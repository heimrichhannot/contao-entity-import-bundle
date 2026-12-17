<?php

/*
 * Copyright (c) 2026 Heimrich & Hannot GmbH
 *
 * @license LGPL-3.0-or-later
 */

namespace HeimrichHannot\EntityImportBundle\Tests\Monitor;

use Contao\CoreBundle\Framework\ContaoFramework;
use Doctrine\DBAL\Connection;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use HeimrichHannot\ContaoMonitorHealthApi\Api\ApiCheckInterface;
use HeimrichHannot\EntityImportBundle\Monitor\ImportSourceApiCheck;
use HeimrichHannot\EntityImportBundle\Source\FacebookSource;
use HeimrichHannot\EntityImportBundle\Source\InstagramSource;
use HeimrichHannot\EntityImportBundle\Source\LinkedInSource;
use HeimrichHannot\EntityImportBundle\Source\SourceFactory;
use HeimrichHannot\EntityImportBundle\Source\YouTubeSource;
use HeimrichHannot\EntityImportBundle\Tests\Source\SourceTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

if (!interface_exists(ApiCheckInterface::class)) {
    require_once __DIR__.'/../Fixtures/MonitorHealth/stubs.php';
}

class ImportSourceApiCheckTest extends SourceTestCase
{
    private const INSTAGRAM = ['id' => 32, 'title' => 'Instagram &#40;Test&#41;', 'type' => 'instagram', 'instagramApi' => 'instagram', 'metaApiVersion' => 'v24.0', 'instagramAccessToken' => 'SECRET'];

    /**
     * @param class-string $class
     */
    #[DataProvider('sources')]
    public function testAsksForAsLittleAsPossible(string $class, array $row, string $url, array $query, string $body = '{"id": "1"}'): void
    {
        [$status] = $this->runCheck($class, $row + ['id' => 1, 'title' => 'x'], new Response(200, [], $body));

        $this->assertSame(['ok', 'Zugangsdaten angenommen.', null], [$status->status, $status->message, $status->expiresAt]);
        $this->assertCount(1, $this->history);
        $this->assertSame($url, (string) $this->history[0]['request']->getUri()->withQuery(''));
        $this->assertSame($query, $this->requestQuery());
    }

    public static function sources(): iterable
    {
        yield 'instagram' => [InstagramSource::class, self::INSTAGRAM, 'https://graph.instagram.com/v24.0/me', ['access_token' => 'SECRET', 'fields' => 'id']];
        yield 'instagram with facebook login' => [InstagramSource::class, ['instagramApi' => 'facebook', 'appId' => '1', 'instagramUserID' => '178'] + self::INSTAGRAM, 'https://graph.facebook.com/v24.0/178', ['access_token' => 'SECRET', 'fields' => 'id']];
        yield 'facebook' => [FacebookSource::class, ['type' => 'facebook', 'facebookPageId' => '5', 'facebookAccessToken' => 'SECRET', 'metaApiVersion' => 'v24.0', 'appSecret' => ''], 'https://graph.facebook.com/v24.0/5', ['fields' => 'id', 'access_token' => 'SECRET']];
        yield 'linkedin' => [LinkedInSource::class, ['type' => 'linkedin', 'appPageId' => '5', 'linkedinAccessToken' => 'SECRET', 'linkedInVersion' => '202511'], 'https://api.linkedin.com/rest/posts', ['author' => 'urn:li:organization:5', 'q' => 'author', 'count' => '1']];
        yield 'youtube' => [YouTubeSource::class, ['type' => 'youtube', 'apiKey' => 'SECRET', 'youtubeMode' => 'channel', 'youtubeChannel' => 'UC1'], 'https://www.googleapis.com/youtube/v3/channels', ['id' => 'UC1', 'part' => 'contentDetails', 'key' => 'SECRET'], '{"items":[{"contentDetails":{"relatedPlaylists":{"uploads":"UU1"}}}]}'];
    }

    #[DataProvider('expiries')]
    public function testReportsTokensThatWereNotRefreshed(int $days, string $expected): void
    {
        $expires = time() + $days * 86400;
        [$status] = $this->runCheck(InstagramSource::class, ['accessTokenExpiration' => (string) $expires] + self::INSTAGRAM, new Response(200, [], '{"id": "1"}'));

        $this->assertSame([$expected, $expires, 'Instagram (Test)'], [$status->status, $status->expiresAt, $status->label]);
    }

    public static function expiries(): iterable
    {
        yield [50, 'ok'];
        yield [22, 'ok'];
        yield [20, 'warning'];
        yield [6, 'error'];
        yield [-1, 'error'];
    }

    #[DataProvider('failures')]
    public function testReportsFailuresWithoutTheToken(Response|ConnectException $response, string $expected, string $message): void
    {
        [$status] = $this->runCheck(InstagramSource::class, self::INSTAGRAM, $response);

        $this->assertSame([$expected, $message], [$status->status, $status->message]);
    }

    public static function failures(): iterable
    {
        yield 'expired token' => [new Response(400, [], '{"error":{"message":"Session has expired"}}'), 'error', 'HTTP 400: Session has expired'];
        yield 'server error' => [new Response(503), 'warning', 'HTTP 503'];
        yield 'no connection' => [new ConnectException('https://graph.instagram.com/?access_token=SECRET', new Request('GET', '/')), 'warning', 'The API could not be reached.'];
    }

    public function testReportsMissingCredentials(): void
    {
        [$status] = $this->runCheck(InstagramSource::class, ['instagramAccessToken' => ''] + self::INSTAGRAM);

        $this->assertSame('error', $status->status);
    }

    public function testReportsThatLinkedInNeedsANewLogin(): void
    {
        [$status] = $this->runCheck(LinkedInSource::class, [
            'id' => 1, 'title' => 'x', 'type' => 'linkedin', 'appPageId' => '5', 'linkedinAccessToken' => 'SECRET', 'linkedInVersion' => '202511',
            'accessTokenExpiration' => (string) (time() + 50 * 86400), 'linkedinRefreshTokenExpires' => (string) (time() + 10 * 86400),
        ], new Response(200, [], '{"elements":[]}'));

        $this->assertSame('warning', $status->status);
    }

    public function testSkipsFiles(): void
    {
        $this->assertSame([], $this->runCheck(InstagramSource::class, ['type' => 'file'] + self::INSTAGRAM));
    }

    private function runCheck(string $class, array $row, Response|ConnectException ...$responses): array
    {
        $factory = $this->createStub(SourceFactory::class);
        $factory->method('createInstance')->willReturn($this->createSource($class, $row, []));

        $connection = $this->createStub(Connection::class);
        $connection->method('fetchAllAssociative')->willReturn([$row]);

        return array_values([...(new ImportSourceApiCheck($connection, $this->createStub(ContaoFramework::class), $factory, $this->mockHttpClient($responses)))->check()]);
    }
}
