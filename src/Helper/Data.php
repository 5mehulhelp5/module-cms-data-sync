<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2025 Sutunam https://www.sutunam.com/
 */

namespace Sutunam\CmsDataSync\Helper;

use Magento\Cms\Api\Data\BlockInterface;
use Magento\Cms\Block\Widget\Block as CmsBlockWidget;
use Magento\Cms\Model\ResourceModel\Block\CollectionFactory as BlockCollectionFactory;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\DataObject;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Filesystem;
use Magento\Framework\Filter\FilterManager;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Store\Model\StoreRepository;
use Magento\Theme\Model\ResourceModel\Theme;
use Magento\Theme\Model\ThemeFactory;
use Magento\Widget\Model\ResourceModel\Widget\Instance\CollectionFactory as WidgetInstanceCollectionFactory;
use Magento\Widget\Model\Widget\Instance;
use Psr\Log\LoggerInterface;
use Sutunam\CmsDataSync\Api\Data\BlockInterface as SutunamBlockInterface;
use Sutunam\CmsDataSync\Api\Data\WidgetInstanceInterface;
use Sutunam\CmsDataSync\Api\Data\WidgetInstancePageInterface;
use Sutunam\CmsDataSync\Helper\Config as ConfigHelper;

class Data
{
    public const STORES_MAPPED = 'stores_mapped';

    public const STORES_UNMAPPED = 'stores_unmapped';

    /**
     * Seconds a media download may take
     */
    private const MEDIA_DOWNLOAD_TIMEOUT = 30;

    /**
     * Stream context of the media downloads: a remote host that does not answer cannot block the sync
     */
    private const MEDIA_CONTEXT_OPTIONS = ['http' => ['timeout' => self::MEDIA_DOWNLOAD_TIMEOUT]];

    /**
     * Regex of a media path of the WYSIWYG folder, also of a resized copy that the Media Gallery inserts from
     * ".renditions/" (the file is saved at the same path, as the content keeps it)
     */
    private const MEDIA_PATH_REGEX = '(?:\\.renditions\\/)?wysiwyg\\/';

    /**
     * @var array
     */
    protected $remoteStoreViews = [];

    /**
     * @var array
     */
    protected $remoteCmsSyncConfigs = [];

    /**
     * ID of the same CMS block on the other host, by sync action and block ID
     *
     * @var array<string, array<string, string>>
     */
    private $mappedBlockIds = [];

    /**
     * SHA-1 of the image that the remote host serves for a media file it does not have, null when it answers
     * "not found"; false until it is asked (once per sync run)
     *
     * @var string|null|false
     */
    private $remotePlaceholderHash = false;

    /**
     * Media files already handled in this sync run: local file path, or false when it could not be saved
     *
     * @var array<string, string|false>
     */
    private $savedMedia = [];

    /**
     * @var ApiHelper
     */
    protected $apiHelper;

    /**
     * @var StoreManagerInterface
     */
    protected $storeManager;

    /**
     * @var BlockCollectionFactory
     */
    protected $blockCollectionFactory;

    /**
     * @var StoreRepository
     */
    protected $storeRepository;

    /**
     * @var Filesystem
     */
    protected $fileSystem;

    /**
     * @var Config
     */
    protected $configHelper;

    /**
     * @var FilterManager
     */
    protected $filter;

    /**
     * @var WidgetInstanceCollectionFactory
     */
    protected $instanceCollectionFactory;

    /**
     * @var ThemeFactory
     */
    protected $theme;

    /**
     * @var Theme
     */
    protected $themeResource;

    /**
     * @var LoggerInterface
     */
    protected $logger;

    /**
     * Constructor
     *
     * @param ApiHelper $apiHelper
     * @param StoreManagerInterface $storeManager
     * @param BlockCollectionFactory $blockCollectionFactory
     * @param StoreRepository $storeRepository
     * @param Filesystem $fileSystem
     * @param Config $configHelper
     * @param FilterManager $filter
     * @param WidgetInstanceCollectionFactory $instanceCollectionFactory
     * @param ThemeFactory $theme
     * @param Theme $themeResource
     * @param LoggerInterface $logger
     */
    public function __construct(
        ApiHelper $apiHelper,
        StoreManagerInterface $storeManager,
        BlockCollectionFactory $blockCollectionFactory,
        StoreRepository $storeRepository,
        Filesystem $fileSystem,
        ConfigHelper $configHelper,
        FilterManager $filter,
        WidgetInstanceCollectionFactory $instanceCollectionFactory,
        ThemeFactory $theme,
        Theme $themeResource,
        LoggerInterface $logger
    ) {
        $this->apiHelper = $apiHelper;
        $this->storeManager = $storeManager;
        $this->blockCollectionFactory = $blockCollectionFactory;
        $this->storeRepository = $storeRepository;
        $this->fileSystem = $fileSystem;
        $this->configHelper = $configHelper;
        $this->filter = $filter;
        $this->instanceCollectionFactory = $instanceCollectionFactory;
        $this->theme = $theme;
        $this->themeResource = $themeResource;
        $this->logger = $logger;
    }

