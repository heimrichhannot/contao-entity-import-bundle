<?php

/*
 * Copyright (c) 2026 Heimrich & Hannot GmbH
 *
 * @license LGPL-3.0-or-later
 */

namespace HeimrichHannot\EntityImportBundle\Tests\Source;

use GuzzleHttp\Psr7\Response;
use HeimrichHannot\EntityImportBundle\Exception\SourceException;
use HeimrichHannot\EntityImportBundle\Source\InstagramSource;

class InstagramSourceTest extends SourceTestCase
{
    private const MODEL = ['instagramApi' => 'instagram', 'metaApiVersion' => 'v24.0', 'instagramAccessToken' => 'IGA-test-token'];

    public function testReadsThePostsOfTheFeed(): void
    {
        $source = $this->createSource(InstagramSource::class, self::MODEL + ['fieldMapping' => self::mapping(['id', 'timestamp', 'media_url'])], [
            new Response(200, [], json_encode(['data' => [
                ['id' => '1', 'media_type' => 'IMAGE', 'media_url' => 'https://example.org/1.jpg', 'timestamp' => '2026-11-05T16:43:33+0000'],
                ['id' => '2', 'media_type' => 'VIDEO', 'thumbnail_url' => 'https://example.org/2.jpg', 'timestamp' => '', 'is_shared_to_feed' => false],
            ]])),
        ]);

        $this->assertSame([['id' => '1', 'timestamp' => 1793897013, 'media_url' => 'https://example.org/1.jpg']], $source->getMappedData());

        $this->assertCount(1, $this->history);
        $this->assertSame('https://graph.instagram.com/v24.0/me/media', (string) $this->history[0]['request']->getUri()->withQuery(''));
        $this->assertSame(['access_token' => 'IGA-test-token', 'fields' => InstagramSource::MEDIA_FIELDS, 'limit' => '100'], $this->requestQuery());
    }

    public function testReadsTheAccountOfAFacebookLogin(): void
    {
        $this->createSource(InstagramSource::class, ['instagramApi' => 'facebook', 'appId' => '1', 'instagramUserID' => '178'] + self::MODEL + ['fieldMapping' => ''], [
            new Response(200, [], json_encode(['data' => []])),
        ])->getMappedData();

        $this->assertSame('https://graph.facebook.com/v24.0/178/media', (string) $this->history[0]['request']->getUri()->withQuery(''));
    }

    public function testReportsAnExpiredTokenWithoutTheToken(): void
    {
        $source = $this->createSource(InstagramSource::class, self::MODEL + ['fieldMapping' => ''], [
            new Response(400, [], json_encode(['error' => ['message' => 'Error validating access token: Session has expired', 'code' => 190]])),
        ]);

        $this->expectExceptionObject(new SourceException('HTTP 400: Error validating access token: Session has expired', 400));

        $source->getMappedData();
    }

    public function testReportsAMissingToken(): void
    {
        $source = $this->createSource(InstagramSource::class, ['instagramAccessToken' => ''] + self::MODEL + ['fieldMapping' => ''], []);

        $this->expectException(SourceException::class);

        $source->getMappedData();
    }
}
