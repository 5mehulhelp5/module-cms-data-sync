<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2025 Sutunam https://www.sutunam.com/
 */

namespace Sutunam\CmsDataSync\Model\Processors\Cms;

use Magento\Widget\Model\ResourceModel\Widget\Instance\CollectionFactory;
use Magento\Widget\Model\Widget\Instance;
use Magento\Widget\Model\Widget\InstanceFactory;
use Magento\Framework\Phrase;
use Magento\Store\Model\Store;
use Sutunam\CmsDataSync\Api\Data\WidgetInstanceInterface;
use Sutunam\CmsDataSync\Api\ProcessorInterface;
use Sutunam\CmsDataSync\Helper\ApiConnection;
use Sutunam\CmsDataSync\Helper\ApiHelper;
use Sutunam\CmsDataSync\Helper\Config as ConfigHelper;
use Sutunam\CmsDataSync\Helper\Data as DataHelper;
use Sutunam\CmsDataSync\Model\WidgetInstance;
use Psr\Log\LoggerInterface;
use Sutunam\CmsDataSync\Model\Content\ChangeDetector;
use Sutunam\CmsDataSync\Model\ContentCodec;
use Sutunam\CmsDataSync\Model\ItemSyncer;
use Sutunam\CmsDataSync\Model\SyncResultLogger;

class Widget implements ProcessorInterface
{
    /**
     * Number of identifiers per query of the local items, to bound the IN list
     */
    private const IDENTIFIER_CHUNK_SIZE = 500;

    public const SYNC_TYPE = ApiHelper::CMS_TYPE_WIDGET;

    public const SUTUNAM_CMS_WIDGET_API_ENDPOINT = 'sync/cmsWidget/';

    /**
     * @var InstanceFactory
     */
    protected $instanceFactory;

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
     * @var CollectionFactory
     */
    protected $instanceCollectionFactory;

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
     * @param InstanceFactory $instanceFactory
     * @param ApiHelper $apiHelper
     * @param ApiConnection $apiConnection
     * @param DataHelper $dataHelper
     * @param ConfigHelper $configHelper
     * @param CollectionFactory $instanceCollectionFactory
     * @param LoggerInterface $logger
     * @param SyncResultLogger $resultLogger
     * @param ItemSyncer $itemSyncer
     * @param ContentCodec $contentCodec
     * @param ChangeDetector $changeDetector
     */
    public function __construct(
        InstanceFactory $instanceFactory,
        ApiHelper $apiHelper,
        ApiConnection $apiConnection,
        DataHelper $dataHelper,
        ConfigHelper $configHelper,
        CollectionFactory $instanceCollectionFactory,
        LoggerInterface $logger,
        SyncResultLogger $resultLogger,
        ItemSyncer $itemSyncer,
        ContentCodec $contentCodec,
        ChangeDetector $changeDetector
    ) {
        $this->instanceFactory = $instanceFactory;
        $this->apiHelper = $apiHelper;
        $this->apiConnection = $apiConnection;
        $this->dataHelper = $dataHelper;
        $this->configHelper = $configHelper;
        $this->instanceCollectionFactory = $instanceCollectionFactory;
        $this->logger = $logger;
        $this->resultLogger = $resultLogger;
        $this->itemSyncer = $itemSyncer;
        $this->contentCodec = $contentCodec;
        $this->changeDetector = $changeDetector;
    }