    /**
     * Get Store Id by Store Code
     *
     * @param string $code
     * @return int|null
     */
    public function getStoreIdByCode($code)
    {
        try {
            $store = $this->storeRepository->get($code);
            return $store->getId();
        } catch (\Magento\Framework\Exception\NoSuchEntityException $e) {
            return null;
        }
    }

    /**
     * Get store code list by id lists
     *
     * @param array $storeIds
     * @return array
     */
    public function getStoreCodesByIds($storeIds)
    {
        try {
            $result = [];
            foreach ($storeIds as $storeId) {
                $result[$storeId] = $this->storeManager->getStore($storeId)->getCode();
            }
        } catch (NoSuchEntityException $e) {
            $this->logger->critical($e->getMessage());
        }
        return $result;
    }

    /**
     * Get remote store id list by my store codes
     *
     * @param array $myStoreCodes
     * @return array
     */
    public function getRemoteStoreIdsListByMyStoreCodes($myStoreCodes)
    {
        $result = [
            self::STORES_MAPPED => [],
            self::STORES_UNMAPPED => []
        ];

        if (!$this->remoteStoreViews) {
            try {
                $this->remoteStoreViews = $this->apiHelper->requestStoreInfo();
            } catch (\Exception $e) {
                $this->logger->critical($e);
                return $result;
            }
        }

        foreach ($myStoreCodes as $myStoreId => $myStoreCode) {
            if (!isset($this->remoteStoreViews[$myStoreCode])) {
                $result[self::STORES_UNMAPPED][$myStoreCode] = $myStoreId;
                continue;
            }
            $result[self::STORES_MAPPED][$myStoreCode]
                = (int) $this->remoteStoreViews[$myStoreCode][ApiHelper::TYPE_ID];
        }

        return $result;
    }

    /**
     * Check whether the remote store views are known
     *
     * A remote host always has the admin store view, so no store view after
     * getRemoteStoreIdsListByMyStoreCodes() means that their request failed (no answer or an error).
     *
     * @return bool
     */
    public function hasRemoteStoreViews(): bool
    {
        return (bool)$this->remoteStoreViews;
    }

    /**
     * Get remote store id list by my store codes
     *
     * @param array $remoteStoreCodes
     * @return array
     */
    public function getUnmappedRemoteStoreIdsByRemoteStoreCodes($remoteStoreCodes)
    {
        $result = [];

        if (!$this->remoteStoreViews) {
            try {
                $this->remoteStoreViews = $this->apiHelper->requestStoreInfo();
            } catch (\Exception $e) {
                $this->logger->critical($e);
                return $result;
            }
        }

        foreach ($remoteStoreCodes as $remoteStoreCode) {
            if ($this->getStoreIdByCode($remoteStoreCode) != null) {
                continue;
            }
            $result[] = $this->remoteStoreViews[$remoteStoreCode][ApiHelper::TYPE_ID];
        }

        return $result;
    }

    /**
     * Get remote store id list by my store ids
     *
     * @param array $myStoreIds
     * @return array
     */
    public function getMappedRemoteStoreIdsListByMyStoreIds($myStoreIds)
    {
        $myStoreCodes = $this->getStoreCodesByIds($myStoreIds);
        return $this->getRemoteStoreIdsListByMyStoreCodes($myStoreCodes)[self::STORES_MAPPED];
    }

    /**
     * Get my store id list by remote store codes
     *
     * @param array $remoteStoreCodes
     * @return array
     */
    public function getMyMappedStoreIdsListByRemoteStoreCodes($remoteStoreCodes)
    {
        $result = [];
        foreach ($remoteStoreCodes as $remoteStoreCode) {
            if ($this->getStoreIdByCode($remoteStoreCode) == null) {
                continue;
            }
            $result[] = (int) $this->getStoreIdByCode($remoteStoreCode);
        }

        return $result;
    }

    /**
     * Pick the remote item to pull among the remote items found for the store views of my item
     *
     * A single remote item is picked as is. Among several ones, only the remote item of exactly the same
     * store views is picked: the others share only some store views with my item.
     *
     * @param array $remoteItems
     * @param string[] $myStoreCodes
     * @param string $storeCodesKey key of the store codes in a remote item
     * @return array<string, mixed>|null
     */
    public function pickRemoteItemByStoreCodes(array $remoteItems, array $myStoreCodes, string $storeCodesKey): ?array
    {
        if (count($remoteItems) === 1) {
            return reset($remoteItems);
        }

        $myStoreCodes = array_values(array_unique($myStoreCodes));
        sort($myStoreCodes);
        $picked = [];
        foreach ($remoteItems as $remoteItem) {
            $remoteStoreCodes = array_values(array_unique((array)($remoteItem[$storeCodesKey] ?? [])));
            sort($remoteStoreCodes);
            if ($remoteStoreCodes === $myStoreCodes) {
                $picked[] = $remoteItem;
            }
        }

        return count($picked) === 1 ? $picked[0] : null;
    }

