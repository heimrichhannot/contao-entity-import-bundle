<?php

namespace HeimrichHannot\EntityImportBundle\EventListener\DataContainer;

use Contao\Config;
use Contao\CoreBundle\DependencyInjection\Attribute\AsCallback;
use Contao\Database;
use Contao\Date;
use Contao\DataContainer;
use Contao\Message;
use Contao\Model;
use Contao\StringUtil;
use Contao\System;
use Contao\Widget;
use Doctrine\DBAL\Connection;
use HeimrichHannot\EntityImportBundle\Event\AddSourceFieldMappingPresetsEvent;
use HeimrichHannot\EntityImportBundle\Exception\AccessTokenException;
use HeimrichHannot\EntityImportBundle\LinkedIn\LinkedInLogin;
use HeimrichHannot\EntityImportBundle\Meta\MetaLogin;
use HeimrichHannot\EntityImportBundle\Model\EntityImportSourceModel;
use HeimrichHannot\EntityImportBundle\Source\AbstractFileSource;
use HeimrichHannot\EntityImportBundle\Source\CSVFileSource;
use HeimrichHannot\EntityImportBundle\Source\FacebookSource;
use HeimrichHannot\EntityImportBundle\Source\LinkedInSource;
use HeimrichHannot\EntityImportBundle\Source\RSSFileSource;
use HeimrichHannot\EntityImportBundle\Source\SourceFactory;
use HeimrichHannot\EntityImportBundle\Source\YouTubeSource;
use HeimrichHannot\EntityImportBundle\Token\AccessTokenRefresher;
use HeimrichHannot\EntityImportBundle\Util\EntityImportUtil;
use HeimrichHannot\UtilsBundle\Util\Utils;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

class EntityImportSourceContainer
{
    const TYPE_DATABASE = 'db';
    const TYPE_FILE = 'file';

    const TYPE_YOUTUBE = 'youtube';
    const TYPE_INSTAGRAM = 'instagram';
    const TYPE_FACEBOOK = 'facebook';
    const TYPE_LINKEDIN = 'linkedin';
    const TYPES = [
        self::TYPE_DATABASE,
        self::TYPE_FILE,
        self::TYPE_YOUTUBE,
        self::TYPE_INSTAGRAM,
        self::TYPE_FACEBOOK,
        self::TYPE_LINKEDIN,
    ];

    const RETRIEVAL_TYPE_HTTP = 'http';
    const RETRIEVAL_TYPE_CONTAO_FILE_SYSTEM = 'contao_file_system';
    const RETRIEVAL_TYPE_ABSOLUTE_PATH = 'absolute_path';

    const RETRIEVAL_TYPES = [
        self::RETRIEVAL_TYPE_HTTP,
        self::RETRIEVAL_TYPE_CONTAO_FILE_SYSTEM,
        self::RETRIEVAL_TYPE_ABSOLUTE_PATH,
    ];

    const FILETYPE_CSV = 'csv';
    const FILETYPE_JSON = 'json';
    const FILETYPE_RSS = 'rss';
    const FILETYPE_XML = 'xml';

    const FILETYPES = [
        self::FILETYPE_CSV,
        self::FILETYPE_JSON,
        self::FILETYPE_RSS,
        self::FILETYPE_XML
    ];

    /**
     * The palette selectors that belong to one source type only. All other selectors (`type`) apply
     * to every source.
     *
     * @see restrictSelectorsToType()
     */
    const TYPE_SELECTORS = [
        'retrievalType' => self::TYPE_FILE,
        'fileType' => self::TYPE_FILE,
        'youtubeMode' => self::TYPE_YOUTUBE,
        'instagramApi' => self::TYPE_INSTAGRAM,
    ];

    protected $activeBundles;

    public function __construct(
        private readonly SourceFactory $sourceFactory,
        private readonly Utils $utils,
        private readonly Connection $conn,
        private readonly EntityImportUtil $util,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly RequestStack $requestStack,
        private readonly AccessTokenRefresher $accessTokenRefresher,
        private readonly MetaLogin $metaLogin,
        private readonly LinkedInLogin $linkedInLogin,
    ) {
        $this->activeBundles = System::getContainer()->getParameter('kernel.bundles');
    }

