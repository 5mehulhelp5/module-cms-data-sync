<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2026 Sutunam https://www.sutunam.com/
 */

declare(strict_types=1);

namespace Sutunam\CmsDataSync\Model\History;

use Magento\Cms\Model\BlockFactory;
use Magento\Cms\Model\Page\Authorization as PageAuthorization;
use Magento\Cms\Model\PageFactory;
use Magento\Cms\Model\ResourceModel\Block as BlockResource;
use Magento\Cms\Model\ResourceModel\Page as PageResource;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Model\AbstractModel;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Widget\Model\ResourceModel\Widget\Instance as WidgetInstanceResource;
use Magento\Widget\Model\Widget\Instance as WidgetInstance;
use Magento\Widget\Model\Widget\InstanceFactory as WidgetInstanceFactory;
use Psr\Log\LoggerInterface;
use Sutunam\CmsDataSync\Helper\ApiHelper;
use Sutunam\CmsDataSync\Helper\Data as DataHelper;
use Sutunam\CmsDataSync\Model\ResourceModel\History as HistoryResource;

/**
 * Restore a CMS page, block or widget instance to a version of its sync history
 *
 * The current content is kept in the history first, in the same transaction as the restore:
 * when it cannot be kept, the item is not changed, so a restore can always be undone.
 */
class Restorer
{
    /**
     * @var HistoryRecorder
     */
    private $historyRecorder;

    /**
     * @var SnapshotReader
     */
    private $snapshotReader;

    /**
     * @var HistoryResource
     */
    private $historyResource;

    /**
     * @var BlockFactory
     */
    private $blockFactory;

    /**
     * @var BlockResource
     */
    private $blockResource;

    /**
     * @var PageFactory
     */
    private $pageFactory;

    /**
     * @var PageResource
     */
    private $pageResource;

    /**
     * @var PageAuthorization
     */
    private $pageAuthorization;

    /**
     * @var WidgetInstanceFactory
     */
    private $widgetInstanceFactory;

    /**
     * @var WidgetInstanceResource
     */
    private $widgetInstanceResource;

    /**
     * @var StoreManagerInterface
     */
    private $storeManager;

    /**
     * @var DataHelper
     */
    private $dataHelper;

    /**
     * @var Json
     */
    private $json;

    /**
     * @var LoggerInterface
     */
    private $logger;

    /**
     * Constructor
     *
     * @param HistoryRecorder $historyRecorder
     * @param SnapshotReader $snapshotReader
     * @param HistoryResource $historyResource
     * @param BlockFactory $blockFactory
     * @param BlockResource $blockResource
     * @param PageFactory $pageFactory
     * @param PageResource $pageResource
     * @param PageAuthorization $pageAuthorization
     * @param WidgetInstanceFactory $widgetInstanceFactory
     * @param WidgetInstanceResource $widgetInstanceResource
     * @param StoreManagerInterface $storeManager
     * @param DataHelper $dataHelper
     * @param Json $json
     * @param LoggerInterface $logger
     */
    public function __construct(
        HistoryRecorder $historyRecorder,
        SnapshotReader $snapshotReader,
        HistoryResource $historyResource,
        BlockFactory $blockFactory,
        BlockResource $blockResource,
        PageFactory $pageFactory,
        PageResource $pageResource,
        PageAuthorization $pageAuthorization,
        WidgetInstanceFactory $widgetInstanceFactory,
        WidgetInstanceResource $widgetInstanceResource,
        StoreManagerInterface $storeManager,
        DataHelper $dataHelper,
        Json $json,
        LoggerInterface $logger
    ) {
        $this->historyRecorder = $historyRecorder;
        $this->snapshotReader = $snapshotReader;
        $this->historyResource = $historyResource;
        $this->blockFactory = $blockFactory;
        $this->blockResource = $blockResource;
        $this->pageFactory = $pageFactory;
        $this->pageResource = $pageResource;
        $this->pageAuthorization = $pageAuthorization;
        $this->widgetInstanceFactory = $widgetInstanceFactory;
        $this->widgetInstanceResource = $widgetInstanceResource;
        $this->storeManager = $storeManager;
        $this->dataHelper = $dataHelper;
        $this->json = $json;
        $this->logger = $logger;
    }

