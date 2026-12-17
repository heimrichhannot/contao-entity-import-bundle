<?php

/*
 * Copyright (c) 2026 Heimrich & Hannot GmbH
 *
 * @license LGPL-3.0-or-later
 */

namespace HeimrichHannot\EntityImportBundle\Notification;

use Contao\Config;
use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\Email;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Reports errors of importers and access tokens to the Contao system log and by email, as configured in
 * huh_entity_import.debug. By default only importers with useCron send emails: nobody sees the errors of the others
 * but the person who runs them.
 */
class ErrorNotifier
{
    /**
     * @param array{debug: array{contao_log: bool, email: bool|null}} $config
     */
    public function __construct(
        private readonly ContaoFramework $framework,
        private readonly RequestStack $requestStack,
        #[Autowire(service: 'monolog.logger.contao.error')]
        private readonly LoggerInterface $contaoErrorLogger,
        #[Autowire(param: 'huh_entity_import')]
        private readonly array $config,
    ) {
    }

    public function log(string $message): void
    {
        if ($this->config['debug']['contao_log']) {
            $this->contaoErrorLogger->error($message);
        }
    }

    /**
     * @param string $recipients Comma separated; the administrator's address (Contao settings) if empty
     * @param string $domain     The website the message is about; the current host if empty
     * @param bool   $usesCron   Whether the message is about an importer with useCron
     *
     * @return bool False if the email should have been sent, but could not
     */
    public function mail(string $subject, string $text, string $recipients, string $domain, bool $usesCron): bool
    {
        if (!($this->config['debug']['email'] ?? $usesCron)) {
            return true;
        }

        $this->framework->initialize();

        $recipients = $recipients ?: (string) $this->framework->getAdapter(Config::class)->get('adminEmail');
        $domain = $domain ?: $this->requestStack->getCurrentRequest()?->getHost() ?: (string) gethostname();

        try {
            if ('' === $recipients) {
                throw new \RuntimeException('no administrator email address in the Contao settings');
            }

            $email = $this->framework->createInstance(Email::class);
            $email->subject = $this->plainText($subject);
            $email->text = $this->plainText($text)."\n\nWebsite: ".$domain."\n";

            if (!$email->sendTo($recipients)) {
                throw new \RuntimeException('the mailer refused it');
            }
        } catch (\Throwable $e) {
            $this->contaoErrorLogger->error(sprintf('Entity import: the error notification could not be sent (%s).', $e->getMessage()));

            return false;
        }

        return true;
    }

    /**
     * Contao stores titles with encoded entities.
     */
    private function plainText(string $value): string
    {
        return html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
}
