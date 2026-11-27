<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2025 Sutunam https://www.sutunam.com/
 */

namespace Sutunam\CmsDataSync\Helper;

use Psr\Log\LoggerInterface;

class ApiHelper
{
    public const REQUEST_STORE_WEBSITE = 'websites';
    public const REQUEST_STORE_GROUPS = 'storeGroups';
    public const REQUEST_STORE_VIEWS = 'storeViews';
    public const REQUEST_CMS_SYNC_CONFIGS = 'sync/configs';

    public const TYPE_CODE = 'code';
    public const TYPE_ID = 'id';

    public const CMS_TYPE_BLOCK = 'Block';
    public const CMS_TYPE_PAGE = 'Page';
    public const CMS_TYPE_WIDGET = 'Widget';

    public const REQUEST_SYNC_TYPE_PULL = 'pull';

    public const REQUEST_SYNC_TYPE_PUSH = 'push';

    /**
     * Page size used to fetch the remote page/block lists, below the default Web API maximum page size (300)
     */
    public const SEARCH_PAGE_SIZE = 100;

    /**
     * Maximum length of the identifiers of one "in" filter, to keep the request URL below the web server limits
     */
    public const IDENTIFIERS_FILTER_MAX_LENGTH = 2000;

    /**
     * @var \Sutunam\CmsDataSync\Helper\ApiConnection
     */
    protected $api;

    /**
     * @var LoggerInterface
     */
    protected $logger;

    /**
     * Remote CMS lists fetched by getAllCms(), by CMS type (Block, Page, Widget)
     *
     * @var array<string, array<int, array<string, mixed>>>
     */
    protected $allRemoteCms = [];

    /**
     * CMS types whose remote list could not be fetched by the last getAllCms() call
     *
     * @var array<string, bool>
     */
    private $allCmsFailed = [];

    /**
     * @var int[]|null
     */
    private $allRemoteStoreIds = null;

    /**
     * Reason why the last getCmsSyncConfigs() call returned no configs, '' when it succeeded
     *
     * @var string
     */
    private $cmsSyncConfigsError = '';

    /**
     * Constructor
     *
     * @param \Sutunam\CmsDataSync\Helper\ApiConnection $api
     * @param LoggerInterface $logger
     */
    public function __construct(
        ApiConnection $api,
        LoggerInterface $logger
    ) {
        $this->api = $api;
        $this->logger = $logger;
    }

    /**
     * Get remote cms page/block/widget by identifier
     *
     * @param string $identifier
     * @param string $cmsType
     * @param array $requestParam
     * @return false|mixed
     */
    public function getDataByIdentifier($identifier, $cmsType = self::CMS_TYPE_BLOCK, $requestParam = [])
    {
        if ($this->isFoundInEveryStoreView((string)$identifier, (string)$cmsType)) {
            return $cmsType === self::CMS_TYPE_WIDGET
                ? $this->findWidgetsByIdentifier((string)$identifier)
                : $this->searchByIdentifier((string)$identifier, (string)$cmsType);
        }

        try {
            $response = $this->api->request(
                ApiConnection::METHOD_GET,
                // An identifier can have characters to encode in a URL path (space, "?", "#")
                "sync/cms$cmsType/identifier/" . rawurlencode((string)$identifier),
                $requestParam
            );

            if (!$response || !$response['success']) {
                return false;
            }
            // An answer without an item list is a failure, not a missing remote item: a push would duplicate it
            if (!isset($response['data']['items']) || !is_array($response['data']['items'])) {
                $this->logger->error(
                    sprintf('Unexpected answer of the remote %s identifier endpoint', $cmsType),
                    ['identifier' => $identifier]
                );
                return false;
            }

            return $response['data']['items'];

        } catch (\Exception $exception) {
            $this->logger->critical($exception->getMessage());
        }
        return false;
    }

    /**
     * Check whether the remote items of an identifier are looked up in every store view, without store ids
     *
     * - Pages: before version 1.2.0, the identifier endpoint ignores the store ids and returns only the first
     *   page of the identifier.
     * - Blocks and widgets whose identifier has a slash or a backslash: the identifier endpoint has it in the URL
     *   path, as "%2F" or "%5C", which Apache refuses by default (AllowEncodedSlashes Off: 404).
     *
     * The caller then filters the items by store views.
     *
     * @param string $identifier
     * @param string $cmsType
     * @return bool
     */
    private function isFoundInEveryStoreView(string $identifier, string $cmsType): bool
    {
        return $cmsType === self::CMS_TYPE_PAGE || strpbrk($identifier, '/\\') !== false;
    }