    /**
     * Sort my items of store views for a pull from the remote item of "All Store Views" of their identifier
     *
     * An item covered by a remote item of its own store views is pulled from that item: it is in neither list.
     * An item of store views that exist on the remote host gets the content of the remote item ("pull");
     * an item of store views that the remote host does not have has no remote item to pull from ("skip").
     *
     * @param array<int|string,int[]> $myItemStoreIds Store view IDs of my items, by item ID
     * @param array[] $remoteItems Remote items of the same identifier
     * @param string $storeCodesKey Key of the store view codes in a remote item
     * @return array{pull: array<int|string>, skip: array<int|string>} Item IDs
     */
    public function sortItemsToPullFromAllStoreViewsItem(
        array $myItemStoreIds,
        array $remoteItems,
        string $storeCodesKey
    ): array {
        $coveredStoreIds = $this->getMyStoreIdsOfRemoteStoreViewItems($remoteItems, $storeCodesKey);

        $sorted = ['pull' => [], 'skip' => []];
        foreach ($myItemStoreIds as $itemId => $storeIds) {
            $storeIds = array_map('intval', $storeIds);
            if (array_intersect($storeIds, $coveredStoreIds)) {
                continue;
            }
            $sorted[$this->getMappedRemoteStoreIdsListByMyStoreIds($storeIds) ? 'pull' : 'skip'][] = $itemId;
        }

        return $sorted;
    }

    /**
     * Get the IDs of my store views that remote items of store views are for ("All Store Views" left out)
     *
     * @param array[] $remoteItems
     * @param string $storeCodesKey Key of the store view codes in a remote item
     * @return int[]
     */
    public function getMyStoreIdsOfRemoteStoreViewItems(array $remoteItems, string $storeCodesKey): array
    {
        $storeIds = [];
        foreach ($remoteItems as $remoteItem) {
            // phpcs:ignore Magento2.Performance.ForeachArrayMerge.ForeachArrayMerge
            $storeIds = array_merge(
                $storeIds,
                $this->getMyMappedStoreIdsListByRemoteStoreCodes((array)($remoteItem[$storeCodesKey] ?? []))
            );
        }

        return array_values(array_unique(array_diff($storeIds, [Store::DEFAULT_STORE_ID])));
    }

    /**
     * Get the IDs of my store views that the remote host has (same store code)
     *
     * @return int[]
     */
    public function getMyStoreIdsOnRemoteHost(): array
    {
        $myStoreCodes = [];
        foreach ($this->storeManager->getStores() as $store) {
            $myStoreCodes[(int)$store->getId()] = (string)$store->getCode();
        }
        $mappedCodes = array_keys($this->getRemoteStoreIdsListByMyStoreCodes($myStoreCodes)[self::STORES_MAPPED]);

        return array_keys(array_intersect($myStoreCodes, $mappedCodes));
    }

    /**
     * Forget the remote store views and configs fetched by a previous sync run
     *
     * @return void
     */
    public function resetCache(): void
    {
        $this->remoteStoreViews = [];
        $this->remoteCmsSyncConfigs = [];
        $this->mappedBlockIds = [];
        $this->remotePlaceholderHash = false;
        $this->savedMedia = [];
    }

    /**
     * Get remote Cms sync configs
     *
     * @return array
     */
    public function getCmsSyncConfigs()
    {
        if (!$this->remoteCmsSyncConfigs) {
            $this->remoteCmsSyncConfigs = $this->apiHelper->getCmsSyncConfigs();
        }

        return $this->remoteCmsSyncConfigs;
    }

    /**
     * Get the SHA-1 of the image that the remote host serves for a missing media file
     *
     * Its media application (pub/get.php) answers a missing file with the placeholder image and HTTP 200, the
     * same as an existing image: a file that cannot exist is requested once per sync run to know it.
     *
     * @return string|null null when the remote host answers "not found"
     */
    private function getRemotePlaceholderHash(): ?string
    {
        if ($this->remotePlaceholderHash !== false) {
            return $this->remotePlaceholderHash;
        }
        $this->remotePlaceholderHash = null;
        $probeUrl = '';
        try {
            $probeUrl = $this->configHelper->getSiteUrl() . $this->configHelper->getRemoteMediaSubdir()
                . 'wysiwyg/cms-sync-missing-' . bin2hex(random_bytes(8)) . '.png';
            // phpcs:ignore Magento2.Functions.DiscouragedFunction
            $content = file_get_contents($probeUrl, false, stream_context_create(self::MEDIA_CONTEXT_OPTIONS));
            if ($content !== false && $content !== '') {
                $this->remotePlaceholderHash = sha1($content);
            }
        } catch (\Exception $e) {
            // "Not found" (a warning turned into an exception by the error handler): no placeholder to detect.
            // Logged at debug level: also a timeout or a TLS error turns the placeholder detection off for the run
            $this->logger->debug(
                'Remote media placeholder not found, placeholder detection disabled: ' . $e->getMessage(),
                ['url' => $probeUrl, 'exception' => get_class($e)]
            );
            $this->remotePlaceholderHash = null;
        }

        return $this->remotePlaceholderHash;
    }

