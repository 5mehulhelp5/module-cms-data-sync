<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2025 Sutunam https://www.sutunam.com/
 */

declare(strict_types=1);

namespace Sutunam\CmsDataSync\Test\Unit\Helper;

use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Sutunam\CmsDataSync\Helper\ApiConnection;
use Sutunam\CmsDataSync\Helper\ApiHelper;

class ApiHelperTest extends TestCase
{
    /**
     * Requests sent to the remote host: [method, endpoint, params]
     *
     * @var array<int, array{0: string, 1: string, 2: array}>
     */
    private $requests = [];

    /**
     * Messages logged, by level
     *
     * @var array<string, string[]>
     */
    private $logs = [];

    /**
     * The identifier endpoint is requested with the URL-encoded identifier and the given parameters
     *
     * @return void
     */
    public function testBlockIsRequestedByEncodedIdentifier(): void
    {
        $items = [['id' => 5, 'identifier' => 'footer links a?b#c', 'store_id' => [1]]];
        $helper = $this->createHelper(function () use ($items): array {
            return $this->success(['items' => $items]);
        }, 1);

        $this->assertSame($items, $helper->getDataByIdentifier('footer links a?b#c', 'Block', ['store_ids' => '1']));
        $this->assertSame(
            ['GET', 'sync/cmsBlock/identifier/footer%20links%20a%3Fb%23c', ['store_ids' => '1']],
            $this->requests[0]
        );
    }

    /**
     * A block identifier with a slash is searched (query string): Apache refuses "%2F" in the URL path
     *
     * @return void
     */
    public function testBlockIdentifierWithSlashIsSearched(): void
    {
        $items = [['id' => 5, 'identifier' => 'footer/links', 'store_id' => [1]], ['id' => 6, 'store_id' => [2]]];
        $helper = $this->createHelper(function () use ($items): array {
            return $this->success(['items' => $items, 'total_count' => 2]);
        }, 1);

        $this->assertSame($items, $helper->getDataByIdentifier('footer/links', 'Block', ['store_ids' => '1']));
        [$method, $endpoint, $params] = $this->requests[0];
        $this->assertSame(['GET', 'sync/cmsBlock/search'], [$method, $endpoint]);
        $this->assertSame('footer/links', $params['searchCriteria[filter_groups][0][filters][0][value]']);
        $this->assertArrayNotHasKey('store_ids', $params);

        // The items of every store view are filtered by the caller: no other request for "All Store Views"
        $helper = $this->createHelper(function () use ($items): array {
            return $this->success(['items' => $items, 'total_count' => 2]);
        }, 1);
        $result = $helper->getDataByIdentifierForStores('footer\\links', 'Block', [2]);
        $this->assertSame([$items[1]], $result['items']);
        $this->assertFalse($result['failed']);
    }

    /**
     * A widget identifier with a slash is found in the list of every remote instance, requested each time
     *
     * @return void
     */
    public function testWidgetIdentifierWithSlashIsFoundInTheList(): void
    {
        $items = [
            ['instance_id' => 1, 'identifier' => 'promo/top', 'store_ids' => '1'],
            ['instance_id' => 2, 'identifier' => 'other', 'store_ids' => '1'],
            ['instance_id' => 3, 'identifier' => 'promo/top', 'store_ids' => '2'],
        ];
        $helper = $this->createHelper(function () use ($items): array {
            return $this->success(['items' => $items]);
        }, 2);

        $this->assertSame([$items[0], $items[2]], $helper->getDataByIdentifier('promo/top', 'Widget'));
        $this->assertSame(['GET', 'sync/cmsWidget', []], $this->requests[0]);
        $this->assertSame([$items[2]], $helper->getDataByIdentifierForStores('promo/top', 'Widget', [2])['items']);

        $helper = $this->createHelper(function (): array {
            return $this->failure();
        }, 1);
        $this->assertFalse($helper->getDataByIdentifier('promo/top', 'Widget'));
    }

    /**
     * A failed request or an exception gives false, an exception is logged
     *
     * @return void
     */
    public function testFailedIdentifierRequestGivesFalse(): void
    {
        $helper = $this->createHelper(function (): array {
            return $this->failure();
        }, 1);
        $this->assertFalse($helper->getDataByIdentifier('footer', 'Widget'));

        $helper = $this->createHelper(static function (): array {
            throw new \RuntimeException('Connection refused');
        }, 1);
        $this->assertFalse($helper->getDataByIdentifier('footer', 'Block'));
        $this->assertSame(['Connection refused'], $this->logs['critical'] ?? []);

        // A success without an item list is a failure, not a missing remote item
        $helper = $this->createHelper(function (): array {
            return $this->success([]);
        }, 1);
        $this->assertFalse($helper->getDataByIdentifier('footer', 'Block'));
        $this->assertSame(['Unexpected answer of the remote Block identifier endpoint'], $this->logs['error'] ?? []);
    }

