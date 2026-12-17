<?php

/*
 * Copyright (c) 2026 Heimrich & Hannot GmbH
 *
 * @license LGPL-3.0-or-later
 */

namespace HeimrichHannot\EntityImportBundle\Tests\Notification;

use Contao\Config;
use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\Email;
use Contao\TestCase\ContaoTestCase;
use HeimrichHannot\EntityImportBundle\HeimrichHannotContaoEntityImportBundle;
use HeimrichHannot\EntityImportBundle\Notification\ErrorNotifier;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\RequestStack;

class ErrorNotifierTest extends ContaoTestCase
{
    /**
     * @var list<array{recipients: string, subject: string, text: string}>
     */
    private array $mails = [];

    #[DataProvider('mailSettings')]
    public function testMailsImportersWithCronByDefault(array $debug, bool $usesCron, int $mails): void
    {
        $this->assertTrue($this->createNotifier($debug)->mail('Subject', 'Text', '', 'example.org', $usesCron));
        $this->assertCount($mails, $this->mails);
    }

    public static function mailSettings(): iterable
    {
        yield 'default, cron' => [[], true, 1];
        yield 'default, no cron' => [[], false, 0];
        yield 'on, no cron' => [['email' => true], false, 1];
        yield 'off, cron' => [['email' => false], true, 0];
    }

    public function testMailsPlainTextToTheAdministratorOrTheGivenAddress(): void
    {
        $notifier = $this->createNotifier();
        $notifier->mail('Import &#40;Fotos&#41;', 'A &amp; B', '', 'example.org', true);
        $notifier->mail('S', 'T', 'editor@example.org', 'example.org', true);

        $this->assertSame(['recipients' => 'admin@example.org', 'subject' => 'Import (Fotos)', 'text' => "A & B\n\nWebsite: example.org\n"], $this->mails[0]);
        $this->assertSame('editor@example.org', $this->mails[1]['recipients']);
    }

    public function testAFailingMailerIsLoggedAndReported(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')->with('Entity import: the error notification could not be sent (Connection refused).');

        $this->assertFalse($this->createNotifier([], $logger, new \RuntimeException('Connection refused'))->mail('S', 'T', '', '', true));
    }

    public function testLogsUnlessDisabled(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')->with('logged');

        $this->createNotifier([], $logger)->log('logged');
        $this->createNotifier(['contao_log' => false], $logger)->log('not logged');
    }

    private function createNotifier(array $debug = [], ?LoggerInterface $logger = null, ?\Throwable $failure = null): ErrorNotifier
    {
        $config = $this->createStub(\Contao\CoreBundle\Framework\Adapter::class);
        $config->method('__call')->willReturn('admin@example.org');

        $framework = $this->createStub(ContaoFramework::class);
        $framework->method('getAdapter')->willReturnMap([[Config::class, $config]]);
        $framework->method('createInstance')->willReturnCallback(function () use ($failure): Email {
            $data = [];
            $email = $this->createStub(Email::class);
            $email->method('__set')->willReturnCallback(static function (string $key, mixed $value) use (&$data): void {
                $data[$key] = $value;
            });
            $email->method('sendTo')->willReturnCallback(function (string $recipients) use (&$data, $failure): bool {
                if ($failure) {
                    throw $failure;
                }

                $this->mails[] = ['recipients' => $recipients] + $data;

                return true;
            });

            return $email;
        });

        // the real configuration with its defaults
        $extension = (new HeimrichHannotContaoEntityImportBundle())->getContainerExtension();
        $this->assertSame('huh_entity_import', $extension->getAlias());
        $configuration = $extension->getConfiguration([], new ContainerBuilder());

        return new ErrorNotifier($framework, new RequestStack(), $logger ?? new NullLogger(), (new Processor())->processConfiguration($configuration, [['debug' => $debug]]));
    }
}