    #[AsCallback('tl_entity_import_source', 'config.onsubmit')]
    public function setPreset(?DataContainer $dc): void
    {
        if (!($preset = $dc->activeRecord->fieldMappingPresets)) {
            return;
        }

        $dca = &$GLOBALS['TL_DCA']['tl_entity_import_source'];

        $this->conn->update('tl_entity_import_source', [
            'fieldMappingPresets' => '',
            'fieldMapping' => serialize($dca['fields']['fieldMappingPresets']['eval']['presets'][$preset]),
        ], ['id' => $dc->id]);
    }

    /**
     * The "refresh access token" checkbox is an action, not a value: it is never stored.
     */
    #[AsCallback('tl_entity_import_source', 'fields.refreshAccessToken.save')]
    public function onSaveRefreshAccessToken(): mixed
    {
        return null;
    }

    /**
     * Ticking "refresh access token" submits the form; refresh the saved token then (like the "request access
     * token" checkbox of pdir/social-feed-bundle).
     */
    #[AsCallback('tl_entity_import_source', 'config.onsubmit')]
    public function refreshAccessToken(?DataContainer $dc): void
    {
        if (null === $dc || !$this->requestStack->getCurrentRequest()?->request->get('refreshAccessToken')) {
            return;
        }

        try {
            $expires = $this->accessTokenRefresher->refresh((int) $dc->id);
        } catch (AccessTokenException $e) {
            Message::addError(sprintf($GLOBALS['TL_LANG']['MSC']['entityImport']['accessTokenRefreshError'], StringUtil::specialchars($e->getMessage())));

            return;
        }

        Message::addConfirmation($expires
            ? sprintf($GLOBALS['TL_LANG']['MSC']['entityImport']['accessTokenRefreshedUntil'], Date::parse(Config::get('datimFormat'), $expires))
            : $GLOBALS['TL_LANG']['MSC']['entityImport']['accessTokenRefreshed']);
    }

