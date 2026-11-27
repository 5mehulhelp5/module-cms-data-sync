<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2025 Sutunam https://www.sutunam.com/
 */

declare(strict_types=1);

namespace Sutunam\CmsDataSync\Test\Unit\Model\Processors\Cms;

use Sutunam\CmsDataSync\Helper\ApiHelper;
use Sutunam\CmsDataSync\Model\SyncResultLogger;

/**
 * Tests of pull() and pullAll() shared by the Block and Page processors
 *
 * Used by the test cases that extend BlockPageTestCase.
 */
trait BlockPagePullTestsTrait
{
    /**
     * An item that cannot be loaded is not pulled
     *
     * @return void
     */
    public function testPullFailsWhenItemCannotBeLoaded(): void
    {
        $result = $this->processor->pull('999');

        $this->assertFalse($result['success']);
        $this->assertSame($this->msg('load_failed'), $this->text($result, 'error_message'));
        $this->assertSame([], $this->lookupCalls);
    }

    /**
     * An item of store views that the remote host does not have is not pulled
     *
     * @return void
     */
    public function testPullFailsWhenNoStoreViewIsOnRemoteHost(): void
    {
        $this->addLocalItem(10, [3]);

        $result = $this->processor->pull('10');

        $this->assertFalse($result['success']);
        $this->assertSame($this->msg('scope_mismatch'), $this->text($result, 'error_message'));
        $this->assertSame([], $this->lookupCalls, 'The remote host is not asked');
        $this->assertSame('Local content', $this->local(10)->getData('content'));
    }

    /**
     * When the remote store views cannot be fetched, the pull reports a connection error, not a scope mismatch
     *
     * @return void
     */
    public function testPullReportsConnectionErrorWhenRemoteStoreViewsFail(): void
    {
        $this->remoteStoreViewsFailed = true;
        $this->buildProcessor();
        $this->addLocalItem(10, [1]);

        $result = $this->processor->pull('10');

        $this->assertFalse($result['success']);
        $this->assertSame(
            'Cannot get the store views from remote host ' . self::SITE_NAME
            . ' (no answer or an error, see var/log/cms-sync.log)',
            $this->text($result, 'error_message')
        );
        $this->assertSame([], $this->lookupCalls, 'The remote items are not asked');
        $this->assertSame('Local content', $this->local(10)->getData('content'));
    }

    /**
     * When the remote items cannot be asked, the pull reports a connection error, not a missing remote item
     *
     * @return void
     */
    public function testPullReportsConnectionErrorWhenRemoteItemsCannotBeAsked(): void
    {
        $this->addLocalItem(10, [1]);
        $this->remoteLookup['footer'] = ['failed' => true];

        $result = $this->processor->pull('10');

        $this->assertFalse($result['success']);
        $this->assertSame(
            $this->msg('lookup_failed', 'footer', self::SITE_NAME),
            $this->text($result, 'error_message')
        );
        $this->assertSame('Local content', $this->local(10)->getData('content'));
    }

    /**
     * Without a remote item of the identifier, the item is not changed
     *
     * @return void
     */
    public function testPullFailsWithoutRemoteItem(): void
    {
        $this->addLocalItem(10, [1, 2]);

        $result = $this->processor->pull('10');

        $this->assertFalse($result['success']);
        $this->assertSame($this->msg('no_remote_item', 'footer'), $this->text($result, 'error_message'));
        $this->assertSame(
            [['identifier' => 'footer', 'store_ids' => [11, 12]]],
            $this->lookupCalls,
            'The remote items of the mapped remote store views are asked'
        );
        $this->assertSame('Local content', $this->local(10)->getData('content'));
    }

    /**
     * Among several remote items, only the one of exactly the same store views is pulled
     *
     * @return void
     */
    public function testPullPicksRemoteItemOfSameStoreViews(): void
    {
        $cases = [
            'one remote item of the same store views' => [
                [$this->remoteItem(55, ['default']), $this->remoteItem(56, ['default', 'fr'])],
                56,
            ],
            'no remote item of the same store views' => [
                [$this->remoteItem(55, ['default']), $this->remoteItem(57, ['fr'])],
                null,
            ],
        ];
        foreach ($cases as $case => [$remoteItems, $expectedRemoteId]) {
            $this->resetWorld();
            $this->buildProcessor();
            $this->addLocalItem(10, [1, 2]);
            $this->remoteLookup['footer'] = ['items' => $remoteItems];

            $result = $this->processor->pull('10');

            if ($expectedRemoteId === null) {
                $this->assertFalse($result['success'], $case);
                $this->assertSame($this->msg('ambiguous', 'footer'), $this->text($result, 'error_message'), $case);
                $this->assertSame('Local content', $this->local(10)->getData('content'), $case);
                continue;
            }
            $this->assertTrue($result['success'], $case);
            $this->assertSame(
                'Remote content ' . $expectedRemoteId . ' ' . self::LOCAL_URL . 'img.png',
                $this->local(10)->getData('content'),
                $case
            );
            $this->assertSame([1, 2], $this->storesOf(10), $case);
        }
    }