    /**
     * Pull cms widget instance from remote host by my id
     *
     * @param string $id
     * @return array
     * @throws \Magento\Framework\Exception\NoSuchEntityException
     */
    public function pull($id)
    {
        $result = [
            'success' => false,
            'notice_message' => '',
            'error_message' => ''
        ];

        /** @var WidgetInstance|false $widgetInstance */
        $widgetInstance = $this->getWigetInstance($id);
        if (!$widgetInstance || !$widgetInstance->getId()) {
            $result['error_message'] = __('Fail to load CMS widget content');
            return $result;
        }

        $widgetInstanceStoreIds = $widgetInstance->getStoreIds();
        $widgetInstanceStoreCodes = $this->dataHelper->getStoreCodesByIds($widgetInstanceStoreIds);
        $remoteStoreIds = $this->dataHelper->getRemoteStoreIdsListByMyStoreCodes($widgetInstanceStoreCodes);

        $mappedStoresIds = $remoteStoreIds[DataHelper::STORES_MAPPED];
        if (!$mappedStoresIds) {
            // No store view is mapped when the remote host did not answer: a connection error, not a scope mismatch
            $result['error_message'] = $this->dataHelper->hasRemoteStoreViews()
                ? __('Widget store scope does not match')
                : __(
                    'Cannot get the store views from remote host %1 (no answer or an error, see var/log/cms-sync.log)',
                    $this->configHelper->getSiteName()
                );
            return $result;
        }

        $remoteWidgetInstance = $this->remoteItemsToPull[(string)$id] ?? null;
        $isAllStoreViewsInstance = isset($this->contentOnlyPulls[(string)$id]);
        if ($remoteWidgetInstance === null) {
            $remoteWidgetInstances = $this->apiHelper->getDataByIdentifierForStores(
                $widgetInstance->getData(WidgetInstanceInterface::IDENTIFIER),
                ApiHelper::CMS_TYPE_WIDGET,
                array_values($mappedStoresIds)
            );
            // The remote host did not answer: not the same as "no remote widget instance"
            if ($remoteWidgetInstances['failed']) {
                $result['error_message'] = __(
                    'Fail to retrieve the remote widget instances of identifier %1 from remote host %2',
                    $widgetInstance->getData(WidgetInstanceInterface::IDENTIFIER),
                    $this->configHelper->getSiteName()
                );
                return $result;
            }
            $isAllStoreViewsInstance = $remoteWidgetInstances['all_store_views'];
            $remoteWidgetInstances = $remoteWidgetInstances['items'];

            if (!$remoteWidgetInstances) {
                $result['error_message'] = __(
                    'No widget instance exists with identifier %1',
                    $widgetInstance->getData(WidgetInstanceInterface::IDENTIFIER)
                );
                return $result;
            }

            $remoteWidgetInstance = $this->dataHelper->pickRemoteItemByStoreCodes(
                $remoteWidgetInstances,
                $widgetInstanceStoreCodes,
                WidgetInstanceInterface::STORE_CODES
            );
        }

        if (!$remoteWidgetInstance) {
            $result['error_message'] = __('Widget instance store scope does not match');
            return $result;
        }

        $myThemeId = $this->dataHelper->getThemeIdByCode($remoteWidgetInstance[WidgetInstanceInterface::THEME_CODE]);
        if (!$myThemeId) {
            $result['error_message'] = __(
                'No theme found for remote theme code %1',
                $remoteWidgetInstance[WidgetInstanceInterface::THEME_CODE]
            );
            return $result;
        }

        // The remote instance of "All Store Views" only gives its content: my instance keeps its store views
        if ($this->configHelper->isOverwrite() && !$isAllStoreViewsInstance) {
            $storeCodesOfRemoteWidget = $remoteWidgetInstance[WidgetInstanceInterface::STORE_CODES];
            $mappingStoreIdByCodesOfRemoteWidget = $this->dataHelper->getMyMappedStoreIdsListByRemoteStoreCodes(
                $storeCodesOfRemoteWidget
            );

            if ($diff = array_diff($mappingStoreIdByCodesOfRemoteWidget, $widgetInstanceStoreIds)) {
                $checkInstanceUsingDiffStores = $this->instanceCollectionFactory->create()
                    ->addFieldToFilter(WidgetInstanceInterface::IDENTIFIER, ['eq' => $widgetInstance->getIdentifier()])
                    ->addFieldToFilter(WidgetInstanceInterface::INSTANCE_ID, ['neq' => $id])
                    ->addStoreFilter($diff)
                    ->getSize();
                if (!$checkInstanceUsingDiffStores) {
                    $widgetInstanceStoreIds = array_merge(
                        $remoteStoreIds[DataHelper::STORES_UNMAPPED],
                        $mappingStoreIdByCodesOfRemoteWidget
                    );
                }
            } else {
                // My store views that the remote host does not have are kept, as in the branch above
                $widgetInstanceStoreIds = array_merge(
                    $remoteStoreIds[DataHelper::STORES_UNMAPPED] ?? [],
                    $mappingStoreIdByCodesOfRemoteWidget
                );
            }
        }

        try {
            $data = $this->dataHelper->formatWidgetInstanceParams(
                $remoteWidgetInstance,
                ApiHelper::REQUEST_SYNC_TYPE_PULL
            );
            $widgetInstance->setData($data);
            $widgetInstance->setThemeId($myThemeId);
            $widgetInstance->setStoreIds($widgetInstanceStoreIds);
            $widgetInstance->setPageGroups(
                $this->dataHelper->formatPageGroupsToSave($remoteWidgetInstance[WidgetInstanceInterface::PAGE_GROUPS])
            );
            $widgetInstance->setId($id);
            $widgetInstance->save(); /** @phpstan-ignore-line */
            if ($this->configHelper->isSyncMedia()) {
                $this->dataHelper->saveAllImageFromCmsContent(
                    json_encode($widgetInstance->getWidgetParameters())
                );
            }
        } catch (\Exception $e) {
            $result['error_message'] = $e->getMessage();
            $this->logger->critical($e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return $result;
        }
        $result['success'] = true;
        $result['type'] = 'updated';
        $result['success_message'] = __(
            'Update widget instance identifier %1',
            $widgetInstance->getData(WidgetInstanceInterface::IDENTIFIER)
        );
        return $result;
    }

    /**
     * Pull all cms widget instance from remote host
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
     * Pull all cms widget instance from remote host, with the local hashes of the run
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

        $allRemoteWidgetInstances = $this->apiHelper->getAllCms(ApiHelper::CMS_TYPE_WIDGET);
        if (!$allRemoteWidgetInstances) {
            // The remote host did not answer or answered with an error: its widget instances are unknown, not missing
            $result['error_message'] = $this->apiHelper->isAllCmsFailed(ApiHelper::CMS_TYPE_WIDGET)
                ? __(
                    'Cannot get the widgets from remote host %1 (no answer or an error, see var/log/cms-sync.log)',
                    $this->configHelper->getSiteName()
                )
                : __('No widget instance exists on remote host %1', $this->configHelper->getSiteName());
            return $result;
        }
        // Only the remote instances of a theme that I have: the other ones are not pulled
        $remoteInstancesByIdentifier = [];
        foreach ($allRemoteWidgetInstances as $remoteWidgetInstance) {
            if ($this->dataHelper->getThemeIdByCode($remoteWidgetInstance[WidgetInstanceInterface::THEME_CODE] ?? '')) {
                $identifier = (string)($remoteWidgetInstance[WidgetInstanceInterface::IDENTIFIER] ?? '');
                $remoteInstancesByIdentifier[$identifier][] = $remoteWidgetInstance;
            }
        }
        $this->localHashes = $this->getLocalHashes(array_keys($remoteInstancesByIdentifier));
        $allStoreViewsPulled = [];
        foreach ($allRemoteWidgetInstances as $remoteWidgetInstance) {
            $myThemeId = $this->dataHelper->getThemeIdByCode(
                $remoteWidgetInstance[WidgetInstanceInterface::THEME_CODE]
            );

            if (!$myThemeId) {
                continue;
            }

            //Get Stores Ids list on my site that have the same values code with remote codes list
            $myStoreIds = $this->dataHelper->getMyMappedStoreIdsListByRemoteStoreCodes(
                (array)($remoteWidgetInstance[WidgetInstanceInterface::STORE_CODES] ?? [])
            );

            //Skip this remote widget if there's not stores compatibled
            if (!$myStoreIds) {
                continue;
            }

            //Get widgets by identifier and my store list
            $myWidgetInstances = $this->instanceCollectionFactory->create()
                ->addFieldToFilter(
                    WidgetInstanceInterface::IDENTIFIER,
                    [
                        'eq' => $remoteWidgetInstance[WidgetInstanceInterface::IDENTIFIER]
                    ]
                )
                // Without the default store: an "All Store Views" instance is not the instance of a store view
                ->addStoreFilter($myStoreIds, false);
            $isAllStoreViewsFallback = false;
            $identifier = (string)$remoteWidgetInstance[WidgetInstanceInterface::IDENTIFIER];
            if (!$myWidgetInstances->getSize() && !in_array(Store::DEFAULT_STORE_ID, $myStoreIds, true)) {
                // Else my "All Store Views" instance, shown in these store views too: a new one would be a duplicate.
                // It gets the content of the remote instance only: taking the store views of the remote instance
                // would remove it from my store views that the remote host does not have.
                $myAllStoreViewsInstances = $this->instanceCollectionFactory->create()
                    ->addFieldToFilter(WidgetInstanceInterface::IDENTIFIER, ['eq' => $identifier])
                    ->addStoreFilter([Store::DEFAULT_STORE_ID]);
                if ($myAllStoreViewsInstances->getSize()) {
                    // Only the first remote instance of this identifier: the next ones would replace its content
                    if (isset($allStoreViewsPulled[$identifier])) {
                        continue;
                    }
                    $allStoreViewsPulled[$identifier] = true;
                    $myWidgetInstances = $myAllStoreViewsInstances;
                    $isAllStoreViewsFallback = true;
                }
            }

            $usagedStores = [];

            if ($myWidgetInstances->getSize() > 0) {
                foreach ($myWidgetInstances as $myWidgetInstance) {
                    // phpcs:ignore Magento2.Performance.ForeachArrayMerge.ForeachArrayMerge
                    $usagedStores = array_merge($myWidgetInstance->getStoreIds(), $usagedStores);
                    $this->pullMyItem(
                        $myWidgetInstance->getId(),
                        $remoteWidgetInstance,
                        $result,
                        $isAllStoreViewsFallback
                    );
                }
            }

            // A remote instance of "All Store Views" and no such instance of mine: as the Sync button, my instances
            // of store views (of the same theme) get its content. A new instance of "All Store Views" would duplicate
            // them: a new instance is only for my store views without an instance of this identifier.
            if (!$myWidgetInstances->getSize() && in_array(Store::DEFAULT_STORE_ID, $myStoreIds, true)) {
                $myStoreViewItems = $this->instanceCollectionFactory->create()
                    ->addFieldToFilter(
                        WidgetInstanceInterface::IDENTIFIER,
                        ['eq' => $remoteWidgetInstance[WidgetInstanceInterface::IDENTIFIER]]
                    )
                    ->addFieldToFilter(WidgetInstanceInterface::THEME_ID, $myThemeId);
                if ($myStoreViewItems->getSize()) {
                    $remoteItemsOfIdentifier = $remoteInstancesByIdentifier[
                        (string)$remoteWidgetInstance[WidgetInstanceInterface::IDENTIFIER]
                    ] ?? [];
                    $this->pullStoreViewItems(
                        $myStoreViewItems,
                        $remoteWidgetInstance,
                        $remoteItemsOfIdentifier,
                        $result
                    );
                    // My store views of the remote host without a widget instance of this identifier get a new one,
                    // except the store views of another remote widget instance: they get theirs
                    $myStoreIds = array_values(array_diff(
                        $this->dataHelper->getMyStoreIdsOnRemoteHost(),
                        $this->dataHelper->getMyStoreIdsOfRemoteStoreViewItems(
                            $remoteItemsOfIdentifier,
                            WidgetInstanceInterface::STORE_CODES
                        )
                    ));
                    $usagedStores = $this->getUsedStoreIds(
                        (string)$remoteWidgetInstance[WidgetInstanceInterface::IDENTIFIER],
                        $myStoreIds
                    );
                }
            }

            // The pulls above can change the store views of my instances: create only for the ones still unused
            if ($myWidgetInstances->getSize() > 0 && $this->configHelper->isOverwrite()) {
                $usagedStores = $this->getUsedStoreIds(
                    (string)$remoteWidgetInstance[WidgetInstanceInterface::IDENTIFIER],
                    $myStoreIds
                );
            }

            // My instance of "All Store Views" is already shown in every store view: a new one would be a duplicate
            if (!array_diff($myStoreIds, $usagedStores) || in_array(0, array_map('intval', $usagedStores), true)) {
                continue;
            }

            // The new entity only: the variable may still hold a local item of the loop above
            $myWidgetInstance = null;
            $saved = false;
            try {
                $myWidgetInstance = $this->instanceFactory->create();

                unset($remoteWidgetInstance[WidgetInstanceInterface::ID]);
                $myWidgetInstanceStoreIds  = array_diff($myStoreIds, $usagedStores);

                $data = $this->dataHelper->formatWidgetInstanceParams(
                    $remoteWidgetInstance,
                    ApiHelper::REQUEST_SYNC_TYPE_PULL
                );

                $myWidgetInstance->setData($data);
                $myWidgetInstance->setStoreIds(implode(',', $myWidgetInstanceStoreIds));
                $myWidgetInstance->setThemeId($myThemeId);
                $myWidgetInstance->setPageGroups(
                    $this->dataHelper->formatPageGroupsToSave(
                        $remoteWidgetInstance[WidgetInstanceInterface::PAGE_GROUPS]
                    )
                );

                // @phpstan-ignore-next-line
                $myWidgetInstance->save();
                $saved = true;
                // Created: the work after the save (media...) can still fail, the item exists
                $result['total_create_success']++;

                if ($this->configHelper->isSyncMedia()) {
                    $this->dataHelper->saveAllImageFromCmsContent(
                        json_encode($myWidgetInstance->getWidgetParameters())
                    );
                }

                $this->resultLogger->logResult(
                    self::SYNC_TYPE,
                    ApiHelper::REQUEST_SYNC_TYPE_PULL,
                    (int)$myWidgetInstance->getId(),
                    ['success' => true, 'type' => 'created']
                );
                $result['success_message'] .= __(
                    'Pull Widget — ID: %1, Status: %2',
                    $myWidgetInstance->getId(),
                    __('Create successfully')
                ) . '<br>';

            } catch (\Throwable $e) {
                // No ID: the new instance was not created
                $result['error_message'] .= __('Pull Widget — Create failed: %1', $e->getMessage()) . '<br>';
                $this->logger->critical($e->getMessage(), ['trace' => $e->getTraceAsString()]);
                // A save rolled back keeps its ID: only a committed save is a created instance
                if ($saved) {
                    // Saved, but the work after the save failed (media...)
                    $this->resultLogger->logResult(
                        self::SYNC_TYPE,
                        ApiHelper::REQUEST_SYNC_TYPE_PULL,
                        (int)$myWidgetInstance->getId(),
                        ['success' => true, 'type' => 'created', 'error_message' => $e->getMessage()]
                    );
                    continue;
                }
                $result['total_failed']++;
                $this->resultLogger->logNotCreated(
                    self::SYNC_TYPE,
                    (string)($remoteWidgetInstance[WidgetInstanceInterface::IDENTIFIER] ?? ''),
                    $remoteWidgetInstance[WidgetInstanceInterface::STORE_CODES] ?? [],
                    $e->getMessage()
                );
            }
        }

        return $result;
    }

    /**
     * Push cms widget to remote host by my id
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

        $entity = $this->getWigetInstance($id);
        if ($entity && $entity->getId()) {
            $remoteCmsSyncConfigs = $this->dataHelper->getCmsSyncConfigs();
            if (!$remoteCmsSyncConfigs) {
                $result['error_message'] = $this->getRemoteConfigsError();
                return $result;
            }

            $isRemoteHostOverWritable = $remoteCmsSyncConfigs[ConfigHelper::XML_CMS_DATA_SYNC_IS_OVERWRITE] ?: 0;

            $remoteStoreIds = $this->dataHelper->getMappedRemoteStoreIdsListByMyStoreIds($entity->getStoreIds());
            if (!$remoteStoreIds) {
                $result['error_message'] = __('No remote store found for widget ID %1', $id);
                return $result;
            }

            $data = [
                'widgetInstance'
                => $this->dataHelper->formatWidgetInstanceParams($entity, ApiHelper::REQUEST_SYNC_TYPE_PUSH)
            ];
            $data['widgetInstance'][WidgetInstanceInterface::PAGE_GROUPS] =
                $this->dataHelper->formatPageGroupsToParams($entity->getPageGroups());

            // Only the remote instances of this instance's store views, else the one of "All Store Views"
            $remoteWidgetInstances = $this->apiHelper->getDataByIdentifierForStores(
                $entity->getData(WidgetInstanceInterface::IDENTIFIER),
                ApiHelper::CMS_TYPE_WIDGET,
                array_values($remoteStoreIds)
            );
            if ($remoteWidgetInstances['failed']) {
                $result['error_message'] = __(
                    'Fail to retrieve the remote widget instances of identifier %1 from remote host %2',
                    $entity->getData(WidgetInstanceInterface::IDENTIFIER),
                    $this->configHelper->getSiteName()
                );
                return $result;
            }
            // The remote instance of "All Store Views" only gets the content: it keeps its store views
            $keepRemoteStores = $remoteWidgetInstances['all_store_views'];
            $storeIdsToCover = $remoteWidgetInstances['store_ids'];
            $remoteWidgetInstances = $remoteWidgetInstances['items'];

            $data['widgetInstance'][WidgetInstanceInterface::MEDIA] = $this->dataHelper->getAllImageFromCmsContent(
                json_encode($entity->getWidgetParameters())
            );

            $encodedData = $this->contentCodec->encodeForRemote($data, $remoteCmsSyncConfigs);
            if ($encodedData === null) {
                $result['error_message'] = $this->contentCodec->hasRejectedValueOutsideEncodedFields($data)
                    ? __('The widget has a script tag outside its parameters: it cannot be pushed')
                    : __(
                        'The widget parameters have a script tag: '
                        . 'the remote host %1 needs CMS Data Sync 1.2.0 or newer to receive it',
                        $this->configHelper->getSiteName()
                    );
                return $result;
            }
            $data = $encodedData;

            if (!$remoteWidgetInstances) {
                $data['widgetInstance'][WidgetInstanceInterface::STORE_IDS] = $remoteStoreIds;
                $response = $this->apiConnection->request(
                    ApiConnection::METHOD_POST,
                    self::SUTUNAM_CMS_WIDGET_API_ENDPOINT,
                    [],
                    $data
                );

                if ($response['success']) {
                    $result['success'] = $response['success'];
                    $result['type'] = 'created';
                    $result['success_message'] = __(
                        'Create new remote widget instance ID %1 successfully',
                        $response['data'][WidgetInstanceInterface::ID]
                    );
                    return $result;
                }

                $result['error_message'] = __(
                    'Fail to create new remote widget instance ID: %1 - Reason:%2',
                    $id,
                    $response['message']
                );

                return $result;
            }

            $remoteUsedStoreCodes = [];

            foreach ($remoteWidgetInstances as $remoteWidgetInstance) {
                // phpcs:ignore Magento2.Performance.ForeachArrayMerge.ForeachArrayMerge
                $remoteUsedStoreCodes = array_merge(
                    $remoteWidgetInstance[WidgetInstanceInterface::STORE_CODES],
                    $remoteUsedStoreCodes
                );
            }

            $myStoreIdsByRemoteIds
                = $this->dataHelper->getMyMappedStoreIdsListByRemoteStoreCodes($remoteUsedStoreCodes);
            // A remote instance of "All Store Views" (the remote host has no instance of my store views) is matched
            // by its identifier: it gets my content and keeps its store views, also when other instances of mine
            // share it
            $checkNumOfInstanceWithIdentifier = 0;
            if ($myStoreIdsByRemoteIds && !$keepRemoteStores) {
                $checkNumOfInstanceWithIdentifier = $this->instanceCollectionFactory->create()
                    ->addFieldToFilter(
                        WidgetInstanceInterface::IDENTIFIER,
                        ['eq' => $entity->getData(WidgetInstanceInterface::IDENTIFIER)]
                    )
                    ->addFieldToFilter(WidgetInstanceInterface::INSTANCE_ID, ['neq' => $id])
                    // Without the default store: an "All Store Views" instance does not share a store view instance
                    ->addStoreFilter($myStoreIdsByRemoteIds, false)
                    ->getSize();
            }

            // Another instance in the store views of these remote instances would be overwritten
            if ($checkNumOfInstanceWithIdentifier > 0) {
                $result['error_message'] = __(
                    'Fail to update remote widget instance ID: %1 - Reason:%2',
                    $id,
                    'There\'s other CMS widget instance affects with the same remote CMS widget instance'
                        . ' except widget instance ID: ' . $id
                );
                return $result;
            }

            $countRemoteWidgetInstances = count($remoteWidgetInstances);
            $remoteUsedStoreIds = [];

            foreach ($remoteWidgetInstances as $remoteWidgetInstance) {
                $remoteWidgetInstanceId = $remoteWidgetInstance[WidgetInstanceInterface::ID];
                $remoteWidgetInstanceStoreIds = explode(
                    ',',
                    $remoteWidgetInstance[WidgetInstanceInterface::STORE_IDS]
                );
                // phpcs:ignore Magento2.Performance.ForeachArrayMerge.ForeachArrayMerge
                $remoteUsedStoreIds = array_merge($remoteWidgetInstanceStoreIds, $remoteUsedStoreIds);

                if (!$isRemoteHostOverWritable) {
                    // Same notice for every remote instance: shown once
                    $result['notice_message'] = __(
                        'Overwrite disabled on the remote host %1',
                        $this->configHelper->getSiteName()
                    );
                    continue;
                }

                $storeIdsParams = $remoteWidgetInstanceStoreIds;
                if ($countRemoteWidgetInstances == 1 && !$keepRemoteStores) {
                    $storeIdsParams = $remoteStoreIds;
                    $remoteUsedStoreIds = $storeIdsToCover;
                }
                // phpcs:ignore Magento2.Performance.ForeachArrayMerge.ForeachArrayMerge
                $data['widgetInstance'][WidgetInstanceInterface::STORE_IDS] = array_merge(
                    $this->dataHelper->getUnmappedRemoteStoreIdsByRemoteStoreCodes(
                        $remoteWidgetInstance[WidgetInstanceInterface::STORE_CODES]
                    ),
                    $storeIdsParams
                );

                $data['widgetInstance'][WidgetInstanceInterface::ID] = $remoteWidgetInstanceId;

                $response = $this->apiConnection->request(
                    ApiConnection::METHOD_PUT,
                    self::SUTUNAM_CMS_WIDGET_API_ENDPOINT . $remoteWidgetInstanceId,
                    [],
                    $data
                );

                if ($response['success']) {
                    $result['success'] = true;
                    $result['success_message'] .= ($result['success_message'] !== '' ? "\n" : '') . __(
                        'Update remote widget instance ID %1 successfully',
                        $remoteWidgetInstanceId
                    );
                } else {
                    $result['error_message'] .= ($result['error_message'] !== '' ? "\n" : '') . __(
                        'Fail to update remote widget instance ID: %1 - Reason:%2',
                        $remoteWidgetInstanceId,
                        $response['message'] ?? ''
                    );
                }
            }

            // The remote instance of "All Store Views" is already shown in every store view
            $diff = array_values(array_diff($storeIdsToCover, $remoteUsedStoreIds));
            if (!$keepRemoteStores && $diff) {
                $data['widgetInstance'][WidgetInstanceInterface::STORE_IDS] = $diff;
                unset($data['widgetInstance'][WidgetInstanceInterface::ID]);
                $response = $this->apiConnection->request(
                    ApiConnection::METHOD_POST,
                    self::SUTUNAM_CMS_WIDGET_API_ENDPOINT,
                    [],
                    $data
                );

                if ($response['success']) {
                    $result['success'] = true;
                    $result['success_message'] .= ($result['success_message'] !== '' ? "\n" : '') . __(
                        'Created new remote widget instance ID %1 successfully',
                        $response['data'][WidgetInstanceInterface::ID],
                    );
                } else {
                    $result['error_message'] .= ($result['error_message'] !== '' ? "\n" : '') . __(
                        'Fail to create new remote widget instance ID: %1 - Reason:%2',
                        $id,
                        $response['message'] ?? ''
                    );
                }
            }
            $result['type'] = 'updated';
        } else {
            $result['error_message'] = __('Fail to load CMS widget content.');
        }
        return $result;
    }

    /**
     * Push all cms widget to remote host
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

        $allWidgetInstanceIds = $this->instanceCollectionFactory->create()->getAllIds();
        if (!$allWidgetInstanceIds) {
            $result['error_message'] = __(
                'No widget instance exists on remote host %1',
                $this->configHelper->getSiteName()
            );
            return $result;
        }

        foreach ($allWidgetInstanceIds as $widgetId) {
            $response = $this->itemSyncer->sync($this, self::SYNC_TYPE, ApiHelper::REQUEST_SYNC_TYPE_PUSH, $widgetId);
            if (!$response['success']) {
                $result[$this->resultLogger->getStatus($response) === SyncResultLogger::STATUS_SKIPPED
                    ? 'total_skipped' : 'total_failed']++;
                $result['error_message'] .= ($response['error_message'] ? __(
                    'Push Widget ID: %1, Status: %2',
                    $widgetId,
                    $response['error_message']
                ) . '<br>' : '');
                $result['notice_message'] .= ($response['notice_message'] ? __(
                    'Push Widget ID: %1, Status: %2',
                    $widgetId,
                    $response['notice_message']
                ) . '<br>' : '');
                continue;
            }

            if ($response['type'] == 'created') {
                $result['total_create_success']++;
                $result['success_message'] .= __(
                    'Push Widget ID: %1',
                    $widgetId,
                    __('Create successfully')
                );
                continue;
            }

            $result['success_message'] .= __(
                'Push Widget ID: %1',
                $widgetId,
                __('Update successfully')
            );
            $result['total_update_success']++;
        }
        return $result;
    }

    /**
     * Get the store views used by my widget instances of an identifier that share some of the given store views
     *
     * An instance of "All Store Views" is included: its store id 0 tells that every store view is used.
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
        $instances = $this->instanceCollectionFactory->create()
            ->addFieldToFilter(WidgetInstanceInterface::IDENTIFIER, ['eq' => $identifier])
            ->addStoreFilter($storeIds);
        foreach ($instances as $instance) {
            // phpcs:ignore Magento2.Performance.ForeachArrayMerge.ForeachArrayMerge
            $usedStoreIds = array_merge($usedStoreIds, array_map('intval', (array)$instance->getStoreIds()));
        }

        return array_values(array_unique($usedStoreIds));
    }

    /**
     * Pull my widget instances of store views from the remote widget instance of "All Store Views" of their identifier
     *
     * @param \Magento\Widget\Model\ResourceModel\Widget\Instance\Collection $myItems My instances of the identifier
     * @param array $remoteItem Remote widget instance of "All Store Views"
     * @param array[] $remoteItems Remote widget instances of the identifier, of a theme that I have
     * @param array $result
     * @return void
     */
    private function pullStoreViewItems($myItems, array $remoteItem, array $remoteItems, array &$result): void
    {
        $myItemStoreIds = [];
        foreach ($myItems as $myWidgetInstance) {
            $myItemStoreIds[$myWidgetInstance->getId()] = (array)$myWidgetInstance->getStoreIds();
        }
        $sorted = $this->dataHelper->sortItemsToPullFromAllStoreViewsItem(
            $myItemStoreIds,
            $remoteItems,
            WidgetInstanceInterface::STORE_CODES
        );

        foreach ($sorted['skip'] as $myWidgetInstanceId) {
            $message = __('Skip - No store view of this widget instance on the remote host');
            $result['notice_message'] .= __('Pull Widget — ID: %1, Status: %2', $myWidgetInstanceId, $message) . '<br>';
            $result['total_skipped']++;
        }
        foreach ($sorted['pull'] as $myWidgetInstanceId) {
            $this->pullMyItem($myWidgetInstanceId, $remoteItem, $result, true);
        }
    }

    /**
     * Get the local content hashes of my widget instances of the given identifiers, in one batch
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
                $chunkIds = $this->instanceCollectionFactory->create()
                    ->addFieldToFilter(WidgetInstanceInterface::IDENTIFIER, ['in' => $chunk])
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
     * Pull one of my widget instances from a remote instance during "Pull All", and add its result to the run result
     *
     * @param string|int $myItemId
     * @param array $remoteItem
     * @param array $result
     * @param bool $contentOnly Keep the store views of my widget instance (remote widget instance of "All Store Views")
     * @return void
     */
    private function pullMyItem($myItemId, array $remoteItem, array &$result, bool $contentOnly = false): void
    {
        if (!$this->configHelper->isOverwrite()) {
            $result['notice_message'] .= __(
                'Pull Widget — ID: %1, Status: %2',
                $myItemId,
                __('Skip - Overwrite disabled')
            ) . '<br>';
            $result['total_skipped']++;
            return;
        }

        if ($this->changeDetector->isUnchanged($this->localHashes[(int)$myItemId] ?? null, [$remoteItem])) {
            $result['notice_message'] .= __(
                'Pull Widget — ID: %1, Status: %2',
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
                'Pull Widget — ID: %1, Status: %2',
                $myItemId,
                $response['error_message']
            ) . '<br>' : '');
            $result['notice_message'] .= ($response['notice_message'] ? __(
                'Pull Widget — ID: %1, Status: %2',
                $myItemId,
                $response['notice_message']
            ) . '<br>' : '');
            return;
        }

        $result['success_message'] .= __(
            'Pull Widget — ID: %1, Status: %2',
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
     * Get Widget Instance by ID
     *
     * @param int|string $id
     * @return false|Instance
     */
    protected function getWigetInstance($id)
    {
        try {
            /** @phpstan-ignore-next-line */
            return $this->instanceFactory->create()->load($id);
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