    #[AsCallback('tl_entity_import_source', 'config.onload')]
    public function initPalette(?DataContainer $dc): void
    {
        if (null === ($sourceModel = $this->utils->model()->findModelInstanceByPk($dc->table, (int) $dc->id))) {
            return;
        }

        $dca = &$GLOBALS['TL_DCA'][$dc->table];

        $this->restrictSelectorsToType($dc->table, (string) $sourceModel->type);

        // database
        switch ($sourceModel->type) {
            case static::TYPE_INSTAGRAM:
                if (!$this->accessTokenRefresher->supports($sourceModel->row())) {
                    $dca['palettes'][static::TYPE_INSTAGRAM] = str_replace(',refreshAccessToken', '', $dca['palettes'][static::TYPE_INSTAGRAM]);
                }

                $this->addRedirectUriToMetaLoginHelp((int) $sourceModel->id);

                break;

            case static::TYPE_YOUTUBE:
                $this->util->transformFieldMappingSourceValueToSelect(YouTubeSource::getFieldOptions());

                break;

            case static::TYPE_FACEBOOK:
                $this->util->transformFieldMappingSourceValueToSelect(FacebookSource::getFieldOptions());
                $this->addRedirectUriToMetaLoginHelp((int) $sourceModel->id);

                break;

            case static::TYPE_LINKEDIN:
                $this->util->transformFieldMappingSourceValueToSelect(LinkedInSource::getFieldOptions());

                if (!$this->accessTokenRefresher->supports($sourceModel->row())) {
                    $dca['palettes'][static::TYPE_LINKEDIN] = str_replace(',refreshAccessToken', '', $dca['palettes'][static::TYPE_LINKEDIN]);
                }

                $field = &$dca['fields']['linkedinAccessTokenButton'];
                $label = $GLOBALS['TL_LANG']['tl_entity_import_source']['linkedinAccessTokenButton'] ?? ['', '%s'];
                $field['label'] = [$label[0], sprintf($label[1], $this->linkedInLogin->getRedirectUri())];

                break;

            case static::TYPE_DATABASE:
                if (!$sourceModel->dbSourceTable) {
                    $dca['palettes'][static::TYPE_DATABASE] = str_replace('fieldMappingCopier', '', $dca['palettes'][static::TYPE_DATABASE]);
                    $dca['palettes'][static::TYPE_DATABASE] = str_replace('fieldMapping', '', $dca['palettes'][static::TYPE_DATABASE]);
                } else {
                    try {
                        $options = array_values(Database::getInstance()->getFieldNames($sourceModel->dbSourceTable, true));

                        $this->util->transformFieldMappingSourceValueToSelect(
                            array_combine($options, $options)
                        );
                    } catch (\Exception) {
                    }
                }

                break;

            case static::TYPE_FILE:
                $fileType = $sourceModel->fileType;

                switch ($fileType) {
                    case static::FILETYPE_CSV:
                        /** @var CSVFileSource $source */
                        $source = $this->sourceFactory->createInstance($sourceModel->id);

                        $options = [];
                        $fields = $source->getHeadingLine();

                        foreach ($fields as $index => $field) {
                            if ($sourceModel->csvHeaderRow) {
                                $options[' '.$index] = $field.' ['.$GLOBALS['TL_LANG']['MSC']['entityImport']['column'].' '.$index.']';
                            } else {
                                $options[' '.$index] = $GLOBALS['TL_LANG']['MSC']['entityImport']['column'].' '.$index;
                            }
                        }

                        $this->util->transformFieldMappingSourceValueToSelect(
                            $options
                        );

                        $dca['fields']['fileContent']['eval']['rte'] = 'ace';

                        break;

                    case static::FILETYPE_JSON:
                        $dca['fields']['fileContent']['eval']['rte'] = 'ace|json';

                        break;

                    case static::FILETYPE_XML:
                        $dca['fields']['fileContent']['eval']['rte'] = 'ace|xml';

                        break;

                    case static::FILETYPE_RSS:
                        /** @var RSSFileSource $source */
                        $source = $this->sourceFactory->createInstance($sourceModel->id);

                        $options = $source->getPostFieldsAsOptions();

                        $this->util->transformFieldMappingSourceValueToSelect(
                            array_combine($options, $options)
                        );

                        $dca['fields']['fileContent']['eval']['rte'] = 'ace|xml';

                        break;

                    default:
                        break;
                }

                break;
        }

        // field mapping presets
        $event = $this->eventDispatcher->dispatch(
            new AddSourceFieldMappingPresetsEvent([], $sourceModel),
            AddSourceFieldMappingPresetsEvent::NAME
        );

        $presets = $event->getPresets();

        if (empty($presets)) {
            unset($dca['fields']['fieldMappingPresets']);
        } else {
            $options = array_keys($presets);

            asort($presets);

            $dca['fields']['fieldMappingPresets']['options'] = $options;
            $dca['fields']['fieldMappingPresets']['eval']['presets'] = $presets;
        }
    }

    #[AsCallback('tl_entity_import_source', 'fields.fileContent.load')]
    public function onLoadFileContent(?string $value, ?DataContainer $dc)
    {
        if (null === ($sourceModel = $this->utils->model()->findModelInstanceByPk('tl_entity_import_source', (int) $dc->id))) {
            return '';
        }

        if ($sourceModel->type !== static::TYPE_FILE) {
            return '';
        }

        if (!$sourceModel->fileType) {
            return '';
        }

        return $this->getFileContent($sourceModel);
    }