    /**
     * A remote item of "All Store Views" only gives its content: the item keeps its store views
     *
     * @return void
     */
    public function testPullFromAllStoreViewsRemoteItemKeepsLocalStoreViews(): void
    {
        $this->addLocalItem(10, [1]);
        $this->remoteLookup['footer'] = [
            'items' => [$this->remoteItem(77, ['admin'])],
            'all_store_views' => true,
        ];

        $result = $this->processor->pull('10');

        $this->assertTrue($result['success']);
        $this->assertSame('updated', $result['type'] ?? null, 'a pull updates my item');
        $this->assertSame($this->msg('pull_success', 'footer'), $this->text($result, 'success_message'));
        $this->assertSame([1], $this->storesOf(10));
        $this->assertSame('Remote title 77', $this->local(10)->getData('title'));
        $this->assertSame(10, (int)$this->local(10)->getId(), 'The item keeps its ID');
    }

    /**
     * With overwrite, the item gets the store views of the remote item, and keeps the ones unknown to the remote host
     *
     * @return void
     */
    public function testPullWithOverwriteTakesStoreViewsOfRemoteItem(): void
    {
        $cases = [
            'store views added' => [[1], [1, 2]],
            'local store view unknown to the remote host kept' => [[1, 3], [1, 2, 3]],
        ];
        foreach ($cases as $case => [$localStores, $expectedStores]) {
            $this->resetWorld();
            $this->buildProcessor();
            $this->addLocalItem(10, $localStores);
            $this->remoteLookup['footer'] = ['items' => [$this->remoteItem(55, ['default', 'fr'])]];

            $result = $this->processor->pull('10');

            $this->assertTrue($result['success'], $case);
            $this->assertSame($expectedStores, $this->storesOf(10), $case);
        }
    }

    /**
     * With overwrite, the item does not take the store views that another item of the identifier uses
     *
     * @return void
     */
    public function testPullWithOverwriteKeepsStoreViewsUsedByAnotherItem(): void
    {
        $this->addLocalItem(10, [1]);
        $this->addLocalItem(11, [2], ['content' => 'Other content']);
        $this->remoteLookup['footer'] = ['items' => [$this->remoteItem(55, ['default', 'fr'])]];

        $result = $this->processor->pull('10');

        $this->assertTrue($result['success']);
        $this->assertSame([1], $this->storesOf(10));
        $this->assertSame([2], $this->storesOf(11));
        $this->assertSame('Other content', $this->local(11)->getData('content'));
    }

    /**
     * With overwrite, an item pulled from a remote item of fewer store views gets the remote store views
     *
     * @return void
     */
    public function testPullWithOverwriteTakesFewerStoreViewsOfRemoteItem(): void
    {
        $this->addLocalItem(10, [1, 2]);
        $this->remoteLookup['footer'] = ['items' => [$this->remoteItem(55, ['default'])]];

        $result = $this->processor->pull('10');

        $this->assertTrue($result['success']);
        $this->assertSame([1], $this->storesOf(10));
    }

    /**
     * With overwrite, a store view that the remote host does not have is kept, as when the remote item has more
     *
     * @return void
     */
    public function testPullWithOverwriteKeepsLocalStoreViewUnknownToRemoteHost(): void
    {
        $this->addLocalItem(10, [1, 3]);
        $this->remoteLookup['footer'] = ['items' => [$this->remoteItem(55, ['default'])]];

        $result = $this->processor->pull('10');

        $this->assertTrue($result['success']);
        $this->assertSame([1, 3], $this->storesOf(10));
    }

    /**
     * Without overwrite, the item keeps its store views
     *
     * @return void
     */
    public function testPullWithoutOverwriteKeepsStoreViews(): void
    {
        $this->overwrite = false;
        $this->addLocalItem(10, [1]);
        $this->remoteLookup['footer'] = ['items' => [$this->remoteItem(55, ['default', 'fr'])]];

        $result = $this->processor->pull('10');

        $this->assertTrue($result['success']);
        $this->assertSame([1], $this->storesOf(10));
        $this->assertSame('Remote title 55', $this->local(10)->getData('title'));
    }

    /**
     * The URL of the remote host is replaced with the local one in the pulled content
     *
     * @return void
     */
    public function testPullReplacesRemoteDomain(): void
    {
        $this->addLocalItem(10, [1]);
        $this->remoteLookup['footer'] = ['items' => [$this->remoteItem(55, ['default'])]];

        $this->processor->pull('10');

        $this->assertSame(
            'Remote content 55 ' . self::LOCAL_URL . 'img.png',
            $this->local(10)->getData('content')
        );
    }

