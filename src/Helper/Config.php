<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2025 Sutunam https://www.sutunam.com/
 */

namespace Sutunam\CmsDataSync\Helper;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;

class Config
{
    public const API_PREFIX = 'rest/V1/';

    /**
     * ACL resource of the sync actions (Sync button, Mass Action, Sync All)
     */
    public const ACL_RESOURCE_SYNC = 'Sutunam_CmsDataSync::cms_data_sync';

    public const XML_BASE_PATH = "cms_data_sync/connection/";

    public const XML_CMS_DATA_SYNC_ENABLED = "enabled";

    public const XML_CMS_DATA_SYNC_SITE_NAME = "site_name";

    public const XML_CMS_DATA_SYNC_SITE_URL = "site_url";

    public const XML_CMS_DATA_SYNC_USERNAME = "username";

    public const XML_CMS_DATA_SYNC_PASSWORD = "password";

    public const XML_CMS_DATA_SYNC_SYNC_MEDIA = "sync_media";

    public const XML_CMS_DATA_SYNC_MEDIA_TYPE = "media_type";

    public const XML_CMS_DATA_SYNC_REMOTE_MEDIA_SUBDIR = "remote_media_subdir";

    public const XML_CMS_DATA_SYNC_IS_OVERWRITE = "is_overwrite";

    public const XML_CMS_DATA_SYNC_DEBUG_LOG = "debug_log";

    public const XML_CMS_DATA_SYNC_ITEMS_PER_MESSAGE = "items_per_message";

    /**
     * Items per queue message when the setting is empty or invalid
     */
    public const DEFAULT_ITEMS_PER_MESSAGE = 30;
    public const XML_CMS_DATA_SYNC_HISTORY_LIMIT = "history_limit";

    public const XML_CMS_DATA_SYNC_SKIP_UNCHANGED = "skip_unchanged";

    /**
     * @var ScopeConfigInterface
     */
    protected $scopeConfig;

    /**
     * Constructor
     *
     * @param ScopeConfigInterface $scopeConfig
     */
    public function __construct(ScopeConfigInterface $scopeConfig)
    {
        $this->scopeConfig = $scopeConfig;
    }

    /**
     * Get config with path and scope
     *
     * @param string $path
     * @param string $scope
     * @return mixed
     */
    public function getConfig($path, $scope = ScopeInterface::SCOPE_WEBSITE)
    {
        return $this->scopeConfig->getValue(self::XML_BASE_PATH . $path, $scope);
    }

    /**
     * Get is_enabled config value
     *
     * @param string $scope
     * @return mixed
     */
    public function isEnabled($scope = ScopeInterface::SCOPE_WEBSITE)
    {
        return $this->getConfig(self::XML_CMS_DATA_SYNC_ENABLED, $scope);
    }

    /**
     * Get remote site name
     *
     * @param string $scope
     * @return mixed
     */
    public function getSiteName($scope = ScopeInterface::SCOPE_WEBSITE)
    {
        return $this->getConfig(self::XML_CMS_DATA_SYNC_SITE_NAME, $scope);
    }

    /**
     * Get remote site url
     *
     * @param string $scope
     * @return mixed
     */
    public function getSiteUrl($scope = ScopeInterface::SCOPE_WEBSITE)
    {
        return $this->getConfig(self::XML_CMS_DATA_SYNC_SITE_URL, $scope);
    }

    /**
     * Get account username
     *
     * @param string $scope
     * @return mixed
     */
    public function getUsername($scope = ScopeInterface::SCOPE_WEBSITE)
    {
        return $this->getConfig(self::XML_CMS_DATA_SYNC_USERNAME, $scope);
    }

    /**
     * Get account password
     *
     * @param string $scope
     * @return mixed
     */
    public function getPassword($scope = ScopeInterface::SCOPE_WEBSITE)
    {
        return $this->getConfig(self::XML_CMS_DATA_SYNC_PASSWORD, $scope);
    }

    /**
     * Get sync_media config value
     *
     * @param string $scope
     * @return mixed
     */
    public function isSyncMedia($scope = ScopeInterface::SCOPE_WEBSITE)
    {
        return $this->getConfig(self::XML_CMS_DATA_SYNC_SYNC_MEDIA, $scope);
    }

    /**
     * Get media_type config value
     *
     * @param string $scope
     * @return mixed
     */
    public function getMediaType($scope = ScopeInterface::SCOPE_WEBSITE)
    {
        return ($mediaType = $this->getConfig(self::XML_CMS_DATA_SYNC_MEDIA_TYPE, $scope)) ?
            explode(',', $mediaType) : [];
    }

    /**
     * Get config remote media subdir value
     *
     * @param string $scope
     * @return mixed
     */
    public function getRemoteMediaSubdir($scope = ScopeInterface::SCOPE_WEBSITE)
    {
        return $this->getConfig(self::XML_CMS_DATA_SYNC_REMOTE_MEDIA_SUBDIR, $scope);
    }

    /**
     * Get config is_overwrite value
     *
     * @param string $scope
     * @return mixed
     */
    public function isOverwrite($scope = ScopeInterface::SCOPE_WEBSITE)
    {
        return $this->getConfig(self::XML_CMS_DATA_SYNC_IS_OVERWRITE, $scope);
    }

    /**
     * Get the maximum number of items of one sync queue message
     *
     * @return int
     */
    public function getItemsPerMessage(): int
    {
        $value = (int)$this->getConfig(
            self::XML_CMS_DATA_SYNC_ITEMS_PER_MESSAGE,
            ScopeConfigInterface::SCOPE_TYPE_DEFAULT
        );

        return $value > 0 ? $value : self::DEFAULT_ITEMS_PER_MESSAGE;
    }

    /**
     * Check whether the API request and response bodies are written to the log
     *
     * @return bool
     */
    public function isDebugLog(): bool
    {
        return (bool)$this->getConfig(self::XML_CMS_DATA_SYNC_DEBUG_LOG, ScopeConfigInterface::SCOPE_TYPE_DEFAULT);
    }

    /**
     * Check whether the items with the same content on both hosts are skipped by the bulk syncs
     *
     * @return bool
     */
    public function isSkipUnchanged(): bool
    {
        return (bool)$this->getConfig(
            self::XML_CMS_DATA_SYNC_SKIP_UNCHANGED,
            ScopeConfigInterface::SCOPE_TYPE_DEFAULT
        );
    }

    /**
     * Get the number of sync history versions kept per CMS item, 0 when the history is disabled
     *
     * @return int
     */
    public function getHistoryLimit(): int
    {
        return max(0, (int)$this->getConfig(
            self::XML_CMS_DATA_SYNC_HISTORY_LIMIT,
            ScopeConfigInterface::SCOPE_TYPE_DEFAULT
        ));
    }
}
