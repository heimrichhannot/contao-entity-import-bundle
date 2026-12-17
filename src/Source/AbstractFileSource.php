<?php

/*
 * Copyright (c) 2021 Heimrich & Hannot GmbH
 *
 * @license LGPL-3.0-or-later
 */

namespace HeimrichHannot\EntityImportBundle\Source;

use Contao\StringUtil;
use Ausi\SlugGenerator\SlugGenerator;
use HeimrichHannot\EntityImportBundle\EventListener\DataContainer\EntityImportSourceContainer;
use HeimrichHannot\EntityImportBundle\Event\AfterFileSourceGetContentEvent;
use HeimrichHannot\EntityImportBundle\Event\BeforeAuthenticationEvent;
use HeimrichHannot\EntityImportBundle\Exception\SourceException;
use Contao\FilesModel;
use HeimrichHannot\UtilsBundle\Util\Utils;
use Contao\CoreBundle\InsertTag\InsertTagParser;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

abstract class AbstractFileSource extends AbstractSource
{
    /**
     * Why the last getFileContent() could not read the file, null if it could.
     */
    protected ?string $retrievalError = null;

    /**
     * AbstractFileSource constructor.
     */
    public function __construct(
        protected EventDispatcherInterface $eventDispatcher,
        Utils $utils,
        ParameterBagInterface $parameterBag,
        InsertTagParser $insertTagParser
    )
    {
        parent::__construct($utils, $parameterBag, $insertTagParser);
    }

    public function getLinesFromFile(int $limit, bool $cache = false): string
    {
        $fileContent = $this->getFileContent($cache);
        $lines = explode("\n", $fileContent);

        return implode("\n", \array_slice($lines, 0, $limit));
    }

    public function getFileContent(bool $cache = false): string
    {
        $content = '';
        $this->retrievalError = null;
        $projectDir = $this->parameterBag->get('kernel.project_dir');

        switch ($this->sourceModel->retrievalType) {
            case EntityImportSourceContainer::RETRIEVAL_TYPE_CONTAO_FILE_SYSTEM:
                $fileModel = FilesModel::findByUuid($this->sourceModel->fileSRC);

                if (null === $fileModel) {
                    $this->retrievalError = 'The file does not exist.';

                    break;
                }

                $path = $projectDir.'/'.$fileModel->path;

                if (file_exists($path)) {
                    $content = file_get_contents($path);
                } else {
                    $this->retrievalError = 'The file does not exist.';
                }

                break;

            case EntityImportSourceContainer::RETRIEVAL_TYPE_HTTP:
                $auth = [];

                if (null !== $this->sourceModel->httpAuth) {
                    $httpAuth = StringUtil::deserialize($this->sourceModel->httpAuth, true);
                    $auth = ['auth' => [$httpAuth['username'], $httpAuth['password']]];
                }

                if (!$this->sourceModel->httpMethod || !$this->sourceModel->sourceUrl) {
                    return '';
                }

                $event = $this->eventDispatcher->dispatch(new BeforeAuthenticationEvent($auth, $this->sourceModel), BeforeAuthenticationEvent::NAME);

                if ($cache) {
                    $generator = new SlugGenerator();
                    $cacheKey = $generator->generate($this->sourceModel->sourceUrl);
                    $content = $this->getValueFromRemoteCache($cacheKey);

                    if (empty($content)) {
                        $result = $this->storeValueToRemoteCache($this->sourceModel->sourceUrl, $cacheKey, $this->sourceModel->httpMethod, $event->getAuth());
                        $content = $this->getValueFromRemoteCache($cacheKey);
                        $this->setRetrievalErrorFromStatus($result['statusCode']);
                    }

                    break;
                }

                $result = $this->getContentFromUrl($this->sourceModel->httpMethod, $this->sourceModel->sourceUrl, $event->getAuth());
                $content = $result['result'];
                $this->setRetrievalErrorFromStatus($result['statusCode']);

                break;

            case EntityImportSourceContainer::RETRIEVAL_TYPE_ABSOLUTE_PATH:
                $path = $this->sourceModel->absolutePath;

                if (file_exists($path)) {
                    $content = file_get_contents($path);
                } else {
                    $this->retrievalError = 'The file does not exist.';
                }

                break;
        }

        $event = $this->eventDispatcher->dispatch(new AfterFileSourceGetContentEvent($content, $this->sourceModel), AfterFileSourceGetContentEvent::NAME);

        // a listener provided the content
        if ($event->getContent() !== $content) {
            $this->retrievalError = null;
        }

        return $event->getContent();
    }

    /**
     * To be called by getMappedData() after reading the file, so an import does not go on with no or wrong data.
     *
     * @throws SourceException
     */
    protected function assertFileRetrieved(): void
    {
        if (null !== $this->retrievalError) {
            throw new SourceException($this->retrievalError);
        }
    }

    private function setRetrievalErrorFromStatus(int $statusCode): void
    {
        if ($statusCode < 200 || $statusCode > 299) {
            $this->retrievalError = 0 === $statusCode ? 'The URL could not be reached.' : sprintf('The URL answered with HTTP %s.', $statusCode);
        }
    }
}