    /**
     * The media of the content are synced only when the media sync is enabled
     *
     * @return void
     */
    public function testPullSyncsMediaOnlyWhenEnabled(): void
    {
        foreach ([true, false] as $syncMedia) {
            $this->resetWorld();
            $this->buildProcessor();
            $this->syncMedia = $syncMedia;
            $this->addLocalItem(10, [1]);
            $this->remoteLookup['footer'] = ['items' => [$this->remoteItem(55, ['default'])]];

            $result = $this->processor->pull('10');

            $case = $syncMedia ? 'media sync enabled' : 'media sync disabled';
            $this->assertTrue($result['success'], $case);
            $expected = ['content' => 'Remote content 55 ' . self::LOCAL_URL . 'img.png'];
            $this->assertSame(
                $syncMedia ? [$expected] : [],
                $this->mediaCalls,
                $case
            );
        }
    }

    /**
     * A failed save is reported with its reason
     *
     * @return void
     */
    public function testPullReportsSaveException(): void
    {
        $this->addLocalItem(10, [1]);
        $this->saveFailures = [10];
        $this->remoteLookup['footer'] = ['items' => [$this->remoteItem(55, ['default'])]];

        $result = $this->processor->pull('10');

        $this->assertFalse($result['success']);
        $this->assertSame('Save failed for 10', $this->text($result, 'error_message'));
        $this->assertSame('Local content', $this->local(10)->getData('content'));
    }

    /**
     * "Pull All" without remote item reports it
     *
     * @return void
     */
    public function testPullAllWithoutRemoteItems(): void
    {
        $result = $this->processor->pullAll();

        $this->assertCounters($result, 0, 0, 0, 0);
        $this->assertSame($this->msg('none_on_remote', self::SITE_NAME), $this->text($result, 'error_message'));
    }

    /**
     * "Pull All" tells a remote host that could not be asked from a remote host without items
     *
     * @return void
     */
    public function testPullAllReportsRemoteListThatCannotBeFetched(): void
    {
        $this->remoteAllFailed = true;

        $result = $this->processor->pullAll();

        $this->assertCounters($result, 0, 0, 0, 0);
        $this->assertSame($this->msg('list_failed', self::SITE_NAME), $this->text($result, 'error_message'));
    }

    /**
     * "Pull All" ignores a remote item of store views that the local host does not have
     *
     * @return void
     */
    public function testPullAllSkipsRemoteItemsOfUnmappedStoreViews(): void
    {
        $this->remoteAll = [$this->remoteItem(55, ['en'])];

        $result = $this->processor->pullAll();

        $this->assertCounters($result, 0, 0, 0, 0);
        $this->assertSame([], $this->localItems);
        $this->assertSame([], $this->recorded->records);
    }

    /**
     * "Pull All" updates the item that matches a remote item, from that remote item
     *
     * @return void
     */
    public function testPullAllUpdatesExistingItem(): void
    {
        $this->addLocalItem(10, [1]);
        $this->remoteAll = [$this->remoteItem(55, ['default'])];

        $result = $this->processor->pullAll();

        $this->assertCounters($result, 1, 0, 0, 0);
        $this->assertStringContainsString(
            $this->msg('pull_line', 10, 'Update successfully'),
            $this->text($result, 'success_message')
        );
        $this->assertSame('Remote title 55', $this->local(10)->getData('title'));
        $this->assertSame([], $this->lookupCalls, 'The remote item is not searched again');
        $records = $this->recordedOf('result');
        $this->assertCount(1, $records);
        $this->assertSame(10, $records[0]['id']);
        $this->assertSame(ApiHelper::REQUEST_SYNC_TYPE_PULL, $records[0]['action']);
        $this->assertSame(SyncResultLogger::STATUS_SYNCED, $records[0]['status']);
        $this->assertSame([], $this->createdItems());
    }

    /**
     * "Pull All" updates each item from the remote item of its store view when the remote host splits it
     *
     * @return void
     */
    public function testPullAllUpdatesItemsFromRemoteItemsOfTheirStoreViews(): void
    {
        $this->addLocalItem(10, [1]);
        $this->addLocalItem(11, [2]);
        $this->remoteAll = [$this->remoteItem(55, ['default']), $this->remoteItem(56, ['fr'])];

        $result = $this->processor->pullAll();

        $this->assertCounters($result, 2, 0, 0, 0);
        $this->assertSame('Remote title 55', $this->local(10)->getData('title'));
        $this->assertSame('Remote title 56', $this->local(11)->getData('title'));
        $this->assertSame([1], $this->storesOf(10));
        $this->assertSame([2], $this->storesOf(11));
    }

    /**
     * "Pull All" without overwrite skips the existing item, records it, and creates one for the unused store views
     *
     * @return void
     */
    public function testPullAllSkipsExistingItemWhenOverwriteDisabled(): void
    {
        $this->overwrite = false;
        $this->addLocalItem(10, [1]);
        $this->remoteAll = [$this->remoteItem(55, ['default', 'fr'])];

        $result = $this->processor->pullAll();

        $this->assertCounters($result, 0, 1, 0, 1);
        $this->assertStringContainsString(
            $this->msg('pull_line', 10, 'Skip - Overwrite disabled'),
            $this->text($result, 'notice_message')
        );
        $this->assertSame('Local content', $this->local(10)->getData('content'));
        $created = $this->createdItems();
        $this->assertCount(1, $created);
        $this->assertSame([2], $this->storesOf((int)array_key_first($created)));
    }

