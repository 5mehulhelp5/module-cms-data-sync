<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2026 Sutunam https://www.sutunam.com/
 */

declare(strict_types=1);

namespace Sutunam\CmsDataSync\Test\Unit\Model\History;

use Magento\Framework\Serialize\Serializer\Json;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Sutunam\CmsDataSync\Helper\ApiHelper;
use Sutunam\CmsDataSync\Helper\Config;
use Sutunam\CmsDataSync\Model\History\HistoryRecorder;
use Sutunam\CmsDataSync\Model\History\SnapshotReader;
use Sutunam\CmsDataSync\Model\ResourceModel\History as HistoryResource;

/**
 * The mocks of setUp() have expectations in some tests only
 */
#[AllowMockObjectsWithoutExpectations]
class HistoryRecorderTest extends TestCase
{
    private const BEFORE = ['fields' => ['identifier' => 'footer', 'content' => 'old'], 'store_ids' => [0]];

    /**
     * @var SnapshotReader&MockObject
     */
    private $reader;

    /**
     * @var HistoryResource&MockObject
     */
    private $resource;

    /**
     * @var LoggerInterface&MockObject
     */
    private $logger;

    /**
     * Set up the mocks
     *
     * @return void
     */
    protected function setUp(): void
    {
        $this->reader = $this->createMock(SnapshotReader::class);
        $this->reader->method('isSupported')->willReturn(true);
        $this->resource = $this->createMock(HistoryResource::class);
        $this->logger = $this->createMock(LoggerInterface::class);
    }

    /**
     * Create the recorder with the given number of versions per item
     *
     * @param int $limit
     * @return HistoryRecorder
     */
    private function createRecorder(int $limit = 3): HistoryRecorder
    {
        $config = $this->createStub(Config::class);
        $config->method('getHistoryLimit')->willReturn($limit);

        return new HistoryRecorder($this->reader, $this->resource, $config, new Json(), $this->logger);
    }

    /**
     * A changed item gets a version with its data before the change, and the oldest versions are deleted
     *
     * @return void
     */
    public function testRecordKeepsVersionOfChangedItem(): void
    {
        $this->reader->method('read')->willReturn(['fields' => ['identifier' => 'footer', 'content' => 'new']]);
        $this->resource->expects($this->once())->method('addEntry')->with([
            HistoryResource::ENTITY_TYPE => ApiHelper::CMS_TYPE_BLOCK,
            HistoryResource::ENTITY_ID => 7,
            HistoryResource::IDENTIFIER => 'footer',
            HistoryResource::ACTION => HistoryRecorder::ACTION_PULL,
            HistoryResource::SOURCE => 'DEV',
            HistoryResource::REQUESTED_BY => 'admin',
            HistoryResource::SNAPSHOT => json_encode(self::BEFORE),
        ]);
        $this->resource->expects($this->once())->method('prune')->with(ApiHelper::CMS_TYPE_BLOCK, 7, 3);

        $this->assertTrue(
            $this->createRecorder()->record(
                ApiHelper::CMS_TYPE_BLOCK,
                '7',
                self::BEFORE,
                HistoryRecorder::ACTION_PULL,
                'admin',
                'DEV'
            )
        );
    }

    /**
     * An item that the sync did not change gets no version: the same pull again keeps the older versions
     *
     * @return void
     */
    public function testRecordSkipsUnchangedItem(): void
    {
        $this->reader->method('read')->willReturn(self::BEFORE);
        $this->resource->expects($this->never())->method('addEntry');

        $this->assertFalse(
            $this->createRecorder()->record(ApiHelper::CMS_TYPE_PAGE, 7, self::BEFORE, HistoryRecorder::ACTION_PUSH)
        );
    }

    /**
     * No version without data read before the change (new item) or when the history is disabled
     *
     * @return void
     */
    public function testRecordSkipsNewItemAndDisabledHistory(): void
    {
        $this->reader->expects($this->never())->method('read');
        $this->resource->expects($this->never())->method('addEntry');

        $this->assertFalse(
            $this->createRecorder()->record(ApiHelper::CMS_TYPE_BLOCK, 7, null, HistoryRecorder::ACTION_PUSH)
        );
        $this->assertFalse(
            $this->createRecorder(0)->record(ApiHelper::CMS_TYPE_BLOCK, 7, self::BEFORE, HistoryRecorder::ACTION_PUSH)
        );
        $this->assertNull($this->createRecorder(0)->capture(ApiHelper::CMS_TYPE_BLOCK, 7));
    }

    /**
     * An error of the history is logged and never thrown: the sync goes on
     *
     * @return void
     */
    public function testErrorsAreLoggedNotThrown(): void
    {
        $this->reader->method('read')->willThrowException(new \RuntimeException('db down'));
        $this->logger->expects($this->exactly(2))->method('error');
        $recorder = $this->createRecorder();

        $this->assertNull($recorder->capture(ApiHelper::CMS_TYPE_WIDGET, 2));
        $this->assertFalse(
            $recorder->record(ApiHelper::CMS_TYPE_WIDGET, 2, self::BEFORE, HistoryRecorder::ACTION_PULL)
        );
    }

