<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2025 Sutunam https://www.sutunam.com/
 */

namespace Sutunam\CmsDataSync\Model\Processors\Cms;

use Magento\Cms\Api\Data\PageInterface;
use Magento\Cms\Model\PageFactory;
use Magento\Cms\Model\PageRepository;
use Magento\Cms\Model\ResourceModel\Page\CollectionFactory as PageCollectionFactory;
use Magento\Framework\Phrase;
use Magento\Store\Model\Store;
use Sutunam\CmsDataSync\Api\Data\PageInterface as SutunamPageInterface;
use Sutunam\CmsDataSync\Api\ProcessorInterface;
use Sutunam\CmsDataSync\Helper\ApiConnection;
use Sutunam\CmsDataSync\Helper\ApiHelper;
use Sutunam\CmsDataSync\Helper\Data as DataHelper;
use Sutunam\CmsDataSync\Helper\Config as ConfigHelper;
use Psr\Log\LoggerInterface;
use Sutunam\CmsDataSync\Model\Content\ChangeDetector;
use Sutunam\CmsDataSync\Model\ContentCodec;
use Sutunam\CmsDataSync\Model\ItemSyncer;
use Sutunam\CmsDataSync\Model\SyncResultLogger;

class Page implements ProcessorInterface
{
    /**
     * Number of identifiers per query of the local items, to bound the IN list
     */
    private const IDENTIFIER_CHUNK_SIZE = 500;

    public const SYNC_TYPE = ApiHelper::CMS_TYPE_PAGE;

    public const SUTUNAM_CMS_PAGE_API_ENDPOINT = "sync/cmsPage/";
    public const PAGE = "page";

    /**
     * @var PageRepository
     */
    protected $pageRepository;

    /**
     * @var PageFactory
     */
    protected $pageFactory;

    /**
     * @var ApiHelper
     */
    protected $apiHelper;

    /**
     * @var ApiConnection
     */
    protected $apiConnection;

    /**
     * @var DataHelper
     */
    protected $dataHelper;

    /**
     * @var ConfigHelper
     */
    protected $configHelper;

    /**
     * @var PageCollectionFactory
     */
    protected $pageCollectionFactory;

    /**
     * @var LoggerInterface
     */
    protected $logger;

    /**
     * @var SyncResultLogger
     */
    private $resultLogger;

    /**
     * @var ItemSyncer
     */
    private $itemSyncer;

    /**
     * @var ContentCodec
     */
    private $contentCodec;

    /**
     * Remote items given by "Pull All" to the pull of my item, by my item ID
     *
     * @var array<string, array<string, mixed>>
     */
    private $remoteItemsToPull = [];

    /**
     * My items that "Pull All" pulls from a remote item of "All Store Views": they keep their store views
     *
     * @var array<string, bool>
     */
    private $contentOnlyPulls = [];

    /**
     * @var ChangeDetector
     */
    private $changeDetector;

    /**
     * Local content hashes of the run of "Pull All", by my item ID: only the items of the remote identifiers
     *
     * @var array<int, string|null>
     */
    private $localHashes = [];

    /**
     * Constructor
     *
     * @param PageRepository $pageRepository
     * @param PageFactory $pageFactory
     * @param ApiHelper $apiHelper
     * @param ApiConnection $apiConnection
     * @param DataHelper $dataHelper
     * @param ConfigHelper $configHelper
     * @param PageCollectionFactory $pageCollectionFactory
     * @param LoggerInterface $logger
     * @param SyncResultLogger $resultLogger
     * @param ItemSyncer $itemSyncer
     * @param ContentCodec $contentCodec
     * @param ChangeDetector $changeDetector
     */
    public function __construct(
        PageRepository $pageRepository,
        PageFactory $pageFactory,
        ApiHelper $apiHelper,
        ApiConnection $apiConnection,
        DataHelper $dataHelper,
        ConfigHelper $configHelper,
        PageCollectionFactory $pageCollectionFactory,
        LoggerInterface $logger,
        SyncResultLogger $resultLogger,
        ItemSyncer $itemSyncer,
        ContentCodec $contentCodec,
        ChangeDetector $changeDetector
    ) {
        $this->pageFactory = $pageFactory;
        $this->pageRepository = $pageRepository;
        $this->apiHelper = $apiHelper;
        $this->apiConnection = $apiConnection;
        $this->dataHelper = $dataHelper;
        $this->configHelper = $configHelper;
        $this->pageCollectionFactory = $pageCollectionFactory;
        $this->logger = $logger;
        $this->resultLogger = $resultLogger;
        $this->itemSyncer = $itemSyncer;
        $this->contentCodec = $contentCodec;
        $this->changeDetector = $changeDetector;
    }

