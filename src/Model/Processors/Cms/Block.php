<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2025 Sutunam https://www.sutunam.com/
 */

namespace Sutunam\CmsDataSync\Model\Processors\Cms;

use Magento\Cms\Api\Data\BlockInterface;
use Magento\Cms\Model\BlockFactory;
use Magento\Cms\Model\BlockRepository;
use Magento\Cms\Model\ResourceModel\Block\CollectionFactory as BlockCollectionFactory;
use Magento\Framework\Phrase;
use Magento\Store\Model\Store;
use Sutunam\CmsDataSync\Api\Data\BlockInterface as SutunamBlockInterface;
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

class Block implements ProcessorInterface
{
    /**
     * Number of identifiers per query of the local items, to bound the IN list
     */
    private const IDENTIFIER_CHUNK_SIZE = 500;

    public const SYNC_TYPE = ApiHelper::CMS_TYPE_BLOCK;

    public const SUTUNAM_CMS_BLOCK_API_ENDPOINT = "sync/cmsBlock/";

    /**
     * @var BlockRepository
     */
    protected $blockRepository;

    /**
     * @var BlockFactory
     */
    protected $blockFactory;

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
     * @var BlockCollectionFactory
     */
    protected $blockCollectionFactory;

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
     * @param BlockRepository $blockRepository
     * @param BlockFactory $blockFactory
     * @param ApiHelper $apiHelper
     * @param ApiConnection $apiConnection
     * @param DataHelper $dataHelper
     * @param ConfigHelper $configHelper
     * @param BlockCollectionFactory $blockCollectionFactory
     * @param LoggerInterface $logger
     * @param SyncResultLogger $resultLogger
     * @param ItemSyncer $itemSyncer
     * @param ContentCodec $contentCodec
     * @param ChangeDetector $changeDetector
     */
    public function __construct(
        BlockRepository $blockRepository,
        BlockFactory $blockFactory,
        ApiHelper $apiHelper,
        ApiConnection $apiConnection,
        DataHelper $dataHelper,
        ConfigHelper $configHelper,
        BlockCollectionFactory $blockCollectionFactory,
        LoggerInterface $logger,
        SyncResultLogger $resultLogger,
        ItemSyncer $itemSyncer,
        ContentCodec $contentCodec,
        ChangeDetector $changeDetector
    ) {
        $this->blockFactory = $blockFactory;
        $this->blockRepository = $blockRepository;
        $this->apiHelper = $apiHelper;
        $this->apiConnection = $apiConnection;
        $this->dataHelper = $dataHelper;
        $this->configHelper = $configHelper;
        $this->blockCollectionFactory = $blockCollectionFactory;
        $this->logger = $logger;
        $this->resultLogger = $resultLogger;
        $this->itemSyncer = $itemSyncer;
        $this->contentCodec = $contentCodec;
        $this->changeDetector = $changeDetector;
    }