    /**
     * Pages are searched by identifier (every store view), not requested with the identifier endpoint
     *
     * @return void
     */
    public function testPageIsSearchedByIdentifier(): void
    {
        $items = [['id' => 2, 'store_id' => [1]], ['id' => 3, 'store_id' => [2]]];
        $helper = $this->createHelper(function () use ($items): array {
            return $this->success(['items' => $items, 'total_count' => 2]);
        }, 1);

        $this->assertSame($items, $helper->getDataByIdentifier('home', 'Page', ['store_ids' => '1']));
        [$method, $endpoint, $params] = $this->requests[0];
        $this->assertSame('GET', $method);
        $this->assertSame('sync/cmsPage/search', $endpoint);
        $this->assertSame('identifier', $params['searchCriteria[filter_groups][0][filters][0][field]']);
        $this->assertSame('home', $params['searchCriteria[filter_groups][0][filters][0][value]']);
        $this->assertSame('eq', $params['searchCriteria[filter_groups][0][filters][0][condition_type]']);
        $this->assertSame(ApiHelper::SEARCH_PAGE_SIZE, $params['searchCriteria[pageSize]']);
        $this->assertArrayNotHasKey('store_ids', $params);
    }

    /**
     * A page search with an empty item list gives an empty list; a failed or broken one, or an answer without item
     * list (proxy or maintenance page), gives false: a push must not create the page
     *
     * @return void
     */
    public function testPageSearchFailures(): void
    {
        $helper = $this->createHelper(function (): array {
            return $this->success(['items' => [], 'total_count' => 0]);
        }, 1);
        $this->assertSame([], $helper->getDataByIdentifier('home', 'Page'));

        $helper = $this->createHelper(function (): array {
            return $this->success(['total_count' => 0]);
        }, 1);
        $this->assertFalse($helper->getDataByIdentifier('home', 'Page'));
        $this->assertSame(['Unexpected answer of the remote page search'], $this->logs['error'] ?? []);

        $helper = $this->createHelper(function (): array {
            return $this->success(null);
        }, 1);
        $this->assertFalse($helper->getDataByIdentifier('home', 'Page'));

        $helper = $this->createHelper(function (): array {
            return $this->failure();
        }, 1);
        $this->assertFalse($helper->getDataByIdentifier('home', 'Page'));

        $helper = $this->createHelper(static function (): array {
            throw new \RuntimeException('Timeout');
        }, 1);
        $this->assertFalse($helper->getDataByIdentifier('home', 'Page'));
        $this->assertSame(['Timeout'], $this->logs['critical'] ?? []);
    }

    /**
     * The remote items of the requested store views are returned; items of other store views are left out
     *
     * @return void
     */
    public function testItemsOfRequestedStoreViewsAreReturned(): void
    {
        $helper = $this->createHelper(function (): array {
            return $this->success(['items' => [
                ['id' => 1, 'store_id' => ['3']],
                ['id' => 2, 'store_id' => ['2']],
                ['id' => 3, 'store_id' => [4, 1]],
            ]]);
        }, 1);

        $result = $helper->getDataByIdentifierForStores('footer', 'Block', ['1', '2']);

        $this->assertSame(
            [
                'items' => [['id' => 2, 'store_id' => ['2']], ['id' => 3, 'store_id' => [4, 1]]],
                'all_store_views' => false,
                'store_ids' => [1, 2],
                'failed' => false,
            ],
            $result
        );
        $this->assertSame(['store_ids' => '1,2'], $this->requests[0][2]);
    }

    /**
     * Widget store ids are a comma-separated string
     *
     * @return void
     */
    public function testWidgetStoreIdsStringIsMatched(): void
    {
        $widget = ['id' => 9, 'store_ids' => '2,5'];
        $helper = $this->createHelper(function () use ($widget): array {
            return $this->success(['items' => [$widget]]);
        }, 1);

        $result = $helper->getDataByIdentifierForStores('footer-widget', 'Widget', [5]);

        $this->assertSame([$widget], $result['items']);
        $this->assertFalse($result['all_store_views']);
    }

