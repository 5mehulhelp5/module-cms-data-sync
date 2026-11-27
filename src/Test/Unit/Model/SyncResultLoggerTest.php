<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2026 Sutunam https://www.sutunam.com/
 */

declare(strict_types=1);

namespace Sutunam\CmsDataSync\Test\Unit\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Sutunam\CmsDataSync\Helper\ApiHelper;
use Sutunam\CmsDataSync\Model\SyncResultLogger;

/**
 * Result logger tests on a fake connection: every query reads the rows of its table, every log line is kept
 */
class SyncResultLoggerTest extends TestCase
{
    private const PAGE = ApiHelper::CMS_TYPE_PAGE;
    private const BLOCK = ApiHelper::CMS_TYPE_BLOCK;
    private const WIDGET = ApiHelper::CMS_TYPE_WIDGET;
    private const PULL = ApiHelper::REQUEST_SYNC_TYPE_PULL;
    private const PUSH = ApiHelper::REQUEST_SYNC_TYPE_PUSH;
    private const PREFIX = 'm_';

    /**
     * @var array<string, array> table => row returned by fetchRow
     */
    private $rows = [];

    /**
     * @var array<string, array> table => values returned by fetchCol
     */
    private $cols = [];

    /**
     * @var array<string, \Exception> table => exception thrown by a read of the table
     */
    private $readFailures = [];

    /**
     * @var string[] tables read, in order
     */
    private $reads = [];

    /**
     * @var array<int, array{level: string, message: string, context: array}>
     */
    private $logs = [];

    /**
     * @var array<int, string> select object id => table
     */
    private $selectTables = [];

    /**
     * @var SyncResultLogger
     */
    private $resultLogger;

    /**
     * Create the result logger with a fake connection and a logger that keeps the messages
     *
     * @return void
     */
    protected function setUp(): void
    {
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturnCallback(function () {
            return $this->createSelect();
        });
        $connection->method('fetchRow')->willReturnCallback(function ($select) {
            return $this->rows[$this->read($select)] ?? false;
        });
        $connection->method('fetchCol')->willReturnCallback(function ($select) {
            return $this->cols[$this->read($select)] ?? [];
        });
        $connection->method('fetchPairs')->willReturnCallback(function ($select) {
            return $this->read($select) === self::PREFIX . 'store'
                ? [0 => 'admin', 1 => 'default', 2 => 'fr', 3 => 'de']
                : [];
        });

        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnCallback(static function ($name) {
            return self::PREFIX . $name;
        });

        $logger = $this->createStub(LoggerInterface::class);
        foreach (['info', 'warning', 'error', 'critical'] as $level) {
            $logger->method($level)->willReturnCallback(function ($message, array $context = []) use ($level) {
                $this->logs[] = ['level' => $level, 'message' => (string)$message, 'context' => $context];
            });
        }

        $this->resultLogger = new SyncResultLogger($resource, $logger);
    }

    /**
     * The status follows the success flag, the error and the notice of the response
     *
     * @return void
     */
    public function testGetStatus(): void
    {
        $cases = [
            'success' => [['success' => true], SyncResultLogger::STATUS_SYNCED],
            'success with notice' => [['success' => true, 'notice_message' => 'n'], SyncResultLogger::STATUS_SYNCED],
            'success with error' => [
                ['success' => true, 'error_message' => 'Store fr failed'],
                SyncResultLogger::STATUS_WARNING,
            ],
            'success with empty markup error' => [
                ['success' => true, 'error_message' => ' <br/> '],
                SyncResultLogger::STATUS_SYNCED,
            ],
            'notice only' => [
                ['success' => false, 'notice_message' => 'Overwrite disabled'],
                SyncResultLogger::STATUS_SKIPPED,
            ],
            'error and notice' => [
                ['success' => false, 'error_message' => 'e', 'notice_message' => 'n'],
                SyncResultLogger::STATUS_FAILED,
            ],
            'nothing' => [[], SyncResultLogger::STATUS_FAILED],
            'empty markup notice' => [['notice_message' => '<br>'], SyncResultLogger::STATUS_FAILED],
        ];
        foreach ($cases as $name => [$response, $expected]) {
            $this->assertSame($expected, $this->resultLogger->getStatus($response), $name);
        }
    }

    /**
     * A synced or skipped item is neither logged nor read
     *
     * @return void
     */
    public function testSyncedAndSkippedItemsAreNotLogged(): void
    {
        $this->givenPage(5, 'home', [1]);

        $this->resultLogger->logResult(self::PAGE, self::PUSH, 5, ['success' => true, 'type' => 'created']);
        $this->resultLogger->logResult(self::PAGE, self::PULL, 5, ['success' => false, 'notice_message' => 'Skip']);

        $this->assertSame([], $this->logs);
        $this->assertSame([], $this->reads);
    }

    /**
     * A failure is logged on one line with the item identifier, sorted store views and the admin user
     *
     * @return void
     */
    public function testFailureIsLoggedOnOneLine(): void
    {
        $this->givenPage(5, 'home', [2, 1]);
        $this->resultLogger->setRequestedBy('admin_user');

        $this->resultLogger->logResult(self::PAGE, self::PUSH, 5, [
            'success' => false,
            'error_message' => 'Line 1<br>Line <b>2</b>',
        ]);

        $this->assertSame([[
            'level' => 'warning',
            'message' => 'Sync failed: push Page ID 5 "home" (default, fr): Line 1 | Line 2',
            'context' => ['requested_by' => 'admin_user'],
        ]], $this->logs);
    }