    /**
     * Restore the CMS item of a history version
     *
     * @param array<string,mixed> $entry History row (see HistoryResource::getEntry())
     * @param string $requestedBy Admin user name
     * @return array{entity_type: string, entity_id: int, identifier: string, restored: bool}
     *     restored is false when the version is already the current content
     * @throws LocalizedException When the version cannot be restored: nothing is changed
     */
    public function restore(array $entry, string $requestedBy): array
    {
        $type = (string)($entry[HistoryResource::ENTITY_TYPE] ?? '');
        $id = (int)($entry[HistoryResource::ENTITY_ID] ?? 0);
        $result = [
            'entity_type' => $type,
            'entity_id' => $id,
            'identifier' => (string)($entry[HistoryResource::IDENTIFIER] ?? ''),
            'restored' => false,
        ];
        if (!$this->snapshotReader->isSupported($type)) {
            throw new LocalizedException(__('This version of the sync history cannot be restored.'));
        }
        $snapshot = $this->decodeSnapshot((string)($entry[HistoryResource::SNAPSHOT] ?? ''));

        if (!$this->historyRecorder->isEnabled()) {
            throw new LocalizedException(__(
                'The sync history is disabled: the current content cannot be kept, so the version is not restored.'
            ));
        }
        $before = $this->readCurrent($type, $id);
        if ($before === $snapshot) {
            return $result;
        }

        $model = match ($type) {
            ApiHelper::CMS_TYPE_BLOCK => $this->prepareBlock($id, $snapshot),
            ApiHelper::CMS_TYPE_PAGE => $this->preparePage($id, $snapshot),
            default => $this->prepareWidget($id, $snapshot),
        };
        $this->save($type, $id, $model, $before, $requestedBy);
        $result['restored'] = true;

        return $result;
    }

    /**
     * Read the current content of the item, to keep it in the history before the restore
     *
     * @param string $type
     * @param int $id
     * @return array<string, mixed>
     * @throws LocalizedException When the item does not exist or cannot be read
     */
    private function readCurrent(string $type, int $id): array
    {
        try {
            $current = $this->snapshotReader->read($type, $id);
        } catch (\Exception $e) {
            $this->logger->error(
                sprintf('Sync history: cannot read %s ID %d before a restore: %s', $type, $id, $e->getMessage()),
                ['exception' => get_class($e), 'trace' => $e->getTraceAsString()]
            );
            throw new LocalizedException(__(
                'The current content cannot be kept in the sync history, so the version is not restored.'
            ));
        }
        if ($current === null) {
            throw $this->getNotFoundException($type, $id);
        }

        return $current;
    }

    /**
     * Decode the data of a version
     *
     * @param string $snapshot
     * @return array<string, mixed> fields, store_ids, page_groups (see SnapshotReader::read())
     * @throws LocalizedException
     */
    private function decodeSnapshot(string $snapshot): array
    {
        try {
            $data = $this->json->unserialize($snapshot);
        } catch (\InvalidArgumentException $e) {
            $this->logger->error('Sync history: a version cannot be decoded: ' . $e->getMessage());
            throw new LocalizedException(__('This version of the sync history cannot be read.'), $e);
        }
        if (!is_array($data) || !isset($data[SnapshotReader::FIELDS]) || !is_array($data[SnapshotReader::FIELDS])) {
            throw new LocalizedException(__('This version of the sync history cannot be read.'));
        }

        return $data;
    }

    /**
     * Load a CMS block and set the data of the version
     *
     * @param int $id
     * @param array<string,mixed> $snapshot
     * @return AbstractModel
     * @throws LocalizedException
     */
    private function prepareBlock(int $id, array $snapshot): AbstractModel
    {
        $block = $this->blockFactory->create();
        $this->blockResource->load($block, $id);
        if (!$block->getId()) {
            throw $this->getNotFoundException(ApiHelper::CMS_TYPE_BLOCK, $id);
        }

        $storeIds = $this->filterStoreIds((array)($snapshot[SnapshotReader::STORE_IDS] ?? []));
        $block->addData($snapshot[SnapshotReader::FIELDS]);
        // The store views are saved from "stores" when it is set (by the load): both get the version store views
        $block->setData('store_id', $storeIds);
        $block->setData('stores', $storeIds);

        return $block;
    }

