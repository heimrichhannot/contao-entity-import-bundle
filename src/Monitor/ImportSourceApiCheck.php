<?php

/*
 * Copyright (c) 2026 Heimrich & Hannot GmbH
 *
 * @license LGPL-3.0-or-later
 */

namespace HeimrichHannot\EntityImportBundle\Monitor;

use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\StringUtil;
use Doctrine\DBAL\Connection;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use HeimrichHannot\ContaoMonitorHealthApi\Api\ApiCheckInterface;
use HeimrichHannot\ContaoMonitorHealthApi\Api\ApiStatus;
use HeimrichHannot\EntityImportBundle\Exception\ApiException;
use HeimrichHannot\EntityImportBundle\Exception\SourceException;
use HeimrichHannot\EntityImportBundle\Source\AbstractSource;
use HeimrichHannot\EntityImportBundle\Source\ApiSourceInterface;
use HeimrichHannot\EntityImportBundle\Source\SourceFactory;
use HeimrichHannot\EntityImportBundle\Token\AccessTokenRefresher;

/**
 * Reports to the monitor whether the APIs of the sources that a cronjob imports from accept their credentials, and
 * when the access token expires. Only registered if heimrichhannot/contao-monitorhealth-api is installed.
 *
 * Tokens are refreshed 30 days before they expire (AccessTokenRefreshCron), so fewer than 21 days mean that the
 * refresh keeps failing.
 */
class ImportSourceApiCheck implements ApiCheckInterface
{
    private const WARN_BEFORE = 21 * 86400;

    private const ERROR_BEFORE = 7 * 86400;

    private const LOGIN_BEFORE = 30 * 86400;

    public function __construct(
        private readonly Connection $connection,
        private readonly ContaoFramework $framework,
        private readonly SourceFactory $sourceFactory,
        private readonly ?ClientInterface $client = null,
    ) {
    }

    public function check(): iterable
    {
        $this->framework->initialize();

        $rows = $this->connection->fetchAllAssociative(
            'SELECT * FROM tl_entity_import_source WHERE id IN (SELECT pid FROM tl_entity_import_config WHERE useCron = ?) ORDER BY id',
            ['1'],
        );

        foreach ($rows as $row) {
            // files and databases have no API; their errors are mailed by the import itself
            if (!\in_array($row['type'], ['instagram', 'facebook', 'youtube', 'linkedin'], true)) {
                continue;
            }

            $source = $this->sourceFactory->createInstance((int) $row['id']);

            if ($source instanceof ApiSourceInterface) {
                yield 'entity_import_source_'.$row['id'] => $this->getStatus($source, $row);
            }
        }
    }

    private function getStatus(ApiSourceInterface $source, array $row): ApiStatus
    {
        $label = StringUtil::decodeEntities((string) $row['title']);
        $expires = (int) ($row['accessTokenExpiration'] ?? 0) ?: null;

        if ($source instanceof AbstractSource) {
            $source->setHttpClient($this->client ?? new Client(['timeout' => 5, 'connect_timeout' => 5]));
        }

        $start = microtime(true);

        try {
            $source->testApi();
        } catch (SourceException $e) {
            $temporary = $e instanceof ApiException && (0 === $e->getCode() || 429 === $e->getCode() || $e->getCode() >= 500);

            return new ApiStatus($label, $temporary ? ApiStatus::WARNING : ApiStatus::ERROR, $e->getMessage(), null, $expires);
        }

        $duration = (int) round((microtime(true) - $start) * 1000);
        $left = null === $expires ? null : $expires - time();

        [$status, $message] = match (true) {
            null !== $left && $left <= 0 => [ApiStatus::ERROR, 'Zugangsdaten angenommen, der Token ist laut Import-Quelle aber abgelaufen.'],
            null !== $left && $left <= self::ERROR_BEFORE => [ApiStatus::ERROR, 'Der Token läuft in wenigen Tagen ab und wurde nicht verlängert.'],
            null !== $left && $left <= self::WARN_BEFORE => [ApiStatus::WARNING, 'Der Token läuft bald ab und wurde nicht verlängert.'],
            'linkedin' === $row['type'] && AccessTokenRefresher::linkedInRefreshTokenExpired($row, self::LOGIN_BEFORE) => [ApiStatus::WARNING, 'Neue LinkedIn-Anmeldung in der Import-Quelle nötig.'],
            default => [ApiStatus::OK, 'Zugangsdaten angenommen.'],
        };

        return new ApiStatus($label, $status, $message, $duration, $expires);
    }
}