    /**
     * A partly failed item is logged as a warning with its notice; a failure without error says so
     *
     * @return void
     */
    public function testWarningAndUnknownError(): void
    {
        $this->givenPage(5, 'home', [1]);

        $this->resultLogger->logResult(self::PAGE, self::PUSH, 5, [
            'success' => true,
            'error_message' => 'Store fr: failed',
            'notice_message' => 'Image kept',
        ]);
        $this->resultLogger->logResult(self::PAGE, self::PUSH, 5, ['success' => false]);

        $this->assertSame(
            [
                'Sync warning: push Page ID 5 "home" (default): Store fr: failed | Image kept',
                'Sync failed: push Page ID 5 "home" (default): Unknown error',
            ],
            array_column($this->logs, 'message')
        );
    }

    /**
     * A widget reads its store views from its store_ids column, the store codes are read once
     *
     * @return void
     */
    public function testWidgetStoreCodesFromStoreIdsColumn(): void
    {
        $this->rows[self::PREFIX . 'widget_instance'] = ['identifier' => 'promo', 'store_ids' => '3,0'];

        $this->resultLogger->logResult(self::WIDGET, self::PULL, 7, ['error_message' => 'Bad theme']);
        $this->resultLogger->logResult(self::WIDGET, self::PULL, 7, ['error_message' => 'Bad theme']);

        $this->assertSame(
            'Sync failed: pull Widget ID 7 "promo" (admin, de): Bad theme',
            $this->logs[0]['message']
        );
        $this->assertSame(1, count(array_keys($this->reads, self::PREFIX . 'store', true)));
        $this->assertNotContains(self::PREFIX . 'cms_page_store', $this->reads);
    }

    /**
     * An item missing locally, or whose labels cannot be read, is still logged without its labels
     *
     * @return void
     */
    public function testItemWithoutLabelsIsStillLogged(): void
    {
        $this->resultLogger->logResult(self::BLOCK, self::PUSH, 9, ['error_message' => 'Gone']);
        $this->readFailures[self::PREFIX . 'cms_page'] = new \RuntimeException('DB down');
        $this->resultLogger->logResult(self::PAGE, self::PUSH, 5, ['error_message' => 'Timeout']);

        $this->assertSame('Sync failed: push Block ID 9 "?" (): Gone', $this->logs[0]['message']);
        $this->assertSame('error', $this->logs[1]['level']);
        $this->assertSame('Cannot read the CMS item of the sync log: DB down', $this->logs[1]['message']);
        $this->assertSame('Sync failed: push Page ID 5 "?" (): Timeout', $this->logs[2]['message']);
    }

    /**
     * An unknown type or an empty ID is logged without reading the database
     *
     * @return void
     */
    public function testUnknownTypeOrEmptyIdIsNotRead(): void
    {
        $this->resultLogger->logResult('Product', self::PUSH, 5, ['error_message' => 'e']);
        $this->resultLogger->logResult(self::PAGE, self::PUSH, 0, ['error_message' => 'e']);

        $this->assertSame([], $this->reads);
        $this->assertCount(2, $this->logs);
    }

    /**
     * A remote item that could not be created is logged with its identifier and sorted remote store views
     *
     * @return void
     */
    public function testLogNotCreated(): void
    {
        $this->resultLogger->setRequestedBy('john');

        $this->resultLogger->logNotCreated(self::BLOCK, 'footer', ['fr', 'default', 'fr'], 'Save <b>failed</b>');

        $this->assertSame([[
            'level' => 'warning',
            'message' => 'Sync failed: pull Block ID new "footer" (default, fr): Save failed',
            'context' => ['requested_by' => 'john'],
        ]], $this->logs);
        $this->assertSame([], $this->reads);
    }

    /**
     * The items of a request that could not be processed are logged on one line, nothing without items
     *
     * @return void
     */
    public function testLogRequestFailed(): void
    {
        $this->resultLogger->setRequestedBy('john');

        $this->resultLogger->logRequestFailed(self::PAGE, self::PUSH, [], 'Lock busy');
        $this->resultLogger->logRequestFailed(self::PAGE, self::PUSH, [1, 2], 'Queue <i>down</i>');

        $this->assertSame([[
            'level' => 'warning',
            'message' => 'Sync failed: push Page IDs 1,2: Queue down',
            'context' => ['requested_by' => 'john'],
        ]], $this->logs);
    }

    /**
     * Add a local page with its store views
     *
     * @param int $pageId
     * @param string $identifier
     * @param int[] $storeIds
     * @return void
     */
    private function givenPage(int $pageId, string $identifier, array $storeIds): void
    {
        $this->rows[self::PREFIX . 'cms_page'] = ['identifier' => $identifier];
        $this->cols[self::PREFIX . 'cms_page_store'] = array_map('strval', $storeIds);
    }

    /**
     * Create a select that remembers its table
     *
     * @return Select
     */
    private function createSelect(): Select
    {
        $select = $this->createStub(Select::class);
        $selectId = spl_object_id($select);
        $select->method('from')->willReturnCallback(function ($table) use ($select, $selectId) {
            $this->selectTables[$selectId] = (string)$table;
            return $select;
        });
        $select->method('where')->willReturn($select);

        return $select;
    }

    /**
     * Register the read of a select and get its table
     *
     * @param mixed $select
     * @return string
     * @throws \Exception
     */
    private function read($select): string
    {
        $table = $this->selectTables[spl_object_id($select)] ?? '';
        $this->reads[] = $table;
        if (isset($this->readFailures[$table])) {
            throw $this->readFailures[$table];
        }

        return $table;
    }
}
