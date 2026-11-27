<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2025 Sutunam https://www.sutunam.com/
 */

declare(strict_types=1);

namespace Sutunam\CmsDataSync\Test\Unit\Model\Processors\Cms;

use Magento\Framework\AuthorizationInterface;
use Magento\Framework\DataObject;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Widget\Model\ResourceModel\Widget\Instance\Collection;
use Magento\Widget\Model\ResourceModel\Widget\Instance\CollectionFactory;
use Magento\Widget\Model\Widget\Instance;
use Magento\Widget\Model\Widget\InstanceFactory;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Sutunam\CmsDataSync\Helper\ApiConnection;
use Sutunam\CmsDataSync\Helper\ApiHelper;
use Sutunam\CmsDataSync\Helper\Config as ConfigHelper;
use Sutunam\CmsDataSync\Helper\Data as DataHelper;
use Sutunam\CmsDataSync\Model\Content\ChangeDetector;
use Sutunam\CmsDataSync\Model\ContentCodec;
use Sutunam\CmsDataSync\Model\Processors\Cms\Widget;
use Sutunam\CmsDataSync\Model\ItemSyncer;
use Sutunam\CmsDataSync\Model\SyncResultLogger;
use Sutunam\CmsDataSync\Test\Unit\Model\History\DisabledHistoryTrait;

/**
 * Widget instance processor, with an in-memory table of my widget instances
 *
 * My store views: 0 admin, 1 default, 2 fr, 3 de (not on the remote host).
 * Remote store views: admin 0, default 11, fr 12, es 13 (not on my host).
 * My themes: Hyva/default (4), Custom/other (9). Magento/luma does not exist on my host.
 */
class WidgetTest extends TestCase
{
    use DisabledHistoryTrait;

    private const MY_STORES = [0 => 'admin', 1 => 'default', 2 => 'fr', 3 => 'de'];

    private const REMOTE_STORES = ['admin' => 0, 'default' => 11, 'fr' => 12, 'es' => 13];

    private const THEMES = ['Hyva/default' => '4', 'Custom/other' => '9'];

    /**
     * @var \stdClass In-memory widget instance table: rows, nextId, saveException, loadException
     */
    private $db;

    /**
     * @var DataHelper Fake helper, with the real item picking and sorting
     */
    private $dataHelper;

    /**
     * @var SyncResultLogger Fake result logger that keeps its calls, with the real status computation
     */
    private $resultLogger;

    /**
     * @var ApiHelper
     */
    private $apiHelper;

    /**
     * @var ApiConnection
     */
    private $apiConnection;

    /**
     * @var LoggerInterface
     */
    private $logger;

    /**
     * @var ItemSyncer|null Replaces the real item syncer when set
     */
    private $itemSyncer;

    /**
     * @var bool Result of ChangeDetector::isEnabled()
     */
    private $skipUnchanged = false;

    /**
     * @var array<int, string|null> Local hashes by instance ID
     */
    private $localHashes = [];

    /**
     * @var \Throwable|null Exception thrown by ChangeDetector::getLocalHashes()
     */
    private $hashFailure;

    /**
     * @var int[] Sizes of the "in" lists of the collection filters
     */
    private $inFilterSizes = [];

    /**
     * @var array[] Calls of ChangeDetector::getLocalHashes(): type and IDs
     */
    private $hashCalls = [];

    /**
     * @var array[] Calls of ChangeDetector::isUnchanged(): local hash and remote items
     */
    private $unchangedCalls = [];

    /**
     * @var bool
     */
    private $overwrite = true;

    /**
     * @var bool
     */
    private $syncMedia = true;

    /**
     * Create the in-memory table and the fake helpers
     *
     * @return void
     */
    protected function setUp(): void
    {
        $this->db = new \stdClass();
        $this->db->rows = [];
        $this->db->nextId = 100;
        $this->db->saveException = null;
        $this->db->loadException = null;

        $this->dataHelper = $this->createDataHelper();
        $this->resultLogger = $this->createResultLogger();
        $this->apiHelper = $this->createStub(ApiHelper::class);
        $this->apiConnection = $this->createStub(ApiConnection::class);
        $this->logger = $this->createStub(LoggerInterface::class);
        $this->itemSyncer = null;
        $this->skipUnchanged = false;
        $this->localHashes = [];
        $this->hashCalls = [];
        $this->hashFailure = null;
        $this->inFilterSizes = [];
        $this->unchangedCalls = [];
    }

    /**
     * A widget instance that cannot be loaded is not pulled
     *
     * @return void
     */
    public function testPullFailsWhenWidgetInstanceCannotBeLoaded(): void
    {
        $this->apiHelper = $this->createMock(ApiHelper::class);
        $this->apiHelper->expects($this->never())->method('getDataByIdentifierForStores');

        $result = $this->createProcessor()->pull('404');

        $this->assertFalse($result['success']);
        $this->assertSame('Fail to load CMS widget content', (string)$result['error_message']);
    }

    /**
     * A load exception is logged and reported as a load failure
     *
     * @return void
     */
    public function testPullLogsLoadException(): void
    {
        $this->addLocal(10, 'promo', '1');
        $this->db->loadException = new \RuntimeException('Connection lost');
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->logger->expects($this->once())->method('critical')->with('Connection lost');

        $result = $this->createProcessor()->pull('10');

        $this->assertFalse($result['success']);
        $this->assertSame('Fail to load CMS widget content', (string)$result['error_message']);
    }

    /**
     * A widget instance of store views that the remote host does not have is not pulled
     *
     * @return void
     */
    public function testPullFailsWhenNoStoreViewIsOnRemoteHost(): void
    {
        $this->addLocal(10, 'promo', '3');
        $this->apiHelper = $this->createMock(ApiHelper::class);
        $this->apiHelper->expects($this->never())->method('getDataByIdentifierForStores');

        $result = $this->createProcessor()->pull('10');

        $this->assertFalse($result['success']);
        $this->assertSame('Widget store scope does not match', (string)$result['error_message']);
    }

    /**
     * Without a remote instance of the identifier, the error names the identifier
     *
     * @return void
     */
    public function testPullFailsWhenRemoteHostHasNoInstance(): void
    {
        $this->addLocal(10, 'promo', '1,3');
        $this->apiHelper = $this->createMock(ApiHelper::class);
        $this->apiHelper->expects($this->once())
            ->method('getDataByIdentifierForStores')
            ->with('promo', ApiHelper::CMS_TYPE_WIDGET, [11])
            ->willReturn($this->lookup([]));

        $result = $this->createProcessor()->pull('10');

        $this->assertFalse($result['success']);
        $this->assertSame('No widget instance exists with identifier promo', (string)$result['error_message']);
        $this->assertSame([], $this->db->saved ?? []);
    }

    /**
     * When the remote instances cannot be asked, the pull reports a connection error, not a missing instance
     *
     * @return void
     */
    public function testPullReportsConnectionErrorWhenRemoteInstancesCannotBeAsked(): void
    {
        $this->addLocal(10, 'promo', '1,3');
        $this->stubLookup($this->lookup([], false, [], true));

        $result = $this->createProcessor()->pull('10');

        $this->assertFalse($result['success']);
        $this->assertSame(
            'Fail to retrieve the remote widget instances of identifier promo from remote host REMOTE',
            (string)$result['error_message']
        );
        $this->assertSame([], $this->db->saved ?? []);
    }

    /**
     * Among several remote instances, only the one of exactly the same store views is pulled
     *
     * @return void
     */
    public function testPullPicksRemoteInstanceOfSameStoreViews(): void
    {
        $this->addLocal(10, 'promo', '1,2');
        $this->stubLookup($this->lookup([
            $this->remote(71, 'promo', ['default'], ['title' => 'Default only']),
            $this->remote(72, 'promo', ['fr', 'default'], ['title' => 'Default and fr']),
        ]));

        $result = $this->createProcessor()->pull('10');

        $this->assertTrue($result['success']);
        $this->assertSame('Default and fr', $this->db->rows[10]['title']);
    }

    /**
     * When the remote store views cannot be fetched, the pull reports a connection error, not a scope mismatch
     *
     * @return void
     */
    public function testPullReportsConnectionErrorWhenRemoteStoreViewsFail(): void
    {
        $this->addLocal(10, 'promo', '1');
        $this->dataHelper = $this->createDataHelper([]);
        $this->apiHelper = $this->createMock(ApiHelper::class);
        $this->apiHelper->expects($this->never())->method('getDataByIdentifierForStores');

        $result = $this->createProcessor()->pull('10');

        $this->assertFalse($result['success']);
        $this->assertSame(
            'Cannot get the store views from remote host REMOTE (no answer or an error, see var/log/cms-sync.log)',
            (string)$result['error_message']
        );
    }