    /**
     * "Pull All" with remote items of store views and my item of "All Store Views": my item gets the content of the
     * first remote item and keeps "All Store Views" (my store views missing on the remote host keep it), no item
     * is created next to it
     *
     * @return void
     */
    public function testPullAllStoreViewRemoteItemsUpdateAllStoreViewsItem(): void
    {
        $this->addLocalItem(10, [0]);
        $this->remoteAll = [$this->remoteItem(55, ['default']), $this->remoteItem(56, ['fr'])];

        $result = $this->processor->pullAll();

        $this->assertCounters($result, 1, 0, 0, 0);
        $this->assertSame('Remote title 55', $this->local(10)->getData('title'));
        $this->assertSame([0], $this->storesOf(10));
        $this->assertSame([], $this->createdItems());
    }

    /**
     * "Pull All" without overwrite: my item of "All Store Views" is skipped once (first remote item of store views),
     * and no item is created for store views it already has
     *
     * @return void
     */
    public function testPullAllStoreViewRemoteItemsWithoutOverwriteKeepAllStoreViewsItem(): void
    {
        $this->overwrite = false;
        $this->addLocalItem(10, [0]);
        $this->remoteAll = [$this->remoteItem(55, ['default']), $this->remoteItem(56, ['fr'])];

        $result = $this->processor->pullAll();

        $this->assertCounters($result, 0, 0, 0, 1);
        $this->assertSame('Local content', $this->local(10)->getData('content'));
        $this->assertSame([0], $this->storesOf(10));
        $this->assertSame([], $this->createdItems());
    }

    /**
     * "Pull All" does not create an item next to my item of "All Store Views" when its pull failed
     *
     * @return void
     */
    public function testPullAllDoesNotCreateItemNextToAllStoreViewsItemWhosePullFailed(): void
    {
        $this->saveFailures = [10];
        $this->addLocalItem(10, [0]);
        $this->remoteAll = [$this->remoteItem(55, ['default'])];

        $result = $this->processor->pullAll();

        $this->assertCounters($result, 0, 0, 1, 0);
        $this->assertSame([0], $this->storesOf(10));
        $this->assertSame([], $this->createdItems());
    }

    /**
     * "Pull All" without any item of the identifier creates one item per remote item of store views
     *
     * @return void
     */
    public function testPullAllCreatesItemPerRemoteStoreViewItemWithoutLocalItem(): void
    {
        $this->remoteAll = [$this->remoteItem(55, ['default']), $this->remoteItem(56, ['fr'])];

        $result = $this->processor->pullAll();

        $this->assertCounters($result, 0, 2, 0, 0);
        $this->assertSame([self::FIRST_NEW_ID, self::FIRST_NEW_ID + 1], array_keys($this->createdItems()));
        $this->assertSame([1], $this->storesOf(self::FIRST_NEW_ID));
        $this->assertSame([2], $this->storesOf(self::FIRST_NEW_ID + 1));
    }

    /**
     * "Pull All" creates an item for the store views of a remote item that have no item of its identifier
     *
     * @return void
     */
    public function testPullAllCreatesItemForUnusedStoreViews(): void
    {
        $this->syncMedia = true;
        $this->remoteAll = [$this->remoteItem(55, ['default', 'fr'])];

        $result = $this->processor->pullAll();

        $this->assertCounters($result, 0, 1, 0, 0);
        $this->assertSame([self::FIRST_NEW_ID], array_keys($this->localItems));
        $created = $this->local(self::FIRST_NEW_ID);
        $this->assertSame([1, 2], $this->storesOf(self::FIRST_NEW_ID));
        $this->assertSame('footer', $created->getData('identifier'));
        $this->assertSame('Remote content 55 ' . self::LOCAL_URL . 'img.png', $created->getData('content'));
        $this->assertFalse($created->hasData('id'), 'The remote ID is not saved');
        $this->assertStringContainsString(
            $this->msg('pull_line', self::FIRST_NEW_ID, 'Create successfully'),
            $this->text($result, 'success_message')
        );
        $this->assertSame([['content' => $created->getData('content')]], $this->mediaCalls);
        $records = $this->recordedOf('result');
        $this->assertCount(1, $records);
        $this->assertSame(self::FIRST_NEW_ID, $records[0]['id']);
        $this->assertSame(['success' => true, 'type' => 'created'], $records[0]['response']);
    }