    /**
     * When the response already has the item of "All Store Views", it is used without another request
     *
     * @return void
     */
    public function testAllStoreViewsItemOfResponseIsUsed(): void
    {
        $allStoreViewsItem = ['id' => 7, 'store_id' => [0]];
        $helper = $this->createHelper(function () use ($allStoreViewsItem): array {
            return $this->success(['items' => [['id' => 6, 'store_id' => [3]], $allStoreViewsItem]]);
        }, 1);

        $result = $helper->getDataByIdentifierForStores('footer', 'Block', [1]);

        $this->assertSame(
            ['items' => [$allStoreViewsItem], 'all_store_views' => true, 'store_ids' => [1], 'failed' => false],
            $result
        );
    }

    /**
     * Without an item of the store views, the item of "All Store Views" is requested
     *
     * @return void
     */
    public function testAllStoreViewsItemIsRequestedAsFallback(): void
    {
        $allStoreViewsItem = ['id' => 7, 'store_id' => ['0']];
        $respond = function (string $method, string $endpoint, array $params) use ($allStoreViewsItem): array {
            return $this->success(['items' => $params['store_ids'] === '0' ? [$allStoreViewsItem] : []]);
        };
        $helper = $this->createHelper($respond, 2);

        $result = $helper->getDataByIdentifierForStores('footer', 'Block', [1, 2]);

        $this->assertSame(
            ['items' => [$allStoreViewsItem], 'all_store_views' => true, 'store_ids' => [1, 2], 'failed' => false],
            $result
        );
        $this->assertSame(['store_ids' => '0'], $this->requests[1][2]);
    }

    /**
     * Without any item of the store views nor of "All Store Views", nothing is found but nothing failed
     *
     * @return void
     */
    public function testNoItemFound(): void
    {
        $helper = $this->createHelper(function (string $method, string $endpoint, array $params): array {
            // An "All Store Views" request still answering items of a store view must not be taken
            return $this->success(['items' => $params['store_ids'] === '0' ? [['id' => 8, 'store_id' => [3]]] : []]);
        }, 2);

        $this->assertSame(
            ['items' => [], 'all_store_views' => false, 'store_ids' => [1], 'failed' => false],
            $helper->getDataByIdentifierForStores('footer', 'Block', [1])
        );
    }

    /**
     * A failed request is reported as failed, so a push does not create an item that may already exist
     *
     * @return void
     */
    public function testFailedRequestsAreReported(): void
    {
        $helper = $this->createHelper(function (): array {
            return $this->failure();
        }, 1);
        $result = $helper->getDataByIdentifierForStores('footer', 'Block', [1]);
        $this->assertTrue($result['failed']);
        $this->assertSame([], $result['items']);

        $helper = $this->createHelper(function (string $method, string $endpoint, array $params): array {
            return $params['store_ids'] === '0' ? $this->failure() : $this->success(['items' => []]);
        }, 2);
        $this->assertTrue($helper->getDataByIdentifierForStores('footer', 'Block', [1])['failed']);
    }

    /**
     * For my item of "All Store Views", the remote items of the other store views are returned when the remote
     * host has no item of "All Store Views", with the store views that the push must cover
     *
     * @return void
     */
    public function testAllStoreViewsFallsBackToOtherStoreViews(): void
    {
        $items = [['id' => 11, 'store_id' => [1]], ['id' => 12, 'store_id' => [2]]];
        $helper = $this->createHelper(function (string $method, string $endpoint, array $params) use ($items): array {
            if ($endpoint === 'store/storeViews') {
                return $this->success($this->storeViews());
            }

            return $this->success(['items' => $params['store_ids'] === '1,2' ? $items : []]);
        }, 3);

        $result = $helper->getDataByIdentifierForStores('footer', 'Block', [0]);

        $this->assertSame(
            ['items' => $items, 'all_store_views' => false, 'store_ids' => [1, 2], 'failed' => false],
            $result
        );
        $this->assertSame(
            ['sync/cmsBlock/identifier/footer', 'store/storeViews', 'sync/cmsBlock/identifier/footer'],
            array_column($this->requests, 1)
        );
    }