    /**
     * Without a remote instance of exactly the same store views among several ones, nothing is pulled
     *
     * @return void
     */
    public function testPullFailsWhenNoRemoteInstanceHasSameStoreViews(): void
    {
        $this->addLocal(10, 'promo', '1,2');
        $this->stubLookup($this->lookup([
            $this->remote(71, 'promo', ['default']),
            $this->remote(72, 'promo', ['fr']),
        ]));

        $result = $this->createProcessor()->pull('10');

        $this->assertFalse($result['success']);
        $this->assertSame('Widget instance store scope does not match', (string)$result['error_message']);
        $this->assertSame('Promo', $this->db->rows[10]['title']);
    }

    /**
     * A remote instance of a theme that I do not have is not pulled
     *
     * @return void
     */
    public function testPullFailsWhenThemeOfRemoteInstanceIsMissing(): void
    {
        $this->addLocal(10, 'promo', '1');
        $this->stubLookup($this->lookup([$this->remote(71, 'promo', ['default'], ['theme_code' => 'Magento/luma'])]));

        $result = $this->createProcessor()->pull('10');

        $this->assertFalse($result['success']);
        $this->assertSame('Promo', $this->db->rows[10]['title']);
        $message = (string)$result['error_message'];
        $this->assertSame('No theme found for remote theme code Magento/luma', $message);
    }

    /**
     * The pull saves the formatted remote data with my theme, store views, page groups and ID, then its media
     *
     * @return void
     */
    public function testPullSavesFormattedRemoteInstance(): void
    {
        $this->addLocal(10, 'promo', '1,2');
        $this->apiHelper = $this->createMock(ApiHelper::class);
        $this->apiHelper->expects($this->once())
            ->method('getDataByIdentifierForStores')
            ->with('promo', ApiHelper::CMS_TYPE_WIDGET, [11, 12])
            ->willReturn($this->lookup([$this->remote(77, 'promo', ['default', 'fr'], ['title' => 'Remote promo'])]));

        $result = $this->createProcessor()->pull('10');

        $this->assertTrue($result['success']);
        $this->assertSame('', (string)$result['error_message']);
        $this->assertSame(
            'Update widget instance identifier promo',
            (string)($result['success_message'] ?? ''),
            'the Sync button shows a success message'
        );
        $this->assertSame('updated', $result['type'] ?? null, 'a pull updates my instance');
        $row = $this->db->rows[10];
        $this->assertSame(10, (int)$row['instance_id'], 'my instance keeps its ID');
        $this->assertSame('Remote promo', $row['title']);
        $this->assertSame('4', $row['theme_id'], 'theme ID of my theme of the same code');
        $this->assertSame('{"url":"https:\/\/local.test\/promo"}', $row['widget_parameters']);
        $this->assertSame([1, 2], $this->storesOf(10));
        $this->assertSame(
            [['page_group' => 'all_pages', 'formatted' => 'save']],
            $row['page_groups'],
            'page groups formatted to be saved'
        );
        $this->assertSame([ApiHelper::REQUEST_SYNC_TYPE_PULL], $this->dataHelper->calls['format']);
        $this->assertSame(
            [['{"url":"https:\/\/local.test\/promo"}']],
            $this->dataHelper->calls['saveMedia'],
            'media of the pulled parameters'
        );
    }

    /**
     * The media are not saved when the media sync is disabled
     *
     * @return void
     */
    public function testPullWithoutMediaSync(): void
    {
        $this->syncMedia = false;
        $this->addLocal(10, 'promo', '1');
        $this->stubLookup($this->lookup([$this->remote(77, 'promo', ['default'])]));

        $result = $this->createProcessor()->pull('10');

        $this->assertTrue($result['success']);
        $this->assertSame([], $this->dataHelper->calls['saveMedia']);
    }

    /**
     * With overwrite, my instance gets the store views of the remote instance and keeps the ones the remote lacks
     *
     * @return void
     */
    public function testPullWithOverwriteTakesStoreViewsOfRemoteInstance(): void
    {
        $this->addLocal(10, 'promo', '1,3');
        $this->stubLookup($this->lookup([$this->remote(77, 'promo', ['default', 'fr'])]));

        $result = $this->createProcessor()->pull('10');

        $this->assertTrue($result['success']);
        $this->assertSame([1, 2, 3], $this->storesOf(10));
    }

    /**
     * With overwrite, the store views used by another instance of the identifier are not taken
     *
     * @return void
     */
    public function testPullWithOverwriteKeepsStoreViewsWhenAnotherInstanceUsesThem(): void
    {
        $this->addLocal(10, 'promo', '1,3');
        $this->addLocal(11, 'promo', '2');
        $this->stubLookup($this->lookup([$this->remote(77, 'promo', ['default', 'fr'])]));

        $result = $this->createProcessor()->pull('10');

        $this->assertTrue($result['success']);
        $this->assertSame([1, 3], $this->storesOf(10));
        $this->assertSame([2], $this->storesOf(11));
    }

    /**
     * With overwrite and a remote instance of fewer store views, my store views unknown to the remote are kept
     *
     * @return void
     */
    public function testPullWithOverwriteKeepsStoreViewsUnknownToRemoteHost(): void
    {
        $this->addLocal(10, 'promo', '1,3');
        $this->stubLookup($this->lookup([$this->remote(77, 'promo', ['default'])]));

        $result = $this->createProcessor()->pull('10');

        $this->assertTrue($result['success']);
        $this->assertSame([1, 3], $this->storesOf(10));
    }

    /**
     * Without overwrite, my instance keeps its store views
     *
     * @return void
     */
    public function testPullWithoutOverwriteKeepsStoreViews(): void
    {
        $this->overwrite = false;
        $this->addLocal(10, 'promo', '1,3');
        $this->stubLookup($this->lookup([$this->remote(77, 'promo', ['default', 'fr'], ['title' => 'Remote'])]));

        $result = $this->createProcessor()->pull('10');

        $this->assertTrue($result['success']);
        $this->assertSame('Remote', $this->db->rows[10]['title']);
        $this->assertSame([1, 3], $this->storesOf(10));
        $this->assertSame([['{"url":"https:\/\/local.test\/promo"}']], $this->dataHelper->calls['saveMedia']);
    }

    /**
     * The remote instance of "All Store Views" only gives its content: my instance keeps its store views
     *
     * @return void
     */
    public function testPullFromRemoteAllStoreViewsInstanceKeepsMyStoreViews(): void
    {
        $this->addLocal(10, 'promo', '1');
        $this->stubLookup($this->lookup([$this->remote(90, 'promo', ['admin'], ['title' => 'All'])], true));

        $result = $this->createProcessor()->pull('10');

        $this->assertTrue($result['success']);
        $this->assertSame('All', $this->db->rows[10]['title']);
        $this->assertSame([1], $this->storesOf(10));
    }

    /**
     * A save exception is logged and reported as the error of the pull
     *
     * @return void
     */
    public function testPullReportsSaveException(): void
    {
        $this->addLocal(10, 'promo', '1');
        $this->stubLookup($this->lookup([$this->remote(77, 'promo', ['default'], ['title' => 'Remote'])]));
        $this->db->saveException = new \RuntimeException('Deadlock found');
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->logger->expects($this->once())->method('critical')->with('Deadlock found');

        $result = $this->createProcessor()->pull('10');

        $this->assertFalse($result['success']);
        $this->assertSame('Deadlock found', (string)$result['error_message']);
        $this->assertSame('Promo', $this->db->rows[10]['title']);
        $this->assertSame([], $this->dataHelper->calls['saveMedia']);
    }

    /**
     * "Pull All" reports a remote host without widget instances
     *
     * @return void
     */
    public function testPullAllFailsWithoutRemoteInstances(): void
    {
        $this->stubAllCms([]);

        $result = $this->createProcessor()->pullAll();

        $this->assertSame('No widget instance exists on remote host REMOTE', (string)$result['error_message']);
        $this->assertSame(0, $result['total_create_success'] + $result['total_update_success']);
    }

    /**
     * "Pull All" tells a remote host that could not be asked from a remote host without widget instances
     *
     * @return void
     */
    public function testPullAllReportsRemoteListThatCannotBeFetched(): void
    {
        $apiHelper = $this->createStub(ApiHelper::class);
        $apiHelper->method('getAllCms')->willReturn([]);
        $apiHelper->method('isAllCmsFailed')->willReturn(true);
        $this->apiHelper = $apiHelper;

        $result = $this->createProcessor()->pullAll();

        $this->assertSame(
            'Cannot get the widgets from remote host REMOTE (no answer or an error, see var/log/cms-sync.log)',
            (string)$result['error_message']
        );
        $this->assertSame(0, $result['total_create_success'] + $result['total_update_success']);
    }

    /**
     * "Pull All" ignores the remote instances of a missing theme and of store views that I do not have
     *
     * @return void
     */
    public function testPullAllSkipsMissingThemeAndUnmappedStoreViews(): void
    {
        $this->addLocal(10, 'promo', '1');
        $this->stubAllCms([
            $this->remote(71, 'promo', ['default'], ['theme_code' => 'Magento/luma', 'title' => 'Luma']),
            $this->remote(72, 'banner', ['es']),
        ]);

        $result = $this->createProcessor()->pullAll();

        $this->assertCounts($result, 0, 0, 0, 0);
        $this->assertSame('Promo', $this->db->rows[10]['title']);
        $this->assertCount(1, $this->db->rows);
        $this->assertSame([], $this->resultLogger->calls);
    }