    /**
     * Load a CMS page and set the data of the version
     *
     * The admin user needs the "Edit Page Design" right when the version changes the design of the page.
     *
     * @param int $id
     * @param array<string,mixed> $snapshot
     * @return AbstractModel
     * @throws LocalizedException
     */
    private function preparePage(int $id, array $snapshot): AbstractModel
    {
        $page = $this->pageFactory->create();
        $this->pageResource->load($page, $id);
        if (!$page->getId()) {
            throw $this->getNotFoundException(ApiHelper::CMS_TYPE_PAGE, $id);
        }

        $storeIds = $this->filterStoreIds((array)($snapshot[SnapshotReader::STORE_IDS] ?? []));
        $page->addData($snapshot[SnapshotReader::FIELDS]);
        $page->setData('store_id', $storeIds);
        $page->setData('stores', $storeIds);
        $this->pageAuthorization->authorizeFor($page);

        return $page;
    }

    /**
     * Load a widget instance and set the data of the version, with its page groups
     *
     * @param int $id
     * @param array<string,mixed> $snapshot
     * @return AbstractModel
     * @throws LocalizedException
     */
    private function prepareWidget(int $id, array $snapshot): AbstractModel
    {
        /** @var WidgetInstance $instance */
        $instance = $this->widgetInstanceFactory->create();
        $this->widgetInstanceResource->load($instance, $id);
        if (!$instance->getId()) {
            throw $this->getNotFoundException(ApiHelper::CMS_TYPE_WIDGET, $id);
        }

        $fields = $snapshot[SnapshotReader::FIELDS];
        $fields['store_ids'] = implode(',', $this->filterStoreIds(
            explode(',', (string)($fields['store_ids'] ?? ''))
        ));
        $instance->addData($fields);
        $instance->setData(
            'page_groups',
            $this->dataHelper->formatPageGroupsToSave($snapshot[SnapshotReader::PAGE_GROUPS] ?? [])
        );

        return $instance;
    }

    /**
     * Keep the store views of a version that still exist
     *
     * @param array<int|string,mixed> $storeIds
     * @return int[]
     * @throws LocalizedException When none of them exists any more
     */
    private function filterStoreIds(array $storeIds): array
    {
        $existing = array_map('intval', array_keys($this->storeManager->getStores(true)));
        $kept = [];
        foreach ($storeIds as $storeId) {
            if (is_numeric($storeId) && in_array((int)$storeId, $existing, true)) {
                $kept[] = (int)$storeId;
            }
        }
        if (!$kept) {
            throw new LocalizedException(__('The store views of this version no longer exist.'));
        }

        return array_values(array_unique($kept));
    }

    /**
     * Keep the current content in the history and save the restored item, both or none
     *
     * The model is saved by its own save(), as by a pull: same events and plugins (widget identifier...).
     *
     * @param string $type
     * @param int $id
     * @param AbstractModel $model
     * @param array<string,mixed> $before Current content
     * @param string $requestedBy
     * @return void
     * @throws LocalizedException
     */
    private function save(string $type, int $id, AbstractModel $model, array $before, string $requestedBy): void
    {
        $connection = $this->historyResource->getConnection();
        $connection->beginTransaction();
        try {
            $this->historyRecorder->keep($type, $id, $before, HistoryRecorder::ACTION_RESTORE, $requestedBy);
            // The model's own save(), not a repository: same events and plugins as a pull (see above), and widget
            // instances have no service contract
            // @phpstan-ignore bitExpertMagento.abstractModelUseServiceContract
            $model->save();
            $connection->commit();
        } catch (\Throwable $e) {
            // Any error (a TypeError of a plugin too) must not leave the transaction open
            $connection->rollBack();
            $this->logger->error(
                sprintf('Sync history: cannot restore %s ID %d: %s', $type, $id, $e->getMessage()),
                ['exception' => get_class($e), 'trace' => $e->getTraceAsString()]
            );
            if ($e instanceof LocalizedException) {
                throw $e;
            }
            throw new LocalizedException(
                __('The version cannot be restored. Please see the log.'),
                $e instanceof \Exception ? $e : null
            );
        }
    }

    /**
     * Get the error of a CMS item that no longer exists
     *
     * @param string $type
     * @param int $id
     * @return LocalizedException
     */
    private function getNotFoundException(string $type, int $id): LocalizedException
    {
        return match ($type) {
            ApiHelper::CMS_TYPE_BLOCK => new LocalizedException(__('The CMS block with ID %1 no longer exists.', $id)),
            ApiHelper::CMS_TYPE_PAGE => new LocalizedException(__('The CMS page with ID %1 no longer exists.', $id)),
            default => new LocalizedException(__('The widget instance with ID %1 no longer exists.', $id)),
        };
    }
}