    /**
     * The remote store views are fetched once per sync run, until the cache is reset
     *
     * @return void
     */
    public function testRemoteStoreViewsAreFetchedOncePerRun(): void
    {
        $helper = $this->createHelper(function (string $method, string $endpoint): array {
            return $this->success($endpoint === 'store/storeViews' ? $this->storeViews() : ['items' => []]);
        }, 8);

        $this->assertSame([], $helper->getDataByIdentifierForStores('a', 'Block', [0])['items']);
        $this->assertSame([], $helper->getDataByIdentifierForStores('b', 'Block', [0])['items']);
        $helper->resetCache();
        $helper->getDataByIdentifierForStores('c', 'Block', [0]);

        $this->assertCount(2, array_keys(array_column($this->requests, 1), 'store/storeViews'));
    }

    /**
     * A failed request of the other store views is reported as failed
     *
     * @return void
     */
    public function testAllStoreViewsFallbackFailure(): void
    {
        $helper = $this->createHelper(function (string $method, string $endpoint, array $params): array {
            if ($endpoint === 'store/storeViews') {
                return $this->success($this->storeViews());
            }

            return $params['store_ids'] === '0' ? $this->success(['items' => []]) : $this->failure();
        }, 3);

        $result = $helper->getDataByIdentifierForStores('footer', 'Block', [0]);

        $this->assertTrue($result['failed']);
        $this->assertSame([], $result['items']);
    }

    /**
     * A failed request of the remote store views is a failure, not a missing remote item
     *
     * @return void
     */
    public function testFailedStoreViewsRequestForAllStoreViews(): void
    {
        $helper = $this->createHelper(function (string $method, string $endpoint): array {
            return $endpoint === 'store/storeViews' ? $this->failure() : $this->success(['items' => []]);
        }, 2);

        $result = $helper->getDataByIdentifierForStores('footer', 'Block', [0]);

        $this->assertSame([], $result['items']);
        $this->assertTrue($result['failed']);
    }

    /**
     * Pages: the search items are already the items of every store view, they are filtered without new request
     *
     * @return void
     */
    public function testPageSearchIgnoresStoreIds(): void
    {
        $search = [['id' => 1, 'store_id' => [1]], ['id' => 2, 'store_id' => [2]], ['id' => 3, 'store_id' => [9]]];
        $helper = $this->createHelper(function (string $method, string $endpoint) use ($search): array {
            return $this->success($endpoint === 'store/storeViews' ? $this->storeViews() : ['items' => $search]);
        }, 2);

        $result = $helper->getDataByIdentifierForStores('home', 'Page', [0]);

        $this->assertSame([$search[0], $search[1]], $result['items']);
        $this->assertSame([1, 2], $result['store_ids']);
        $this->assertSame(['sync/cmsPage/search', 'store/storeViews'], array_column($this->requests, 1));
    }

    /**
     * Pages of store views: the page of "All Store Views" of the search is the fallback, without new request
     *
     * @return void
     */
    public function testPageFallbackToAllStoreViewsWithoutNewRequest(): void
    {
        $allStoreViewsPage = ['id' => 4, 'store_id' => [0]];
        $helper = $this->createHelper(function () use ($allStoreViewsPage): array {
            return $this->success(['items' => [['id' => 3, 'store_id' => [2]], $allStoreViewsPage]]);
        }, 1);
        $result = $helper->getDataByIdentifierForStores('home', 'Page', [1]);
        $this->assertSame([$allStoreViewsPage], $result['items']);
        $this->assertTrue($result['all_store_views']);

        $helper = $this->createHelper(function (): array {
            return $this->success(['items' => [['id' => 3, 'store_id' => [2]]]]);
        }, 1);
        $this->assertSame(
            ['items' => [], 'all_store_views' => false, 'store_ids' => [1], 'failed' => false],
            $helper->getDataByIdentifierForStores('home', 'Page', [1])
        );
    }

    /**
     * Without other remote store view, my item of "All Store Views" has no remote item
     *
     * @return void
     */
    public function testAllStoreViewsWithoutOtherRemoteStoreView(): void
    {
        $helper = $this->createHelper(function (string $method, string $endpoint): array {
            return $this->success(
                $endpoint === 'store/storeViews' ? [['id' => 0, 'code' => 'admin']] : ['items' => []]
            );
        }, 2);

        $this->assertSame(
            ['items' => [], 'all_store_views' => false, 'store_ids' => [0], 'failed' => false],
            $helper->getDataByIdentifierForStores('footer', 'Block', [0])
        );
    }