    /**
     * "Pull All" updates my instance from the remote instance it matches, without searching the remote host again
     *
     * @return void
     */
    public function testPullAllUpdatesExistingInstance(): void
    {
        $this->addLocal(10, 'promo', '1');
        $this->apiHelper = $this->createMock(ApiHelper::class);
        $this->apiHelper->method('getAllCms')
            ->willReturn([$this->remote(77, 'promo', ['default'], ['title' => 'New'])]);
        $this->apiHelper->expects($this->never())->method('getDataByIdentifierForStores');

        $result = $this->createProcessor()->pullAll();

        $this->assertCounts($result, 1, 0, 0, 0);
        $this->assertSame('New', $this->db->rows[10]['title']);
        $this->assertCount(1, $this->db->rows, 'no new instance');
        $this->assertStringContainsString('Pull Widget — ID: 10', $result['success_message']);
        $this->assertSame(
            [['logResult', 'Widget', 'pull', 10, true]],
            $this->resultLoggerCalls(['logResult'])
        );
    }

    /**
     * "Pull All" skips the instance whose content hash is the one of the remote instance
     *
     * @return void
     */
    public function testPullAllSkipsUnchangedInstance(): void
    {
        $this->skipUnchanged = true;
        $this->localHashes = [10 => 'same'];
        $this->addLocal(10, 'promo', '1');
        $this->stubAllCms([$this->remote(77, 'promo', ['default'], ['title' => 'New', 'sync_hash' => 'same'])]);

        $result = $this->createProcessor()->pullAll();

        $this->assertCounts($result, 0, 0, 1, 0);
        $this->assertStringContainsString('Pull Widget — ID: 10, Status: Skip - Unchanged', $result['notice_message']);
        $this->assertSame('Promo', $this->db->rows[10]['title']);
        $this->assertSame([], $this->resultLoggerCalls(['logResult']));
    }

    /**
     * "Pull All" reads the local instances of the remote identifiers by chunks of 500 identifiers
     *
     * @return void
     */
    public function testPullAllChunksTheLocalIdentifiersQuery(): void
    {
        $this->skipUnchanged = true;
        $remote = [];
        for ($id = 1; $id <= 501; $id++) {
            $this->addLocal($id, 'item-' . $id, '1');
            $remote[] = $this->remote($id + 1000, 'item-' . $id, ['default']);
        }
        $this->stubAllCms($remote);

        $this->createProcessor()->pullAll();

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
        $this->addLocal(10, 'promo', '1');
        $this->stubAllCms([$this->remote(77, 'promo', ['default'], ['title' => 'New', 'sync_hash' => 'same'])]);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->logger->expects($this->once())->method('error')->with(
            $this->anything(),
            $this->callback(static function (array $context): bool {
                return $context['type'] === 'Widget' && $context['exception'] === 'Connection lost';
            })
        );

        $result = $this->createProcessor()->pullAll();

        $this->assertCounts($result, 1, 0, 0, 0);
        $this->assertSame('New', $this->db->rows[10]['title']);
    }

    /**
     * "Pull All" pulls the instance whose content hash differs
     *
     * @return void
     */
    public function testPullAllPullsChangedInstance(): void
    {
        $this->skipUnchanged = true;
        $this->localHashes = [10 => 'local'];
        $this->addLocal(10, 'promo', '1');
        $this->stubAllCms([$this->remote(77, 'promo', ['default'], ['title' => 'New', 'sync_hash' => 'remote'])]);

        $result = $this->createProcessor()->pullAll();

        $this->assertCounts($result, 1, 0, 0, 0);
        $this->assertSame('New', $this->db->rows[10]['title']);
    }

    /**
     * "Pull All" computes the local hashes once, for the instances of the remote identifiers of my themes only
     *
     * @return void
     */
    public function testPullAllComputesLocalHashesOnce(): void
    {
        $this->skipUnchanged = true;
        $this->addLocal(10, 'promo', '1');
        $this->addLocal(11, 'promo', '2');
        $this->addLocal(12, 'unrelated', '1');
        $this->addLocal(13, 'other-theme', '1');
        $this->stubAllCms([
            $this->remote(77, 'promo', ['default'], ['sync_hash' => 'a']),
            $this->remote(78, 'promo', ['fr'], ['sync_hash' => 'b']),
            $this->remote(79, 'other-theme', ['default'], ['theme_code' => 'Unknown/theme']),
        ]);

        $this->createProcessor()->pullAll();

        $this->assertCount(1, $this->hashCalls);
        $this->assertSame('widget', strtolower($this->hashCalls[0][0]));
        $ids = $this->hashCalls[0][1];
        sort($ids);
        $this->assertSame([10, 11], $ids);
    }

    /**
     * "Pull All" does not look at the hashes when the unchanged items are not skipped
     *
     * @return void
     */
    public function testPullAllWithoutSkipDoesNotComputeHashes(): void
    {
        $this->localHashes = [10 => 'same'];
        $this->addLocal(10, 'promo', '1');
        $this->stubAllCms([$this->remote(77, 'promo', ['default'], ['sync_hash' => 'same'])]);

        $result = $this->createProcessor()->pullAll();

        $this->assertCounts($result, 1, 0, 0, 0);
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
        $this->addLocal(10, 'promo', '1');
        $this->stubAllCms([$this->remote(77, 'promo', ['default'], ['sync_hash' => 'same'])]);

        $result = $this->createProcessor()->pullAll();

        $this->assertStringContainsString('Skip - Overwrite disabled', $result['notice_message']);
        $this->assertStringNotContainsString('Skip - Unchanged', $result['notice_message']);
    }

    /**
     * A local hash that cannot be computed never skips the instance
     *
     * @return void
     */
    public function testPullAllPullsInstanceWithoutLocalHash(): void
    {
        $this->skipUnchanged = true;
        $this->localHashes = [10 => null];
        $this->addLocal(10, 'promo', '1');
        $this->stubAllCms([$this->remote(77, 'promo', ['default'], ['sync_hash' => 'same'])]);

        $result = $this->createProcessor()->pullAll();

        $this->assertCounts($result, 1, 0, 0, 0);
    }

    /**
     * The Sync button (pull of one instance) never checks the hash
     *
     * @return void
     */
    public function testSinglePullDoesNotCheckHash(): void
    {
        $this->skipUnchanged = true;
        $this->localHashes = [10 => 'same'];
        $this->addLocal(10, 'promo', '1');
        $this->stubLookup($this->lookup([$this->remote(77, 'promo', ['default'], ['sync_hash' => 'same'])]));

        $this->createProcessor()->pull('10');

        $this->assertSame([], $this->hashCalls);
        $this->assertSame([], $this->unchangedCalls);
    }

    /**
     * An instance pulled from a first remote instance is not skipped against its pre-run hash for the next one
     *
     * @return void
     */
    public function testPullAllPullsInstanceOfSeveralRemoteItemsEvenWhenHashMatchesTheSecond(): void
    {
        $this->skipUnchanged = true;
        $this->localHashes = [10 => 'second'];
        $this->addLocal(10, 'promo', '1');
        $this->stubAllCms([
            $this->remote(77, 'promo', ['default'], ['sync_hash' => 'first']),
            $this->remote(78, 'promo', ['default'], ['sync_hash' => 'second']),
        ]);

        $result = $this->createProcessor()->pullAll();

        $this->assertCounts($result, 2, 0, 0, 0);
    }

    /**
     * "Pull All" updates my instance from each remote instance of a store view, and creates the missing one
     *
     * @return void
     */
    public function testPullAllWithRemoteInstancePerStoreView(): void
    {
        $this->addLocal(10, 'promo', '1,2');
        $this->stubAllCms([
            $this->remote(71, 'promo', ['default'], ['title' => 'Default']),
            $this->remote(72, 'promo', ['fr'], ['title' => 'Fr']),
        ]);

        $result = $this->createProcessor()->pullAll();

        $this->assertCounts($result, 1, 1, 0, 0);
        $this->assertSame('Default', $this->db->rows[10]['title']);
        $this->assertSame([1], $this->storesOf(10));
        $this->assertSame('Fr', $this->db->rows[100]['title']);
        $this->assertSame([2], $this->storesOf(100));
    }

    /**
     * "Pull All" pulls my instance of "All Store Views" when I have no instance of the remote store views
     *
     * @return void
     */
    public function testPullAllFallsBackToMyAllStoreViewsInstance(): void
    {
        $this->addLocal(10, 'promo', '0');
        $this->stubAllCms([$this->remote(77, 'promo', ['default'], ['title' => 'New'])]);

        $result = $this->createProcessor()->pullAll();

        $this->assertCounts($result, 1, 0, 0, 0);
        $this->assertSame('New', $this->db->rows[10]['title']);
        $this->assertCount(1, $this->db->rows, 'no duplicate of my "All Store Views" instance');
    }

