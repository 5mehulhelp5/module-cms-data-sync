<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2026 Sutunam https://www.sutunam.com/
 */

declare(strict_types=1);

namespace Sutunam\CmsDataSync\ViewModel;

use Magento\Cms\Api\BlockRepositoryInterface as CmsBlockRepositoryInterface;
use Magento\Cms\Block\Widget\Block as CmsBlockWidget;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Framework\UrlInterface;
use Magento\Framework\View\Element\Block\ArgumentInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;
use Sutunam\CmsDataSync\Helper\ApiHelper;
use Sutunam\CmsDataSync\Model\History\HistoryRecorder;
use Sutunam\CmsDataSync\Model\History\SnapshotReader;
use Sutunam\CmsDataSync\Model\ResourceModel\History as HistoryResource;

/**
 * Sync history of the CMS item of an edit screen: its versions and the restore form
 */
class SyncHistory implements ArgumentInterface
{
    public const ADMIN_RESOURCE = 'Sutunam_CmsDataSync::cms_data_sync';

    /**
     * ACL resource to save each CMS type
     */
    private const SAVE_RESOURCES = [
        ApiHelper::CMS_TYPE_BLOCK => 'Magento_Cms::block',
        ApiHelper::CMS_TYPE_PAGE => 'Magento_Cms::save',
        ApiHelper::CMS_TYPE_WIDGET => 'Magento_Widget::widget_instance',
    ];

    /**
     * Versions counted by item ID, by type
     *
     * @var array<string, int>
     */
    private $counts = [];

    /**
     * Labels of the CMS blocks of the CMS Static Block widget versions, by block ID or identifier
     *
     * @var array<string, string>
     */
    private $cmsBlockLabels = [];

    /**
     * @var HistoryResource
     */
    private $historyResource;

    /**
     * @var RequestInterface
     */
    private $request;

    /**
     * @var AuthorizationInterface
     */
    private $authorization;

    /**
     * @var UrlInterface
     */
    private $urlBuilder;

    /**
     * @var TimezoneInterface
     */
    private $timezone;

    /**
     * @var StoreManagerInterface
     */
    private $storeManager;

    /**
     * @var Json
     */
    private $json;

    /**
     * @var HistoryRecorder
     */
    private $historyRecorder;

    /**
     * @var LoggerInterface
     */
    private $logger;

    /**
     * @var CmsBlockRepositoryInterface
     */
    private $cmsBlockRepository;

    /**
     * Constructor
     *
     * @param HistoryResource $historyResource
     * @param RequestInterface $request
     * @param AuthorizationInterface $authorization
     * @param UrlInterface $urlBuilder
     * @param TimezoneInterface $timezone
     * @param StoreManagerInterface $storeManager
     * @param Json $json
     * @param HistoryRecorder $historyRecorder
     * @param LoggerInterface $logger
     * @param CmsBlockRepositoryInterface $cmsBlockRepository
     */
    public function __construct(
        HistoryResource $historyResource,
        RequestInterface $request,
        AuthorizationInterface $authorization,
        UrlInterface $urlBuilder,
        TimezoneInterface $timezone,
        StoreManagerInterface $storeManager,
        Json $json,
        HistoryRecorder $historyRecorder,
        LoggerInterface $logger,
        CmsBlockRepositoryInterface $cmsBlockRepository
    ) {
        $this->historyResource = $historyResource;
        $this->request = $request;
        $this->authorization = $authorization;
        $this->urlBuilder = $urlBuilder;
        $this->timezone = $timezone;
        $this->storeManager = $storeManager;
        $this->json = $json;
        $this->historyRecorder = $historyRecorder;
        $this->logger = $logger;
        $this->cmsBlockRepository = $cmsBlockRepository;
    }

    /**
     * Check whether the admin user can restore a version of the given CMS type
     *
     * @param string $type Block, Page or Widget
     * @return bool
     */
    public function isAllowed(string $type): bool
    {
        return isset(self::SAVE_RESOURCES[$type])
            && $this->authorization->isAllowed(self::ADMIN_RESOURCE)
            && $this->authorization->isAllowed(self::SAVE_RESOURCES[$type]);
    }

    /**
     * Get the ID of the CMS item of the edit screen, 0 for a new item
     *
     * @param string $idParam Request parameter of the item ID
     * @return int
     */
    public function getEntityId(string $idParam): int
    {
        return max(0, (int)$this->request->getParam($idParam));
    }