    /**
     * "Pull All" does not create a second item for the store views that the pull of an item just added to it
     *
     * @return void
     */
    public function testPullAllDoesNotCreateItemForStoreViewsTakenByPull(): void
    {
        $this->addLocalItem(10, [1]);
        $this->remoteAll = [$this->remoteItem(55, ['default', 'fr'])];

        $result = $this->processor->pullAll();

        $this->assertCounters($result, 1, 0, 0, 0);
        $this->assertSame([1, 2], $this->storesOf(10));
        $this->assertSame([], $this->createdItems());
    }

    /**
     * "Pull All" reports a new item that could not be saved as not created
     *
     * @return void
     */
    public function testPullAllRecordsNotCreatedItemWhenSaveFails(): void
    {
        $this->saveFailures = ['new'];
        $this->remoteAll = [$this->remoteItem(55, ['default', 'fr'])];

        $result = $this->processor->pullAll();

        $this->assertCounters($result, 0, 0, 1, 0);
        $this->assertStringContainsString(
            $this->msg('create_failed_line', 'Save failed for new'),
            $this->text($result, 'error_message')
        );
        $this->assertSame([], $this->localItems);
        $this->assertSame([], $this->recordedOf('result'));
        $notCreated = $this->recordedOf('notCreated');
        $this->assertCount(1, $notCreated);
        $this->assertSame('footer', $notCreated[0]['identifier']);
        $this->assertSame(['default', 'fr'], $notCreated[0]['store_codes']);
        $this->assertSame('Save failed for new', $notCreated[0]['message']);
    }

    /**
     * "Pull All" reports a new item saved before a failure (media) as created with the error: it exists, it is
     * not counted as failed, so the bulk operation is not retried for it
     *
     * @return void
     */
    public function testPullAllRecordsCreatedItemWhenWorkAfterSaveFails(): void
    {
        $this->syncMedia = true;
        $this->mediaFailure = true;
        $this->remoteAll = [$this->remoteItem(55, ['default'])];

        $result = $this->processor->pullAll();

        $this->assertCounters($result, 0, 1, 0, 0);
        $this->assertSame([self::FIRST_NEW_ID], array_keys($this->localItems));
        $this->assertSame([], $this->recordedOf('notCreated'));
        $records = $this->recordedOf('result');
        $this->assertCount(1, $records);
        $this->assertSame(self::FIRST_NEW_ID, $records[0]['id']);
        $this->assertSame(
            ['success' => true, 'type' => 'created', 'error_message' => 'Media failed'],
            $records[0]['response']
        );
        $this->assertSame(SyncResultLogger::STATUS_WARNING, $records[0]['status']);
    }

    /**
     * "Pull All" counts an existing item that fails to save as failed, and goes on with the next ones
     *
     * @return void
     */
    public function testPullAllCountsFailedPullOfExistingItem(): void
    {
        $this->addLocalItem(10, [1]);
        $this->addLocalItem(11, [1], ['identifier' => 'header']);
        $this->saveFailures = [10];
        $this->remoteAll = [
            $this->remoteItem(55, ['default']),
            $this->remoteItem(56, ['default'], ['identifier' => 'header']),
        ];

        $result = $this->processor->pullAll();

        $this->assertCounters($result, 1, 0, 1, 0);
        $this->assertStringContainsString(
            $this->msg('pull_line', 10, 'Save failed for 10'),
            $this->text($result, 'error_message')
        );
        $this->assertSame('Remote title 56', $this->local(11)->getData('title'));
        $this->assertSame([], $this->createdItems(), 'No item is created for the store view of the failed item');
        $statuses = array_column($this->recordedOf('result'), 'status', 'id');
        $this->assertSame([10 => SyncResultLogger::STATUS_FAILED, 11 => SyncResultLogger::STATUS_SYNCED], $statuses);
    }

    /**
     * "Pull All" with a remote item of "All Store Views": the local items of store views get its content only
     *
     * @return void
     */
    public function testPullAllAllStoreViewsRemoteItemUpdatesContentOfStoreViewItems(): void
    {
        $this->addLocalItem(10, [1]);
        $this->addLocalItem(11, [2]);
        $this->remoteAll = [$this->remoteItem(77, ['admin'])];

        $result = $this->processor->pullAll();

        $this->assertCounters($result, 2, 0, 0, 0);
        foreach ([10 => [1], 11 => [2]] as $id => $stores) {
            $this->assertSame('Remote title 77', $this->local($id)->getData('title'), 'Item ' . $id);
            $this->assertSame($stores, $this->storesOf($id), 'Item ' . $id . ' keeps its store views');
        }
        $this->assertSame([], $this->createdItems(), 'No item of "All Store Views" is created');
        $this->assertSame([], $this->lookupCalls);
        $this->assertSame([10, 11], $this->recordedIds('result'));
    }