    /**
     * "Pull All" keeps the store views of my instance of "All Store Views" (only its content is pulled), and the
     * next remote instances of the same identifier neither replace its content nor create an instance
     *
     * @return void
     */
    public function testPullAllFallbackKeepsMyAllStoreViewsInstance(): void
    {
        $this->addLocal(10, 'promo', '0');
        $this->stubAllCms([
            $this->remote(77, 'promo', ['default'], ['title' => 'En']),
            $this->remote(78, 'promo', ['fr'], ['title' => 'Fr']),
        ]);

        $result = $this->createProcessor()->pullAll();

        $this->assertCounts($result, 1, 0, 0, 0);
        $this->assertSame('En', $this->db->rows[10]['title']);
        $this->assertSame([0], $this->storesOf(10), 'still shown in my store views that the remote host has not');
        $this->assertCount(1, $this->db->rows, 'no new instance for the store view of the second remote instance');
    }

    /**
     * Without overwrite, "Pull All" skips my instance with the reason, and creates one for the other store views
     *
     * @return void
     */
    public function testPullAllWithoutOverwriteSkipsExistingInstance(): void
    {
        $this->overwrite = false;
        $this->addLocal(10, 'promo', '1');
        $this->stubAllCms([$this->remote(77, 'promo', ['default', 'fr'], ['title' => 'New'])]);

        $result = $this->createProcessor()->pullAll();

        $this->assertCounts($result, 0, 1, 1, 0);
        $this->assertStringContainsString(
            'Pull Widget — ID: 10, Status: Skip - Overwrite disabled',
            $result['notice_message']
        );
        $this->assertSame('Promo', $this->db->rows[10]['title']);
        $this->assertSame([1], $this->storesOf(10));
        $this->assertSame([2], $this->storesOf(100));
    }

    /**
     * "Pull All" creates the remote instance that I do not have
     *
     * @return void
     */
    public function testPullAllCreatesMissingInstance(): void
    {
        $this->stubAllCms([$this->remote(77, 'promo', ['default', 'fr'], ['title' => 'New'])]);

        $result = $this->createProcessor()->pullAll();

        $this->assertCounts($result, 0, 1, 0, 0);
        $row = $this->db->rows[100];
        $this->assertSame('New', $row['title']);
        $this->assertSame('4', $row['theme_id']);
        $this->assertSame([1, 2], $this->storesOf(100));
        $this->assertSame('{"url":"https:\/\/local.test\/promo"}', $row['widget_parameters']);
        $this->assertSame([['page_group' => 'all_pages', 'formatted' => 'save']], $row['page_groups']);
        $this->assertSame([['{"url":"https:\/\/local.test\/promo"}']], $this->dataHelper->calls['saveMedia']);
        $this->assertStringContainsString('Pull Widget — ID: 100', $result['success_message']);
        $this->assertSame(
            [['logResult', 'Widget', 'pull', 100, true]],
            $this->resultLoggerCalls(['logResult'])
        );
    }

    /**
     * A failed creation is counted, logged and recorded with the remote identifier, title and store views
     *
     * @return void
     */
    public function testPullAllLogsFailedCreation(): void
    {
        $this->stubAllCms([$this->remote(77, 'promo', ['default'], ['title' => 'New'])]);
        $this->db->saveException = new \RuntimeException('Invalid layout');
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->logger->expects($this->once())->method('critical')->with('Invalid layout');

        $result = $this->createProcessor()->pullAll();

        $this->assertCounts($result, 0, 0, 0, 1);
        $this->assertStringContainsString('Invalid layout', $result['error_message']);
        $this->assertSame([], $this->db->rows);
        $this->assertSame(
            [['logNotCreated', 'Widget', 'promo', ['default'], 'Invalid layout']],
            $this->resultLoggerCalls(['logNotCreated', 'logResult'])
        );
    }

    /**
     * A created instance whose media fail is counted as created and recorded as created with the error
     *
     * @return void
     */
    public function testPullAllLogsCreatedInstanceWhenMediaFail(): void
    {
        $this->stubAllCms([$this->remote(77, 'promo', ['default'])]);
        $this->dataHelper->mediaException = new \RuntimeException('Media timeout');

        $result = $this->createProcessor()->pullAll();

        $this->assertCounts($result, 0, 1, 0, 0);
        $this->assertStringContainsString('Media timeout', $result['error_message']);
        $this->assertArrayHasKey(100, $this->db->rows);
        $calls = $this->resultLogger->calls;
        $this->assertCount(1, $calls);
        $this->assertSame(['logResult', 'Widget', 'pull', 100], array_slice($calls[0], 0, 4));
        $this->assertSame(
            ['success' => true, 'type' => 'created', 'error_message' => 'Media timeout'],
            $calls[0][4]
        );
    }

    /**
     * Remote "All Store Views" instance and my instances per store view of the same theme
     *
     * My instance without a remote instance of its store views gets the content and keeps its store views;
     * my instance of a store view that the remote host does not have is skipped; my instance covered by a remote
     * instance of its store view is pulled from that one. The remote instances of a theme that I do not have and
     * my instances of another theme are ignored.
     *
     * @return void
     */
    public function testPullAllFromRemoteAllStoreViewsInstanceUpdatesMyStoreViewInstances(): void
    {
        $this->addLocal(5, 'promo', '1');
        $this->addLocal(6, 'promo', '3');
        $this->addLocal(8, 'promo', '2');
        $this->addLocal(9, 'promo', '3', 9);
        $this->stubAllCms([
            $this->remote(90, 'promo', ['admin'], ['title' => 'All']),
            $this->remote(91, 'promo', ['fr'], ['title' => 'Fr']),
            $this->remote(92, 'promo', ['default'], ['title' => 'Luma', 'theme_code' => 'Magento/luma']),
        ]);

        $result = $this->createProcessor()->pullAll();

        $this->assertCounts($result, 2, 0, 1, 0);
        $this->assertSame('All', $this->db->rows[5]['title']);
        $this->assertSame([1], $this->storesOf(5), 'content only: my instance keeps its store views');
        $this->assertSame('Promo', $this->db->rows[6]['title']);
        $this->assertSame('Fr', $this->db->rows[8]['title']);
        $this->assertSame('Promo', $this->db->rows[9]['title'], 'instance of another theme untouched');
        $this->assertCount(4, $this->db->rows, 'no instance of "All Store Views" created');
        $this->assertStringContainsString(
            'Pull Widget — ID: 6, Status: Skip - No store view',
            $result['notice_message']
        );
    }

    /**
     * Remote "All Store Views" instance: my store views of the remote host without an instance get a new one
     *
     * @return void
     */
    public function testPullAllFromRemoteAllStoreViewsInstanceCreatesForUnusedStoreViews(): void
    {
        $this->addLocal(5, 'promo', '1');
        $this->stubAllCms([$this->remote(90, 'promo', ['admin'], ['title' => 'All'])]);

        $result = $this->createProcessor()->pullAll();

        $this->assertCounts($result, 1, 1, 0, 0);
        $this->assertSame([1], $this->storesOf(5));
        $this->assertSame('All', $this->db->rows[5]['title']);
        $this->assertSame([2], $this->storesOf(100), 'new instance for my store view "fr" only, "de" is not remote');
        $this->assertSame('All', $this->db->rows[100]['title']);
    }

    /**
     * Remote "All Store Views" instance without overwrite: my instances are skipped, not changed
     *
     * @return void
     */
    public function testPullAllFromRemoteAllStoreViewsInstanceWithoutOverwrite(): void
    {
        $this->overwrite = false;
        $this->addLocal(5, 'promo', '1');
        $this->addLocal(8, 'promo', '2');
        $this->stubAllCms([$this->remote(90, 'promo', ['admin'], ['title' => 'All'])]);

        $result = $this->createProcessor()->pullAll();

        $this->assertCounts($result, 0, 0, 2, 0);
        $this->assertSame('Promo', $this->db->rows[5]['title']);
        $this->assertSame('Promo', $this->db->rows[8]['title']);
        $this->assertCount(2, $this->db->rows);
    }

    /**
     * A remote "All Store Views" instance with my "All Store Views" instance only updates mine
     *
     * @return void
     */
    public function testPullAllFromRemoteAllStoreViewsInstanceUpdatesMyAllStoreViewsInstance(): void
    {
        $this->addLocal(5, 'promo', '0');
        $this->addLocal(6, 'promo', '1');
        $this->stubAllCms([$this->remote(90, 'promo', ['admin'], ['title' => 'All'])]);

        $result = $this->createProcessor()->pullAll();

        $this->assertCounts($result, 1, 0, 0, 0);
        $this->assertSame('All', $this->db->rows[5]['title']);
        $this->assertSame([0], $this->storesOf(5));
        $this->assertSame('Promo', $this->db->rows[6]['title']);
        $this->assertCount(2, $this->db->rows);
    }

