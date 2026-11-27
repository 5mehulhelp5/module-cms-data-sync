<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2025 Sutunam https://www.sutunam.com/
 */

namespace Sutunam\CmsDataSync\Model;

use Magento\Framework\Api\DataObjectHelper;
use Magento\Framework\Exception\CouldNotSaveException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Widget\Model\ResourceModel\Widget\Instance\CollectionFactory as WidgetInstanceCollectionFactory;
use Magento\Widget\Model\Widget\Instance;
use Magento\Widget\Model\Widget\InstanceFactory;
use Sutunam\CmsDataSync\Api\Data\WidgetInstanceInterface;
use Sutunam\CmsDataSync\Api\Data\WidgetInstanceInterfaceFactory;
use Sutunam\CmsDataSync\Api\Data\WidgetInstanceSearchResultsInterfaceFactory;
use Sutunam\CmsDataSync\Api\WidgetRepositoryInterface;
use Sutunam\CmsDataSync\Helper\ApiHelper;
use Sutunam\CmsDataSync\Helper\Config;
use Sutunam\CmsDataSync\Helper\Data as DataHelper;
use Psr\Log\LoggerInterface;
use Sutunam\CmsDataSync\Model\Content\HashProvider;
use Sutunam\CmsDataSync\Model\History\HistoryRecorder;
use Sutunam\CmsDataSync\Model\History\RequesterResolver;

class WidgetRepository implements WidgetRepositoryInterface
{
    /**
     * @var InstanceFactory
     */
    protected $instance;

    /**
     * @var WidgetInstanceCollectionFactory
     */
    protected $instanceCollectionFactory;

    /**
     * @var DataHelper
     */
    protected $dataHelper;

    /**
     * @var Config
     */
    protected $configHelper;

    /**
     * @var WidgetInstanceSearchResultsInterfaceFactory
     */
    protected $searchResultsInterface;

    /**
     * @var WidgetInstanceInterfaceFactory
     */
    protected $widgetInstanceInterface;

    /**
     * @var DataObjectHelper
     */
    protected $dataObjectHelper;

    /**
     * @var StoreManagerInterface
     */
    protected $storeManager;

    /**
     * @var ContentCodec
     */
    private $contentCodec;

    /**
     * @var HistoryRecorder
     */
    private $historyRecorder;

    /**
     * @var RequesterResolver
     */
    private $requesterResolver;

    /**
     * @var HashProvider
     */
    private $hashProvider;

    /**
     * @var LoggerInterface
     */
    private $logger;

    /**
     * Constructor
     *
     * @param InstanceFactory $instance
     * @param WidgetInstanceCollectionFactory $instanceCollectionFactory
     * @param DataHelper $dataHelper
     * @param Config $configHelper
     * @param WidgetInstanceSearchResultsInterfaceFactory $searchResultsInterface
     * @param WidgetInstanceInterfaceFactory $widgetInstanceInterface
     * @param DataObjectHelper $dataObjectHelper
     * @param StoreManagerInterface $storeManager
     * @param ContentCodec $contentCodec
     * @param HistoryRecorder $historyRecorder
     * @param RequesterResolver $requesterResolver
     * @param HashProvider $hashProvider
     * @param LoggerInterface $logger
     */
    public function __construct(
        InstanceFactory $instance,
        WidgetInstanceCollectionFactory $instanceCollectionFactory,
        DataHelper $dataHelper,
        Config $configHelper,
        WidgetInstanceSearchResultsInterfaceFactory $searchResultsInterface,
        WidgetInstanceInterfaceFactory $widgetInstanceInterface,
        DataObjectHelper $dataObjectHelper,
        StoreManagerInterface $storeManager,
        ContentCodec $contentCodec,
        HistoryRecorder $historyRecorder,
        RequesterResolver $requesterResolver,
        HashProvider $hashProvider,
        LoggerInterface $logger
    ) {
        $this->instance = $instance;
        $this->instanceCollectionFactory = $instanceCollectionFactory;
        $this->dataHelper = $dataHelper;
        $this->configHelper = $configHelper;
        $this->searchResultsInterface = $searchResultsInterface;
        $this->widgetInstanceInterface = $widgetInstanceInterface;
        $this->dataObjectHelper = $dataObjectHelper;
        $this->storeManager = $storeManager;
        $this->contentCodec = $contentCodec;
        $this->historyRecorder = $historyRecorder;
        $this->requesterResolver = $requesterResolver;
        $this->hashProvider = $hashProvider;
        $this->logger = $logger;
    }

    /**
     * Get all widget
     *
     * @return \Sutunam\CmsDataSync\Api\Data\WidgetInstanceSearchResultsInterface
     * @throws NoSuchEntityException
     */
    public function getAll()
    {
        $items = [];
        $instanceIds = [];
        foreach ($this->instanceCollectionFactory->create()->getAllIds() as $instanceId) {
            $items[] = $this->convertInstanceToDTO($instanceId);
            $instanceIds[] = (int)$instanceId;
        }

        $this->setSyncHashes($items, $instanceIds);

        $searchResults = $this->searchResultsInterface->create();
        $searchResults->setItems($items);
        $searchResults->setTotalCount($this->instanceCollectionFactory->create()->getSize());

        return $searchResults;
    }