    /**
     * Get every remote page or block of an identifier, whatever its store views
     *
     * The identifier is sent in the query string of the search, not in the URL path.
     *
     * @param string $identifier
     * @param string $cmsType Page or Block
     * @return array|false false when the request fails
     */
    private function searchByIdentifier(string $identifier, string $cmsType)
    {
        $paramPrefix = 'searchCriteria[filter_groups][0][filters]';
        try {
            $response = $this->api->request(ApiConnection::METHOD_GET, 'sync/cms' . $cmsType . '/search', [
                $paramPrefix . '[0][field]' => 'identifier',
                $paramPrefix . '[0][value]' => $identifier,
                $paramPrefix . '[0][condition_type]' => 'eq',
                'searchCriteria[pageSize]' => self::SEARCH_PAGE_SIZE,
            ]);
            if (!$response || !$response['success']) {
                return false;
            }
            // An answer without a list (proxy or maintenance page) is not "no remote item": a push would create it
            if (!isset($response['data']['items']) || !is_array($response['data']['items'])) {
                $this->logger->error(
                    'Unexpected answer of the remote ' . strtolower($cmsType) . ' search',
                    ['identifier' => $identifier]
                );
                return false;
            }

            return $response['data']['items'];
        } catch (\Exception $exception) {
            $this->logger->critical($exception->getMessage(), ['identifier' => $identifier]);
        }

        return false;
    }

    /**
     * Get every remote widget instance of an identifier, whatever its store views
     *
     * The widget API has no search: the list of every remote instance is filtered. It is requested each time, not
     * read from the list cached for "Pull All", so an instance created by this run is found.
     *
     * @param string $identifier
     * @return array|false false when the request fails
     */
    private function findWidgetsByIdentifier(string $identifier)
    {
        try {
            $response = $this->api->request(ApiConnection::METHOD_GET, 'sync/cms' . self::CMS_TYPE_WIDGET);
            if (!$response || !$response['success']) {
                return false;
            }
            if (!isset($response['data']['items']) || !is_array($response['data']['items'])) {
                $this->logger->error('Unexpected answer of the remote widget list', ['identifier' => $identifier]);
                return false;
            }

            return array_values(array_filter($response['data']['items'], static function ($item) use ($identifier) {
                return is_array($item) && (string)($item['identifier'] ?? '') === $identifier;
            }));
        } catch (\Exception $exception) {
            $this->logger->critical($exception->getMessage(), ['identifier' => $identifier]);
        }

        return false;
    }

    /**
     * Get the remote items of an identifier for remote store views, with a fallback when none matches
     *
     * - My item of given store views: when no remote item is found for them, the remote item of "All Store Views"
     *   is used, since it is the item shown in these store views on the remote host (all_store_views: true).
     * - My item of "All Store Views" (store id 0): when the remote host has no item of "All Store Views", its items
     *   of any store view are returned, since my item covers all of them.
     *
     * "store_ids" are the remote store views that a push must cover: the given ones, or every other remote
     * store view when the items of my "All Store Views" item are items per store view. "failed" tells a failed
     * request apart from a missing remote item, so a push does not create an item that may already exist.
     *
     * @param string $identifier
     * @param string $cmsType
     * @param int[] $remoteStoreIds
     * @return array{items: array, all_store_views: bool, store_ids: int[], failed: bool}
     *     all_store_views: the items are the fallback item of "All Store Views"
     */
    public function getDataByIdentifierForStores($identifier, $cmsType, array $remoteStoreIds): array
    {
        $remoteStoreIds = array_map('intval', $remoteStoreIds);
        $result = ['items' => [], 'all_store_views' => false, 'store_ids' => $remoteStoreIds, 'failed' => false];
        $items = $this->getDataByIdentifier($identifier, $cmsType, ['store_ids' => implode(',', $remoteStoreIds)]);
        if ($items === false) {
            return array_merge($result, ['failed' => true]);
        }
        // A remote host of an older version ignores the store ids of a page search and returns its first page
        $matching = $this->filterByStoreIds((array)$items, $remoteStoreIds);
        if ($matching) {
            return array_merge($result, ['items' => $matching]);
        }
        foreach ((array)$items as $item) {
            if (!in_array(0, $remoteStoreIds, true) && in_array(0, $this->getItemStoreIds((array)$item), true)) {
                $result['items'] = [$item];
                $result['all_store_views'] = true;

                return $result;
            }
        }

        if (in_array(0, $remoteStoreIds, true)) {
            $allRemoteStoreIds = $this->getAllRemoteStoreIds();
            // A failed request of the remote store views is a failure, not a missing remote item
            if ($allRemoteStoreIds === null) {
                return array_merge($result, ['failed' => true]);
            }
            $otherStoreIds = array_values(array_diff($allRemoteStoreIds, $remoteStoreIds));
            if (!$otherStoreIds) {
                return $result;
            }
            // A search without store ids: its items are already the items of every store view
            if (!$this->isFoundInEveryStoreView((string)$identifier, (string)$cmsType)) {
                $items = $this->getDataByIdentifier(
                    $identifier,
                    $cmsType,
                    ['store_ids' => implode(',', $otherStoreIds)]
                );
                if ($items === false) {
                    return array_merge($result, ['failed' => true]);
                }
            }
            $items = $this->filterByStoreIds((array)$items, $otherStoreIds);

            return $items ? array_merge($result, ['items' => $items, 'store_ids' => $otherStoreIds]) : $result;
        }

        // A search without store ids: its items were already checked for "All Store Views"
        if ($this->isFoundInEveryStoreView((string)$identifier, (string)$cmsType)) {
            return $result;
        }
        $items = $this->getDataByIdentifier($identifier, $cmsType, ['store_ids' => '0']);
        if ($items === false) {
            return array_merge($result, ['failed' => true]);
        }
        $items = $this->filterByStoreIds((array)$items, [0]);

        return array_merge($result, ['items' => $items, 'all_store_views' => (bool)$items]);
    }