    /**
     * Get the number of versions of the CMS item of the edit screen
     *
     * @param string $type
     * @param string $idParam
     * @return int
     */
    public function getCount(string $type, string $idParam): int
    {
        $id = $this->getEntityId($idParam);
        if ($id === 0) {
            return 0;
        }
        $key = $type . '/' . $id;
        if (!isset($this->counts[$key])) {
            $this->counts[$key] = $this->historyResource->countEntries($type, $id);
        }

        return $this->counts[$key];
    }

    /**
     * Check whether the edit screen shows the sync history
     *
     * Hidden when the history is disabled: a restore needs to keep the current content first.
     *
     * @param string $type
     * @param string $idParam
     * @return bool
     */
    public function isAvailable(string $type, string $idParam): bool
    {
        return $this->isAllowed($type)
            && $this->historyRecorder->isEnabled()
            && $this->getCount($type, $idParam) > 0;
    }

    /**
     * Get the versions of a CMS item, newest first, ready to display
     *
     * @param string $type
     * @param int $id
     * @return array<int, array{history_id: int, date: string, label: string, requested_by: string,
     *     title: string, store_views: string, cms_block: string, preview: string}>
     */
    public function getEntries(string $type, int $id): array
    {
        if ($id <= 0) {
            return [];
        }

        $entries = [];
        foreach ($this->historyResource->getEntries($type, $id) as $entry) {
            $snapshot = $this->decode((string)($entry[HistoryResource::SNAPSHOT] ?? ''));
            $fields = $snapshot[SnapshotReader::FIELDS] ?? [];
            $entries[] = [
                'history_id' => (int)$entry[HistoryResource::HISTORY_ID],
                'date' => $this->formatDate((string)($entry[HistoryResource::CREATED_AT] ?? '')),
                'label' => $this->getActionLabel(
                    (string)($entry[HistoryResource::ACTION] ?? ''),
                    (string)($entry[HistoryResource::SOURCE] ?? '')
                ),
                'requested_by' => (string)($entry[HistoryResource::REQUESTED_BY] ?? ''),
                'title' => $this->getTitle($type, $fields),
                'store_views' => $this->getStoreViewNames($type, $snapshot),
                'cms_block' => $this->getCmsBlockLabel($type, $fields),
                'preview' => $this->getPreview($type, $snapshot),
            ];
        }

        return $entries;
    }

    /**
     * Get the data of a "Sync History" button
     *
     * @param int $count Number of versions
     * @return array<string, mixed>
     */
    public function getButtonData(int $count): array
    {
        return [
            'label' => __('Sync History (%1)', $count),
            'class' => 'action-secondary',
            // No click handler: the modal script opens on the click of data-role="cms-sync-history-open"
            'on_click' => '',
            'data_attribute' => ['role' => 'cms-sync-history-open'],
            'sort_order' => 5,
        ];
    }

    /**
     * Get the URL of the restore action
     *
     * @return string
     */
    public function getRestoreUrl(): string
    {
        return $this->urlBuilder->getUrl('cms_data_sync/history/restore');
    }

    /**
     * Get the URL of the version list of the CMS item of the edit screen, loaded when the modal opens
     *
     * @param string $type
     * @param string $idParam
     * @return string
     */
    public function getListUrl(string $type, string $idParam): string
    {
        return $this->urlBuilder->getUrl(
            'cms_data_sync/history/index',
            ['type' => $type, 'id' => $this->getEntityId($idParam)]
        );
    }

    /**
     * Get the configuration of the history modal script
     *
     * @param string $type
     * @param string $idParam
     * @return string JSON
     */
    public function getModalConfig(string $type, string $idParam): string
    {
        return (string)$this->json->serialize([
            'Sutunam_CmsDataSync/js/sync-history' => [
                'title' => (string)__('Sync History'),
                'listUrl' => $this->getListUrl($type, $idParam),
                'errorMessage' => (string)__('The versions cannot be loaded. Please try again.'),
                'confirmMessage' => (string)__(
                    'Restore this version? The current content is replaced, and kept in the sync history.'
                ),
            ],
        ]);
    }

    /**
     * Get the label of a version
     *
     * @param string $action
     * @param string $source
     * @return string
     */
    private function getActionLabel(string $action, string $source): string
    {
        return (string)match ($action) {
            HistoryRecorder::ACTION_PULL => $source !== ''
                ? __('Before the pull from %1', $source)
                : __('Before a pull'),
            HistoryRecorder::ACTION_PUSH => $source !== ''
                ? __('Before a push received from %1', $source)
                : __('Before a push received from the remote host'),
            HistoryRecorder::ACTION_RESTORE => __('Before a restore'),
            default => $action,
        };
    }