    /**
     * "Pull All" with a remote item of "All Store Views" skips a local item of store views unknown to the remote host,
     * and creates an item only for the store views of the remote host without an item of this identifier
     *
     * @return void
     */
    public function testPullAllAllStoreViewsRemoteItemSkipsStoreViewsMissingOnRemoteHost(): void
    {
        $this->addLocalItem(10, [1]);
        $this->addLocalItem(11, [3]);
        $this->remoteAll = [$this->remoteItem(77, ['admin'])];

        $result = $this->processor->pullAll();

        $this->assertCounters($result, 1, 1, 0, 1);
        $this->assertStringContainsString(
            $this->msg('pull_line', 11, $this->msg('skip_no_store')),
            $this->text($result, 'notice_message')
        );
        $this->assertSame('Local content', $this->local(11)->getData('content'));
        $this->assertSame([3], $this->storesOf(11));
        $this->assertSame('Remote title 77', $this->local(10)->getData('title'));
        $this->assertSame([1], $this->storesOf(10));
        $created = $this->createdItems();
        $this->assertCount(1, $created);
        $this->assertSame([2], $this->storesOf((int)array_key_first($created)), 'Created for "fr" only');
    }

    /**
     * "Pull All" with a remote item of "All Store Views" leaves a local item to the remote item of its store view
     *
     * @return void
     */
    public function testPullAllAllStoreViewsRemoteItemLeavesItemsCoveredByTheirRemoteItem(): void
    {
        $orders = [
            '"All Store Views" first' => [77, 56],
            'store view first' => [56, 77],
        ];
        foreach ($orders as $case => $order) {
            $this->resetWorld();
            $this->buildProcessor();
            $this->addLocalItem(10, [1]);
            $this->addLocalItem(11, [2]);
            $remoteItems = [77 => $this->remoteItem(77, ['admin']), 56 => $this->remoteItem(56, ['fr'])];
            $this->remoteAll = [$remoteItems[$order[0]], $remoteItems[$order[1]]];

            $result = $this->processor->pullAll();

            $this->assertCounters($result, 2, 0, 0, 0, $case);
            $this->assertSame('Remote title 77', $this->local(10)->getData('title'), $case);
            $this->assertSame('Remote title 56', $this->local(11)->getData('title'), $case);
            $this->assertSame([1], $this->storesOf(10), $case);
            $this->assertSame([2], $this->storesOf(11), $case);
            $this->assertSame([], $this->createdItems(), $case);
        }
    }

    /**
     * "Pull All" with a remote item of "All Store Views" whose store views all have their own remote item
     * creates nothing for it and goes on with the next remote items (no empty store filter)
     *
     * @return void
     */
    public function testPullAllAllStoreViewsRemoteItemWithEveryStoreViewCoveredGoesOn(): void
    {
        $this->addLocalItem(10, [1]);
        $this->remoteAll = [
            $this->remoteItem(56, ['default']),
            $this->remoteItem(57, ['fr']),
            $this->remoteItem(77, ['admin']),
            $this->remoteItem(78, ['fr'], ['identifier' => 'header']),
        ];

        $result = $this->processor->pullAll();

        $this->assertSame('Remote title 56', $this->local(10)->getData('title'));
        $this->assertSame([1], $this->storesOf(10));
        $titles = [];
        foreach ($this->createdItems() as $createdId => $created) {
            $titles[(string)$this->local((int)$createdId)->getData('identifier')] =
                [$this->storesOf((int)$createdId), $this->local((int)$createdId)->getData('title')];
        }
        ksort($titles);
        $this->assertSame(
            ['footer' => [[2], 'Remote title 57'], 'header' => [[2], 'Remote title 78']],
            $titles,
            'The remote item after the "All Store Views" item is still pulled'
        );
        $this->assertSame('', $this->text($result, 'error_message'));
    }

    /**
     * "Pull All" with a remote item of "All Store Views" and without overwrite skips the local items of store views
     *
     * @return void
     */
    public function testPullAllAllStoreViewsRemoteItemWithoutOverwrite(): void
    {
        $this->overwrite = false;
        $this->addLocalItem(10, [1]);
        $this->remoteAll = [$this->remoteItem(77, ['admin'])];

        $result = $this->processor->pullAll();

        $this->assertCounters($result, 0, 1, 0, 1);
        $this->assertSame('Local content', $this->local(10)->getData('content'));
        $this->assertStringContainsString(
            $this->msg('pull_line', 10, 'Skip - Overwrite disabled'),
            $this->text($result, 'notice_message')
        );
        $created = $this->createdItems();
        $this->assertCount(1, $created);
        $this->assertSame([2], $this->storesOf((int)array_key_first($created)));
    }

    /**
     * "Pull All" with a remote item of "All Store Views" updates the local item of "All Store Views" as usual
     *
     * @return void
     */
    public function testPullAllAllStoreViewsRemoteItemUpdatesAllStoreViewsItem(): void
    {
        $this->addLocalItem(10, [0]);
        $this->addLocalItem(11, [1]);
        $this->remoteAll = [$this->remoteItem(77, ['admin'])];

        $result = $this->processor->pullAll();

        $this->assertCounters($result, 1, 0, 0, 0);
        $this->assertSame('Remote title 77', $this->local(10)->getData('title'));
        $this->assertSame([0], $this->storesOf(10));
        $this->assertSame('Local content', $this->local(11)->getData('content'), 'The store view item is left alone');
        $this->assertSame([], $this->createdItems());
    }