    /**
     * The widget list is fetched in one request and cached
     *
     * @return void
     */
    public function testWidgetListIsCached(): void
    {
        $widgets = [['id' => 1], ['id' => 2]];
        $helper = $this->createHelper(function () use ($widgets): array {
            return $this->success(['items' => $widgets]);
        }, 1);

        $this->assertSame($widgets, $helper->getAllCms('Widget'));
        $this->assertSame($widgets, $helper->getAllCms('Widget'));
        $this->assertSame([['GET', 'sync/cmsWidget', []]], $this->requests);
    }

    /**
     * A failed widget list is empty and not cached
     *
     * @return void
     */
    public function testFailedWidgetListIsNotCached(): void
    {
        $helper = $this->createHelper(function (): array {
            return $this->failure();
        }, 2);

        $this->assertSame([], $helper->getAllCms('Widget'));
        $this->assertSame([], $helper->getAllCms('Widget'));
    }

    /**
     * A list that could not be fetched is reported as failed, unlike an empty remote list, until the next fetch
     *
     * @return void
     */
    public function testFailedListIsToldFromEmptyList(): void
    {
        // One response per request: failed widget list, empty widget list, failed block list
        $responses = [
            $this->failure('Error: 502 Bad Gateway'),
            $this->success(['items' => []]),
            $this->failure(),
        ];
        $helper = $this->createHelper(function () use (&$responses): array {
            return (array)array_shift($responses);
        }, 3);

        $this->assertFalse($helper->isAllCmsFailed('Widget'), 'Nothing fetched yet');
        $this->assertSame([], $helper->getAllCms('Widget'));
        $this->assertTrue($helper->isAllCmsFailed('Widget'));
        $this->assertFalse($helper->isAllCmsFailed('Block'), 'Per CMS type');
        $this->assertSame(['Cannot get remote Widget list: Error: 502 Bad Gateway'], $this->logs['error']);

        $helper->resetCache();
        $this->assertFalse($helper->isAllCmsFailed('Widget'), 'Forgotten with the cache');

        $this->assertSame([], $helper->getAllCms('Widget'));
        $this->assertFalse($helper->isAllCmsFailed('Widget'), 'Empty, but fetched');

        $this->assertSame([], $helper->getAllCms('Block'));
        $this->assertTrue($helper->isAllCmsFailed('Block'));
    }

    /**
     * Blocks and pages are fetched page by page until the total count, then cached until the cache is reset
     *
     * @return void
     */
    public function testBlockListIsPaginated(): void
    {
        $helper = $this->createHelper($this->paginatedResponder(150), 4);

        $blocks = $helper->getAllCms('Block');
        $this->assertCount(150, $blocks);
        $this->assertSame(range(1, 150), array_column($blocks, 'id'));
        $this->assertSame($blocks, $helper->getAllCms('Block'));

        $params = $this->requests[0][2];
        $this->assertSame('sync/cmsBlock/search', $this->requests[0][1]);
        $this->assertSame('identifier', $params['searchCriteria[filter_groups][0][filters][0][field]']);
        $this->assertSame('neq', $params['searchCriteria[filter_groups][0][filters][0][condition_type]']);
        $this->assertSame([1, 2], array_column(array_column($this->requests, 2), 'searchCriteria[currentPage]'));

        $helper->resetCache();
        $helper->getAllCms('Block');
        $this->assertCount(4, $this->requests);
    }

    /**
     * A full last page does not request an empty page after it
     *
     * @return void
     */
    public function testFullLastPageStopsPagination(): void
    {
        $helper = $this->createHelper($this->paginatedResponder(ApiHelper::SEARCH_PAGE_SIZE), 1);

        $this->assertCount(ApiHelper::SEARCH_PAGE_SIZE, $helper->getAllCms('Page'));
    }

    /**
     * A remote "Maximum Page Size" lower than the page size asked still gives the whole list
     *
     * @return void
     */
    public function testSmallerRemotePageSizeGetsEveryItem(): void
    {
        $helper = $this->createHelper($this->paginatedResponder(70, 30), 3);

        $this->assertSame(range(1, 70), array_column($helper->getAllCms('Block'), 'id'));
        $this->assertSame([1, 2, 3], array_column(array_column($this->requests, 2), 'searchCriteria[currentPage]'));
    }