    /**
     * Pull cms block from remote host by my id
     *
     * @param string $id
     * @return array
     */
    public function pull($id)
    {
        $block = $this->getBlock($id);
        if (!$block) {
            return ['success' => false, 'error_message' => __('Fail to load CMS block content')];
        }

        // Get Store ID and Map to Store Code
        $blockStoreIds = $block->getStores();
        $blockStoreCodes = $this->dataHelper->getStoreCodesByIds($blockStoreIds);
        $remoteStoreIds = $this->dataHelper->getRemoteStoreIdsListByMyStoreCodes($blockStoreCodes);
        $mappedStoresIds = $remoteStoreIds[DataHelper::STORES_MAPPED] ?? [];

        if (!$mappedStoresIds) {
            // No store view is mapped when the remote host did not answer: a connection error, not a scope mismatch
            return ['success' => false, 'error_message' => $this->dataHelper->hasRemoteStoreViews()
                ? __('Block store scope does not match')
                : __(
                    'Cannot get the store views from remote host %1 (no answer or an error, see var/log/cms-sync.log)',
                    $this->configHelper->getSiteName()
                )];
        }

        $remoteBlock = $this->remoteItemsToPull[(string)$id] ?? null;
        $isAllStoreViewsBlock = isset($this->contentOnlyPulls[(string)$id]);
        if ($remoteBlock === null) {
            // Get data remote block
            $remoteBlocks = $this->apiHelper->getDataByIdentifierForStores(
                $block->getIdentifier(),
                ApiHelper::CMS_TYPE_BLOCK,
                array_values($mappedStoresIds)
            );
            // The remote host did not answer: not the same as "no remote block"
            if ($remoteBlocks['failed']) {
                return [
                    'success' => false,
                    'error_message' => __(
                        'Fail to retrieve the remote blocks of identifier %1 from remote host %2',
                        $block->getIdentifier(),
                        $this->configHelper->getSiteName()
                    ),
                    'notice_message' => ''
                ];
            }
            $isAllStoreViewsBlock = $remoteBlocks['all_store_views'];
            $remoteBlocks = $remoteBlocks['items'];

            if (!$remoteBlocks) {
                return [
                    'success' => false,
                    'error_message' => __('No remote block found with identifier %1', $block->getIdentifier()),
                    'notice_message' => ''
                ];
            }

            $remoteBlock = $this->dataHelper->pickRemoteItemByStoreCodes(
                $remoteBlocks,
                $blockStoreCodes,
                SutunamBlockInterface::STORE_CODE
            );
        }

        if (!$remoteBlock) {
            return [
                'success' => false,
                'error_message' => __('Block store scope does not match'),
                'notice_message' => ''
            ];
        }

        // Processing crushing if allowed.
        // The remote block of "All Store Views" only gives its content: my block keeps its store views.
        if ($this->configHelper->isOverwrite() && !$isAllStoreViewsBlock) {
            $storeCodesOfRemoteBlock = $remoteBlock[SutunamBlockInterface::STORE_CODE] ?? [];
            $mappingStoreIdByCodesOfRemoteBlock = $this->dataHelper->getMyMappedStoreIdsListByRemoteStoreCodes(
                $storeCodesOfRemoteBlock
            );

            if ($diff = array_diff($mappingStoreIdByCodesOfRemoteBlock, $blockStoreIds)) {
                $checkBlockUsingDiffStores = $this->blockCollectionFactory->create()
                    ->addFieldToFilter(BlockInterface::IDENTIFIER, ['eq' => $block->getIdentifier()])
                    ->addFieldToFilter(SutunamBlockInterface::STORE_ID, ['in' => $diff])
                    ->addFieldToFilter(BlockInterface::BLOCK_ID, ['neq' => $id])
                    ->getSize();

                if (!$checkBlockUsingDiffStores) {
                    $blockStoreIds = array_merge(
                        $mappingStoreIdByCodesOfRemoteBlock,
                        $remoteStoreIds[DataHelper::STORES_UNMAPPED] ?? []
                    );
                }
            } else {
                // My store views that the remote host does not have are kept, as in the branch above
                $blockStoreIds = array_merge(
                    $mappingStoreIdByCodesOfRemoteBlock,
                    $remoteStoreIds[DataHelper::STORES_UNMAPPED] ?? []
                );
            }
        }

        try {
            $block->setData($remoteBlock);
            $block->setContent($this->dataHelper->replaceDomainInContentByAction(
                $block->getContent(),
                ApiHelper::REQUEST_SYNC_TYPE_PULL
            ));
            $block->setStoreId(array_map('intval', $blockStoreIds));

            $block->setId((int) $id);
            /** @phpstan-ignore-next-line */
            $block->save();

            if ($this->configHelper->isSyncMedia()) {
                $this->dataHelper->saveAllImageFromCmsContent($block->getContent());
            }

            return [
                'success' => true,
                'type' => 'updated',
                'success_message' => __('Update block identifier %1', $block->getIdentifier())
            ];

        } catch (\Exception $e) {
            $this->logger->critical($e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return ['success' => false, 'error_message' => $e->getMessage()];
        }
    }

    /**
     * Pull all cms block from remote host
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
     * Pull all cms block from remote host, with the local hashes of the run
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

        $allRemoteBlocks = $this->apiHelper->getAllCms(ApiHelper::CMS_TYPE_BLOCK);
        if (!$allRemoteBlocks) {
            // The remote host did not answer or answered with an error: its blocks are unknown, not missing
            $result['error_message'] = $this->apiHelper->isAllCmsFailed(ApiHelper::CMS_TYPE_BLOCK)
                ? __(
                    'Cannot get the blocks from remote host %1 (no answer or an error, see var/log/cms-sync.log)',
                    $this->configHelper->getSiteName()
                )
                : __('No block exists on remote host %1', $this->configHelper->getSiteName());
            return $result;
        }
        $remoteBlocksByIdentifier = [];
        foreach ($allRemoteBlocks as $remoteBlock) {
            $remoteBlocksByIdentifier[(string)($remoteBlock[BlockInterface::IDENTIFIER] ?? '')][] = $remoteBlock;
        }
        $this->localHashes = $this->getLocalHashes(array_keys($remoteBlocksByIdentifier));
        $allStoreViewsPulled = [];
        // My blocks of "All Store Views", by identifier: read once, not once per remote block
        $allStoreViewsIdentifiers = $this->getAllStoreViewsIdentifiers();
        foreach ($allRemoteBlocks as $remoteBlock) {
            //Get Stores Ids list on my site that have the same values code with remote codes list
            $myStoreIds = $this->dataHelper->getMyMappedStoreIdsListByRemoteStoreCodes(
                (array)($remoteBlock[SutunamBlockInterface::STORE_CODE] ?? [])
            );

            //Skip this remote block if there's not stores compatibled
            if (!$myStoreIds) {
                continue;
            }

            //Get Blocks by identifier and my store list
            $myBlocks = $this->blockCollectionFactory->create()
                ->addFieldToFilter(BlockInterface::IDENTIFIER, ['eq' => $remoteBlock[BlockInterface::IDENTIFIER]])
                ->addFieldToFilter(SutunamBlockInterface::STORE_ID, ['in' => $myStoreIds]);
            $isAllStoreViewsFallback = false;
            $identifier = (string)$remoteBlock[BlockInterface::IDENTIFIER];
            if (!$myBlocks->getSize()
                && !in_array(Store::DEFAULT_STORE_ID, $myStoreIds, true)
                && isset($allStoreViewsIdentifiers[$identifier])
            ) {
                // Else my block of "All Store Views", shown in these store views too: a new block would duplicate
                // it. It gets the content of the remote block only: taking the store views of the remote block
                // would remove it from my store views that the remote host does not have.
                // Only the first remote item of this identifier: the next ones would replace its content
                if (isset($allStoreViewsPulled[$identifier])) {
                    continue;
                }
                $allStoreViewsPulled[$identifier] = true;
                $myBlocks = $this->blockCollectionFactory->create()
                    ->addFieldToFilter(BlockInterface::IDENTIFIER, ['eq' => $identifier])
                    ->addStoreFilter(Store::DEFAULT_STORE_ID, false);
                $isAllStoreViewsFallback = true;
            }
            // Without such an item, a new item is created for these store views below

            $hasPulled = false;

            // This variable is to check what store ids were used on my site,
            // so we can create the new cms with the stores weren't used when overwrite is disabled.
            $usagedStores = [];

            // if there's no cms mapped -> create the new cms
            if ($myBlocks->getSize() > 0) {
                foreach ($myBlocks as $myBlock) {
                    // phpcs:ignore Magento2.Performance.ForeachArrayMerge.ForeachArrayMerge
                    $usagedStores = array_merge($myBlock->getStores(), $usagedStores);
                    $this->pullMyItem($myBlock->getId(), $remoteBlock, $result, $isAllStoreViewsFallback);
                    $hasPulled = true;
                }
            }

            // A remote block of "All Store Views" and no such block of mine: as the Sync button, my blocks of
            // store views get its content. A new block of "All Store Views" would duplicate them: a new block is
            // only for my store views without a block of this identifier.
            if (!$myBlocks->getSize() && in_array(Store::DEFAULT_STORE_ID, $myStoreIds, true)) {
                $myStoreViewBlocks = $this->blockCollectionFactory->create()
                    ->addFieldToFilter(BlockInterface::IDENTIFIER, ['eq' => $remoteBlock[BlockInterface::IDENTIFIER]]);
                if ($myStoreViewBlocks->getSize()) {
                    $remoteItemsOfIdentifier =
                        $remoteBlocksByIdentifier[(string)$remoteBlock[BlockInterface::IDENTIFIER]] ?? [];
                    $hasPulled = true;
                    $this->pullStoreViewItems($myStoreViewBlocks, $remoteBlock, $remoteItemsOfIdentifier, $result);
                    // My store views of the remote host without a block of this identifier get a new one,
                    // except the store views of another remote block: they get theirs
                    $myStoreIds = array_values(array_diff(
                        $this->dataHelper->getMyStoreIdsOnRemoteHost(),
                        $this->dataHelper->getMyStoreIdsOfRemoteStoreViewItems(
                            $remoteItemsOfIdentifier,
                            SutunamBlockInterface::STORE_CODE
                        )
                    ));
                    $usagedStores = $this->getUsedStoreIds(
                        (string)$remoteBlock[BlockInterface::IDENTIFIER],
                        $myStoreIds
                    );
                }
            }

            // The pulls above can change the store views of my blocks: create only for the ones still unused
            if ($myBlocks->getSize() > 0 && $this->configHelper->isOverwrite()) {
                $usagedStores = $this->getUsedStoreIds((string)$remoteBlock[BlockInterface::IDENTIFIER], $myStoreIds);
            }

            if ($hasPulled) {
                // A pull can change the store views of my blocks of this identifier
                if ($this->hasAllStoreViewsBlock($identifier)) {
                    $allStoreViewsIdentifiers[$identifier] = true;
                } else {
                    unset($allStoreViewsIdentifiers[$identifier]);
                }
            }
            // My block of "All Store Views" (not overwritten, or its pull failed) already has these store views
            if (!array_diff($myStoreIds, $usagedStores) || isset($allStoreViewsIdentifiers[$identifier])) {
                continue;
            }

            // The new entity only: the variable may still hold a local item of the loop above
            $myBlock = null;
            $saved = false;
            try {
                $myBlock = $this->blockFactory->create();

                unset($remoteBlock[SutunamBlockInterface::ID]);
                $myBlockStoreIds = array_diff($myStoreIds, $usagedStores);

                $myBlock->setData($remoteBlock);
                $myBlock->setStoreId(array_map('intval', $myBlockStoreIds));
                $myBlock->setContent($this->dataHelper->replaceDomainInContentByAction(
                    $myBlock->getContent(),
                    ApiHelper::REQUEST_SYNC_TYPE_PULL
                ));

                // @phpstan-ignore-next-line
                $myBlock->save();
                $saved = true;
                // Created: the work after the save (media...) can still fail, the item exists
                $result['total_create_success']++;
                if (in_array(Store::DEFAULT_STORE_ID, array_map('intval', $myBlockStoreIds), true)) {
                    $allStoreViewsIdentifiers[$identifier] = true;
                }

                if ($this->configHelper->isSyncMedia()) {
                    $this->dataHelper->saveAllImageFromCmsContent(
                        $myBlock->getContent()
                    );
                }

                $result['success_message'] .= __(
                    'Pull Block — ID: %1, Status: %2',
                    $myBlock->getId(),
                    __('Create successfully')
                ) . '<br>';
                $this->resultLogger->logResult(
                    self::SYNC_TYPE,
                    ApiHelper::REQUEST_SYNC_TYPE_PULL,
                    (int)$myBlock->getId(),
                    ['success' => true, 'type' => 'created']
                );
            } catch (\Throwable $e) {
                $result['error_message'] .= __(
                    'Pull Block — Create failed: %1',
                    $e->getMessage()
                ) . '<br>';
                $this->logger->critical($e->getMessage(), ['trace' => $e->getTraceAsString()]);
                // A save rolled back keeps its ID: only a committed save is a created block
                if ($saved) {
                    // Saved, but the work after the save failed (media...)
                    $this->resultLogger->logResult(
                        self::SYNC_TYPE,
                        ApiHelper::REQUEST_SYNC_TYPE_PULL,
                        (int)$myBlock->getId(),
                        ['success' => true, 'type' => 'created', 'error_message' => $e->getMessage()]
                    );
                    continue;
                }
                $result['total_failed']++;
                $this->resultLogger->logNotCreated(
                    self::SYNC_TYPE,
                    (string)($remoteBlock[BlockInterface::IDENTIFIER] ?? ''),
                    $remoteBlock[SutunamBlockInterface::STORE_CODE] ?? [],
                    $e->getMessage()
                );
            }
        }

        return $result;
    }

    /**
     * Push cms block to remote host by my id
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

        $entity = $this->getBlock($id);
        if (!$entity) {
            $result['error_message'] = __("Fail to load CMS block content");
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
            $result['error_message'] = __('No remote store found for block ID %1', $id);
            return $result;
        }

        $data = $this->prepareBlockData($entity, $remoteStoreIds);
        $encodedData = $this->contentCodec->encodeForRemote($data, $remoteCmsSyncConfigs);
        if ($encodedData === null) {
            $result['error_message'] = $this->contentCodec->hasRejectedValueOutsideEncodedFields($data)
                ? __('The block has a script tag outside its content: it cannot be pushed')
                : __(
                    'The block content has a script tag: '
                    . 'the remote host %1 needs CMS Data Sync 1.2.0 or newer to receive it',
                    $this->configHelper->getSiteName()
                );
            return $result;
        }
        $data = $encodedData;

        // Only the remote blocks of this block's store views, else the remote block of "All Store Views"
        $remoteBlocks = $this->apiHelper->getDataByIdentifierForStores(
            $entity->getIdentifier(),
            ApiHelper::CMS_TYPE_BLOCK,
            array_values($remoteStoreIds)
        );
        if ($remoteBlocks['failed']) {
            $result['error_message'] = __(
                'Fail to retrieve the remote blocks of identifier %1 from remote host %2',
                $entity->getIdentifier(),
                $this->configHelper->getSiteName()
            );
            return $result;
        }
        // The remote block of "All Store Views" only gets the content: it keeps its store views
        $keepRemoteStores = $remoteBlocks['all_store_views'];
        $storeIdsToCover = $remoteBlocks['store_ids'];
        $remoteBlocks = $remoteBlocks['items'];
        if (!$remoteBlocks) {
            return $this->createRemoteBlock($data, $id, $result);
        }

        $remoteUsedStoreCodes = array_reduce($remoteBlocks, function ($carry, $block) {
            return array_merge($block[SutunamBlockInterface::STORE_CODE], $carry);
        }, []);

        $myStoreIdsByRemoteStoreCodes = $this->dataHelper->getMyMappedStoreIdsListByRemoteStoreCodes(
            $remoteUsedStoreCodes
        );
        // Another block of the same identifier in the store views of these remote blocks would be overwritten.
        // A remote block of "All Store Views" (the remote host has no block of my store views) is matched by its
        // identifier: it gets my content and keeps its store views, also when other blocks of mine share it.
        $checkNumOfOtherBlockWithIdentifier = 0;
        if ($myStoreIdsByRemoteStoreCodes && !$keepRemoteStores) {
            $checkNumOfOtherBlockWithIdentifier = $this->blockCollectionFactory->create()
                ->addFieldToFilter(BlockInterface::IDENTIFIER, ['eq' => $entity->getIdentifier()])
                ->addFieldToFilter(BlockInterface::BLOCK_ID, ['neq' => $id])
                ->addFieldToFilter(SutunamBlockInterface::STORE_ID, ['in' => $myStoreIdsByRemoteStoreCodes])
                ->getSize();
        }

        if ($checkNumOfOtherBlockWithIdentifier > 0) {
            $result['error_message'] = __(
                'Fail to update remote block ID %1 — Reason: %2',
                $id,
                'There\'s other CMS block affects with the same remote CMS block except block ID: ' . $id
            );
            return $result;
        }

        $remoteUsedStoreIds = [];
        $countRemoteBlocks = count($remoteBlocks);
        foreach ($remoteBlocks as $remoteBlock) {
            $remoteBlockId = $remoteBlock[SutunamBlockInterface::ID];
            $remoteBlockStoreIds = $remoteBlock[SutunamBlockInterface::STORE_ID];
            // phpcs:ignore Magento2.Performance.ForeachArrayMerge.ForeachArrayMerge
            $remoteUsedStoreIds = array_merge($remoteBlockStoreIds, $remoteUsedStoreIds);

            if (!$isRemoteHostOverWritable) {
                // Same notice for every remote item: shown once
                $result['notice_message'] = __(
                    'Overwrite disabled on the remote host %1',
                    $this->configHelper->getSiteName()
                );
                continue;
            }

            $storeIdsParams = $remoteBlockStoreIds;
            if ($countRemoteBlocks == 1 && !$keepRemoteStores) {
                // The remote block gets the store views of my block: none of them is left to create
                $storeIdsParams = $remoteStoreIds;
                $remoteUsedStoreIds = $storeIdsToCover;
            }
            // Its store views that my host does not have are kept, as for the pages
            // phpcs:ignore Magento2.Performance.ForeachArrayMerge.ForeachArrayMerge
            $data['block'][SutunamBlockInterface::STORE_ID] = array_merge(
                $this->dataHelper->getUnmappedRemoteStoreIdsByRemoteStoreCodes(
                    $remoteBlock[SutunamBlockInterface::STORE_CODE]
                ),
                $storeIdsParams
            );

            $data['block'][SutunamBlockInterface::ID] = $remoteBlockId;

            $response = $this->apiConnection->request(
                ApiConnection::METHOD_PUT,
                self::SUTUNAM_CMS_BLOCK_API_ENDPOINT . $remoteBlockId,
                [],
                $data
            );

            if ($response['success']) {
                $result['success'] = true;
                $result['success_message'] .= ($result['success_message'] !== '' ? "\n" : '') . __(
                    'Update remote block ID %1 successfully',
                    $remoteBlockId,
                    $id
                );
            } else {
                $result['error_message'] .= ($result['error_message'] !== '' ? "\n" : '') . __(
                    'Fail to update remote block ID %1 — Reason: %2',
                    $remoteBlockId,
                    $response['message'] ?? ''
                );
            }
        }

        // The remote block of "All Store Views" is already shown in every store view
        if (!$keepRemoteStores && $diff = array_values(array_diff($storeIdsToCover, $remoteUsedStoreIds))) {
            $data['block'][SutunamBlockInterface::STORE_ID] = $diff;
            unset($data['block'][SutunamBlockInterface::ID]);
            return $this->createRemoteBlock($data, $id, $result);
        }

        $result['type'] = 'updated';
        return $result;
    }

    /**
     * Prepare the data of the block to push to the remote host
     *
     * @param \Magento\Cms\Model\Block $entity
     * @param array $remoteStoreIds
     * @return array[]
     */
    private function prepareBlockData(\Magento\Cms\Model\Block $entity, array $remoteStoreIds)
    {
        return [
            'block' => [
                BlockInterface::IDENTIFIER => $entity->getIdentifier(),
                BlockInterface::TITLE => $entity->getTitle(),
                BlockInterface::CONTENT => $this->dataHelper->replaceDomainInContentByAction(
                    $entity->getContent(),
                    ApiHelper::REQUEST_SYNC_TYPE_PUSH
                ),
                SutunamBlockInterface::ACTIVE => $entity->isActive(),
                SutunamBlockInterface::MEDIA => $this->dataHelper->getAllImageFromCmsContent($entity->getContent()),
                SutunamBlockInterface::STORE_ID => $remoteStoreIds,
            ]
        ];
    }

    /**
     * Create Remote Block
     *
     * The messages of the remote blocks updated before are kept: the result reports both.
     *
     * @param array $data
     * @param string $id
     * @param array $result
     * @return array
     * @throws \Exception
     */
    private function createRemoteBlock(array $data, $id, array &$result)
    {
        $response = $this->apiConnection->request(
            ApiConnection::METHOD_POST,
            self::SUTUNAM_CMS_BLOCK_API_ENDPOINT,
            [],
            $data
        );

        if ($response['success']) {
            // A remote block was updated before: the item is reported as updated
            $result['type'] = $result['success'] ? 'updated' : 'created';
            $result['success'] = true;
            $result['success_message'] .= ($result['success_message'] !== '' ? "\n" : '') . __(
                'Create new remote block ID %1 successfully',
                $response['data'][SutunamBlockInterface::ID]
            );
        } else {
            $result['type'] = $result['success'] ? 'updated' : '';
            $result['error_message'] .= ($result['error_message'] !== '' ? "\n" : '') . __(
                'Fail to create remote block for my block ID %1 — Reason: %2',
                $id,
                $response['message'] ?? ''
            );
        }

        return $result;
    }

    /**
     * Push all cms block to remote host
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

        $allBlockIds = $this->blockCollectionFactory->create()->getAllIds();
        if (!$allBlockIds) {
            return array_merge($result, [
                'error_message' => __(
                    'No block exists on remote host %1',
                    $this->configHelper->getSiteName()
                )
            ]);
        }

        foreach ($allBlockIds as $blockId) {
            $response = $this->itemSyncer->sync($this, self::SYNC_TYPE, ApiHelper::REQUEST_SYNC_TYPE_PUSH, $blockId);

            if (!$response['success']) {
                $result[$this->resultLogger->getStatus($response) === SyncResultLogger::STATUS_SKIPPED
                    ? 'total_skipped' : 'total_failed']++;
                if (!empty($response['error_message'])) {
                    $result['error_message'] .= __(
                        'Push Block ID %1 – Status: %2.<br>',
                        $blockId,
                        $response['error_message']
                    );
                }
                if (!empty($response['notice_message'])) {
                    $result['notice_message'] .= __(
                        'Push Block ID %1 – Status: %2.<br>',
                        $blockId,
                        $response['notice_message']
                    );
                }
                continue;
            }

            $statusMessage = __('Update successfully');
            switch ($response['type']) {
                case 'created':
                    $result['total_create_success']++;
                    $statusMessage = __('Create successfully');
                    break;
                default:
                    $result['total_update_success']++;
            }

            $result['success_message'] .= __(
                'Push Block ID %1 – Status: %2.<br>',
                $blockId,
                $statusMessage
            );
        }

        return $result;
    }

    /**
     * Get the store views used by my blocks of an identifier that share some of the given store views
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
        $blocks = $this->blockCollectionFactory->create()
            ->addFieldToFilter(BlockInterface::IDENTIFIER, ['eq' => $identifier])
            ->addFieldToFilter(SutunamBlockInterface::STORE_ID, ['in' => $storeIds]);
        foreach ($blocks as $block) {
            // phpcs:ignore Magento2.Performance.ForeachArrayMerge.ForeachArrayMerge
            $usedStoreIds = array_merge($usedStoreIds, array_map('intval', (array)$block->getStores()));
        }

        return array_values(array_unique($usedStoreIds));
    }

    /**
     * Get the identifiers of my blocks of "All Store Views"
     *
     * @return array<string, bool>
     */
    private function getAllStoreViewsIdentifiers(): array
    {
        $collection = $this->blockCollectionFactory->create();
        $collection->addStoreFilter(Store::DEFAULT_STORE_ID, false);
        $collection->addFieldToSelect([BlockInterface::BLOCK_ID, BlockInterface::IDENTIFIER]);
        $identifiers = [];
        foreach ($collection as $item) {
            $identifiers[(string)$item->getData(BlockInterface::IDENTIFIER)] = true;
        }

        return $identifiers;
    }

    /**
     * Check whether I have a block of "All Store Views" with this identifier
     *
     * @param string $identifier
     * @return bool
     */
    private function hasAllStoreViewsBlock(string $identifier): bool
    {
        return $this->blockCollectionFactory->create()
            ->addFieldToFilter(BlockInterface::IDENTIFIER, ['eq' => $identifier])
            ->addStoreFilter(Store::DEFAULT_STORE_ID, false)
            ->getSize() > 0;
    }

    /**
     * Pull my blocks of store views from the remote block of "All Store Views" of their identifier
     *
     * @param \Magento\Cms\Model\ResourceModel\Block\Collection $myBlocks My blocks of the identifier
     * @param array $remoteBlock Remote block of "All Store Views"
     * @param array[] $remoteBlocks Remote blocks of the identifier
     * @param array $result
     * @return void
     */
    private function pullStoreViewItems($myBlocks, array $remoteBlock, array $remoteBlocks, array &$result): void
    {
        $myBlockStoreIds = [];
        foreach ($myBlocks as $myBlock) {
            $myBlockStoreIds[$myBlock->getId()] = (array)$myBlock->getStores();
        }
        $sorted = $this->dataHelper->sortItemsToPullFromAllStoreViewsItem(
            $myBlockStoreIds,
            $remoteBlocks,
            SutunamBlockInterface::STORE_CODE
        );

        foreach ($sorted['skip'] as $myBlockId) {
            $message = __('Skip - No store view of this block on the remote host');
            $result['notice_message'] .= __('Pull Block — ID: %1, Status: %2', $myBlockId, $message) . '<br>';
            $result['total_skipped']++;
        }
        foreach ($sorted['pull'] as $myBlockId) {
            $this->pullMyItem($myBlockId, $remoteBlock, $result, true);
        }
    }

    /**
     * Get the local content hashes of my blocks of the given identifiers, in one batch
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
                $chunkIds = $this->blockCollectionFactory->create()
                    ->addFieldToFilter(BlockInterface::IDENTIFIER, ['in' => $chunk])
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
     * Pull one of my blocks from a remote block during "Pull All", and add its result to the run result
     *
     * @param string|int $myItemId
     * @param array $remoteItem
     * @param array $result
     * @param bool $contentOnly Keep the store views of my block (remote block of "All Store Views")
     * @return void
     */
    private function pullMyItem($myItemId, array $remoteItem, array &$result, bool $contentOnly = false): void
    {
        if (!$this->configHelper->isOverwrite()) {
            $result['notice_message'] .= __(
                'Pull Block — ID: %1, Status: %2',
                $myItemId,
                __('Skip - Overwrite disabled')
            ) . '<br>';
            $result['total_skipped']++;
            return;
        }

        if ($this->changeDetector->isUnchanged($this->localHashes[(int)$myItemId] ?? null, [$remoteItem])) {
            $result['notice_message'] .= __(
                'Pull Block — ID: %1, Status: %2',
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
                'Pull Block — ID: %1, Status: %2',
                $myItemId,
                $response['error_message']
            ) . '<br>' : '');
            $result['notice_message'] .= ($response['notice_message'] ? __(
                'Pull Block — ID: %1, Status: %2',
                $myItemId,
                $response['notice_message']
            ) . '<br>' : '');
            return;
        }

        $result['success_message'] .= __(
            'Pull Block — ID: %1, Status: %2',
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
     * Get block by id
     *
     * @param string $id
     * @return false|\Magento\Cms\Model\Block
     */
    protected function getBlock($id)
    {
        try {
            return $this->blockRepository->getById($id);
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