    /**
     * Get the ids of every remote store view, except the admin store view (0), fetched once per sync run
     *
     * @return int[]|null null when the request fails
     */
    private function getAllRemoteStoreIds(): ?array
    {
        if ($this->allRemoteStoreIds !== null) {
            return $this->allRemoteStoreIds;
        }
        $storeViews = $this->requestStoreInfo();
        // A failed request (a remote host always has the admin store view) is not cached: the next item asks again
        if (!$storeViews) {
            return null;
        }
        $this->allRemoteStoreIds = array_values(array_diff(
            array_map('intval', array_column($storeViews, self::TYPE_ID)),
            [0]
        ));

        return $this->allRemoteStoreIds;
    }

    /**
     * Keep the remote items that have one of the given store ids
     *
     * @param array $items
     * @param int[] $storeIds
     * @return array
     */
    private function filterByStoreIds(array $items, array $storeIds): array
    {
        return array_values(array_filter($items, function ($item) use ($storeIds): bool {
            return (bool)array_intersect($this->getItemStoreIds((array)$item), $storeIds);
        }));
    }

    /**
     * Get the store ids of a remote item: "store_id" (page, block) or "store_ids" (widget)
     *
     * @param array $item
     * @return int[]
     */
    private function getItemStoreIds(array $item): array
    {
        $storeIds = $item['store_id'] ?? $item['store_ids'] ?? [];
        if (is_string($storeIds)) {
            $storeIds = explode(',', $storeIds);
        }

        return array_map('intval', array_values((array)$storeIds));
    }

    /**
     * Get all remote cms block/page/widget depend on cmsType
     *
     * Pages and blocks are fetched page by page: when the remote host enables the Web API input limits,
     * a search without page size only returns its default page size (20 items).
     * The list is complete or empty, never partial, so a failed page never looks like missing remote items.
     *
     * isAllCmsFailed() tells an empty list from a list that could not be fetched.
     *
     * @param string $cmsType
     * @return array
     */
    public function getAllCms($cmsType)
    {
        if (!empty($this->allRemoteCms[$cmsType])) {
            return $this->allRemoteCms[$cmsType];
        }

        // Failed until the list is fetched
        $this->allCmsFailed[$cmsType] = true;
        try {
            if ($cmsType == self::CMS_TYPE_WIDGET) {
                $response = $this->api->request(ApiConnection::METHOD_GET, "sync/cms$cmsType");
                if (!$response || !$response['success']) {
                    $this->logger->error(sprintf(
                        'Cannot get remote %s list: %s',
                        $cmsType,
                        $response['message'] ?? ''
                    ));
                    return [];
                }
                unset($this->allCmsFailed[$cmsType]);
                $this->allRemoteCms[$cmsType] = $response['data']['items'] ?? [];
                return $this->allRemoteCms[$cmsType];
            }

            $items = $this->searchAll($cmsType, [
                'field' => 'identifier',
                'value' => null,
                'condition_type' => 'neq',
            ]);
            if ($items === null) {
                return [];
            }

            $this->allRemoteCms[$cmsType] = $items;
            unset($this->allCmsFailed[$cmsType]);
        } catch (\Exception $exception) {
            $this->logger->critical($exception->getMessage());
            return [];
        }

        return $this->allRemoteCms[$cmsType];
    }