    /**
     * A remote host that ignores the page number gives no list rather than a partial or repeated one
     *
     * @return void
     */
    public function testRemoteIgnoringPageNumberEmptiesTheList(): void
    {
        $paginated = $this->paginatedResponder(150);
        $helper = $this->createHelper(function (string $method, string $endpoint, array $params) use ($paginated) {
            return $paginated($method, $endpoint, ['searchCriteria[currentPage]' => 1] + $params);
        }, 2);

        $this->assertSame([], $helper->getAllCms('Block'));
        $this->assertTrue($helper->isAllCmsFailed('Block'));
        $this->assertSame(['Cannot get remote Block list: 100 of 150 items received'], $this->logs['error']);
    }

    /**
     * A failed page empties the whole list: it is never partial
     *
     * @return void
     */
    public function testFailedPageEmptiesTheList(): void
    {
        $paginated = $this->paginatedResponder(250);
        $helper = $this->createHelper(function (string $method, string $endpoint, array $params) use ($paginated) {
            return $params['searchCriteria[currentPage]'] === 2
                ? $this->failure('Error: 504 Gateway Timeout')
                : $paginated($method, $endpoint, $params);
        }, 2);

        $this->assertSame([], $helper->getAllCms('Block'));
        $this->assertSame(['Cannot get remote Block list, page 2: Error: 504 Gateway Timeout'], $this->logs['error']);

        $helper = $this->createHelper(static function (): array {
            throw new \RuntimeException('Connection reset');
        }, 1);
        $this->assertSame([], $helper->getAllCms('Block'));
        $this->assertSame(['Connection reset'], $this->logs['critical']);
    }

    /**
     * The remote items of the identifiers come from one "in" search, grouped by identifier
     *
     * @return void
     */
    public function testGetDataByIdentifiersGroupsByIdentifier(): void
    {
        $pages = [
            1 => [['identifier' => 'a', 'sync_hash' => 'h1'], ['identifier' => 'b', 'sync_hash' => 'h2']],
            2 => [['identifier' => 'a', 'sync_hash' => 'h3']],
        ];
        $helper = $this->createHelper(function (string $method, string $endpoint, array $params) use ($pages): array {
            return $this->success(['items' => $pages[$params['searchCriteria[currentPage]']], 'total_count' => 3]);
        }, 2);

        $result = $helper->getDataByIdentifiers('Page', ['a', 'b', 'a', '', 'c']);

        $this->assertSame(['a', 'b'], array_keys($result));
        $this->assertSame(['h1', 'h3'], array_column($result['a'], 'sync_hash'));
        $this->assertSame(['h2'], array_column($result['b'], 'sync_hash'));
        $params = $this->requests[0][2];
        $this->assertSame('sync/cmsPage/search', $this->requests[0][1]);
        $this->assertSame('in', $params['searchCriteria[filter_groups][0][filters][0][condition_type]']);
        $this->assertSame('a,b,c', $params['searchCriteria[filter_groups][0][filters][0][value]']);
    }

    /**
     * No identifier gives no item and no request
     *
     * @return void
     */
    public function testGetDataByIdentifiersWithoutIdentifier(): void
    {
        $helper = $this->createHelper(function (): array {
            return $this->failure();
        }, 0);

        $this->assertSame([], $helper->getDataByIdentifiers('Block', ['', '']));
    }

    /**
     * A failed page gives no list, never a partial one
     *
     * @return void
     */
    public function testGetDataByIdentifiersReturnsNullOnFailedPage(): void
    {
        $helper = $this->createHelper(function (): array {
            return $this->failure('Error: 504');
        }, 1);

        $this->assertNull($helper->getDataByIdentifiers('Block', ['a']));
        $this->assertSame(['Cannot get remote Block list, page 1: Error: 504'], $this->logs['error']);
    }

    /**
     * A transport exception gives no list (logged), it does not stop the run
     *
     * @return void
     */
    public function testGetDataByIdentifiersReturnsNullOnException(): void
    {
        $helper = $this->createHelper(static function (): array {
            throw new \RuntimeException('Connection reset');
        }, 1);

        $this->assertNull($helper->getDataByIdentifiers('Page', ['a']));
        $this->assertSame(['Connection reset'], $this->logs['critical']);
    }