    /**
     * Save a media file of the remote host in my media folder, unless I already have it
     *
     * A file that exists in my media folder is kept as it is, without downloading it: an image changed on the
     * remote host under the same name is not synced. Each file is handled once per sync run, also when
     * several items use it.
     *
     * @param string $remoteImagePath path in the media folder, as in the CMS content
     * @return false|string the local file path, false when it could not be saved
     */
    public function saveMediaFromRemoteHost($remoteImagePath)
    {
        $remoteImagePath = (string)$remoteImagePath;
        if (array_key_exists($remoteImagePath, $this->savedMedia)) {
            return $this->savedMedia[$remoteImagePath];
        }
        $this->savedMedia[$remoteImagePath] = $this->downloadMedia($remoteImagePath);

        return $this->savedMedia[$remoteImagePath];
    }

    /**
     * Download a media file of the remote host, unless I already have it
     *
     * @param string $remoteImagePath
     * @return false|string
     */
    private function downloadMedia(string $remoteImagePath)
    {
        try {
            // The file is saved under its decoded name: the URL ".../summer%20sale.jpg" of the content is served
            // from "summer sale.jpg"
            $segments = array_map('rawurldecode', explode('/', $remoteImagePath));
            foreach ($segments as $segment) {
                // A decoded "%2F" or ".." must not write outside the media directory: refused before
                // the download
                if ($segment === '..' || strpbrk($segment, "/\\\0") !== false) {
                    $this->logger->error('Remote image path refused: ' . $remoteImagePath);
                    return false;
                }
            }

            $imageName = (string)array_pop($segments);
            if (!$this->isAllowedMediaFileName($imageName)) {
                $this->logger->error('Remote media file type refused: ' . $remoteImagePath);
                return false;
            }
            $subDir = $segments ? implode('/', $segments) . '/' : '';
            $mediaDirectory = $this->fileSystem->getDirectoryWrite(DirectoryList::MEDIA);
            $filePath = $mediaDirectory->getAbsolutePath() . $subDir . $imageName;
            if ($mediaDirectory->isFile($subDir . $imageName)) {
                return $filePath;
            }

            // The path comes from the CMS content, so it can have spaces or other characters to encode in a URL
            $remoteImageUrlFull = $this->configHelper->getSiteUrl() .
                $this->configHelper->getRemoteMediaSubdir() .
                implode('/', array_map(static function (string $segment): string {
                    // Decoded first, so an already encoded path is not encoded twice
                    // phpcs:ignore Magento2.Functions.DiscouragedFunction
                    return rawurlencode(rawurldecode($segment));
                }, explode('/', $remoteImagePath)));
            // phpcs:ignore Magento2.Functions.DiscouragedFunction
            $context = stream_context_create(self::MEDIA_CONTEXT_OPTIONS);
            // phpcs:ignore Magento2.Functions.DiscouragedFunction
            $remoteImageContent = file_get_contents($remoteImageUrlFull, false, $context);
            if ($remoteImageContent === false) {
                $this->logger->error('Remote image file could not be opened: ' . $remoteImageUrlFull);
                return false;
            }
            // Magento serves its placeholder image (HTTP 200) for a missing media file: it must not be saved
            $placeholderHash = $this->getRemotePlaceholderHash();
            if ($placeholderHash !== null && sha1($remoteImageContent) === $placeholderHash) {
                $this->logger->warning(
                    'Remote image not found (placeholder served), not saved: ' . $remoteImageUrlFull
                );
                return false;
            }

            if ($subDir !== '' && !$mediaDirectory->isExist($subDir)) {
                $mediaDirectory->create($subDir);
            }
            $mediaDirectory->writeFile($subDir . $imageName, $remoteImageContent);

            return $filePath;
        } catch (\Exception $e) {
            $this->logger->critical(
                'Remote image file could not be saved: ' . $remoteImagePath . ': ' . $e->getMessage()
            );
        }

        return false;
    }