    /**
     * Get the remote items of the given identifiers, with one list request instead of one request per item
     *
     * Pages and blocks are searched with an "in" filter, 100 items per page. Widgets have no search endpoint:
     * their whole list is used (cached for the run).
     *
     * @param string $cmsType
     * @param string[] $identifiers
     * An identifier with a comma cannot be part of an "in" filter value: it is left out (logged), so it has no
     * remote item in the result and its item is synced as without the comparison. Long identifier lists are
     * searched in several requests.
     *
     * @return array<string, array[]>|null remote items grouped by identifier, [] for no identifier; null when the
     *     list cannot be fetched
     */
    public function getDataByIdentifiers(string $cmsType, array $identifiers): ?array
    {
        $identifiers = array_filter(array_map('strval', $identifiers), static function (string $value): bool {
            return $value !== '';
        });
        $identifiers = array_values(array_unique($identifiers));
        if (!$identifiers) {
            return [];
        }
        $withComma = array_values(array_filter($identifiers, static function (string $value): bool {
            return strpos($value, ',') !== false;
        }));
        if ($withComma) {
            $this->logger->info('CMS sync: identifiers with a comma are not compared, their items are synced.', [
                'type' => $cmsType,
                'identifiers' => $withComma,
            ]);
            $identifiers = array_values(array_diff($identifiers, $withComma));
            if (!$identifiers) {
                return [];
            }
        }

        if ($cmsType === self::CMS_TYPE_WIDGET) {
            $items = $this->getAllCms($cmsType);
            if (!$items) {
                return null;
            }
        } else {
            $items = [];
            foreach ($this->chunkIdentifiers($identifiers) as $chunk) {
                try {
                    $chunkItems = $this->searchAll($cmsType, [
                        'field' => 'identifier',
                        'value' => implode(',', $chunk),
                        'condition_type' => 'in',
                    ]);
                } catch (\Exception $exception) {
                    $this->logger->critical($exception->getMessage(), ['type' => $cmsType, 'identifiers' => $chunk]);
                    return null;
                }
                if ($chunkItems === null) {
                    return null;
                }
                foreach ($chunkItems as $item) {
                    $items[] = $item;
                }
            }
        }

        $wanted = array_flip($identifiers);
        $result = [];
        foreach ($items as $item) {
            $identifier = (string)($item['identifier'] ?? '');
            if (isset($wanted[$identifier])) {
                $result[$identifier][] = $item;
            }
        }

        return $result;
    }

    /**
     * Split identifiers into lists whose "in" filter value stays below the maximum length
     *
     * @param string[] $identifiers
     * @return string[][]
     */
    private function chunkIdentifiers(array $identifiers): array
    {
        $chunks = [];
        $chunk = [];
        $length = 0;
        foreach ($identifiers as $identifier) {
            $identifierLength = strlen(rawurlencode($identifier)) + 3;
            if ($chunk && $length + $identifierLength > self::IDENTIFIERS_FILTER_MAX_LENGTH) {
                $chunks[] = $chunk;
                $chunk = [];
                $length = 0;
            }
            $chunk[] = $identifier;
            $length += $identifierLength;
        }
        if ($chunk) {
            $chunks[] = $chunk;
        }

        return $chunks;
    }

