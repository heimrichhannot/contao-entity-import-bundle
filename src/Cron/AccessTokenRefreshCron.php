<?php

/*
 * Copyright (c) 2026 Heimrich & Hannot GmbH
 *
 * @license LGPL-3.0-or-later
 */

namespace HeimrichHannot\EntityImportBundle\Cron;

use Contao\CoreBundle\DependencyInjection\Attribute\AsCronJob;
use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\System;
use Doctrine\DBAL\Connection;
use HeimrichHannot\EntityImportBundle\EventListener\DataContainer\EntityImportSourceContainer;
use HeimrichHannot\EntityImportBundle\Exception\AccessTokenException;
use HeimrichHannot\EntityImportBundle\Notification\ErrorNotifier;
use HeimrichHannot\EntityImportBundle\Token\AccessTokenRefresher;

/**
 * Refreshes every access token that AccessTokenRefresher supports and that expires within the next 30 days (or
 * whose expiry is unknown), so an import source keeps working without a new login.
 *
 * Problems are logged every day. The administrator gets one email per source until the problem is solved, if an
 * importer with useCron uses the source: at once if only a new login helps, for failed refreshes not before 21 days
 * are left, because the next day's attempt usually succeeds.
 */
#[AsCronJob('daily')]
class AccessTokenRefreshCron
{
    private const REFRESH_BEFORE = 30 * 86400;

    private const MAIL_FAILED_REFRESH_BEFORE = 21 * 86400;

    public function __construct(
        private readonly Connection $connection,
        private readonly AccessTokenRefresher $refresher,
        private readonly ContaoFramework $framework,
        private readonly ErrorNotifier $errorNotifier,
    ) {
    }

    public function __invoke(): void
    {
        foreach ($this->connection->fetchAllAssociative('SELECT * FROM tl_entity_import_source') as $source) {
            $errors = [];
            $mail = false;

            if (null !== ($error = $this->getLoginError($source))) {
                $errors[] = $error;
                $mail = true;
            }

            $expires = (int) ($source['accessTokenExpiration'] ?? 0);

            if ($this->refresher->supports($source) && $expires <= time() + self::REFRESH_BEFORE) {
                try {
                    $this->refresher->refresh((int) $source['id']);
                } catch (AccessTokenException $e) {
                    $errors[] = sprintf('the access token could not be refreshed (%s).', $e->getMessage());
                    $mail = $mail || $expires <= time() + self::MAIL_FAILED_REFRESH_BEFORE;
                }
            }

            $locked = (bool) ($source['errorNotificationLock'] ?? '');

            if ([] === $errors) {
                if ($locked) {
                    $this->setLock($source, '');
                }

                continue;
            }

            foreach ($errors as $error) {
                $this->errorNotifier->log(sprintf('Entity import source ID %s: %s', $source['id'], $error));
            }

            if ($mail && !$locked && $this->mail($source, $errors)) {
                $this->setLock($source, '1');
            }
        }
    }

    /**
     * Tokens that cannot be refreshed (any longer), so somebody has to request a new one.
     */
    private function getLoginError(array $source): ?string
    {
        if (EntityImportSourceContainer::TYPE_LINKEDIN !== ($source['type'] ?? '')) {
            return null;
        }

        if (AccessTokenRefresher::linkedInRefreshTokenExpired($source, self::REFRESH_BEFORE)) {
            return sprintf('the LinkedIn refresh token is valid until %s only; please request a new access token in the import source.', date('Y-m-d', (int) $source['linkedinRefreshTokenExpires']));
        }

        $expires = (int) ($source['accessTokenExpiration'] ?? 0);

        if ('' === (string) ($source['linkedinRefreshToken'] ?? '') && $expires > 0 && $expires <= time() + self::REFRESH_BEFORE) {
            return sprintf('the LinkedIn access token is valid until %s only and cannot be refreshed automatically; please request a new one in the import source.', date('Y-m-d', $expires));
        }

        return null;
    }

    private function mail(array $source, array $errors): bool
    {
        $configs = $this->connection->fetchAllAssociative('SELECT errorNotificationEmail, cronDomain FROM tl_entity_import_config WHERE pid = ? AND useCron = ?', [$source['id'], '1']);

        $this->framework->initialize();
        $this->framework->getAdapter(System::class)->loadLanguageFile('default');

        $lang = $GLOBALS['TL_LANG']['MSC']['entityImport'] ?? [];
        $title = (string) ($source['title'] ?? '');
        $expires = (int) ($source['accessTokenExpiration'] ?? 0);

        return $this->errorNotifier->mail(
            sprintf($lang['accessTokenEmailSubject'] ?? 'The access token of the import source "%s" needs attention', $title),
            sprintf(
                $lang['accessTokenEmailText'] ?? "Import source: %s\nAccess token valid until: %s\nError: %s",
                sprintf('%s (ID %s)', $title, $source['id']),
                $expires > 0 ? date('Y-m-d H:i', $expires) : '?',
                implode("\n", $errors),
            ),
            implode(',', array_unique(array_filter(array_column($configs, 'errorNotificationEmail')))),
            (string) (array_values(array_filter(array_column($configs, 'cronDomain')))[0] ?? ''),
            [] !== $configs,
        );
    }

    private function setLock(array $source, string $lock): void
    {
        $this->connection->update('tl_entity_import_source', ['errorNotificationLock' => $lock], ['id' => $source['id']]);
    }
}