    /**
     * Whether a media file of the remote host may be saved in my media folder
     *
     * The content of the remote host decides which files are downloaded, so only the file types of the "Media Type"
     * setting are saved, and no hidden file (".htaccess"): a script or a server config file must never be written
     * to the media folder.
     *
     * @param string $fileName decoded file name, without its folder
     * @return bool
     */
    private function isAllowedMediaFileName(string $fileName): bool
    {
        if ($fileName === '' || $fileName[0] === '.') {
            return false;
        }
        $dotPosition = strrpos($fileName, '.');
        $extension = $dotPosition === false ? '' : strtolower(substr($fileName, $dotPosition + 1));
        if ($extension === '') {
            return false;
        }
        $allowedExtensions = array_map(static function ($type): string {
            return strtolower(trim((string)$type));
        }, $this->configHelper->getMediaType());

        return in_array($extension, $allowedExtensions, true);
    }

    /**
     * Get all image in cms content
     *
     * @param string $cmsContent
     * @return array
     */
    public function getAllImageFromCmsContent($cmsContent)
    {
        try {
            $mediaPaths = [];
            $cmsContentDecode = $this->decodingCmsContent($cmsContent);
            preg_match_all(
                '/{{\s*media\s+url\s*=\s*(' . self::MEDIA_PATH_REGEX . '[^}\s]+)\s*}}/',
                $cmsContentDecode,
                $matches1
            );
            $mediaPaths = array_merge($mediaPaths, $matches1[1]);

            $mediaExtensions = implode('|', $this->configHelper->getMediaType());
            preg_match_all(
                '/src=["\'].*?(' . self::MEDIA_PATH_REGEX . '[^"\']+\.(?:' . $mediaExtensions . '))["\']/i',
                $cmsContentDecode,
                $matches2
            );
            $mediaPaths = array_merge($mediaPaths, $matches2[1]);

            preg_match_all(
                '/data-background-images\s*=\s*"([^"]+)"/',
                $cmsContentDecode,
                $jsonMatches
            );

            foreach ($jsonMatches[1] as $jsonString) {
                $jsonDecoded = json_decode(htmlspecialchars_decode($jsonString), true);
                if (!is_array($jsonDecoded)) {
                    continue;
                }
                foreach ($jsonDecoded as $imgPath) {
                    if (preg_match(
                        '/{{\s*media\s+url\s*=\s*(' . self::MEDIA_PATH_REGEX . '[^}\s]+)\s*}}/',
                        $imgPath,
                        $match
                    )) {
                        $mediaPaths[] = $match[1];
                    }
                }
            }

            $unescapedContent = str_replace('\/', '/', $cmsContentDecode);
            $mediaUrlBase = preg_quote(
                $this->storeManager->getStore()->getBaseUrl(\Magento\Framework\UrlInterface::URL_TYPE_MEDIA, true),
                '/'
            );

            $regex = '/["\']*[^"\'\s]+["\']*\s*[:=]\s*["\']*(?:' . $mediaUrlBase .
                '|{{\s*media\s+url\s*=\s*)?(' . self::MEDIA_PATH_REGEX .
                '[^"\'}]+\.(?:' . $mediaExtensions . '))["\']*/i';

            preg_match_all($regex, $unescapedContent, $matches3);
            $mediaPaths = array_merge($mediaPaths, $matches3[1]);

            preg_match_all(
                '/`image`\s*:\s*`wysiwyg\|([^`]+)`/',
                $cmsContentDecode,
                $matches4
            );

            $mediaPaths = array_merge($mediaPaths, array_map(function ($val) {
                $parts = explode('|', $val);
                $parts = array_map(function ($p) {
                    return trim($p, '/');
                }, $parts);
                return 'wysiwyg/' . implode('/', $parts);
            }, $matches4[1]));

            return array_values(array_unique($mediaPaths));
        } catch (\Magento\Framework\Exception\NoSuchEntityException $e) {
            return [];
        }
    }

    /**
     * Decoding CMS content (should be decoding the cms content because widget param potentially has encoding content)
     *
     * @param string|null $string
     * @return string
     */
    public function decodingCmsContent($string)
    {
        // A page or block can have no content
        $string = (string)$string;
        while ($string !== html_entity_decode($string, ENT_QUOTES | ENT_HTML5)) { // phpcs:ignore
            $string = html_entity_decode($string, ENT_QUOTES | ENT_HTML5); // phpcs:ignore
        }

        return $string;
    }

    /**
     * Save the media files of a CMS content that I do not have yet
     *
     * @param string $cmsContent
     * @return void
     */
    public function saveAllImageFromCmsContent($cmsContent)
    {
        $allImages = $this->getAllImageFromCmsContent($cmsContent);
        foreach ($allImages as $imagePath) {
            $this->saveMediaFromRemoteHost($imagePath);
        }
    }