    /**
     * A comma cannot be part of an "in" filter value: no request, no list
     *
     * @return void
     */
    public function testGetDataByIdentifiersLeavesOutCommaIdentifier(): void
    {
        $helper = $this->createHelper(function (): array {
            return $this->success(['items' => [['identifier' => 'a', 'sync_hash' => 'h1']], 'total_count' => 1]);
        }, 1);

        $result = $helper->getDataByIdentifiers('Page', ['a', 'b,c']);

        $this->assertSame(['a'], array_keys($result), 'the other identifiers are still compared');
        $this->assertSame('a', $this->requests[0][2]['searchCriteria[filter_groups][0][filters][0][value]']);
        $this->assertCount(1, $this->logs['info'], 'the identifier left out is logged');

        $helper = $this->createHelper(function (): array {
            return $this->failure();
        }, 0);
        $this->assertSame([], $helper->getDataByIdentifiers('Page', ['b,c']), 'nothing to request');
    }

    /**
     * Long identifier lists are searched in several requests, each below the maximum filter length
     *
     * @return void
     */
    public function testGetDataByIdentifiersSplitsLongLists(): void
    {
        $identifiers = [];
        for ($index = 0; $index < 60; $index++) {
            $identifiers[] = sprintf('%s-%02d', str_repeat('x', 60), $index);
        }
        $helper = $this->createHelper(function (string $method, string $endpoint, array $params): array {
            $values = explode(',', $params['searchCriteria[filter_groups][0][filters][0][value]']);
            $items = array_map(static function (string $identifier): array {
                return ['identifier' => $identifier, 'sync_hash' => 'h-' . $identifier];
            }, $values);

            return $this->success(['items' => $items, 'total_count' => count($items)]);
        }, 2);

        $result = $helper->getDataByIdentifiers('Page', $identifiers);

        $this->assertSame($identifiers, array_keys($result), 'the results of every request are merged');
        foreach ($this->requests as $request) {
            $this->assertLessThanOrEqual(
                ApiHelper::IDENTIFIERS_FILTER_MAX_LENGTH,
                strlen($request[2]['searchCriteria[filter_groups][0][filters][0][value]'])
            );
        }
    }

    /**
     * Widgets have no search endpoint: the whole list is used, and a failed list gives null
     *
     * @return void
     */
    public function testGetDataByIdentifiersWidgetUsesFullList(): void
    {
        $widgets = [['identifier' => 'w1', 'sync_hash' => 'x'], ['identifier' => 'w2'], ['identifier' => 'w3']];
        $helper = $this->createHelper(function () use ($widgets): array {
            return $this->success(['items' => $widgets]);
        }, 1);

        $result = $helper->getDataByIdentifiers('Widget', ['w1', 'w2']);

        $this->assertSame(['w1', 'w2'], array_keys($result));
        $this->assertSame([$widgets[0]], $result['w1']);
        $this->assertSame('sync/cmsWidget', $this->requests[0][1]);

        $helper = $this->createHelper(function (): array {
            return $this->failure();
        }, 1);
        $this->assertNull($helper->getDataByIdentifiers('Widget', ['w1']));
    }

    /**
     * getAllCms() keeps returning the whole list through the shared paging, and its failure flag
     *
     * @return void
     */
    public function testGetAllCmsStillReturnsWholeList(): void
    {
        $helper = $this->createHelper($this->paginatedResponder(120), 2);

        $this->assertSame(range(1, 120), array_column($helper->getAllCms('Page'), 'id'));
        $this->assertFalse($helper->isAllCmsFailed('Page'));
    }

    /**
     * Store info is indexed by code by default, or by the given key
     *
     * @return void
     */
    public function testStoreInfoIsIndexed(): void
    {
        $helper = $this->createHelper(function (): array {
            return $this->success($this->storeViews());
        }, 2);

        $byCode = $helper->requestStoreInfo();
        $this->assertSame(['admin', 'en', 'fr'], array_keys($byCode));
        $this->assertSame(2, $byCode['fr']['id']);
        $this->assertSame([0, 1, 2], array_keys($helper->requestStoreInfo('storeViews', ApiHelper::TYPE_ID)));

        $helper = $this->createHelper(function (): array {
            return $this->success([['id' => 1, 'code' => 'base']]);
        }, 1);
        $this->assertSame(['base'], array_keys($helper->requestStoreInfo(ApiHelper::REQUEST_STORE_WEBSITE)));
        $this->assertSame('store/websites', $this->requests[0][1]);
    }

    /**
     * Store info is empty when the request fails or throws
     *
     * @return void
     */
    public function testStoreInfoFailures(): void
    {
        $helper = $this->createHelper(function (): array {
            return $this->failure();
        }, 1);
        $this->assertSame([], $helper->requestStoreInfo());

        $helper = $this->createHelper(static function (): array {
            throw new \RuntimeException('DNS failure');
        }, 1);
        $this->assertSame([], $helper->requestStoreInfo());
        $this->assertSame(['DNS failure'], $this->logs['critical']);
    }