    /**
     * A widget instance that cannot be loaded is not pushed
     *
     * @return void
     */
    public function testPushFailsWhenWidgetInstanceCannotBeLoaded(): void
    {
        $this->apiConnection = $this->createMock(ApiConnection::class);
        $this->apiConnection->expects($this->never())->method('request');

        $result = $this->createProcessor()->push('404');

        $this->assertFalse($result['success']);
        $this->assertSame('Fail to load CMS widget content.', (string)$result['error_message']);
    }

    /**
     * The push stops when the remote configuration cannot be fetched
     *
     * @return void
     */
    public function testPushFailsWithoutRemoteConfiguration(): void
    {
        $this->addLocal(10, 'promo', '1');
        $this->dataHelper->cmsSyncConfigs = [];
        $this->apiConnection = $this->createMock(ApiConnection::class);
        $this->apiConnection->expects($this->never())->method('request');

        $result = $this->createProcessor()->push('10');

        $this->assertFalse($result['success']);
        $this->assertSame(
            'Fail to retrieve configuration from remote host REMOTE: no answer, see var/log/cms-sync.log',
            (string)$result['error_message']
        );

        $this->apiHelper = $this->createConfiguredStub(
            ApiHelper::class,
            ['getCmsSyncConfigsError' => 'Unable to generate remote host access token']
        );
        $result = $this->createProcessor()->push('10');

        $this->assertSame(
            'Fail to retrieve configuration from remote host REMOTE: Unable to generate remote host access token',
            (string)$result['error_message'],
            'the reason of the failure is given'
        );
    }

    /**
     * A widget instance of store views that the remote host does not have is not pushed
     *
     * @return void
     */
    public function testPushFailsWithoutRemoteStoreView(): void
    {
        $this->addLocal(10, 'promo', '3');
        $this->apiConnection = $this->createMock(ApiConnection::class);
        $this->apiConnection->expects($this->never())->method('request');

        $result = $this->createProcessor()->push('10');

        $this->assertFalse($result['success']);
        $this->assertSame('No remote store found for widget ID 10', (string)$result['error_message']);
    }

    /**
     * A failed search of the remote instances does not create a remote instance that may exist
     *
     * @return void
     */
    public function testPushFailsWhenRemoteSearchFails(): void
    {
        $this->addLocal(10, 'promo', '1');
        $this->stubLookup($this->lookup([], false, [11], true));
        $this->apiConnection = $this->createMock(ApiConnection::class);
        $this->apiConnection->expects($this->never())->method('request');

        $result = $this->createProcessor()->push('10');

        $this->assertFalse($result['success']);
        $this->assertSame(
            'Fail to retrieve the remote widget instances of identifier promo from remote host REMOTE',
            (string)$result['error_message']
        );
    }

    /**
     * Parameters with a script are refused by a remote host that cannot decode them, and encoded otherwise
     *
     * @return void
     */
    public function testPushEncodesScriptOnlyForRemoteHostThatDecodesIt(): void
    {
        $parameters = '{"html":"<script>alert(1)</script>"}';
        $this->addLocal(10, 'promo', '1', 4, ['widget_parameters' => $parameters]);
        $this->stubLookup($this->lookup([], false, [11]));

        $this->apiConnection = $this->createMock(ApiConnection::class);
        $this->apiConnection->expects($this->never())->method('request');
        $result = $this->createProcessor()->push('10');
        $this->assertFalse($result['success']);
        $this->assertSame(
            'The widget parameters have a script tag: the remote host REMOTE needs CMS Data Sync 1.2.0 or newer'
            . ' to receive it',
            (string)$result['error_message']
        );

        $this->dataHelper->cmsSyncConfigs[ContentCodec::CONFIG_KEY] = ContentCodec::ENCODING;
        $sent = [];
        $this->apiConnection = $this->createMock(ApiConnection::class);
        $this->apiConnection->expects($this->once())
            ->method('request')
            ->willReturnCallback(function (string $method, string $endpoint, array $params, array $data) use (&$sent) {
                $sent = $data;

                return ['success' => true, 'data' => ['id' => 501]];
            });
        $result = $this->createProcessor()->push('10');

        $this->assertTrue($result['success']);
        $this->assertSame(
            ContentCodec::MARKER . base64_encode($parameters),
            $sent['widgetInstance']['widget_parameters']
        );
    }

    /**
     * Without a remote instance, the push creates one in the remote store views of my instance
     *
     * @return void
     */
    public function testPushCreatesRemoteInstance(): void
    {
        $this->addLocal(10, 'promo', '1,2');
        $this->stubLookup($this->lookup([], false, [11, 12]));
        $this->apiConnection = $this->createMock(ApiConnection::class);
        $this->apiConnection->expects($this->once())
            ->method('request')
            ->with(
                'POST',
                Widget::SUTUNAM_CMS_WIDGET_API_ENDPOINT,
                [],
                $this->callback(function (array $data): bool {
                    $instance = $data['widgetInstance'];
                    $this->assertSame([11, 12], array_values($instance['store_ids']));
                    $this->assertSame('promo', $instance['identifier']);
                    $this->assertSame('Hyva/default', $instance['theme_code']);
                    $this->assertSame('{"url":"https:\/\/remote.test\/promo"}', $instance['widget_parameters']);
                    $this->assertSame(
                        [['page_group' => 'all_pages', 'formatted' => 'params']],
                        $instance['page_groups']
                    );
                    $this->assertSame(['wysiwyg/promo.jpg'], $instance['media']);
                    $this->assertArrayNotHasKey('id', $instance);

                    return true;
                })
            )
            ->willReturn(['success' => true, 'data' => ['id' => 501]]);

        $result = $this->createProcessor()->push('10');

        $this->assertTrue($result['success']);
        $this->assertSame('created', $result['type']);
        $this->assertSame('Create new remote widget instance ID 501 successfully', (string)$result['success_message']);
        $this->assertSame([ApiHelper::REQUEST_SYNC_TYPE_PUSH], $this->dataHelper->calls['format']);
    }

    /**
     * A failed remote creation reports the reason given by the remote host
     *
     * @return void
     */
    public function testPushReportsFailedCreation(): void
    {
        $this->addLocal(10, 'promo', '1');
        $this->stubLookup($this->lookup([], false, [11]));
        $this->apiConnection = $this->createMock(ApiConnection::class);
        $this->apiConnection->expects($this->once())
            ->method('request')
            ->willReturn(['success' => false, 'message' => 'Invalid theme']);

        $result = $this->createProcessor()->push('10');

        $this->assertFalse($result['success']);
        $this->assertSame(
            'Fail to create new remote widget instance ID: 10 - Reason:Invalid theme',
            (string)$result['error_message']
        );
    }

    /**
     * A single remote instance is updated with the remote store views of my instance
     *
     * @return void
     */
    public function testPushUpdatesSingleRemoteInstance(): void
    {
        $this->addLocal(10, 'promo', '1,2');
        $this->stubLookup($this->lookup([$this->remote(77, 'promo', ['default'])], false, [11, 12]));
        $this->apiConnection = $this->createMock(ApiConnection::class);
        $this->apiConnection->expects($this->once())
            ->method('request')
            ->with(
                'PUT',
                Widget::SUTUNAM_CMS_WIDGET_API_ENDPOINT . '77',
                [],
                $this->callback(function (array $data): bool {
                    $this->assertSame([11, 12], array_values($data['widgetInstance']['store_ids']));
                    $this->assertSame(77, $data['widgetInstance']['id']);

                    return true;
                })
            )
            ->willReturn(['success' => true]);

        $result = $this->createProcessor()->push('10');

        $this->assertTrue($result['success']);
        $this->assertSame('updated', $result['type']);
        $this->assertSame('Update remote widget instance ID 77 successfully', (string)$result['success_message']);
        $this->assertSame('', (string)$result['error_message']);
    }

    /**
     * Overwrite disabled on the remote host: nothing is sent and the notice with the host name is shown once
     *
     * @return void
     */
    public function testPushWithRemoteOverwriteDisabled(): void
    {
        $this->dataHelper->cmsSyncConfigs[ConfigHelper::XML_CMS_DATA_SYNC_IS_OVERWRITE] = 0;
        $this->addLocal(10, 'promo', '1,2');
        $this->stubLookup($this->lookup([
            $this->remote(77, 'promo', ['default']),
            $this->remote(78, 'promo', ['fr']),
        ], false, [11, 12]));
        $this->apiConnection = $this->createMock(ApiConnection::class);
        $this->apiConnection->expects($this->never())->method('request');

        $result = $this->createProcessor()->push('10');

        $this->assertFalse($result['success']);
        $this->assertSame('Overwrite disabled on the remote host REMOTE', (string)$result['notice_message']);
        $this->assertSame('', (string)$result['error_message']);
        $this->assertSame(SyncResultLogger::STATUS_SKIPPED, $this->resultLogger->getStatus($result));
    }

