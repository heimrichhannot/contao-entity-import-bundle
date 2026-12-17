<?php

/*
 * Copyright (c) 2026 Heimrich & Hannot GmbH
 *
 * @license LGPL-3.0-or-later
 */

namespace HeimrichHannot\EntityImportBundle\Tests\Source;

use GuzzleHttp\Psr7\Response;
use HeimrichHannot\EntityImportBundle\Event\AfterFileSourceGetContentEvent;
use HeimrichHannot\EntityImportBundle\Exception\SourceException;
use HeimrichHannot\EntityImportBundle\Source\JSONFileSource;
use HeimrichHannot\UtilsBundle\Util\Utils;
use Contao\CoreBundle\InsertTag\InsertTagParser;
use HeimrichHannot\EntityImportBundle\Model\EntityImportSourceModel;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\EventDispatcher\EventDispatcher;

class JSONFileSourceTest extends SourceTestCase
{
    public function testReadsTheItems(): void
    {
        $this->assertSame([['id' => 1], ['id' => 2]], $this->createFileSource(new Response(200, [], '{"data": [{"id": 1}, {"id": 2}]}'))->getMappedData());
    }

    #[DataProvider('failures')]
    public function testReportsFailedRequests(Response $response, string $message): void
    {
        $source = $this->createFileSource($response);

        $this->expectExceptionObject(new SourceException($message));

        $source->getMappedData();
    }

    public static function failures(): iterable
    {
        yield 'error with a JSON body' => [new Response(500, [], '{"data": []}'), 'The URL answered with HTTP 500.'];
        yield 'HTML instead of JSON' => [new Response(200, [], '<h1>Maintenance</h1>'), 'The file contains no valid JSON.'];
    }

    public function testAListenerMayProvideTheContent(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(AfterFileSourceGetContentEvent::NAME, static fn (AfterFileSourceGetContentEvent $event) => $event->setContent('{"data": [{"id": 3}]}'));

        $this->assertSame([['id' => 3]], $this->createFileSource(new Response(401), $dispatcher)->getMappedData());
    }

    private function createFileSource(Response $response, ?EventDispatcher $dispatcher = null): JSONFileSource
    {
        $source = new JSONFileSource($dispatcher ?? new EventDispatcher(), $this->createStub(Utils::class), new ParameterBag(['kernel.project_dir' => '/']), $this->createStub(InsertTagParser::class));
        $source->setHttpClient($this->mockHttpClient([$response]));
        $source->setSourceModel($this->createClassWithPropertiesStub(EntityImportSourceModel::class, [
            'retrievalType' => 'http',
            'httpMethod' => 'GET',
            'httpAuth' => null,
            'sourceUrl' => 'https://example.org/data.json',
            'pathToDataArray' => 'data',
            'fieldMapping' => self::mapping(['id']),
        ]));

        return $source;
    }
}
