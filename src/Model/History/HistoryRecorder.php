<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2026 Sutunam https://www.sutunam.com/
 */

declare(strict_types=1);

namespace Sutunam\CmsDataSync\Model\History;

use Magento\Framework\Serialize\Serializer\Json;
use Psr\Log\LoggerInterface;
use Sutunam\CmsDataSync\Helper\Config as ConfigHelper;
use Sutunam\CmsDataSync\Model\ResourceModel\History as HistoryResource;

/**
 * Keep the version of a CMS item before a pull, a received push or a restore changes it
 *
 * Usage: track() reads the item, runs the change and keeps the version read before when the change
 * modified the item. The history never makes a sync fail: its errors are logged.
 * During a run (beginRun()/endRun()), an item gets one version at most: the one before the run.
 */
class HistoryRecorder
{
    public const ACTION_PULL = 'pull';
    public const ACTION_PUSH = 'push';
    public const ACTION_RESTORE = 'restore';

    /**
     * Items with a version kept during the current run ("type/id" => true), null out of a run
     *
     * @var array<string, bool>|null
     */
    private $runVersions = null;

    /**
     * @var SnapshotReader
     */
    private $snapshotReader;

    /**
     * @var HistoryResource
     */
    private $historyResource;

    /**
     * @var ConfigHelper
     */
    private $configHelper;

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
     * @param SnapshotReader $snapshotReader
     * @param HistoryResource $historyResource
     * @param ConfigHelper $configHelper
     * @param Json $json
     * @param LoggerInterface $logger
     */
    public function __construct(
        SnapshotReader $snapshotReader,
        HistoryResource $historyResource,
        ConfigHelper $configHelper,
        Json $json,
        LoggerInterface $logger
    ) {
        $this->snapshotReader = $snapshotReader;
        $this->historyResource = $historyResource;
        $this->configHelper = $configHelper;
        $this->json = $json;
        $this->logger = $logger;
    }

    /**
     * Check whether the history keeps versions (history_limit greater than 0)
     *
     * @return bool
     */
    public function isEnabled(): bool
    {
        return $this->configHelper->getHistoryLimit() > 0;
    }

    /**
     * Start a run (Pull All, selected items): each item gets one version at most until endRun()
     *
     * A run can pull the same item several times, when several remote items match it: only the version
     * before the run is kept, so the intermediate states do not prune it.
     *
     * @return void
     */
    public function beginRun(): void
    {
        $this->runVersions = [];
    }

    /**
     * End the current run
     *
     * @return void
     */
    public function endRun(): void
    {
        $this->runVersions = null;
    }

    /**
     * Run a change of a CMS item, and keep its version from before the change when the change modified it
     *
     * The version is kept even when the change throws after it saved the item (media error...).
     *
     * @param string $type Block, Page or Widget
     * @param int|string|null $id
     * @param callable $change
     * @param string $action pull, push or restore
     * @param \Closure|string|null $requestedBy Admin user name, or a closure returning it (only called
     *     when a version is kept)
     * @param string|null $source Remote host of a pull or of a received push
     * @return mixed The result of the change
     * @throws \Throwable The exception of the change
     */
    public function track(
        string $type,
        $id,
        callable $change,
        string $action,
        \Closure|string|null $requestedBy = null,
        ?string $source = null
    ): mixed {
        $before = $this->capture($type, $id);
        try {
            return $change();
        } finally {
            if ($before !== null) {
                $this->record($type, $id, $before, $action, $requestedBy, $source);
            }
        }
    }

    /**
     * Read a CMS item before it is changed, null when the history is disabled or the item does not exist
     *
     * @param string $type Block, Page or Widget
     * @param int|string|null $id
     * @return array<string, mixed>|null
     */
    public function capture(string $type, $id): ?array
    {
        try {
            if (!$this->snapshotReader->isSupported($type) || !$this->isEnabled()) {
                return null;
            }

            return $this->snapshotReader->read($type, (int)$id);
        } catch (\Throwable $e) {
            $this->logger->error(
                sprintf('Sync history: cannot read %s ID %s: %s', $type, (string)$id, $e->getMessage()),
                ['exception' => get_class($e), 'trace' => $e->getTraceAsString()]
            );
            return null;
        }
    }

    /**
     * Keep the version read before the change, when the change modified the item
     *
     * @param string $type Block, Page or Widget
     * @param int|string|null $id
     * @param array<string,mixed>|null $before Result of capture() before the change
     * @param string $action pull, push or restore
     * @param \Closure|string|null $requestedBy Admin user name, or a closure returning it
     * @param string|null $source Remote host of a pull or of a received push
     * @return bool Whether a version was kept
     */
    public function record(
        string $type,
        $id,
        ?array $before,
        string $action,
        \Closure|string|null $requestedBy = null,
        ?string $source = null
    ): bool {
        if ($before === null) {
            return false;
        }
        $key = $type . '/' . (int)$id;
        if ($this->runVersions !== null && isset($this->runVersions[$key])) {
            return false;
        }

        try {
            if (!$this->isEnabled() || $this->snapshotReader->read($type, (int)$id) === $before) {
                return false;
            }
            $this->keep($type, $id, $before, $action, $requestedBy, $source);
        } catch (\Throwable $e) {
            $this->logger->error(
                sprintf('Sync history: cannot keep the version of %s ID %s: %s', $type, (string)$id, $e->getMessage()),
                ['action' => $action, 'exception' => get_class($e), 'trace' => $e->getTraceAsString()]
            );
            return false;
        }

        if ($this->runVersions !== null) {
            $this->runVersions[$key] = true;
        }

        return true;
    }

    /**
     * Add a version and delete the oldest versions of the item beyond the limit
     *
     * Unlike record(), the version is always added and its errors are thrown (used by the restore,
     * which must not change the item when its current version cannot be kept).
     *
     * @param string $type Block, Page or Widget
     * @param int|string|null $id
     * @param array<string,mixed> $before Result of capture() before the change
     * @param string $action pull, push or restore
     * @param \Closure|string|null $requestedBy Admin user name, or a closure returning it
     * @param string|null $source Remote host of a pull or of a received push
     * @return void
     * @throws \Exception When the version cannot be saved
     */
    public function keep(
        string $type,
        $id,
        array $before,
        string $action,
        \Closure|string|null $requestedBy = null,
        ?string $source = null
    ): void {
        if ($requestedBy instanceof \Closure) {
            $requestedBy = $requestedBy();
        }

        $this->historyResource->addEntry([
            HistoryResource::ENTITY_TYPE => $type,
            HistoryResource::ENTITY_ID => (int)$id,
            HistoryResource::IDENTIFIER => isset($before[SnapshotReader::FIELDS]['identifier'])
                ? (string)$before[SnapshotReader::FIELDS]['identifier'] : null,
            HistoryResource::ACTION => $action,
            HistoryResource::SOURCE => $source ?: null,
            HistoryResource::REQUESTED_BY => is_string($requestedBy) && $requestedBy !== '' ? $requestedBy : null,
            HistoryResource::SNAPSHOT => (string)$this->json->serialize($before),
        ]);
        $this->historyResource->prune($type, (int)$id, $this->configHelper->getHistoryLimit());
    }
}