    /**
     * Another instance of mine in the store views of the remote instance would be overwritten: nothing is sent
     *
     * @return void
     */
    public function testPushFailsWhenAnotherInstanceSharesRemoteInstance(): void
    {
        $this->addLocal(10, 'promo', '1');
        $this->addLocal(11, 'promo', '2');
        $this->stubLookup($this->lookup([$this->remote(77, 'promo', ['default', 'fr'])], false, [11]));
        $this->apiConnection = $this->createMock(ApiConnection::class);
        $this->apiConnection->expects($this->never())->method('request');

        $result = $this->createProcessor()->push('10');

        $this->assertFalse($result['success']);
        $this->assertStringContainsString(
            'There\'s other CMS widget instance affects',
            (string)$result['error_message']
        );
    }

    /**
     * My "All Store Views" instance does not conflict with the push of a store view instance
     *
     * @return void
     */
    public function testPushIgnoresMyAllStoreViewsInstanceInConflictCheck(): void
    {
        $this->addLocal(10, 'promo', '1');
        $this->addLocal(11, 'promo', '0');
        $this->stubLookup($this->lookup([$this->remote(77, 'promo', ['default'])], false, [11]));
        $this->apiConnection = $this->createMock(ApiConnection::class);
        $this->apiConnection->expects($this->once())->method('request')->willReturn(['success' => true]);

        $result = $this->createProcessor()->push('10');

        $this->assertTrue($result['success']);
    }

    /**
     * The remote instance of "All Store Views" only gets the content: it keeps its store views
     *
     * @return void
     */
    public function testPushToRemoteAllStoreViewsInstanceKeepsRemoteStoreViews(): void
    {
        $this->addLocal(10, 'promo', '1,2');
        $this->stubLookup($this->lookup([$this->remote(90, 'promo', ['admin'])], true, [11, 12]));
        $this->apiConnection = $this->createMock(ApiConnection::class);
        $this->apiConnection->expects($this->once())
            ->method('request')
            ->with(
                'PUT',
                Widget::SUTUNAM_CMS_WIDGET_API_ENDPOINT . '90',
                [],
                $this->callback(function (array $data): bool {
                    $this->assertSame(['0'], array_values($data['widgetInstance']['store_ids']));

                    return true;
                })
            )
            ->willReturn(['success' => true]);

        $result = $this->createProcessor()->push('10');

        $this->assertTrue($result['success']);
        $this->assertSame('updated', $result['type']);
    }

    /**
     * The remote instance of "All Store Views" is matched by its identifier: it gets my content, keeps its store views,
     * also when another instance of mine has the identifier
     *
     * @return void
     */
    public function testPushToRemoteAllStoreViewsInstanceUpdatesItWithAnotherInstance(): void
    {
        $this->addLocal(10, 'promo', '1');
        $this->addLocal(11, 'promo', '3');
        $this->stubLookup($this->lookup([$this->remote(90, 'promo', ['admin'])], true, [11]));
        $this->apiConnection = $this->createMock(ApiConnection::class);
        $this->apiConnection->expects($this->once())
            ->method('request')
            ->with(
                'PUT',
                Widget::SUTUNAM_CMS_WIDGET_API_ENDPOINT . '90',
                [],
                $this->callback(function (array $data): bool {
                    $this->assertSame(['0'], array_values($data['widgetInstance']['store_ids']));

                    return true;
                })
            )
            ->willReturn(['success' => true]);

        $result = $this->createProcessor()->push('10');

        $this->assertTrue($result['success']);
        $this->assertSame('updated', $result['type']);
        $this->assertSame('', (string)$result['error_message']);
    }

    /**
     * Several remote instances are each updated in their own store views; my store views left get a new one
     *
     * @return void
     */
    public function testPushUpdatesEachRemoteInstanceAndCreatesForLeftoverStoreViews(): void
    {
        $this->addLocal(10, 'promo', '1,2');
        $this->stubLookup($this->lookup([
            $this->remote(77, 'promo', ['default']),
            $this->remote(78, 'promo', ['default', 'es']),
        ], false, [11, 12]));
        $requests = [];
        $this->apiConnection = $this->createMock(ApiConnection::class);
        $this->apiConnection->expects($this->exactly(3))
            ->method('request')
            ->willReturnCallback(function (string $method, string $path, array $query, array $data) use (&$requests) {
                $storeIds = array_map('intval', array_values($data['widgetInstance']['store_ids']));
                $requests[] = [$method, $path, $storeIds];
                if ($method === 'POST') {
                    $this->assertArrayNotHasKey('id', $data['widgetInstance']);

                    return ['success' => true, 'data' => ['id' => 79]];
                }

                return $path === Widget::SUTUNAM_CMS_WIDGET_API_ENDPOINT . '78'
                    ? ['success' => false, 'message' => 'Locked']
                    : ['success' => true];
            });

        $result = $this->createProcessor()->push('10');

        $endpoint = Widget::SUTUNAM_CMS_WIDGET_API_ENDPOINT;
        $this->assertSame('PUT', $requests[0][0]);
        $this->assertSame($endpoint . '77', $requests[0][1]);
        $this->assertSame([11], $requests[0][2], 'remote instance keeps its store views');
        $this->assertSame($endpoint . '78', $requests[1][1]);
        $this->assertEqualsCanonicalizing([13, 11, 13], $requests[1][2], 'with its store views unknown to me');
        $this->assertSame(['POST', $endpoint, [12]], $requests[2]);
        $this->assertTrue($result['success']);
        $this->assertSame('updated', $result['type']);
        $this->assertSame(
            "Update remote widget instance ID 77 successfully\nCreated new remote widget instance ID 79 successfully",
            (string)$result['success_message']
        );
        $this->assertSame(
            'Fail to update remote widget instance ID: 78 - Reason:Locked',
            (string)$result['error_message']
        );
    }

    /**
     * "Push All" without any widget instance of mine
     *
     * @return void
     */
    public function testPushAllWithoutInstances(): void
    {
        $result = $this->createProcessor()->pushAll();

        $this->assertNotSame('', (string)$result['error_message']);
        $this->assertCounts($result, 0, 0, 0, 0);
    }

    /**
     * "Push All" counts each result of the item syncer: created, updated, skipped (notice only), failed
     *
     * @return void
     */
    public function testPushAllCountsEachResult(): void
    {
        foreach ([1, 2, 3, 4] as $id) {
            $this->addLocal($id, 'w' . $id, '1');
        }
        $responses = [
            1 => ['success' => true, 'type' => 'created', 'error_message' => '', 'notice_message' => ''],
            2 => ['success' => true, 'type' => 'updated', 'error_message' => '', 'notice_message' => ''],
            3 => ['success' => false, 'type' => '', 'error_message' => '', 'notice_message' => 'Overwrite disabled'],
            4 => ['success' => false, 'type' => '', 'error_message' => 'Remote down', 'notice_message' => ''],
        ];
        $this->itemSyncer = $this->createMock(ItemSyncer::class);
        $processor = $this->createProcessor();
        $this->itemSyncer->expects($this->exactly(4))
            ->method('sync')
            ->willReturnCallback(function ($syncedProcessor, $type, $action, $id) use ($processor, $responses) {
                $this->assertSame($processor, $syncedProcessor);
                $this->assertSame(ApiHelper::CMS_TYPE_WIDGET, $type);
                $this->assertSame(ApiHelper::REQUEST_SYNC_TYPE_PUSH, $action);

                return $responses[(int)$id];
            });

        $result = $processor->pushAll();

        $this->assertCounts($result, 1, 1, 1, 1);
        $this->assertSame('Push Widget ID: 4, Status: Remote down<br>', $result['error_message']);
        $this->assertSame('Push Widget ID: 3, Status: Overwrite disabled<br>', $result['notice_message']);
    }

    /**
     * Assert the counters of a "Pull All" or "Push All" result
     *
     * @param array $result
     * @param int $updated
     * @param int $created
     * @param int $skipped
     * @param int $failed
     * @return void
     */
    private function assertCounts(array $result, int $updated, int $created, int $skipped, int $failed): void
    {
        $this->assertSame(
            ['updated' => $updated, 'created' => $created, 'skipped' => $skipped, 'failed' => $failed],
            [
                'updated' => $result['total_update_success'],
                'created' => $result['total_create_success'],
                'skipped' => $result['total_skipped'],
                'failed' => $result['total_failed'],
            ],
            'Result: ' . strip_tags((string)$result['error_message'] . ' ' . $result['notice_message'])
        );
    }

    /**
     * Create the processor with the current doubles
     *
     * @return Widget
     */
    private function createProcessor(): Widget
    {
        $instanceFactory = $this->createStub(InstanceFactory::class);
        $instanceFactory->method('create')->willReturnCallback(function () {
            return $this->createInstance();
        });
        $collectionFactory = $this->createStub(CollectionFactory::class);
        $collectionFactory->method('create')->willReturnCallback(function () {
            return $this->createCollection();
        });
        $configHelper = $this->createStub(ConfigHelper::class);
        $configHelper->method('isOverwrite')->willReturnCallback(function () {
            return $this->overwrite;
        });
        $configHelper->method('isSyncMedia')->willReturnCallback(function () {
            return $this->syncMedia;
        });
        $configHelper->method('getSiteName')->willReturn('REMOTE');

        return new Widget(
            $instanceFactory,
            $this->apiHelper,
            $this->apiConnection,
            $this->dataHelper,
            $configHelper,
            $collectionFactory,
            $this->logger,
            $this->resultLogger,
            $this->itemSyncer ?? new ItemSyncer(
                $this->resultLogger,
                $this->logger,
                $this->createDisabledHistoryRecorder(),
                $this->createStub(ConfigHelper::class)
            ),
            new ContentCodec(
                $this->createConfiguredStub(AuthorizationInterface::class, ['isAllowed' => true]),
                new NullLogger()
            ),
            $this->createChangeDetector()
        );
    }