    /**
     * "Pull All" with a remote item of "All Store Views" and no local item of its identifier creates it as is
     *
     * @return void
     */
    public function testPullAllAllStoreViewsRemoteItemWithoutLocalItemIsCreated(): void
    {
        $this->addLocalItem(10, [1], ['identifier' => 'header']);
        $this->remoteAll = [$this->remoteItem(77, ['admin'])];

        $result = $this->processor->pullAll();

        $this->assertCounters($result, 0, 1, 0, 0);
        $this->assertSame([0], $this->storesOf(self::FIRST_NEW_ID));
        $this->assertSame('Local content', $this->local(10)->getData('content'));
    }

    /**
     * "Pull All" gives each new item of a store view the content of the remote item of that store view,
     * whatever the order of the remote items
     *
     * @return void
     */
    public function testPullAllAllStoreViewsRemoteItemDoesNotCreateStoreViewOfOtherRemoteItem(): void
    {
        $this->overwrite = false;
        $this->addLocalItem(10, [1]);
        $this->remoteAll = [$this->remoteItem(77, ['admin']), $this->remoteItem(56, ['fr'])];

        $result = $this->processor->pullAll();

        $created = $this->createdItems();
        $this->assertCount(1, $created);
        $createdId = (int)array_key_first($created);
        $this->assertSame([2], $this->storesOf($createdId));
        $this->assertSame('Remote title 56', $this->local($createdId)->getData('title'));
        $this->assertCounters($result, 0, 1, 0, 1);
    }

    /**
     * Same as above with the remote item of the store view listed first: the result is the same
     *
     * @return void
     */
    public function testPullAllStoreViewRemoteItemFirstGivesSameResult(): void
    {
        $this->overwrite = false;
        $this->addLocalItem(10, [1]);
        $this->remoteAll = [$this->remoteItem(56, ['fr']), $this->remoteItem(77, ['admin'])];

        $result = $this->processor->pullAll();

        $created = $this->createdItems();
        $this->assertCount(1, $created);
        $createdId = (int)array_key_first($created);
        $this->assertSame([2], $this->storesOf($createdId));
        $this->assertSame('Remote title 56', $this->local($createdId)->getData('title'));
        $this->assertCounters($result, 0, 1, 0, 1);
    }

    /**
     * "Pull All" skips the item whose content hash is the one of the remote item
     *
     * @return void
     */
    public function testPullAllSkipsUnchangedItem(): void
    {
        $this->skipUnchanged = true;
        $this->localHashes = [10 => 'same'];
        $this->addLocalItem(10, [1]);
        $this->remoteAll = [$this->remoteItem(55, ['default'], ['sync_hash' => 'same'])];

        $result = $this->processor->pullAll();

        $this->assertCounters($result, 0, 0, 0, 1);
        $this->assertStringContainsString(
            $this->msg('pull_line', 10, 'Skip - Unchanged'),
            $this->text($result, 'notice_message')
        );
        $this->assertSame('Local content', $this->local(10)->getData('content'));
        $this->assertSame([], $this->recordedOf('result'), 'Nothing is synced, so nothing is recorded');
    }

    /**
     * "Pull All" pulls the item whose content hash differs from the one of the remote item
     *
     * @return void
     */
    public function testPullAllPullsChangedItem(): void
    {
        $this->skipUnchanged = true;
        $this->localHashes = [10 => 'local'];
        $this->addLocalItem(10, [1]);
        $this->remoteAll = [$this->remoteItem(55, ['default'], ['sync_hash' => 'remote'])];

        $result = $this->processor->pullAll();

        $this->assertCounters($result, 1, 0, 0, 0);
        $this->assertSame('Remote title 55', $this->local(10)->getData('title'));
        $this->assertCount(1, $this->recordedOf('result'));
    }

    /**
     * "Pull All" computes the local hashes once, for the local items of the remote identifiers only
     *
     * @return void
     */
    public function testPullAllComputesLocalHashesOnce(): void
    {
        $this->skipUnchanged = true;
        $this->addLocalItem(10, [1]);
        $this->addLocalItem(11, [2]);
        $this->addLocalItem(12, [1], ['identifier' => 'other-identifier']);
        $this->remoteAll = [
            $this->remoteItem(55, ['default'], ['sync_hash' => 'a']),
            $this->remoteItem(56, ['fr'], ['sync_hash' => 'b']),
        ];

        $this->processor->pullAll();

        $this->assertCount(1, $this->hashCalls);
        $this->assertSame($this->getCmsType(), $this->hashCalls[0][0]);
        $this->assertSame([10, 11], $this->sorted($this->hashCalls[0][1]));
    }

