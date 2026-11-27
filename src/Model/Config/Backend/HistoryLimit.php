<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2026 Sutunam https://www.sutunam.com/
 */

declare(strict_types=1);

namespace Sutunam\CmsDataSync\Model\Config\Backend;

use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\Initial as InitialConfig;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Config\Value;
use Magento\Framework\Data\Collection\AbstractDb;
use Magento\Framework\Exception\ValidatorException;
use Magento\Framework\Model\Context;
use Magento\Framework\Model\ResourceModel\AbstractResource;
use Magento\Framework\Registry;
use Psr\Log\LoggerInterface;
use Sutunam\CmsDataSync\Model\ResourceModel\History as HistoryResource;

/**
 * "Sync History Versions per Item": apply a lower number to the versions already kept
 *
 * The oldest versions beyond the new number are deleted, all of them when the history is disabled (0).
 * "Use system value" deletes the setting: the default number of config.xml is applied then.
 */
class HistoryLimit extends Value
{
    /**
     * @var HistoryResource
     */
    private $historyResource;

    /**
     * @var LoggerInterface
     */
    private $logger;

    /**
     * @var InitialConfig
     */
    private $initialConfig;

    /**
     * Constructor
     *
     * @param Context $context
     * @param Registry $registry
     * @param ScopeConfigInterface $config
     * @param TypeListInterface $cacheTypeList
     * @param HistoryResource $historyResource
     * @param LoggerInterface $logger
     * @param InitialConfig $initialConfig
     * @param AbstractResource|null $resource
     * @param AbstractDb|null $resourceCollection
     * @param array<string,mixed> $data
     */
    public function __construct(
        Context $context,
        Registry $registry,
        ScopeConfigInterface $config,
        TypeListInterface $cacheTypeList,
        HistoryResource $historyResource,
        LoggerInterface $logger,
        InitialConfig $initialConfig,
        ?AbstractResource $resource = null,
        ?AbstractDb $resourceCollection = null,
        array $data = []
    ) {
        $this->historyResource = $historyResource;
        $this->logger = $logger;
        $this->initialConfig = $initialConfig;
        parent::__construct($context, $registry, $config, $cacheTypeList, $resource, $resourceCollection, $data);
    }

    /**
     * Refuse a value that is not a whole number of 0 or more
     *
     * The admin form checks it too, but not "bin/magento config:set": "abc" or "-1" would be saved as 0 by the
     * cast below and delete the whole history.
     *
     * @return $this
     * @throws ValidatorException
     */
    public function beforeSave()
    {
        $value = trim((string)$this->getValue());
        if (!ctype_digit($value)) {
            throw new ValidatorException(
                __('The number of sync history versions must be a whole number of 0 or more.')
            );
        }
        $this->setValue($value);

        return parent::beforeSave();
    }

    /**
     * Delete the versions beyond the new number of versions per item
     *
     * @return $this
     */
    public function afterSave()
    {
        if ($this->isValueChanged()) {
            $this->prune((int)$this->getValue());
        }

        return parent::afterSave();
    }

    /**
     * "Use system value": delete the versions beyond the default number of versions per item
     *
     * @return $this
     */
    public function afterDelete()
    {
        $default = $this->initialConfig->getData(ScopeConfigInterface::SCOPE_TYPE_DEFAULT);
        foreach (explode('/', (string)$this->getPath()) as $part) {
            $default = is_array($default) ? ($default[$part] ?? null) : null;
        }
        if (is_scalar($default) && ctype_digit(trim((string)$default))) {
            $this->prune((int)$default);
        }

        return parent::afterDelete();
    }

    /**
     * Keep at most the given number of versions per item
     *
     * @param int $limit
     * @return void
     */
    private function prune(int $limit): void
    {
        try {
            $this->historyResource->pruneAll($limit);
        } catch (\Exception $e) {
            // The setting is saved anyway: the extra versions are deleted by the next change of each item
            $this->logger->error(
                sprintf('Sync history: cannot apply the limit of %d versions: %s', $limit, $e->getMessage()),
                ['exception' => get_class($e)]
            );
        }
    }
}