    /**
     * Create the fake change detector, driven by the skipUnchanged and localHashes properties
     *
     * @return ChangeDetector
     */
    private function createChangeDetector(): ChangeDetector
    {
        $detector = $this->createStub(ChangeDetector::class);
        $detector->method('isEnabled')->willReturnCallback(function (): bool {
            return $this->skipUnchanged;
        });
        $detector->method('getLocalHashes')->willReturnCallback(function (string $type, array $ids): array {
            if ($this->hashFailure !== null) {
                throw $this->hashFailure;
            }
            $this->hashCalls[] = [$type, $ids];
            $hashes = [];
            foreach ($ids as $id) {
                $hashes[$id] = $this->localHashes[$id] ?? null;
            }

            return $hashes;
        });
        $detector->method('isUnchanged')->willReturnCallback(function (?string $localHash, array $remote): bool {
            $this->unchangedCalls[] = [$localHash, $remote];

            return $localHash !== null && $localHash === ($remote[0]['sync_hash'] ?? null);
        });

        return $detector;
    }

    /**
     * Stub the search of the remote instances by identifier and store views
     *
     * @param array $lookup
     * @return void
     */
    private function stubLookup(array $lookup): void
    {
        $this->apiHelper = $this->createStub(ApiHelper::class);
        $this->apiHelper->method('getDataByIdentifierForStores')->willReturn($lookup);
    }

    /**
     * Stub the list of all remote instances
     *
     * @param array $remoteItems
     * @return void
     */
    private function stubAllCms(array $remoteItems): void
    {
        $this->apiHelper = $this->createStub(ApiHelper::class);
        $this->apiHelper->method('getAllCms')->willReturn($remoteItems);
    }

    /**
     * Result of ApiHelper::getDataByIdentifierForStores()
     *
     * @param array $items
     * @param bool $allStoreViews
     * @param int[] $storeIds
     * @param bool $failed
     * @return array
     */
    private function lookup(
        array $items,
        bool $allStoreViews = false,
        array $storeIds = [],
        bool $failed = false
    ): array {
        return ['items' => $items, 'all_store_views' => $allStoreViews, 'store_ids' => $storeIds, 'failed' => $failed];
    }

    /**
     * Remote widget instance as returned by the remote API
     *
     * @param int $id
     * @param string $identifier
     * @param string[] $storeCodes
     * @param array $data
     * @return array
     */
    private function remote(int $id, string $identifier, array $storeCodes, array $data = []): array
    {
        $storeIds = array_map(static function (string $code): int {
            return self::REMOTE_STORES[$code];
        }, $storeCodes);

        return array_merge([
            'id' => $id,
            'identifier' => $identifier,
            'title' => 'Remote',
            'instance_type' => 'Magento\Cms\Block\Widget\Block',
            'theme_code' => 'Hyva/default',
            'theme_id' => 3,
            'store_codes' => $storeCodes,
            'store_ids' => implode(',', $storeIds),
            'widget_parameters' => '{"url":"https:\/\/remote.test\/promo"}',
            'sort_order' => '0',
            'page_groups' => [['page_group' => 'all_pages', 'layout_handle' => 'default']],
        ], $data);
    }

    /**
     * Add one of my widget instances to the in-memory table
     *
     * @param int $id
     * @param string $identifier
     * @param string $storeIds
     * @param int $themeId
     * @param array $data
     * @return void
     */
    private function addLocal(int $id, string $identifier, string $storeIds, int $themeId = 4, array $data = []): void
    {
        $this->db->rows[$id] = array_merge([
            'instance_id' => $id,
            'identifier' => $identifier,
            'title' => 'Promo',
            'instance_type' => 'Magento\Cms\Block\Widget\Block',
            'theme_id' => (string)$themeId,
            'store_ids' => $storeIds,
            'widget_parameters' => '{"url":"https:\/\/local.test\/promo"}',
            'sort_order' => '0',
            'page_groups' => [['page_group' => 'all_pages', 'layout_handle' => 'default']],
        ], $data);
    }

    /**
     * Get the sorted store view IDs of one of my widget instances
     *
     * @param int $id
     * @return int[]
     */
    private function storesOf(int $id): array
    {
        $storeIds = array_map('intval', explode(',', (string)$this->db->rows[$id]['store_ids']));
        sort($storeIds);

        return $storeIds;
    }

    /**
     * Get the calls of the result logger of the given methods, with the success flag instead of the response
     *
     * @param string[] $methods
     * @return array
     */
    private function resultLoggerCalls(array $methods): array
    {
        $calls = [];
        foreach ($this->resultLogger->calls as $call) {
            if (!in_array($call[0], $methods, true)) {
                continue;
            }
            if ($call[0] === 'logResult') {
                $call[4] = !empty($call[4]['success']);
            }
            $calls[] = $call;
        }

        return $calls;
    }

    /**
     * Create a widget instance loaded from and saved to the in-memory table
     *
     * @return Instance
     */
    private function createInstance(): Instance
    {
        $instance = new class ($this->db) extends Instance {
            /**
             * @var \stdClass
             */
            private $fakeDb;

            /**
             * Constructor
             *
             * @param \stdClass $fakeDb
             */
            public function __construct(\stdClass $fakeDb)
            {
                $this->fakeDb = $fakeDb;
                $this->_idFieldName = 'instance_id';
            }

            /**
             * Load the row of the in-memory table
             *
             * @param int|string $modelId
             * @param string|null $field
             * @return $this
             */
            public function load($modelId, $field = null)
            {
                if ($this->fakeDb->loadException) {
                    throw $this->fakeDb->loadException;
                }
                if (isset($this->fakeDb->rows[(int)$modelId])) {
                    $this->setData($this->fakeDb->rows[(int)$modelId]);
                }

                return $this;
            }

            /**
             * Save the data into the in-memory table, with a new ID for a new instance
             *
             * @return $this
             */
            public function save()
            {
                if ($this->fakeDb->saveException) {
                    throw $this->fakeDb->saveException;
                }
                $id = (int)$this->getId() ?: $this->fakeDb->nextId++;
                $this->setId($id);
                $data = $this->getData();
                if (is_array($data['store_ids'] ?? null)) {
                    $data['store_ids'] = implode(',', $data['store_ids']);
                }
                $this->fakeDb->rows[$id] = $data;
                $this->fakeDb->saved[] = $id;

                return $this;
            }
        };
        (new \ReflectionProperty(Instance::class, 'serializer'))->setValue($instance, new Json());

        return $instance;
    }