    /**
     * Get every remote page or block matching one filter, page by page
     *
     * The list is complete or null, never partial: a partial list is logged as an error.
     *
     * @param string $cmsType Page or Block
     * @param array $filter keys field, value and condition_type
     * @return array[]|null null when a page cannot be fetched or the list is incomplete
     * @throws \Exception when the request cannot be sent (remote host unreachable)
     */
    private function searchAll(string $cmsType, array $filter): ?array
    {
        $paramPrefix = 'searchCriteria[filter_groups][0][filters]';
        $items = [];
        $currentPage = 1;
        $previousFirstItem = null;
        do {
            $response = $this->api->request(ApiConnection::METHOD_GET, "sync/cms$cmsType/search", [
                $paramPrefix . '[0][field]' => $filter['field'],
                $paramPrefix . '[0][value]' => $filter['value'],
                $paramPrefix . '[0][condition_type]' => $filter['condition_type'],
                'searchCriteria[pageSize]' => self::SEARCH_PAGE_SIZE,
                'searchCriteria[currentPage]' => $currentPage,
            ]);
            if (!$response || !$response['success']) {
                $this->logger->error(sprintf(
                    'Cannot get remote %s list, page %d: %s',
                    $cmsType,
                    $currentPage,
                    $response['message'] ?? ''
                ));
                return null;
            }

            $pageItems = array_values((array)($response['data']['items'] ?? []));
            $totalCount = (int)($response['data']['total_count'] ?? 0);
            // A remote host that ignores the page number returns the same page again
            $firstItem = $pageItems[0] ?? null;
            if ($currentPage > 1 && $firstItem !== null && $firstItem === $previousFirstItem) {
                break;
            }
            $previousFirstItem = $firstItem;
            foreach ($pageItems as $item) {
                $items[] = $item;
            }
            $currentPage++;
            // The remote "Maximum Page Size" can be lower than the page size asked: the total count drives the
            // loop, an empty page ends it
        } while ($pageItems && count($items) < $totalCount);

        if (count($items) < $totalCount) {
            // The list is complete or nothing, never partial: the missing items would be skipped silently
            $this->logger->error(sprintf(
                'Cannot get remote %s list: %d of %d items received',
                $cmsType,
                count($items),
                $totalCount
            ));
            return null;
        }

        return $items;
    }

    /**
     * Check whether the last getAllCms() call of this CMS type could not get the remote list
     *
     * The remote host did not answer, or answered with an error: its items are unknown, not missing.
     *
     * @param string $cmsType
     * @return bool
     */
    public function isAllCmsFailed(string $cmsType): bool
    {
        return isset($this->allCmsFailed[$cmsType]);
    }

    /**
     * Forget the remote lists fetched by a previous sync run
     *
     * @return void
     */
    public function resetCache(): void
    {
        $this->allRemoteCms = [];
        $this->allCmsFailed = [];
        $this->allRemoteStoreIds = null;
    }

    /**
     * Get remote store info
     *
     * @param string $type
     * @param string $typeKey
     * @return array
     */
    public function requestStoreInfo($type = self::REQUEST_STORE_VIEWS, $typeKey = self::TYPE_CODE)
    {
        $result = [];
        try {
            $response = $this->api->request(ApiConnection::METHOD_GET, 'store/' . $type);
            if (!$response || !$response['success']) {
                return $result;
            }

            foreach ($response['data'] as $item) {
                $result[$item[$typeKey]] = $item;
            }
        } catch (\Exception $e) {
            $this->logger->critical($e->getMessage());
        }
        return $result;
    }

    /**
     * Get remote cms sync configs info
     *
     * @return array
     */
    public function getCmsSyncConfigs()
    {
        $result = [];
        $this->cmsSyncConfigsError = '';
        try {
            $response = $this->api->request(ApiConnection::METHOD_GET, self::REQUEST_CMS_SYNC_CONFIGS);
            if (!$response || !$response['success']) {
                $this->cmsSyncConfigsError = (string)($response['message'] ?? '');
                return $result;
            }

            // The configs endpoint answers a JSON string, decoded by the connection into a string
            $decoded = is_string($response['data']) ? json_decode($response['data'], true) : null;
            if (!is_array($decoded)) {
                $this->cmsSyncConfigsError = __('unexpected answer of the remote host')->render();
                $this->logger->error('CMS sync: unexpected answer of the remote host to sync/configs.', [
                    'answer_type' => get_debug_type($response['data']),
                ]);
                return $result;
            }
            $result = $decoded;
        } catch (\Exception $e) {
            $this->logger->critical($e->getMessage());
            $this->cmsSyncConfigsError = __('the remote host cannot be reached (%1)', $e->getMessage())->render();
        }
        return $result;
    }

    /**
     * Get the reason why the last getCmsSyncConfigs() call returned no configs
     *
     * @return string '' when the last call succeeded or the reason is unknown
     */
    public function getCmsSyncConfigsError(): string
    {
        return $this->cmsSyncConfigsError;
    }
}