    /**
     * Get the title of a version: the title of a widget instance is told apart from the title of its CMS block
     *
     * @param string $type
     * @param array<string,mixed> $fields
     * @return string
     */
    private function getTitle(string $type, array $fields): string
    {
        $title = (string)($fields['title'] ?? '');
        if ($type !== ApiHelper::CMS_TYPE_WIDGET || $title === '') {
            return $title;
        }

        return (string)__('Widget: %1', $title);
    }

    /**
     * Get the CMS block shown by a CMS Static Block widget version: title, identifier and ID
     *
     * The widget only stores the block ID (or identifier): the block is read as it is now, so a deleted block
     * is shown by its stored value.
     *
     * @param string $type
     * @param array<string,mixed> $fields
     * @return string Empty for another type or widget, or a version without a block
     */
    private function getCmsBlockLabel(string $type, array $fields): string
    {
        if ($type !== ApiHelper::CMS_TYPE_WIDGET
            || ltrim((string)($fields['instance_type'] ?? ''), '\\') !== CmsBlockWidget::class
        ) {
            return '';
        }
        $blockId = $this->decode((string)($fields['widget_parameters'] ?? ''))['block_id'] ?? null;
        if (!is_scalar($blockId) || (string)$blockId === '') {
            return '';
        }
        $blockId = (string)$blockId;
        if (isset($this->cmsBlockLabels[$blockId])) {
            return $this->cmsBlockLabels[$blockId];
        }

        try {
            $cmsBlock = $this->cmsBlockRepository->getById($blockId);
            $label = (string)__(
                '%1 (identifier: %2, ID: %3)',
                (string)$cmsBlock->getTitle(),
                (string)$cmsBlock->getIdentifier(),
                (string)$cmsBlock->getId()
            );
        } catch (NoSuchEntityException $e) {
            // A block deleted since the version was kept: its stored ID or identifier is shown
            $label = (string)__('%1 (deleted block)', $blockId);
        }

        return $this->cmsBlockLabels[$blockId] = $label;
    }

    /**
     * Get the content of a version to display
     *
     * @param string $type
     * @param array<string,mixed> $snapshot
     * @return string
     */
    private function getPreview(string $type, array $snapshot): string
    {
        $fields = $snapshot[SnapshotReader::FIELDS] ?? [];
        if ($type !== ApiHelper::CMS_TYPE_WIDGET) {
            return (string)($fields['content'] ?? '');
        }

        $parameters = $this->decode((string)($fields['widget_parameters'] ?? ''));
        $preview = [
            'widget_parameters' => $parameters ?: (string)($fields['widget_parameters'] ?? ''),
            'page_groups' => $snapshot[SnapshotReader::PAGE_GROUPS] ?? [],
        ];
        $encoded = json_encode($preview, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return $encoded === false ? '' : $encoded;
    }

    /**
     * Get the store view names of a version
     *
     * @param string $type
     * @param array<string,mixed> $snapshot
     * @return string
     */
    private function getStoreViewNames(string $type, array $snapshot): string
    {
        $storeIds = $type === ApiHelper::CMS_TYPE_WIDGET
            ? explode(',', (string)($snapshot[SnapshotReader::FIELDS]['store_ids'] ?? ''))
            : (array)($snapshot[SnapshotReader::STORE_IDS] ?? []);

        $names = [];
        foreach ($storeIds as $storeId) {
            if ($storeId === '' || $storeId === null) {
                continue;
            }
            if ((int)$storeId === Store::DEFAULT_STORE_ID) {
                $names[] = (string)__('All Store Views');
                continue;
            }
            try {
                $names[] = (string)$this->storeManager->getStore((int)$storeId)->getName();
            } catch (NoSuchEntityException $e) {
                // A store view deleted since: its ID is shown
                $names[] = '#' . (int)$storeId;
            }
        }

        return implode(', ', $names);
    }

    /**
     * Format the date of a version (stored in UTC) in the admin time zone
     *
     * @param string $date
     * @return string
     */
    private function formatDate(string $date): string
    {
        if ($date === '') {
            return '';
        }

        return $this->timezone->formatDateTime($date, \IntlDateFormatter::MEDIUM, \IntlDateFormatter::MEDIUM);
    }

    /**
     * Decode JSON data, an empty array when it is not a JSON object or array
     *
     * @param string $data
     * @return array<string|int, mixed>
     */
    private function decode(string $data): array
    {
        if ($data === '') {
            return [];
        }
        try {
            $decoded = $this->json->unserialize($data);
        } catch (\InvalidArgumentException $e) {
            // Shown without its data: its restore fails with "cannot be read"
            $this->logger->error('Sync history: a version cannot be decoded: ' . $e->getMessage());
            return [];
        }

        return is_array($decoded) ? $decoded : [];
    }
}