    /**
     * Create a widget instance collection that filters the in-memory table as the SQL conditions would
     *
     * As a database collection, the matching instances are fetched once.
     *
     * @return Collection
     */
    // phpcs:ignore Generic.Metrics.NestingLevel.TooHigh
    private function createCollection(): Collection
    {
        $createInstance = function (array $row): Instance {
            return $this->createInstance()->setData($row);
        };
        $inFilterSizes = &$this->inFilterSizes;

        return new class ($this->db, $createInstance, $inFilterSizes) extends Collection {
            /**
             * @var int[]
             */
            private $fakeInFilterSizes;

            /**
             * @var \stdClass
             */
            private $fakeDb;

            /**
             * @var callable
             */
            private $fakeCreateInstance;

            /**
             * @var callable[]
             */
            private $fakeFilters = [];

            /**
             * @var array|null
             */
            private $fakeRows;

            /**
             * Constructor
             *
             * @param \stdClass $fakeDb
             * @param callable $createInstance
             * @param int[] $inFilterSizes
             */
            public function __construct(\stdClass $fakeDb, callable $createInstance, array &$inFilterSizes)
            {
                $this->fakeInFilterSizes = &$inFilterSizes;
                $this->fakeDb = $fakeDb;
                $this->fakeCreateInstance = $createInstance;
            }

            /**
             * Filter by identifier (eq), instance ID (neq) or theme ID
             *
             * @param string|array $field
             * @param mixed $condition
             * @return $this
             */
            public function addFieldToFilter($field, $condition = null)
            {
                if (is_array($condition) && isset($condition['in'])) {
                    $this->fakeInFilterSizes[] = count($condition['in']);
                }
                $this->fakeFilters[] = static function (array $row) use ($field, $condition): bool {
                    $value = (string)($row[$field] ?? '');
                    if (is_array($condition) && array_key_exists('eq', $condition)) {
                        return $value === (string)$condition['eq'];
                    }
                    if (is_array($condition) && array_key_exists('in', $condition)) {
                        return in_array($value, array_map('strval', $condition['in']), true);
                    }
                    if (is_array($condition) && array_key_exists('neq', $condition)) {
                        return $value !== (string)$condition['neq'];
                    }
                    if (is_array($condition)) {
                        throw new \LogicException('Unsupported condition on ' . $field);
                    }

                    return $value === (string)$condition;
                };

                return $this;
            }

            /**
             * Filter by store views, with "All Store Views" (0) unless told otherwise, as the real collection
             *
             * @param array|int $storeIds
             * @param bool $withDefaultStore
             * @return $this
             */
            public function addStoreFilter($storeIds = [], $withDefaultStore = true)
            {
                $storeIds = array_map('intval', (array)$storeIds);
                if ($withDefaultStore) {
                    $storeIds[] = 0;
                }
                $this->fakeFilters[] = static function (array $row) use ($storeIds): bool {
                    $rowStoreIds = array_map('intval', explode(',', (string)$row['store_ids']));

                    return (bool)array_intersect($rowStoreIds, $storeIds);
                };

                return $this;
            }

            /**
             * Get the number of matching instances
             *
             * @return int
             */
            public function getSize()
            {
                return count($this->getFakeRows());
            }

            /**
             * Get the IDs of the matching instances
             *
             * @return array
             */
            public function getAllIds()
            {
                return array_keys($this->getFakeRows());
            }

            /**
             * Iterate over the matching instances
             *
             * @return \ArrayIterator
             */
            #[\ReturnTypeWillChange]
            public function getIterator()
            {
                return new \ArrayIterator(array_map($this->fakeCreateInstance, array_values($this->getFakeRows())));
            }

            /**
             * Fetch the matching rows once
             *
             * @return array
             */
            private function getFakeRows(): array
            {
                if ($this->fakeRows === null) {
                    $this->fakeRows = array_filter($this->fakeDb->rows, function (array $row): bool {
                        foreach ($this->fakeFilters as $filter) {
                            if (!$filter($row)) {
                                return false;
                            }
                        }

                        return true;
                    });
                }

                return $this->fakeRows;
            }
        };
    }

    /**
     * Create the data helper with the store views and themes of both hosts, and the real picking and sorting
     *
     * @param array<string, int> $remoteStores remote store IDs by code, empty when their request fails
     * @return DataHelper
     */
    private function createDataHelper(array $remoteStores = self::REMOTE_STORES): DataHelper
    {
        return new class (self::MY_STORES, $remoteStores, self::THEMES) extends DataHelper {
            /**
             * @var array{format: string[], saveMedia: array}
             */
            public $calls = ['format' => [], 'saveMedia' => []];

            /**
             * @var array
             */
            public $cmsSyncConfigs = [ConfigHelper::XML_CMS_DATA_SYNC_IS_OVERWRITE => 1];

            /**
             * @var \Throwable|null
             */
            public $mediaException;

            /**
             * @var array<int, string>
             */
            private $fakeMyStores;

            /**
             * @var array<string, int>
             */
            private $fakeRemoteStores;

            /**
             * @var array<string, string>
             */
            private $fakeThemes;

            /**
             * Constructor
             *
             * @param array $myStores
             * @param array $remoteStores
             * @param array $themes
             */
            public function __construct(array $myStores, array $remoteStores, array $themes)
            {
                $this->fakeMyStores = $myStores;
                $this->fakeRemoteStores = $remoteStores;
                $this->fakeThemes = $themes;
            }

            /**
             * @inheritdoc
             */
            public function getStoreCodesByIds($storeIds)
            {
                $codes = [];
                foreach ($storeIds as $storeId) {
                    $codes[$storeId] = $this->fakeMyStores[(int)$storeId];
                }

                return $codes;
            }

            /**
             * @inheritdoc
             */
            public function hasRemoteStoreViews(): bool
            {
                return (bool)$this->fakeRemoteStores;
            }

            /**
             * @inheritdoc
             */
            public function getRemoteStoreIdsListByMyStoreCodes($myStoreCodes)
            {
                $result = [self::STORES_MAPPED => [], self::STORES_UNMAPPED => []];
                foreach ($myStoreCodes as $myStoreId => $myStoreCode) {
                    if (!isset($this->fakeRemoteStores[$myStoreCode])) {
                        $result[self::STORES_UNMAPPED][$myStoreCode] = $myStoreId;
                        continue;
                    }
                    $result[self::STORES_MAPPED][$myStoreCode] = $this->fakeRemoteStores[$myStoreCode];
                }

                return $result;
            }

            /**
             * @inheritdoc
             */
            public function getUnmappedRemoteStoreIdsByRemoteStoreCodes($remoteStoreCodes)
            {
                $result = [];
                foreach ($remoteStoreCodes as $code) {
                    if (!in_array($code, $this->fakeMyStores, true)) {
                        $result[] = $this->fakeRemoteStores[$code];
                    }
                }

                return $result;
            }

            /**
             * @inheritdoc
             */
            public function getMyMappedStoreIdsListByRemoteStoreCodes($remoteStoreCodes)
            {
                $result = [];
                foreach ($remoteStoreCodes as $code) {
                    $myStoreId = array_search($code, $this->fakeMyStores, true);
                    if ($myStoreId !== false) {
                        $result[] = (int)$myStoreId;
                    }
                }

                return $result;
            }

            /**
             * @inheritdoc
             */
            public function getMyStoreIdsOnRemoteHost(): array
            {
                $storeIds = [];
                foreach ($this->fakeMyStores as $storeId => $code) {
                    if ($storeId !== 0 && isset($this->fakeRemoteStores[$code])) {
                        $storeIds[] = $storeId;
                    }
                }

                return $storeIds;
            }

            /**
             * @inheritdoc
             */
            public function getThemeIdByCode($themeCode)
            {
                return $this->fakeThemes[(string)$themeCode] ?? false;
            }

            /**
             * Keep the main fields, with the domain of the other host in the parameters
             *
             * @param mixed $widgetInstanceParams
             * @param string $action
             * @return array
             */
            public function formatWidgetInstanceParams($widgetInstanceParams, $action): array
            {
                if ($widgetInstanceParams instanceof DataObject) {
                    $widgetInstanceParams = $widgetInstanceParams->getData();
                }
                $this->calls['format'][] = $action;
                $domains = ['https:\/\/remote.test', 'https:\/\/local.test'];
                if ($action !== 'pull') {
                    $domains = array_reverse($domains);
                }
                $themeCodes = array_flip($this->fakeThemes);

                return [
                    'identifier' => $widgetInstanceParams['identifier'] ?? '',
                    'title' => $widgetInstanceParams['title'] ?? '',
                    'instance_type' => $widgetInstanceParams['instance_type'] ?? '',
                    'theme_code' => $widgetInstanceParams['theme_code']
                        ?? $themeCodes[(string)$widgetInstanceParams['theme_id']] ?? '',
                    'widget_parameters' => str_replace(
                        $domains[0],
                        $domains[1],
                        (string)$widgetInstanceParams['widget_parameters']
                    ),
                    'sort_order' => $widgetInstanceParams['sort_order'] ?? '',
                ];
            }

            /**
             * @inheritdoc
             */
            public function formatPageGroupsToSave($listPageGroup)
            {
                return array_map(static function (array $group): array {
                    return ['page_group' => $group['page_group'], 'formatted' => 'save'];
                }, $listPageGroup);
            }

            /**
             * @inheritdoc
             */
            public function formatPageGroupsToParams($listPageGroupParams)
            {
                return array_map(static function (array $group): array {
                    return ['page_group' => $group['page_group'], 'formatted' => 'params'];
                }, $listPageGroupParams);
            }

            /**
             * @inheritdoc
             */
            public function getAllImageFromCmsContent($cmsContent)
            {
                return ['wysiwyg/promo.jpg'];
            }

            /**
             * @inheritdoc
             */
            public function saveAllImageFromCmsContent($cmsContent)
            {
                if ($this->mediaException) {
                    throw $this->mediaException;
                }
                $this->calls['saveMedia'][] = [$cmsContent];
            }

            /**
             * @inheritdoc
             */
            public function getCmsSyncConfigs()
            {
                return $this->cmsSyncConfigs;
            }
        };
    }

    /**
     * Create a result logger that keeps its calls instead of logging them, with the real status computation
     *
     * @return SyncResultLogger
     */
    private function createResultLogger(): SyncResultLogger
    {
        return new class extends SyncResultLogger {
            /**
             * @var array[]
             */
            public $calls = [];

            /**
             * Constructor without the database
             */
            public function __construct()
            {
            }

            /**
             * @inheritdoc
             */
            public function logResult(string $type, string $action, int $cmsId, array $response): void
            {
                $this->calls[] = ['logResult', $type, $action, $cmsId, $response];
            }

            /**
             * @inheritdoc
             */
            public function logNotCreated(string $type, string $identifier, $storeCodes, string $message): void
            {
                $this->calls[] = ['logNotCreated', $type, $identifier, $storeCodes, $message];
            }
        };
    }
}