    /**
     * Capture reads the item through the snapshot reader
     *
     * @return void
     */
    public function testCaptureReadsItem(): void
    {
        $this->reader->expects($this->once())->method('read')->with(ApiHelper::CMS_TYPE_PAGE, 4)
            ->willReturn(self::BEFORE);

        $this->assertSame(self::BEFORE, $this->createRecorder()->capture(ApiHelper::CMS_TYPE_PAGE, '4'));
    }

    /**
     * track() runs the change and keeps the version read before it, also when the change throws
     *
     * @return void
     */
    public function testTrackKeepsVersionAlsoWhenTheChangeThrows(): void
    {
        $changed = ['fields' => ['identifier' => 'footer', 'content' => 'new']];
        $this->reader->method('read')->willReturnOnConsecutiveCalls(self::BEFORE, $changed, self::BEFORE, $changed);
        $this->resource->expects($this->exactly(2))->method('addEntry');
        $recorder = $this->createRecorder();

        $this->assertSame(
            'saved',
            $recorder->track(ApiHelper::CMS_TYPE_BLOCK, 7, fn () => 'saved', HistoryRecorder::ACTION_PUSH)
        );
        $this->expectExceptionMessage('media');
        $recorder->track(
            ApiHelper::CMS_TYPE_BLOCK,
            7,
            function () {
                throw new \RuntimeException('media');
            },
            HistoryRecorder::ACTION_PULL
        );
    }

    /**
     * During a run, an item pulled several times keeps one version: the one before the run
     *
     * @return void
     */
    public function testRunKeepsOneVersionPerItem(): void
    {
        $this->reader->method('read')->willReturn(['fields' => ['content' => 'current']]);
        $this->resource->expects($this->exactly(3))->method('addEntry');
        $recorder = $this->createRecorder();

        $recorder->beginRun();
        $this->assertTrue($recorder->record(ApiHelper::CMS_TYPE_BLOCK, 7, self::BEFORE, HistoryRecorder::ACTION_PULL));
        $this->assertFalse($recorder->record(ApiHelper::CMS_TYPE_BLOCK, 7, self::BEFORE, HistoryRecorder::ACTION_PULL));
        $this->assertTrue($recorder->record(ApiHelper::CMS_TYPE_PAGE, 7, self::BEFORE, HistoryRecorder::ACTION_PULL));
        $recorder->endRun();

        $this->assertTrue($recorder->record(ApiHelper::CMS_TYPE_BLOCK, 7, self::BEFORE, HistoryRecorder::ACTION_PULL));
    }

    /**
     * The requester closure is only called when a version is kept
     *
     * @return void
     */
    public function testRequesterIsResolvedOnlyForAKeptVersion(): void
    {
        $this->reader->method('read')->willReturnOnConsecutiveCalls(self::BEFORE, ['fields' => []]);
        $calls = 0;
        $requester = function () use (&$calls) {
            $calls++;
            return 'api_user';
        };
        $this->resource->expects($this->once())->method('addEntry')
            ->with($this->callback(fn (array $entry) => $entry[HistoryResource::REQUESTED_BY] === 'api_user'));
        $recorder = $this->createRecorder();

        $this->assertFalse(
            $recorder->record(ApiHelper::CMS_TYPE_PAGE, 7, self::BEFORE, HistoryRecorder::ACTION_PUSH, $requester)
        );
        $this->assertSame(0, $calls);
        $this->assertTrue(
            $recorder->record(ApiHelper::CMS_TYPE_PAGE, 7, self::BEFORE, HistoryRecorder::ACTION_PUSH, $requester)
        );
        $this->assertSame(1, $calls);
    }

    /**
     * keep() always adds the version and throws its errors (used by the restore)
     *
     * @return void
     */
    public function testKeepThrowsItsErrors(): void
    {
        $this->resource->method('addEntry')->willThrowException(new \RuntimeException('db down'));
        $this->logger->expects($this->never())->method('error');

        $this->expectException(\RuntimeException::class);
        $this->createRecorder()->keep(ApiHelper::CMS_TYPE_BLOCK, 7, self::BEFORE, HistoryRecorder::ACTION_RESTORE);
    }

    /**
     * An error reading the config is logged: capture() never throws, so a sync run goes on
     *
     * @return void
     */
    public function testConfigErrorIsLoggedNotThrown(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('getHistoryLimit')->willThrowException(new \RuntimeException('config'));
        $this->logger->expects($this->exactly(2))->method('error');
        $recorder = new HistoryRecorder($this->reader, $this->resource, $config, new Json(), $this->logger);

        $this->assertNull($recorder->capture(ApiHelper::CMS_TYPE_BLOCK, 7));
        $this->assertFalse($recorder->record(ApiHelper::CMS_TYPE_BLOCK, 7, self::BEFORE, HistoryRecorder::ACTION_PULL));
    }
}