    /**
     * Generated title to identifier
     *
     * @param string|null $title
     * @return string
     */
    public function generateIdentifier($title)
    {
        $checkDuplicatedTitle = $this->instanceCollectionFactory->create()->addFieldToFilter(
            'title',
            ['eq' => $title]
        );
        $lowercaseTitle = strtolower($title);
        if ($checkDuplicatedTitle->getSize() > 1) {
            return $this->filter->translitUrl($lowercaseTitle) . '-' . time();
        }

        return $this->filter->translitUrl($lowercaseTitle);
    }

    /**
     * Get Theme code by theme id
     *
     * @param int|string $themeId
     * @return string
     */
    public function getThemeCodeById($themeId)
    {
        /** @phpstan-ignore-next-line */
        return $this->theme->create()->load($themeId)->getCode();
    }

    /**
     * Get Theme id by theme code
     *
     * @param string|null $themeCode
     * @return string
     * @throws \Magento\Framework\Exception\LocalizedException
     */
    public function getThemeIdByCode($themeCode)
    {
        $connection = $this->themeResource->getConnection();

        $select = $connection->select()->from(
            $this->themeResource->getMainTable(),
            'theme_id'
        )->where('code = :code');

        $bind = [':code' => (string)$themeCode];

        return $connection->fetchOne($select, $bind);
    }

    /**
     * Convert page group from param to correct format using for saving
     *
     * @param WidgetInstancePageInterface[]|mixed $listPageGroup
     * @return array
     */
    public function formatPageGroupsToSave($listPageGroup)
    {
        $result = [];
        foreach ($listPageGroup as $pageGroup) {
            $page = [];
            $page[WidgetInstancePageInterface::PAGE_GROUP] = $pageGroup[WidgetInstancePageInterface::PAGE_GROUP] ?? '';
            $page[WidgetInstancePageInterface::PAGES] = [WidgetInstancePageInterface::LAYOUT_HANDLE => ''];
            $page[WidgetInstancePageInterface::PAGE_LAYOUTS] = [WidgetInstancePageInterface::LAYOUT_HANDLE => ''];
            $page[$pageGroup[WidgetInstancePageInterface::PAGE_GROUP]] = [
                WidgetInstancePageInterface::PAGE_ID => 0,
                WidgetInstancePageInterface::LAYOUT_HANDLE =>
                    $pageGroup[WidgetInstancePageInterface::LAYOUT_HANDLE] ?? '',
                WidgetInstancePageInterface::FOR => $pageGroup[WidgetInstancePageInterface::PAGE_FOR] ?? '',
                WidgetInstancePageInterface::BLOCK => $pageGroup[WidgetInstancePageInterface::BLOCK_REFERENCE] ?? '',
                WidgetInstancePageInterface::TEMPLATE => $pageGroup[WidgetInstancePageInterface::PAGE_TEMPLATE] ?? '',
                WidgetInstancePageInterface::ENTITIES => $pageGroup[WidgetInstancePageInterface::ENTITIES] ?? '',
            ];
            $result[] = $page;
        }
        return $result;
    }

    /**
     * Convert page groups to the correct format of API
     *
     * @param array $listPageGroupParams
     * @return array
     */
    public function formatPageGroupsToParams($listPageGroupParams)
    {
        $pageGroups = [];
        foreach ($listPageGroupParams as $pageGroup) {
            $pageGroups[] = [
                WidgetInstancePageInterface::PAGE_ID => 0,
                WidgetInstancePageInterface::PAGE_GROUP => $pageGroup[WidgetInstancePageInterface::PAGE_GROUP] ?? '',
                WidgetInstancePageInterface::LAYOUT_HANDLE =>
                    $pageGroup[WidgetInstancePageInterface::LAYOUT_HANDLE] ?? '',
                WidgetInstancePageInterface::BLOCK_REFERENCE =>
                    $pageGroup[WidgetInstancePageInterface::BLOCK_REFERENCE] ?? '',
                WidgetInstancePageInterface::PAGE_FOR => $pageGroup[WidgetInstancePageInterface::PAGE_FOR] ?? '',
                WidgetInstancePageInterface::ENTITIES => $pageGroup[WidgetInstancePageInterface::ENTITIES] ?? '',
                WidgetInstancePageInterface::PAGE_TEMPLATE =>
                    $pageGroup[WidgetInstancePageInterface::PAGE_TEMPLATE] ?? '',
            ];
        }
        return $pageGroups;
    }