    /**
     * Pull CMS page from remote host by ID
     *
     * @param string $id
     * @return array
     */
    public function pull($id)
    {
        $result = [
            'success' => false,
            'notice_message' => '',
            'error_message' => ''
        ];

        $page = $this->getPage($id);
        if (!$page) {
            return $this->setError($result, __('Fail to load CMS page content'));
        }

        $pageStoreIds = $page->getStores();
        $pageStoreCodes = $this->dataHelper->getStoreCodesByIds($pageStoreIds);
        $remoteStoreIds = $this->dataHelper->getRemoteStoreIdsListByMyStoreCodes($pageStoreCodes);
        $mappedStoresIds = $remoteStoreIds[DataHelper::STORES_MAPPED] ?? [];

        if (empty($mappedStoresIds)) {
            // No store view is mapped when the remote host did not answer: a connection error, not a scope mismatch
            return $this->setError($result, $this->dataHelper->hasRemoteStoreViews()
                ? (string)__('Page store scope does not match')
                : (string)__(
                    'Cannot get the store views from remote host %1 (no answer or an error, see var/log/cms-sync.log)',
                    $this->configHelper->getSiteName()
                ));
        }

        $remotePage = $this->remoteItemsToPull[(string)$id] ?? null;
        $isAllStoreViewsPage = isset($this->contentOnlyPulls[(string)$id]);
        if ($remotePage === null) {
            $remotePages = $this->apiHelper->getDataByIdentifierForStores(
                $page->getIdentifier(),
                ApiHelper::CMS_TYPE_PAGE,
                array_values($mappedStoresIds)
            );
            // The remote host did not answer: not the same as "no remote page"
            if ($remotePages['failed']) {
                return $this->setError(
                    $result,
                    __(
                        'Fail to retrieve the remote pages of identifier %1 from remote host %2',
                        $page->getIdentifier(),
                        $this->configHelper->getSiteName()
                    )
                );
            }
            $isAllStoreViewsPage = $remotePages['all_store_views'];
            $remotePage = $this->dataHelper->pickRemoteItemByStoreCodes(
                $remotePages['items'],
                $pageStoreCodes,
                SutunamPageInterface::STORE_CODE
            );
        }

        if (!$remotePage) {
            return $this->setError(
                $result,
                __('No unique remote page found for identifier %1', $page->getIdentifier())
            );
        }

        // If the Overwrite mode is turned on, update the Store ID for the page.
        // The remote page of "All Store Views" only gives its content: my page keeps its store views.
        if ($this->configHelper->isOverwrite() && !$isAllStoreViewsPage) {
            $pageStoreIds = $this->updateStoreIdsForOverwrite($page, $remotePage, $remoteStoreIds, $id);
        }

        try {
            $page->setData($remotePage);
            $page->setContent($this->dataHelper->replaceDomainInContentByAction(
                $page->getContent(),
                ApiHelper::REQUEST_SYNC_TYPE_PULL
            ));
            $page->setStoreId(array_map('intval', $pageStoreIds));
            $page->setId((int) $id);
            /** @phpstan-ignore-next-line */
            $page->save();

            if ($this->configHelper->isSyncMedia()) {
                $this->dataHelper->saveAllImageFromCmsContent($page->getContent());
            }

            $result['success'] = true;
            $result['type'] = 'updated';
            $result['success_message'] = __('Pull successfully');
        } catch (\Exception $e) {
            $this->logger->critical($e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return $this->setError($result, $e->getMessage());
        }

        return $result;
    }

    /**
     * Store ID update when overwrite mode is enabled
     *
     * @param \Magento\Cms\Model\Page $page
     * @param array $remotePage
     * @param array $remoteStoreIds
     * @param string $id
     * @return array
     */
    private function updateStoreIdsForOverwrite($page, $remotePage, $remoteStoreIds, $id)
    {
        $storeCodesOfRemotePage = $remotePage[SutunamPageInterface::STORE_CODE] ?? [];
        $mappingStoreIdByCodesOfRemotePage = $this->dataHelper->getMyMappedStoreIdsListByRemoteStoreCodes(
            $storeCodesOfRemotePage
        );

        $pageStoreIds = $page->getStores();
        $diff = array_diff($mappingStoreIdByCodesOfRemotePage, $pageStoreIds);

        if (empty($diff)) {
            // My store views that the remote host does not have are kept, as below
            return array_merge(
                $mappingStoreIdByCodesOfRemotePage,
                $remoteStoreIds[DataHelper::STORES_UNMAPPED] ?? []
            );
        }

        $checkPageUsingDiffStores = $this->pageCollectionFactory->create()
            ->addFieldToFilter(PageInterface::IDENTIFIER, ['eq' => $page->getIdentifier()])
            ->addFieldToFilter(SutunamPageInterface::STORE_ID, ['in' => $diff])
            ->addFieldToFilter(PageInterface::PAGE_ID, ['neq' => $id])
            ->getSize();

        if (!$checkPageUsingDiffStores) {
            return array_merge(
                $remoteStoreIds[DataHelper::STORES_UNMAPPED] ?? [],
                $mappingStoreIdByCodesOfRemotePage
            );
        }

        // Other pages own the other store views of the remote page: taking them would fail on the URL key
        return $pageStoreIds;
    }

    /**
     * Put an error message in the results and return
     *
     * @param array $result
     * @param string $message
     * @return array
     */
    private function setError(array &$result, string $message)
    {
        $result['error_message'] = $message;
        return $result;
    }

    /**
     * Pull all cms page from remote host
     *
     * @return array
     */
    public function pullAll()
    {
        try {
            return $this->pullAllItems();
        } finally {
            // A later pull of one item or run must not see these hashes
            $this->localHashes = [];
        }
    }

    /**
     * Pull all cms page from remote host, with the local hashes of the run
     *
     * @return array
     */
    private function pullAllItems(): array
    {
        $result = [
            'total_update_success' => 0,
            'total_create_success' => 0,
            'total_failed' => 0,
            'total_skipped' => 0,
            'error_message' => '',
            'notice_message' => '',
            'success_message' => ''
        ];

        $allRemotePages = $this->apiHelper->getAllCms(ApiHelper::CMS_TYPE_PAGE);
        if (!$allRemotePages) {
            // The remote host did not answer or answered with an error: its pages are unknown, not missing
            $result['error_message'] = $this->apiHelper->isAllCmsFailed(ApiHelper::CMS_TYPE_PAGE)
                ? __(
                    'Cannot get the pages from remote host %1 (no answer or an error, see var/log/cms-sync.log)',
                    $this->configHelper->getSiteName()
                )
                : __('No remote page exists on host %1', $this->configHelper->getSiteName());
            return $result;
        }
        $remotePagesByIdentifier = [];
        foreach ($allRemotePages as $remotePage) {
            $remotePagesByIdentifier[(string)($remotePage[PageInterface::IDENTIFIER] ?? '')][] = $remotePage;
        }
        $this->localHashes = $this->getLocalHashes(array_keys($remotePagesByIdentifier));
        $allStoreViewsPulled = [];
        // My pages of "All Store Views", by identifier: read once, not once per remote page
        $allStoreViewsIdentifiers = $this->getAllStoreViewsIdentifiers();
        foreach ($allRemotePages as $remotePage) {
            //Get Stores Ids list on my site that have the same values code with remote codes list
            $myStoreIds = $this->dataHelper->getMyMappedStoreIdsListByRemoteStoreCodes(
                (array)($remotePage[SutunamPageInterface::STORE_CODE] ?? [])
            );

            //Skip this remote page if there's not stores compatibled
            if (!$myStoreIds) {
                continue;
            }

            //Get Pages by identifier and my store list
            $myPages = $this->pageCollectionFactory->create()
                ->addFieldToFilter(PageInterface::IDENTIFIER, ['eq' => $remotePage[PageInterface::IDENTIFIER]])
                ->addFieldToFilter(SutunamPageInterface::STORE_ID, ['in' => $myStoreIds]);
            $isAllStoreViewsFallback = false;
            $identifier = (string)$remotePage[PageInterface::IDENTIFIER];
            if (!$myPages->getSize()
                && !in_array(Store::DEFAULT_STORE_ID, $myStoreIds, true)
                && isset($allStoreViewsIdentifiers[$identifier])
            ) {
                // Else my page of "All Store Views", shown in these store views too: a new page would fail on
                // the URL key. It gets the content of the remote page only: taking the store views of the remote
                // page would remove it from my store views that the remote host does not have.
                // Only the first remote item of this identifier: the next ones would replace its content
                if (isset($allStoreViewsPulled[$identifier])) {
                    continue;
                }
                $allStoreViewsPulled[$identifier] = true;
                $myPages = $this->pageCollectionFactory->create()
                    ->addFieldToFilter(PageInterface::IDENTIFIER, ['eq' => $identifier])
                    ->addStoreFilter(Store::DEFAULT_STORE_ID, false);
                $isAllStoreViewsFallback = true;
            }
            // Without such an item, a new item is created for these store views below

            $hasPulled = false;

            // This variable is to check what store ids were used on my site,
            // so we can create the new cms with the stores weren't used when overwrite is disabled.
            $usagedStores = [];

            if ($myPages->getSize() > 0) {
                foreach ($myPages as $myPage) {
                    // phpcs:ignore Magento2.Performance.ForeachArrayMerge.ForeachArrayMerge
                    $usagedStores = array_merge($myPage->getStores(), $usagedStores);
                    $this->pullMyItem($myPage->getId(), $remotePage, $result, $isAllStoreViewsFallback);
                    $hasPulled = true;
                }
            }

            // A remote page of "All Store Views" and no such page of mine: as the Sync button, my pages of store
            // views get its content. A new page of "All Store Views" would fail (same URL key): a new page is only
            // for my store views without a page of this identifier.
            if (!$myPages->getSize() && in_array(Store::DEFAULT_STORE_ID, $myStoreIds, true)) {
                $myStoreViewItems = $this->pageCollectionFactory->create()
                    ->addFieldToFilter(PageInterface::IDENTIFIER, ['eq' => $remotePage[PageInterface::IDENTIFIER]]);
                if ($myStoreViewItems->getSize()) {
                    $remoteItemsOfIdentifier = $remotePagesByIdentifier[(string)$remotePage[PageInterface::IDENTIFIER]]
                        ?? [];
                    $hasPulled = true;
                    $this->pullStoreViewItems($myStoreViewItems, $remotePage, $remoteItemsOfIdentifier, $result);
                    // My store views of the remote host without a page of this identifier get a new one,
                    // except the store views of another remote page: they get theirs
                    $myStoreIds = array_values(array_diff(
                        $this->dataHelper->getMyStoreIdsOnRemoteHost(),
                        $this->dataHelper->getMyStoreIdsOfRemoteStoreViewItems(
                            $remoteItemsOfIdentifier,
                            SutunamPageInterface::STORE_CODE
                        )
                    ));
                    $usagedStores = $this->getUsedStoreIds((string)$remotePage[PageInterface::IDENTIFIER], $myStoreIds);
                }
            }

            // The pulls above can change the store views of my pages: create only for the ones still unused
            if ($myPages->getSize() > 0 && $this->configHelper->isOverwrite()) {
                $usagedStores = $this->getUsedStoreIds((string)$remotePage[PageInterface::IDENTIFIER], $myStoreIds);
            }

            if ($hasPulled) {
                // A pull can change the store views of my pages of this identifier
                if ($this->hasAllStoreViewsPage($identifier)) {
                    $allStoreViewsIdentifiers[$identifier] = true;
                } else {
                    unset($allStoreViewsIdentifiers[$identifier]);
                }
            }
            // My page of "All Store Views" (not overwritten, or its pull failed) already has these store views
            if (!array_diff($myStoreIds, $usagedStores) || isset($allStoreViewsIdentifiers[$identifier])) {
                continue;
            }

            // The new entity only: the variable may still hold a local item of the loop above
            $myPage = null;
            $saved = false;
            try {
                $myPage = $this->pageFactory->create();

                unset($remotePage[SutunamPageInterface::ID]);
                $myPageStoreIds = array_diff($myStoreIds, $usagedStores);

                $myPage->setData($remotePage);
                $myPage->setStoreId(array_map('intval', $myPageStoreIds));
                $myPage->setContent($this->dataHelper->replaceDomainInContentByAction(
                    $myPage->getContent(),
                    ApiHelper::REQUEST_SYNC_TYPE_PULL
                ));

                // @phpstan-ignore-next-line
                $myPage->save();
                $saved = true;
                // Created: the work after the save (media...) can still fail, the item exists
                $result['total_create_success']++;
                if (in_array(Store::DEFAULT_STORE_ID, array_map('intval', $myPageStoreIds), true)) {
                    $allStoreViewsIdentifiers[$identifier] = true;
                }

                if ($this->configHelper->isSyncMedia()) {
                    $this->dataHelper->saveAllImageFromCmsContent(
                        $myPage->getContent()
                    );
                }

                $result['success_message'] .= __(
                    'Pull Page — ID: %1, Status: %2',
                    $myPage->getId(),
                    __('Create successfully')
                ) . '<br>';
                $this->resultLogger->logResult(
                    self::SYNC_TYPE,
                    ApiHelper::REQUEST_SYNC_TYPE_PULL,
                    (int)$myPage->getId(),
                    ['success' => true, 'type' => 'created']
                );
            } catch (\Throwable $e) {
                $result['error_message'] .= __(
                    'Pull Page — Create failed: %1',
                    $e->getMessage()
                ) . '<br>';
                $this->logger->critical($e->getMessage(), ['trace' => $e->getTraceAsString()]);
                // A save rolled back keeps its ID: only a committed save is a created page
                if ($saved) {
                    // Saved, but the work after the save failed (media...)
                    $this->resultLogger->logResult(
                        self::SYNC_TYPE,
                        ApiHelper::REQUEST_SYNC_TYPE_PULL,
                        (int)$myPage->getId(),
                        ['success' => true, 'type' => 'created', 'error_message' => $e->getMessage()]
                    );
                    continue;
                }
                $result['total_failed']++;
                $this->resultLogger->logNotCreated(
                    self::SYNC_TYPE,
                    (string)($remotePage[PageInterface::IDENTIFIER] ?? ''),
                    $remotePage[SutunamPageInterface::STORE_CODE] ?? [],
                    $e->getMessage()
                );
            }
        }

        return $result;
    }

    /**
     * Push CMS page to remote host by my ID
     *
     * @param string $id
     * @return array
     * @throws \Exception
     */
    public function push($id)
    {
        $result = [
            'success' => false,
            'type' => '',
            'error_message' => '',
            'notice_message' => '',
            'success_message' => '',
        ];

        $entity = $this->getPage($id);
        if (!$entity) {
            $result['error_message'] = __("Fail to load CMS page content");
            return $result;
        }
        $remoteCmsSyncConfigs = $this->dataHelper->getCmsSyncConfigs();
        if (!$remoteCmsSyncConfigs) {
            $result['error_message'] = $this->getRemoteConfigsError();
            return $result;
        }

        $isRemoteHostOverWritable = $remoteCmsSyncConfigs[ConfigHelper::XML_CMS_DATA_SYNC_IS_OVERWRITE] ?: 0;
        $remoteStoreIds = $this->dataHelper->getMappedRemoteStoreIdsListByMyStoreIds($entity->getStores());

        if (!$remoteStoreIds) {
            $result['error_message'] = __('No remote store found for page ID %1', $id);
            return $result;
        }

        $data = $this->preparePageData($entity);
        $encodedData = $this->contentCodec->encodeForRemote($data, $remoteCmsSyncConfigs);
        if ($encodedData === null) {
            $result['error_message'] = $this->contentCodec->hasRejectedValueOutsideEncodedFields($data)
                ? __('The page has a script tag outside its content: it cannot be pushed')
                : __(
                    'The page content has a script tag: '
                    . 'the remote host %1 needs CMS Data Sync 1.2.0 or newer to receive it',
                    $this->configHelper->getSiteName()
                );
            return $result;
        }
        $data = $encodedData;

        // Only the remote pages of this page's store views, else the remote page of "All Store Views"
        $remotePages = $this->apiHelper->getDataByIdentifierForStores(
            $entity->getIdentifier(),
            ApiHelper::CMS_TYPE_PAGE,
            array_values($remoteStoreIds)
        );
        if ($remotePages['failed']) {
            $result['error_message'] = __(
                'Fail to retrieve the remote pages of identifier %1 from remote host %2',
                $entity->getIdentifier(),
                $this->configHelper->getSiteName()
            );
            return $result;
        }
        // The remote page of "All Store Views" only gets the content: it keeps its store views
        $keepRemoteStores = $remotePages['all_store_views'];
        $storeIdsToCover = $remotePages['store_ids'];
        $remotePages = $remotePages['items'];

        if (!$remotePages) {
            return $this->createRemotePage($data, $remoteStoreIds, $id, $result);
        }

        $remoteUsedStoreCodes = [];

        foreach ($remotePages as $remotePage) {
            // phpcs:ignore Magento2.Performance.ForeachArrayMerge.ForeachArrayMerge
            $remoteUsedStoreCodes = array_merge($remotePage[SutunamPageInterface::STORE_CODE], $remoteUsedStoreCodes);
        }

        $myStoreIdsByRemoteStoreCodes
            = $this->dataHelper->getMyMappedStoreIdsListByRemoteStoreCodes($remoteUsedStoreCodes);

        // Another page of the same identifier in the store views of these remote pages would be overwritten.
        // A remote page of "All Store Views" (the remote host has no page of my store views) is matched by its
        // identifier: it gets my content and keeps its store views, also when other pages of mine share it.
        $checkNumOfOtherPageWithIdentifier = 0;
        if ($myStoreIdsByRemoteStoreCodes && !$keepRemoteStores) {
            $checkNumOfOtherPageWithIdentifier = $this->pageCollectionFactory->create()
                ->addFieldToFilter(PageInterface::IDENTIFIER, ['eq' => $entity->getIdentifier()])
                ->addFieldToFilter(PageInterface::PAGE_ID, ['neq' => $id])
                ->addStoreFilter($myStoreIdsByRemoteStoreCodes, false)
                ->getSize();
        }
        if ($checkNumOfOtherPageWithIdentifier > 0) {
            $result['error_message'] = __(
                'Fail to update remote page ID %1 — Reason: %2',
                $id,
                'There\'s other CMS page affects with the same remote CMS page except page ID: ' . $id
            );
            return $result;
        }

        $countRemotePages = count($remotePages);
        $remoteUsedStoreIds = [];
        foreach ($remotePages as $remotePage) {
            $remotePageId = $remotePage[SutunamPageInterface::ID];
            $remotePageStoreIds = $remotePage[SutunamPageInterface::STORE_ID];
            // phpcs:ignore Magento2.Performance.ForeachArrayMerge.ForeachArrayMerge
            $remoteUsedStoreIds = array_merge($remotePageStoreIds, $remoteUsedStoreIds);
            if (!$isRemoteHostOverWritable) {
                // Same notice for every remote item: shown once
                $result['notice_message'] = __(
                    'Overwrite disabled on the remote host %1',
                    $this->configHelper->getSiteName()
                );
                continue;
            }

            $storeIdsParams = $remotePageStoreIds;
            if ($countRemotePages == 1 && !$keepRemoteStores) {
                $storeIdsParams = $remoteStoreIds;
                $remoteUsedStoreIds = $storeIdsToCover;
            }
            // phpcs:ignore Magento2.Performance.ForeachArrayMerge.ForeachArrayMerge
            $data[$this::PAGE][SutunamPageInterface::STORE_ID] = array_merge(
                $this->dataHelper->getUnmappedRemoteStoreIdsByRemoteStoreCodes(
                    $remotePage[SutunamPageInterface::STORE_CODE]
                ),
                $storeIdsParams
            );

            $data[$this::PAGE][SutunamPageInterface::ID] = $remotePageId;

            $response = $this->apiConnection->request(
                ApiConnection::METHOD_PUT,
                self::SUTUNAM_CMS_PAGE_API_ENDPOINT . $remotePageId,
                [],
                $data
            );

            if ($response['success']) {
                $result['success'] = true;
                $result['success_message'] .= ($result['success_message'] !== '' ? "\n" : '') . __(
                    'Update remote page ID: %1 successfully',
                    $remotePageId,
                    $id
                );
            } else {
                $result['error_message'] .= ($result['error_message'] !== '' ? "\n" : '') . __(
                    'Fail to update remote page ID %1 — Reason: %2',
                    $remotePageId,
                    $response['message'] ?? ''
                );
            }
        }

        // The remote page of "All Store Views" is already shown in every store view
        if (!$keepRemoteStores && $diff = array_values(array_diff($storeIdsToCover, $remoteUsedStoreIds))) {
            unset($data[$this::PAGE][SutunamPageInterface::ID]);
            return $this->createRemotePage($data, $diff, $id, $result);
        }
        $result['type'] = 'updated';
        return $result;
    }

    /**
     * Prepare Page Data
     *
     * @param \Magento\Cms\Model\Page $entity
     * @return array
     */
    private function preparePageData($entity)
    {
        return [
            $this::PAGE => [
                PageInterface::IDENTIFIER => $entity->getIdentifier(),
                PageInterface::TITLE => $entity->getTitle(),
                PageInterface::PAGE_LAYOUT  => $entity->getPageLayout(),
                PageInterface::META_TITLE => $entity->getMetaTitle(),
                PageInterface::META_KEYWORDS => $entity->getMetaKeywords(),
                PageInterface::META_DESCRIPTION => $entity->getMetaDescription(),
                PageInterface::CONTENT_HEADING => $entity->getContentHeading(),
                PageInterface::CONTENT => $this->dataHelper->replaceDomainInContentByAction(
                    $entity->getContent(),
                    ApiHelper::REQUEST_SYNC_TYPE_PUSH
                ),
                PageInterface::SORT_ORDER => $entity->getSortOrder(),
                PageInterface::LAYOUT_UPDATE_XML => $entity->getLayoutUpdateXml(),
                PageInterface::CUSTOM_THEME => $entity->getCustomTheme(),
                PageInterface::CUSTOM_ROOT_TEMPLATE => $entity->getCustomRootTemplate(),
                PageInterface::CUSTOM_LAYOUT_UPDATE_XML => $entity->getCustomLayoutUpdateXml(),
                PageInterface::CUSTOM_THEME_FROM => $entity->getCustomThemeFrom(),
                PageInterface::CUSTOM_THEME_TO => $entity->getCustomThemeTo(),
                SutunamPageInterface::ACTIVE => $entity->isActive(),
                SutunamPageInterface::MEDIA => $this->dataHelper->getAllImageFromCmsContent($entity->getContent()),
            ]
        ];
    }

    /**
     * Create Remote Page
     *
     * The messages of the remote pages updated before are kept: the result reports both.
     *
     * @param array $data
     * @param array $remoteStoreIds
     * @param string|null $id
     * @param array $result
     * @return array
     * @throws \Exception
     */
    private function createRemotePage($data, $remoteStoreIds, $id, array &$result)
    {
        $data[$this::PAGE][SutunamPageInterface::STORE_ID] = $remoteStoreIds;
        $response = $this->apiConnection->request(
            ApiConnection::METHOD_POST,
            self::SUTUNAM_CMS_PAGE_API_ENDPOINT,
            [],
            $data
        );

        if ($response['success']) {
            // A remote page was updated before: the item is reported as updated
            $result['type'] = $result['success'] ? 'updated' : 'created';
            $result['success'] = true;
            $result['success_message'] .= ($result['success_message'] !== '' ? "\n" : '') . __(
                'Create new remote page ID %1 successfully',
                $response['data'][SutunamPageInterface::ID]
            );
        } else {
            $result['type'] = $result['success'] ? 'updated' : '';
            $result['error_message'] .= ($result['error_message'] !== '' ? "\n" : '') . __(
                'Fail to create remote page for my page ID %1 — Reason: %2',
                $id,
                $response['message'] ?? ''
            );
        }

        return $result;
    }

    /**
     * Push all CMS pages to remote host
     *
     * @return array
     */
    public function pushAll()
    {
        $result = [
            'total_update_success' => 0,
            'total_create_success' => 0,
            'total_failed' => 0,
            'total_skipped' => 0,
            'error_message' => '',
            'notice_message' => '',
            'success_message' => '',
        ];

        $allPageIds = $this->pageCollectionFactory->create()->getAllIds();
        if (empty($allPageIds)) {
            $result['error_message'] = __(
                'No remote page exists on host %1',
                $this->configHelper->getSiteName()
            );
            return $result;
        }

        $errorMessages = [];
        $noticeMessages = [];
        $successMessages = [];

        foreach ($allPageIds as $pageId) {
            $response = $this->itemSyncer->sync($this, self::SYNC_TYPE, ApiHelper::REQUEST_SYNC_TYPE_PUSH, $pageId);

            if (!$response['success']) {
                $result[$this->resultLogger->getStatus($response) === SyncResultLogger::STATUS_SKIPPED
                    ? 'total_skipped' : 'total_failed']++;
                if (!empty($response['error_message'])) {
                    $errorMessages[] = __('Push Page — ID: %1, Status: %2', $pageId, $response['error_message']);
                }
                if (!empty($response['notice_message'])) {
                    $noticeMessages[] = __('Push Page — ID: %1, Status: %2', $pageId, $response['notice_message']);
                }
                continue;
            }

            $statusMessage = ($response['type'] === 'created') ?
                __('Create successfully') :
                __('Update successfully');
            $successMessages[] = __('Push Page — ID: %1, Status: %2', $pageId, $statusMessage);

            if ($response['type'] === 'created') {
                $result['total_create_success']++;
            } else {
                $result['total_update_success']++;
            }
        }

        $result['error_message'] = implode('<br>', $errorMessages);
        $result['notice_message'] = implode('<br>', $noticeMessages);
        $result['success_message'] = implode('<br>', $successMessages);

        return $result;
    }

    /**
     * Get the store views used by my pages of an identifier that share some of the given store views
     *
     * @param string $identifier
     * @param int[] $storeIds
     * @return int[]
     */
    private function getUsedStoreIds(string $identifier, array $storeIds): array
    {
        // An empty store filter would query "IN ()": no store view asked, none used
        if (!$storeIds) {
            return [];
        }

        $usedStoreIds = [];
        $pages = $this->pageCollectionFactory->create()
            ->addFieldToFilter(PageInterface::IDENTIFIER, ['eq' => $identifier])
            ->addFieldToFilter(SutunamPageInterface::STORE_ID, ['in' => $storeIds]);
        foreach ($pages as $page) {
            // phpcs:ignore Magento2.Performance.ForeachArrayMerge.ForeachArrayMerge
            $usedStoreIds = array_merge($usedStoreIds, array_map('intval', (array)$page->getStores()));
        }

        return array_values(array_unique($usedStoreIds));
    }

    /**
     * Get the identifiers of my pages of "All Store Views"
     *
     * @return array<string, bool>
     */
    private function getAllStoreViewsIdentifiers(): array
    {
        $collection = $this->pageCollectionFactory->create();
        $collection->addStoreFilter(Store::DEFAULT_STORE_ID, false);
        $collection->addFieldToSelect([PageInterface::PAGE_ID, PageInterface::IDENTIFIER]);
        $identifiers = [];
        foreach ($collection as $item) {
            $identifiers[(string)$item->getData(PageInterface::IDENTIFIER)] = true;
        }

        return $identifiers;
    }

    /**
     * Check whether I have a page of "All Store Views" with this identifier
     *
     * @param string $identifier
     * @return bool
     */
    private function hasAllStoreViewsPage(string $identifier): bool
    {
        return $this->pageCollectionFactory->create()
            ->addFieldToFilter(PageInterface::IDENTIFIER, ['eq' => $identifier])
            ->addStoreFilter(Store::DEFAULT_STORE_ID, false)
            ->getSize() > 0;
    }

    /**
     * Pull my pages of store views from the remote page of "All Store Views" of their identifier
     *
     * @param \Magento\Cms\Model\ResourceModel\Page\Collection $myItems My pages of the identifier
     * @param array $remoteItem Remote page of "All Store Views"
     * @param array[] $remoteItems Remote pages of the identifier
     * @param array $result
     * @return void
     */
    private function pullStoreViewItems($myItems, array $remoteItem, array $remoteItems, array &$result): void
    {
        $myItemStoreIds = [];
        foreach ($myItems as $myPage) {
            $myItemStoreIds[$myPage->getId()] = (array)$myPage->getStores();
        }
        $sorted = $this->dataHelper->sortItemsToPullFromAllStoreViewsItem(
            $myItemStoreIds,
            $remoteItems,
            SutunamPageInterface::STORE_CODE
        );

        foreach ($sorted['skip'] as $myPageId) {
            $message = __('Skip - No store view of this page on the remote host');
            $result['notice_message'] .= __('Pull Page — ID: %1, Status: %2', $myPageId, $message) . '<br>';
            $result['total_skipped']++;
        }
        foreach ($sorted['pull'] as $myPageId) {
            $this->pullMyItem($myPageId, $remoteItem, $result, true);
        }
    }

    /**
     * Get the local content hashes of my pages of the given identifiers, in one batch
     *
     * Nothing is read when the unchanged items are not skipped. A failure is logged and gives no hash, so that
     * nothing is skipped: the pull goes on, as without the hashes.
     *
     * @param array<int|string,int|string> $identifiers
     * @return array<int,string|null> Hash by my item ID, null when it cannot be computed
     */
    private function getLocalHashes(array $identifiers): array
    {
        if (!$identifiers || !$this->changeDetector->isEnabled()) {
            return [];
        }
        $identifiers = array_map('strval', $identifiers);
        try {
            $ids = [];
            foreach (array_chunk($identifiers, self::IDENTIFIER_CHUNK_SIZE) as $chunk) {
                $chunkIds = $this->pageCollectionFactory->create()
                    ->addFieldToFilter(PageInterface::IDENTIFIER, ['in' => $chunk])
                    ->getAllIds();
                foreach ($chunkIds as $chunkId) {
                    $ids[] = (int)$chunkId;
                }
            }

            return $this->changeDetector->getLocalHashes(self::SYNC_TYPE, array_values(array_unique($ids)));
        } catch (\Exception $exception) {
            $this->logger->error('CMS sync hash: the local hashes cannot be read, nothing is skipped.', [
                'type' => self::SYNC_TYPE,
                'identifiers' => count($identifiers),
                'exception' => $exception->getMessage(),
            ]);

            return [];
        }
    }

    /**
     * Pull one of my pages from a remote page during "Pull All", and add its result to the run result
     *
     * @param string|int $myItemId
     * @param array $remoteItem
     * @param array $result
     * @param bool $contentOnly Keep the store views of my page (remote page of "All Store Views")
     * @return void
     */
    private function pullMyItem($myItemId, array $remoteItem, array &$result, bool $contentOnly = false): void
    {
        if (!$this->configHelper->isOverwrite()) {
            $result['notice_message'] .= __(
                'Pull Page — ID: %1, Status: %2',
                $myItemId,
                __('Skip - Overwrite disabled')
            ) . '<br>';
            $result['total_skipped']++;
            return;
        }

        if ($this->changeDetector->isUnchanged($this->localHashes[(int)$myItemId] ?? null, [$remoteItem])) {
            $result['notice_message'] .= __(
                'Pull Page — ID: %1, Status: %2',
                $myItemId,
                __('Skip - Unchanged')
            ) . '<br>';
            $result['total_skipped']++;
            return;
        }

        $response = $this->pullFromRemoteItem($myItemId, $remoteItem, $contentOnly);
        // Pulled: its content is no longer the one hashed before the run, a next remote item must not skip it
        unset($this->localHashes[(int)$myItemId]);
        if (!$response['success']) {
            $result[$this->resultLogger->getStatus($response) === SyncResultLogger::STATUS_SKIPPED
                ? 'total_skipped' : 'total_failed']++;
            $result['error_message'] .= ($response['error_message'] ? __(
                'Pull Page — ID: %1, Status: %2',
                $myItemId,
                $response['error_message']
            ) . '<br>' : '');
            $result['notice_message'] .= ($response['notice_message'] ? __(
                'Pull Page — ID: %1, Status: %2',
                $myItemId,
                $response['notice_message']
            ) . '<br>' : '');
            return;
        }

        $result['success_message'] .= __(
            'Pull Page — ID: %1, Status: %2',
            $myItemId,
            __('Update successfully')
        ) . '<br>';
        $result['total_update_success']++;
    }

    /**
     * Pull my item from the given remote item, without searching the remote host for it again
     *
     * "Pull All" already knows the remote item: searching it again by the store views of my item
     * finds several remote items when the remote host splits my item by store view.
     *
     * @param string|int $id
     * @param array $remoteItem
     * @param bool $contentOnly Keep the store views of my item (remote item of "All Store Views")
     * @return array
     */
    private function pullFromRemoteItem($id, array $remoteItem, bool $contentOnly = false): array
    {
        $this->remoteItemsToPull[(string)$id] = $remoteItem;
        if ($contentOnly) {
            $this->contentOnlyPulls[(string)$id] = true;
        }
        try {
            return $this->itemSyncer->sync($this, self::SYNC_TYPE, ApiHelper::REQUEST_SYNC_TYPE_PULL, $id);
        } finally {
            unset($this->remoteItemsToPull[(string)$id], $this->contentOnlyPulls[(string)$id]);
        }
    }

    /**
     * Get page by id
     *
     * @param string $id
     * @return false|\Magento\Cms\Model\Page
     */
    protected function getPage($id)
    {
        try {
            return $this->pageRepository->getById($id);
        } catch (\Exception $exception) {
            $this->logger->critical($exception->getMessage());
        }
        return false;
    }

    /**
     * Get the error of a push that cannot get the configuration of the remote host, with the reason
     *
     * @return Phrase
     */
    private function getRemoteConfigsError(): Phrase
    {
        $reason = $this->apiHelper->getCmsSyncConfigsError();

        return __(
            'Fail to retrieve configuration from remote host %1: %2',
            $this->configHelper->getSiteName(),
            $reason !== '' ? $reason : __('no answer, see var/log/cms-sync.log')
        );
    }
}