    /**
     * The remote sync configs are a JSON string, decoded; empty on failure
     *
     * @return void
     */
    public function testCmsSyncConfigs(): void
    {
        $helper = $this->createHelper(function (): array {
            return $this->success('{"sync_media":"1","media_type":"jpg,png"}');
        }, 1);
        $this->assertSame(['sync_media' => '1', 'media_type' => 'jpg,png'], $helper->getCmsSyncConfigs());
        $this->assertSame('sync/configs', $this->requests[0][1]);
        $this->assertSame('', $helper->getCmsSyncConfigsError());

        $helper = $this->createHelper(function (): array {
            return ['success' => false, 'data' => [], 'message' => 'Error: 401 Not allowed'];
        }, 1);
        $this->assertSame([], $helper->getCmsSyncConfigs());
        $this->assertSame('Error: 401 Not allowed', $helper->getCmsSyncConfigsError(), 'the reason is kept');

        $helper = $this->createHelper(static function (): array {
            throw new \RuntimeException('Timeout');
        }, 1);
        $this->assertSame([], $helper->getCmsSyncConfigs());
        $this->assertSame(['Timeout'], $this->logs['critical']);
        $this->assertSame('the remote host cannot be reached (Timeout)', $helper->getCmsSyncConfigsError());

        foreach (['null' => null, 'array' => ['a' => 1], 'not json' => '<html>'] as $case => $data) {
            $helper = $this->createHelper(static function () use ($data): array {
                return ['success' => true, 'data' => $data, 'message' => ''];
            }, 1);
            $this->assertSame([], $helper->getCmsSyncConfigs(), $case);
            $this->assertSame('unexpected answer of the remote host', $helper->getCmsSyncConfigsError(), $case);
        }
    }

    /**
     * Helper whose API connection answers with the given responder and records the requests and logs
     *
     * @param callable $responder function (string $method, string $endpoint, array $params): array
     * @param int $expectedRequests
     * @return ApiHelper
     */
    private function createHelper(callable $responder, int $expectedRequests): ApiHelper
    {
        $this->requests = [];
        $this->logs = [];
        $api = $this->createMock(ApiConnection::class);
        $api->expects($this->exactly($expectedRequests))->method('request')->willReturnCallback(
            function ($method = 'GET', $endpoint = null, $params = []) use ($responder) {
                $this->requests[] = [(string)$method, (string)$endpoint, (array)$params];

                return $responder((string)$method, (string)$endpoint, (array)$params);
            }
        );
        $logger = $this->createStub(LoggerInterface::class);
        foreach (['critical', 'error', 'warning', 'info'] as $level) {
            $logger->method($level)->willReturnCallback(function ($message) use ($level): void {
                $this->logs[$level][] = (string)$message;
            });
        }

        return new ApiHelper($api, $logger);
    }

    /**
     * Responder of a remote list of the given size, answered by pages
     *
     * @param int $total
     * @param int $maxPageSize Remote "Maximum Page Size" lower than the page size asked (0: none)
     * @return callable
     */
    private function paginatedResponder(int $total, int $maxPageSize = 0): callable
    {
        return function (string $method, string $endpoint, array $params) use ($total, $maxPageSize): array {
            $size = $maxPageSize ?: $params['searchCriteria[pageSize]'];
            $first = ($params['searchCriteria[currentPage]'] - 1) * $size + 1;
            $ids = $first > $total ? [] : range($first, min($total, $first + $size - 1));

            return $this->success([
                'items' => array_map(static function (int $id): array {
                    return ['id' => $id];
                }, $ids),
                'total_count' => $total,
            ]);
        };
    }

    /**
     * Remote store views: admin (0), en (1), fr (2)
     *
     * @return array
     */
    private function storeViews(): array
    {
        return [['id' => 0, 'code' => 'admin'], ['id' => 1, 'code' => 'en'], ['id' => 2, 'code' => 'fr']];
    }

    /**
     * Successful API response
     *
     * @param mixed $data
     * @return array
     */
    private function success($data): array
    {
        return ['success' => true, 'data' => $data, 'message' => ''];
    }

    /**
     * Failed API response
     *
     * @param string $message
     * @return array
     */
    private function failure(string $message = 'Error: 500'): array
    {
        return ['success' => false, 'data' => [], 'message' => $message];
    }
}