    public function getFileContent(Model $sourceModel)
    {
        /** @var AbstractFileSource $source */
        $source = $this->sourceFactory->createInstance($sourceModel->id);

        switch ($sourceModel->fileType) {
            case static::FILETYPE_CSV:
                return $source->getLinesFromFile(25, true)."\n...";

            case static::FILETYPE_JSON:
                $string = json_decode($source->getFileContent(true));

                return substr(json_encode($string, JSON_PRETTY_PRINT), 0, 50000);

            case static::FILETYPE_XML:
                $xml = simplexml_load_string($source->getFileContent(true));
                $json = json_encode($xml);
                $string = json_decode($json, true);

                return substr(json_encode($string, JSON_PRETTY_PRINT), 0, 50000);

            case static::FILETYPE_RSS:
                return substr($source->getFileContent(true), 0, 50000);
        }

        return $source->getFileContent(true);
    }

    #[AsCallback('tl_entity_import_source', 'fields.dbSourceTable.options')]
    public function getAllTargetTables(?DataContainer $dc): array
    {
        if (null === ($source = $this->utils->model()->findModelInstanceByPk('tl_entity_import_source', (int) $dc->id))) {
            return [];
        }

        try {
            $options = array_values(Database::getInstance()->listTables(null, true));
        } catch (\Exception $e) {
            Message::addError(sprintf($GLOBALS['TL_LANG']['MSC']['entityImport']['dbConnectionError'], $e->getMessage()));

            return [];
        }

        return $options;
    }

    /**
     * The URL of the "request access token" link (HyperlinkWidget) of Facebook and Instagram (Facebook Login) sources.
     */
    public function getMetaAccessTokenGenerationUrl(DataContainer $dc, Widget $widget): string
    {
        $source = $this->conn->fetchAssociative('SELECT * FROM tl_entity_import_source WHERE id = ?', [(int) $dc->id]);

        if (false === $source) {
            return '#';
        }

        try {
            return $this->metaLogin->getAuthorizationUrl($source) ?? '#';
        } catch (AccessTokenException $e) {
            Message::addError(sprintf($GLOBALS['TL_LANG']['MSC']['entityImport']['accessTokenRequestError'], StringUtil::specialchars($e->getMessage())));

            return '#';
        }
    }

    /**
     * The URL of the "request access token" link (HyperlinkWidget) of LinkedIn sources.
     */
    public function getLinkedInAccessTokenGenerationUrl(DataContainer $dc, Widget $widget): string
    {
        $source = $this->conn->fetchAssociative('SELECT * FROM tl_entity_import_source WHERE id = ?', [(int) $dc->id]);

        return (false !== $source ? $this->linkedInLogin->getAuthorizationUrl($source) : null) ?? '#';
    }

    /**
     * Removes the selectors of the other source types from the palette selectors.
     *
     * Contao's palette builder tries the values of *every* selector field of the record as palette
     * names, and the first one that exists wins. The selector columns keep their (default) values
     * whatever the source type is - instagramApi defaults to "facebook", which is also the name of the
     * Facebook palette, so without this a file, database or LinkedIn source is edited with the Facebook
     * palette.
     *
     * While the type is being changed in the form (submitOnChange), the palette is built from the
     * submitted type, so that is the one used here.
     */
    private function restrictSelectorsToType(string $table, string $type): void
    {
        $request = $this->requestStack->getCurrentRequest();

        if (null !== $request && $table === $request->request->get('FORM_SUBMIT') && null !== $request->request->get('type')) {
            $type = (string) $request->request->get('type');
        }

        if (!\is_array($GLOBALS['TL_DCA'][$table]['palettes']['__selector__'] ?? null)) {
            return;
        }

        $selectors = &$GLOBALS['TL_DCA'][$table]['palettes']['__selector__'];
        $selectors = array_values(array_filter(
            $selectors,
            static fn (string $selector): bool => !isset(self::TYPE_SELECTORS[$selector]) || $type === self::TYPE_SELECTORS[$selector],
        ));
    }

    private function addRedirectUriToMetaLoginHelp(int $sourceId): void
    {
        $field = &$GLOBALS['TL_DCA']['tl_entity_import_source']['fields']['metaAccessTokenButton'];
        $label = $GLOBALS['TL_LANG']['tl_entity_import_source']['metaAccessTokenButton'] ?? ['', '%s'];

        $field['label'] = [$label[0], sprintf($label[1], $this->metaLogin->getRedirectUri($sourceId))];
    }
}