    /**
     * Load widget data by given widget Identifier and store ids list
     *
     * Every widget instance of the identifier is returned when no store id is given.
     * The store filter matches the given store ids only: an instance of "All Store Views" matches store id 0 only.
     *
     * @param string $identifier
     * @param string|null $storeIds Comma separated store ids
     * @return \Sutunam\CmsDataSync\Api\Data\WidgetInstanceSearchResultsInterface
     * @throws NoSuchEntityException
     */
    public function getByIdentifier($identifier, $storeIds)
    {
        $searchedCollection = $this->instanceCollectionFactory->create()
            ->addFieldToFilter(WidgetInstanceInterface::IDENTIFIER, ['eq' => $identifier]);

        // "0" (All Store Views) is a valid filter, so only null and '' mean "no filter"
        if ($storeIds !== null && $storeIds !== '') {
            $searchedCollection->addStoreFilter(explode(',', (string)$storeIds), false);
        }

        $items = [];
        foreach ($searchedCollection->getAllIds() as $instanceId) {
            $items[] = $this->convertInstanceToDTO($instanceId);
        }
        $searchResults = $this->searchResultsInterface->create();
        $searchResults->setItems($items);
        $searchResults->setTotalCount(count($items));

        return $searchResults;
    }

    /**
     * Save widget data
     *
     * @param WidgetInstanceInterface $widgetInstance
     * @return Instance
     * @throws CouldNotSaveException
     * @throws NoSuchEntityException
     * @throws LocalizedException
     */
    public function save(WidgetInstanceInterface $widgetInstance)
    {
        /** @var WidgetInstance $widgetInstance */
        if ($widgetInstance->getId() && !$this->configHelper->isOverwrite()) {
            throw new CouldNotSaveException(__('The CMS block cannot be overwritten'));
        }

        $this->contentCodec->decodeEntity($widgetInstance);

        /** @var WidgetInstance $instance */
        $instance = $this->instance->create();

        if ($widgetInstance->getId()) {
            $instance->load($widgetInstance->getId()); /** @phpstan-ignore-line */
        }

        if ($widgetInstance->getCode() && !$this->dataHelper->getThemeIdByCode($widgetInstance->getThemeCode())) {
            throw new CouldNotSaveException(__('The CMS block cannot be overwritten'));
        }

        // A widget instance pushed by the remote host: keep my version in the sync history (none for a new one)
        $this->historyRecorder->track(
            ApiHelper::CMS_TYPE_WIDGET,
            $instance->getId(),
            function () use ($instance, $widgetInstance) {
                try {
                    if (!$widgetInstance->getOrigData()) {
                        $instance->setData($widgetInstance->getData());
                        $instance->setThemeId($this->dataHelper->getThemeIdByCode($widgetInstance->getThemeCode()));

                        if (empty($widgetInstance->getStoreIds())) {
                            $instance->setStoreIds([$this->storeManager->getStore()->getId()]);
                        }

                        if (!empty($widgetInstance->getPageGroups())) {
                            $pageGroupsArr = $this->dataHelper->formatPageGroupsToSave(
                                $widgetInstance->getPageGroups()
                            );
                            $instance->setPageGroups($pageGroupsArr);
                        }
                        $instance->save(); /** @phpstan-ignore-line */

                        if ($widgetInstance->getMedia() && $this->configHelper->isSyncMedia()) {
                            foreach ($widgetInstance->getMedia() as $media) {
                                $this->dataHelper->saveMediaFromRemoteHost($media);
                            }
                        }
                    }

                } catch (\Exception $exception) {
                    throw new CouldNotSaveException(__($exception->getMessage()));
                }
            },
            HistoryRecorder::ACTION_PUSH,
            fn () => $this->requesterResolver->getPushRequester(),
            $this->requesterResolver->getPushSource()
        );
        return $instance;
    }

    /**
     * Convert Instance to WidgetInstanceInterface
     *
     * @param int $instanceId
     * @return WidgetInstanceInterface
     * @throws \Magento\Framework\Exception\NoSuchEntityException
     */
    public function convertInstanceToDTO($instanceId)
    {
        /** @var WidgetInstance $widgetDTO */
        $widgetDTO = $this->widgetInstanceInterface->create();
        /** @var WidgetInstance $loadInstance */
        $loadInstance = $this->instance->create()->load($instanceId); /** @phpstan-ignore-line */

        $this->dataObjectHelper->populateWithArray(
            $widgetDTO,
            $loadInstance->getData(),
            WidgetInstanceInterface::class
        );

        $widgetDTO->setData($loadInstance->getData());
        $widgetDTO->setId($loadInstance->getId());
        $widgetDTO->setStoreCodes($this->dataHelper->getStoreCodesByIds($loadInstance->getStoreIds()));
        $widgetDTO->setThemeCode($this->dataHelper->getThemeCodeById(
            $loadInstance->getData(WidgetInstanceInterface::THEME_ID)
        ));
        $widgetDTO->setPageGroups($loadInstance->getPageGroups());

        return $widgetDTO;
    }

    /**
     * Set the content hashes of the items of a list, read in one batch
     *
     * The answers of getByIdentifier carry none. When the hashes cannot be read the list still answers without them.
     *
     * @param WidgetInstanceInterface[] $items
     * @param int[] $instanceIds
     * @return void
     */
    private function setSyncHashes(array $items, array $instanceIds): void
    {
        try {
            $hashes = $this->hashProvider->getHashes(ApiHelper::CMS_TYPE_WIDGET, $instanceIds);
        } catch (\Exception $exception) {
            // The hash is optional: the items are synced as without the hash
            $this->logger->error('CMS sync hash: the hashes of the list cannot be read.', [
                'type' => ApiHelper::CMS_TYPE_WIDGET,
                'ids' => count($instanceIds),
                'exception' => $exception->getMessage(),
            ]);

            return;
        }
        foreach ($items as $item) {
            $item->setSyncHash($hashes[(int)$item->getId()] ?? null);
        }
    }
}