    /**
     * Format widget instance params to correct format
     *
     * @param WidgetInstanceInterface|Instance|array $widgetInstanceParams
     * @param string $action
     * @return array
     */
    public function formatWidgetInstanceParams($widgetInstanceParams, $action): array
    {
        if ($widgetInstanceParams instanceof DataObject) {
            $widgetInstanceParams = $widgetInstanceParams->getData();
        }

        $widgetInstanceWidgetParams = $this->replaceDomainInContentByAction(
            $widgetInstanceParams[WidgetInstanceInterface::WIDGET_PARAMETERS],
            $action
        ) ?? [];
        $instanceType = (string)($widgetInstanceParams[WidgetInstanceInterface::INSTANCE_TYPE] ?? '');
        if ($instanceType === CmsBlockWidget::class && is_string($widgetInstanceWidgetParams)) {
            $widgetInstanceWidgetParams = $this->replaceWidgetBlockId($widgetInstanceWidgetParams, $action);
        }

        return [
            WidgetInstanceInterface::IDENTIFIER => $widgetInstanceParams[WidgetInstanceInterface::IDENTIFIER] ?? '',
            WidgetInstanceInterface::TITLE => $widgetInstanceParams[WidgetInstanceInterface::TITLE] ?? '',
            WidgetInstanceInterface::INSTANCE_TYPE => $instanceType,
            WidgetInstanceInterface::THEME_CODE =>
                $this->getThemeCodeById($widgetInstanceParams[WidgetInstanceInterface::THEME_ID]) ?? '',
            WidgetInstanceInterface::WIDGET_PARAMETERS => $widgetInstanceWidgetParams,
            WidgetInstanceInterface::SORT_ORDER => $widgetInstanceParams[WidgetInstanceInterface::SORT_ORDER] ?? '',
        ];
    }

    /**
     * Replace the block ID of a CMS Static Block widget instance with the ID of the same block on the other host
     *
     * The parameters keep the block ID when the block is not found on the other host.
     *
     * @param string $widgetParameters Serialized (JSON) widget parameters
     * @param string $action
     * @return string
     */
    private function replaceWidgetBlockId(string $widgetParameters, string $action): string
    {
        $parameters = json_decode($widgetParameters, true);
        $blockId = is_array($parameters) ? (string)($parameters['block_id'] ?? '') : '';
        $mappedBlockId = $this->mapBlockId($blockId, $action);
        if ($mappedBlockId === null || $mappedBlockId === $blockId) {
            return $widgetParameters;
        }
        $parameters['block_id'] = $mappedBlockId;
        $encoded = json_encode($parameters);

        return $encoded === false ? $widgetParameters : $encoded;
    }

    /**
     * Replace Content BlockId
     *
     * @param string $html
     * @param string $action
     * @return string
     */
    public function replaceContentBlockId(string $html, string $action): string
    {
        // Load HTML to DOMDocument
        $dom = new \DOMDocument('1.0', 'UTF-8');
        libxml_use_internal_errors(true);
        $dom->loadHTML($html, LIBXML_NOWARNING | LIBXML_NOERROR);
        $xpath = new \DOMXPath($dom);
        $nodes = $xpath->query('//div[@data-content-type="block"]');

        $search = [];
        $replace = [];
        foreach ($nodes ?: [] as $node) {
            if (!preg_match('/block_id="([^"]+)"/', (string)$dom->saveXML($node), $matches)) {
                continue;
            }
            $mappedBlockId = $this->mapBlockId($matches[1], $action);
            if ($mappedBlockId !== null) {
                $search[] = 'block_id="' . $matches[1] . '"';
                $replace[] = 'block_id="' . $mappedBlockId . '"';
            }
        }

        // One pass: an ID written by a replacement is not replaced again by another one
        return $search ? strtr($html, array_combine($search, $replace)) : $html;
    }

    /**
     * Get the ID of the same CMS block on the other host
     *
     * Push: the ID of the remote block of the local block. Pull: the ID of the local block of the remote block.
     * The block is matched by identifier and store views, else with the block of "All Store Views".
     *
     * @param string $blockId
     * @param string $action
     * @return string|null Null when the block ID is not a number or the block is not found on the other host
     */
    public function mapBlockId(string $blockId, string $action): ?string
    {
        // A block ID that is not a number is an identifier, which is the same on both hosts
        if (!ctype_digit($blockId)) {
            return null;
        }
        if (isset($this->mappedBlockIds[$action][$blockId])) {
            return $this->mappedBlockIds[$action][$blockId];
        }

        $mappedBlockId = null;
        try {
            if ($action === ApiHelper::REQUEST_SYNC_TYPE_PUSH) {
                $mappedBlockId = $this->getRemoteBlockId($blockId);
            } elseif ($action === ApiHelper::REQUEST_SYNC_TYPE_PULL) {
                $mappedBlockId = $this->getLocalBlockId($blockId);
            }
        } catch (NoSuchEntityException $exception) {
            $this->logger->warning(
                sprintf('Cannot map CMS block ID %s for %s: %s', $blockId, $action, $exception->getMessage())
            );
        }
        if ($mappedBlockId === null) {
            // Not kept: the block can be synced later in the same run
            $this->logger->warning(sprintf(
                'CMS block ID %s has no block on the %s host (%s): the ID is kept',
                $blockId,
                $action === ApiHelper::REQUEST_SYNC_TYPE_PUSH ? 'remote' : 'local',
                $action
            ));

            return null;
        }
        $this->mappedBlockIds[$action][$blockId] = $mappedBlockId;

        return $mappedBlockId;
    }

