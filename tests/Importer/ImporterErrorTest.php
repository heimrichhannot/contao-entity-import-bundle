<?php

/*
 * Copyright (c) 2026 Heimrich & Hannot GmbH
 *
 * @license LGPL-3.0-or-later
 */

namespace HeimrichHannot\EntityImportBundle\Tests\Importer;

use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\CoreBundle\InsertTag\InsertTagParser;
use Contao\CoreBundle\Slug\Slug;
use Contao\TestCase\ContaoTestCase;
use Doctrine\DBAL\Connection;
use HeimrichHannot\EntityImportBundle\Exception\SourceException;
use HeimrichHannot\EntityImportBundle\Importer\Importer;
use HeimrichHannot\EntityImportBundle\Model\EntityImportConfigModel;
use HeimrichHannot\EntityImportBundle\Notification\ErrorNotifier;
use HeimrichHannot\EntityImportBundle\Source\SourceInterface;
use HeimrichHannot\EntityImportBundle\Util\EntityImportUtil;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class ImporterErrorTest extends ContaoTestCase
{
    #[DataProvider('errors')]
    public function testASourceErrorFailsTheImportAndIsReportedOnce(\Throwable $error): void
    {
        $notifier = $this->createMock(ErrorNotifier::class);
        $notifier->expects($this->once())->method('log')->with('Importer "Instagram (ID 26)" failed: '.$error->getMessage());
        $notifier
            ->expects($this->once())
            ->method('mail')
            ->with($this->stringContains('Instagram'), $this->stringContains($error->getMessage()), 'editor@example.org', 'example.org', true)
            ->willReturn(true)
        ;

        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())->method('update')->with('tl_entity_import_config', ['errorNotificationLock' => '1'], ['id' => 26]);
        $connection->expects($this->never())->method('executeStatement');

        $this->assertSame(['state' => 'error', 'error' => $error->getMessage()], $this->createImporter($error, $notifier, $connection)->run());
    }

    public static function errors(): iterable
    {
        yield 'source error' => [new SourceException('HTTP 400: Session has expired')];
        yield 'PHP error' => [new \TypeError('Argument #1 ($data) must be of type array, null given')];
    }

    public function testIsNotReportedAgain(): void
    {
        $notifier = $this->createMock(ErrorNotifier::class);
        $notifier->expects($this->never())->method('mail');

        $this->createImporter(new SourceException('x'), $notifier, $this->createStub(Connection::class), '1')->run();
    }

    public function testADryRunIsNotReported(): void
    {
        $notifier = $this->createMock(ErrorNotifier::class);
        $notifier->expects($this->never())->method('mail');

        $importer = $this->createImporter(new SourceException('x'), $notifier, $this->createStub(Connection::class));
        $importer->setDryRun(true);
        $importer->run();
    }

    public function testTriesAgainIfTheMailCouldNotBeSent(): void
    {
        $notifier = $this->createStub(ErrorNotifier::class);
        $notifier->method('mail')->willReturn(false);

        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('update');

        $this->createImporter(new SourceException('x'), $notifier, $connection)->run();
    }

    private function createImporter(\Throwable $error, ErrorNotifier $notifier, Connection $connection, string $lock = ''): Importer
    {
        $source = $this->createStub(SourceInterface::class);
        $source->method('getMappedData')->willThrowException($error);

        return new Importer(
            new ParameterBag(),
            $this->createStub(ContaoFramework::class),
            $this->createClassWithPropertiesStub(EntityImportConfigModel::class, [
                'id' => 26, 'title' => 'Instagram', 'useCron' => '1', 'cronDomain' => 'example.org', 'errorNotificationEmail' => 'editor@example.org', 'errorNotificationLock' => $lock,
            ]),
            $source,
            new EventDispatcher(),
            new RequestStack(),
            $connection,
            $this->createStub(EntityImportUtil::class),
            $this->createStub(Slug::class),
            $this->createStub(HttpClientInterface::class),
            $this->createStub(InsertTagParser::class),
            $notifier,
        );
    }
}
