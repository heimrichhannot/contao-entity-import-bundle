<?php

/*
 * Copyright (c) 2026 Heimrich & Hannot GmbH
 *
 * @license LGPL-3.0-or-later
 */

namespace HeimrichHannot\EntityImportBundle\Tests\Cron;

use Contao\CoreBundle\Framework\ContaoFramework;
use Doctrine\DBAL\Connection;
use HeimrichHannot\EntityImportBundle\Cron\AccessTokenRefreshCron;
use HeimrichHannot\EntityImportBundle\Exception\AccessTokenException;
use HeimrichHannot\EntityImportBundle\Notification\ErrorNotifier;
use HeimrichHannot\EntityImportBundle\Token\AccessTokenRefresher;
use PHPUnit\Framework\TestCase;

class AccessTokenRefreshCronTest extends TestCase
{
    private array $refreshed = [];
    private array $logs = [];
    private array $mails = [];
    private array $locks = [];

    public function testRefreshesTokensThatExpireWithin30DaysOrWhoseExpiryIsUnknown(): void
    {
        $this->runCron([
            ['id' => 1, 'accessTokenExpiration' => self::days(10)],
            ['id' => 2, 'accessTokenExpiration' => self::days(50)],
            ['id' => 3, 'accessTokenExpiration' => ''],
            ['id' => 4, 'accessTokenExpiration' => '', 'unsupported' => true],
            ['id' => 5, 'accessTokenExpiration' => '', 'fails' => true],
        ]);

        $this->assertSame([1, 3, 5], $this->refreshed);
        $this->assertSame(['Entity import source ID 5: the access token could not be refreshed (HTTP 400: Session has expired).'], $this->logs);
    }

    public function testMailsAFailedRefreshOnceWhen21DaysAreLeft(): void
    {
        $this->runCron([
            ['id' => 1, 'title' => 'early', 'accessTokenExpiration' => self::days(29), 'fails' => true],
            ['id' => 2, 'title' => 'Instagram', 'accessTokenExpiration' => self::days(20), 'fails' => true],
            ['id' => 3, 'title' => 'known', 'accessTokenExpiration' => self::days(10), 'fails' => true, 'errorNotificationLock' => '1'],
        ], [['errorNotificationEmail' => 'editor@example.org', 'cronDomain' => ''], ['errorNotificationEmail' => '', 'cronDomain' => 'example.org']]);

        $this->assertCount(3, $this->logs);
        $this->assertCount(1, $this->mails);
        [$subject, $text, $recipients, $domain, $usesCron] = $this->mails[0];
        $this->assertStringContainsString('Instagram', $subject);
        $this->assertStringContainsString('HTTP 400: Session has expired', $text);
        $this->assertSame(['editor@example.org', 'example.org', true], [$recipients, $domain, $usesCron]);
        $this->assertSame([2 => '1'], $this->locks);
    }

    public function testTellsTheNotifierThatNoCronImporterUsesTheSource(): void
    {
        $this->runCron([['id' => 2, 'accessTokenExpiration' => self::days(5), 'fails' => true]], []);

        $this->assertFalse($this->mails[0][4]);
    }

    public function testReportsAgainAfterTheTokenWasValid(): void
    {
        $this->runCron([
            ['id' => 1, 'accessTokenExpiration' => self::days(50), 'errorNotificationLock' => '1'],
            ['id' => 2, 'accessTokenExpiration' => self::days(5), 'errorNotificationLock' => '1'],
        ]);

        $this->assertSame([1 => '', 2 => ''], $this->locks);
        $this->assertSame([], $this->mails);
    }

    public function testReportsLinkedInTokensThatNeedANewLogin(): void
    {
        $this->runCron([
            ['id' => 9, 'type' => 'linkedin', 'unsupported' => true, 'accessTokenExpiration' => self::days(50), 'linkedinRefreshToken' => 'r', 'linkedinRefreshTokenExpires' => self::days(10)],
            ['id' => 10, 'type' => 'linkedin', 'unsupported' => true, 'accessTokenExpiration' => self::days(50), 'linkedinRefreshToken' => 'r', 'linkedinRefreshTokenExpires' => self::days(300)],
            ['id' => 11, 'type' => 'linkedin', 'unsupported' => true, 'accessTokenExpiration' => self::days(25), 'linkedinRefreshToken' => '', 'linkedinRefreshTokenExpires' => ''],
        ]);

        $this->assertSame([
            sprintf('Entity import source ID 9: the LinkedIn refresh token is valid until %s only; please request a new access token in the import source.', date('Y-m-d', (int) self::days(10))),
            sprintf('Entity import source ID 11: the LinkedIn access token is valid until %s only and cannot be refreshed automatically; please request a new one in the import source.', date('Y-m-d', (int) self::days(25))),
        ], $this->logs);
        $this->assertSame([9 => '1', 11 => '1'], $this->locks);
    }

    private static function days(int $days): string
    {
        return (string) (time() + $days * 86400);
    }

    private function runCron(array $sources, array $configs = [['errorNotificationEmail' => '', 'cronDomain' => '']]): void
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchAllAssociative')->willReturnCallback(static fn (string $sql): array => str_contains($sql, 'tl_entity_import_config') ? $configs : $sources);
        $connection->method('update')->willReturnCallback(function (string $table, array $set, array $where): int {
            $this->locks[$where['id']] = $set['errorNotificationLock'];

            return 1;
        });

        $failing = array_column(array_filter($sources, static fn (array $source): bool => isset($source['fails'])), 'id');

        $refresher = $this->createStub(AccessTokenRefresher::class);
        $refresher->method('supports')->willReturnCallback(static fn (array $source): bool => !isset($source['unsupported']));
        $refresher->method('refresh')->willReturnCallback(function (int $id) use ($failing): int {
            $this->refreshed[] = $id;

            if (\in_array($id, $failing, true)) {
                throw new AccessTokenException('HTTP 400: Session has expired');
            }

            return time() + 5184000;
        });

        $notifier = $this->createStub(ErrorNotifier::class);
        $notifier->method('log')->willReturnCallback(function (string $message): void { $this->logs[] = $message; });
        $notifier->method('mail')->willReturnCallback(function (mixed ...$arguments): bool {
            $this->mails[] = $arguments;

            return true;
        });

        (new AccessTokenRefreshCron($connection, $refresher, $this->createStub(ContaoFramework::class), $notifier))();
    }
}