    /**
     * "Pull All" reads the local items of the remote identifiers by chunks of 500 identifiers
     *
     * @return void
     */
    public function testPullAllChunksTheLocalIdentifiersQuery(): void
    {
        $this->skipUnchanged = true;
        $this->remoteAll = [];
        for ($id = 1; $id <= 501; $id++) {
            $this->addLocalItem($id, [1], ['identifier' => 'item-' . $id]);
            $this->remoteAll[] = $this->remoteItem($id + 1000, ['default'], ['identifier' => 'item-' . $id]);
        }

        $this->processor->pullAll();

        $this->assertCount(1, $this->hashCalls);
        $this->assertCount(501, $this->hashCalls[0][1]);
        $this->assertSame([500, 1], array_slice($this->inFilterSizes, 0, 2));
    }

    /**
     * A failure of the hash pipeline never fails "Pull All": nothing is skipped and the failure is logged
     *
     * @return void
     */
    public function testPullAllPullsEverythingWhenHashesFail(): void
    {
        $this->skipUnchanged = true;
        $this->hashFailure = new \RuntimeException('Connection lost');
        $this->addLocalItem(10, [1]);
        $this->remoteAll = [$this->remoteItem(55, ['default'], ['sync_hash' => 'same'])];

        $result = $this->processor->pullAll();

        $this->assertCounters($result, 1, 0, 0, 0);
        $this->assertCount(1, $this->loggedErrors);
        $this->assertSame($this->getCmsType(), $this->loggedErrors[0]['type']);
        $this->assertSame('Connection lost', $this->loggedErrors[0]['exception']);
    }

    /**
     * "Pull All" does not look at the hashes when the unchanged items are not skipped
     *
     * @return void
     */
    public function testPullAllWithoutSkipDoesNotComputeHashes(): void
    {
        $this->localHashes = [10 => 'same'];
        $this->addLocalItem(10, [1]);
        $this->remoteAll = [$this->remoteItem(55, ['default'], ['sync_hash' => 'same'])];

        $result = $this->processor->pullAll();

        $this->assertCounters($result, 1, 0, 0, 0);
        $this->assertSame([], $this->hashCalls);
    }

    /**
     * The "Overwrite disabled" notice wins over the "Unchanged" one
     *
     * @return void
     */
    public function testPullAllOverwriteDisabledWinsOverUnchanged(): void
    {
        $this->skipUnchanged = true;
        $this->overwrite = false;
        $this->localHashes = [10 => 'same'];
        $this->addLocalItem(10, [1]);
        $this->remoteAll = [$this->remoteItem(55, ['default'], ['sync_hash' => 'same'])];

        $result = $this->processor->pullAll();

        $notice = $this->text($result, 'notice_message');
        $this->assertStringContainsString($this->msg('pull_line', 10, 'Skip - Overwrite disabled'), $notice);
        $this->assertStringNotContainsString('Skip - Unchanged', $notice);
    }

    /**
     * A local hash that cannot be computed never skips the item
     *
     * @return void
     */
    public function testPullAllPullsItemWithoutLocalHash(): void
    {
        $this->skipUnchanged = true;
        $this->localHashes = [10 => null];
        $this->addLocalItem(10, [1]);
        $this->remoteAll = [$this->remoteItem(55, ['default'], ['sync_hash' => 'same'])];

        $result = $this->processor->pullAll();

        $this->assertCounters($result, 1, 0, 0, 0);
    }

    /**
     * The Sync button (pull of one item) never checks the hash, and "Pull All" leaves no hash behind
     *
     * @return void
     */
    public function testSinglePullDoesNotCheckHash(): void
    {
        $this->skipUnchanged = true;
        $this->localHashes = [10 => 'same'];
        $this->addLocalItem(10, [1]);
        $this->remoteAll = [$this->remoteItem(55, ['default'], ['sync_hash' => 'same'])];
        $this->processor->pullAll();
        $this->hashCalls = [];
        $this->unchangedCalls = [];
        $this->remoteLookup['footer'] = ['items' => [$this->remoteItem(55, ['default'], ['sync_hash' => 'same'])]];

        $this->processor->pull('10');

        $this->assertSame([], $this->hashCalls);
        $this->assertSame([], $this->unchangedCalls);
    }

    /**
     * An item pulled from a first remote item is not skipped against its pre-run hash for the next remote item
     *
     * @return void
     */
    public function testPullAllPullsItemOfSeveralRemoteItemsEvenWhenHashMatchesTheSecond(): void
    {
        $this->skipUnchanged = true;
        $this->localHashes = [10 => 'second'];
        $this->addLocalItem(10, [1]);
        $this->remoteAll = [
            $this->remoteItem(55, ['default'], ['sync_hash' => 'first']),
            $this->remoteItem(56, ['default'], ['sync_hash' => 'second']),
        ];

        $result = $this->processor->pullAll();

        $this->assertCounters($result, 2, 0, 0, 0);
        $this->assertCount(2, $this->recordedOf('result'));
    }
}