    /**
     * Get the ID of the remote block of a local block
     *
     * @param string $blockId Local block ID
     * @return string|null
     */
    private function getRemoteBlockId(string $blockId): ?string
    {
        $block = $this->blockCollectionFactory->create()
            ->addFieldToFilter(BlockInterface::BLOCK_ID, $blockId)
            ->setPageSize(1)
            ->getFirstItem();
        if (!$block->getId()) {
            return null;
        }

        $remoteStoreIds = $this->getMappedRemoteStoreIdsListByMyStoreIds((array)$block->getStores());
        if (!$remoteStoreIds) {
            return null;
        }
        $remoteBlocks = $this->apiHelper->getDataByIdentifierForStores(
            $block->getIdentifier(),
            ApiHelper::CMS_TYPE_BLOCK,
            array_values($remoteStoreIds)
        );
        if ($remoteBlocks['failed']) {
            return null;
        }
        $remoteBlockId = $remoteBlocks['items'][0][SutunamBlockInterface::ID] ?? null;

        return $remoteBlockId === null ? null : (string)$remoteBlockId;
    }

    /**
     * Get the ID of the local block of a remote block
     *
     * @param string $remoteBlockId
     * @return string|null
     */
    private function getLocalBlockId(string $remoteBlockId): ?string
    {
        $remoteBlock = null;
        foreach ($this->apiHelper->getAllCms(ApiHelper::CMS_TYPE_BLOCK) as $item) {
            if ((string)($item[SutunamBlockInterface::ID] ?? '') === $remoteBlockId) {
                $remoteBlock = $item;
                break;
            }
        }
        if (!isset($remoteBlock[BlockInterface::IDENTIFIER])) {
            return null;
        }

        $myStoreIds = $this->getMyMappedStoreIdsListByRemoteStoreCodes(
            (array)($remoteBlock[SutunamBlockInterface::STORE_CODE] ?? [])
        );
        // The block of these store views, else the block of "All Store Views", which is shown in every store view,
        // else a block of a store view (my blocks of a remote block of "All Store Views" can be split by store view)
        foreach (array_unique([$myStoreIds, [Store::DEFAULT_STORE_ID], []], SORT_REGULAR) as $storeIds) {
            $blocks = $this->blockCollectionFactory->create()
                ->addFieldToFilter(BlockInterface::IDENTIFIER, $remoteBlock[BlockInterface::IDENTIFIER]);
            if ($storeIds) {
                $blocks->addStoreFilter($storeIds, false);
            }
            $block = $blocks->setOrder(BlockInterface::BLOCK_ID, 'ASC')->setPageSize(1)->getFirstItem();
            if ($block->getId()) {
                return (string)$block->getId();
            }
        }

        return null;
    }

    /**
     * Replace the domain existed on cms content
     *
     * @param string $cmsContent
     * @param string $action
     * @return string|null
     */
    public function replaceDomainInContentByAction($cmsContent, $action): ?string
    {
        try {
            $remoteSiteUrl = $this->configHelper->getSiteUrl();
            // Secure URL forced: the queue consumer runs in CLI, where the current request is never secure
            $mySiteUrl = $this->storeManager->getStore()->getBaseUrl(UrlInterface::URL_TYPE_WEB, true);
            if (empty($mySiteUrl) || empty($remoteSiteUrl) || empty($cmsContent)) {
                return null;
            }

            $cmsContent = ($action == ApiHelper::REQUEST_SYNC_TYPE_PULL) ? str_replace(
                str_replace('/', '\/', $remoteSiteUrl),
                str_replace('/', '\/', $mySiteUrl),
                $cmsContent
            ) : (($action == ApiHelper::REQUEST_SYNC_TYPE_PUSH) ? str_replace(
                str_replace('/', '\/', $mySiteUrl),
                str_replace('/', '\/', $remoteSiteUrl),
                $cmsContent
            ) : $cmsContent);

            $cmsContent = ($action == ApiHelper::REQUEST_SYNC_TYPE_PULL) ? str_replace(
                $remoteSiteUrl,
                $mySiteUrl,
                $cmsContent
            ) : (($action == ApiHelper::REQUEST_SYNC_TYPE_PUSH) ? str_replace(
                $mySiteUrl,
                $remoteSiteUrl,
                $cmsContent
            ) : $cmsContent);

            return $this->replaceContentBlockId($cmsContent, $action);
        } catch (NoSuchEntityException $exception) {
            return null;
        }
    }
}
