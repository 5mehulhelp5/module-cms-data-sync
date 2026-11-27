<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2026 Sutunam https://www.sutunam.com/
 */

declare(strict_types=1);

namespace Sutunam\CmsDataSync\Test\Unit\Model\Content;

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Sutunam\CmsDataSync\Helper\Config;
use Sutunam\CmsDataSync\Model\Content\ChangeDetector;
use Sutunam\CmsDataSync\Model\Content\HashProvider;
use Sutunam\CmsDataSync\Model\History\SnapshotReader;

class ChangeDetectorTest extends TestCase
{
    /**
     * @var Config|Stub
     */
    private $config;

    /**
     * @var HashProvider|Stub|MockObject
     */
    private $hashProvider;

    /**
     * @var SnapshotReader|Stub|MockObject
     */
    private $snapshotReader;

    /**
     * @inheritdoc
     */
    protected function setUp(): void
    {
        $this->snapshotReader = $this->createStub(SnapshotReader::class);
        $this->config = $this->createStub(Config::class);
        $this->hashProvider = $this->createStub(HashProvider::class);
    }

    /**
     * Equal hashes mean the item is unchanged
     *
     * @return void
     */
    public function testEqualHashIsUnchanged(): void
    {
        $this->assertTrue($this->createDetector(true)->isUnchanged('abc', [['sync_hash' => 'abc']]));
    }

    /**
     * A remote item without hash (older version) is changed
     *
     * @return void
     */
    public function testRemoteWithoutHashIsChanged(): void
    {
        $detector = $this->createDetector(true);
        $this->assertFalse($detector->isUnchanged('abc', [['identifier' => 'home']]));
        $this->assertFalse($detector->isUnchanged('abc', [['sync_hash' => null]]));
        $this->assertFalse($detector->isUnchanged('abc', []));
    }

    /**
     * A local hash that could not be computed is changed
     *
     * @return void
     */
    public function testNullLocalHashIsChanged(): void
    {
        $detector = $this->createDetector(true);
        $this->assertFalse($detector->isUnchanged(null, [['sync_hash' => 'abc']]));
        $this->assertFalse($detector->isUnchanged('', [['sync_hash' => '']]));
    }

    /**
     * An empty remote hash never matches
     *
     * @return void
     */
    public function testEmptyRemoteHashNeverMatches(): void
    {
        $this->assertFalse($this->createDetector(true)->isUnchanged('abc', [['sync_hash' => '']]));
    }

    /**
     * Nothing is unchanged when the setting is disabled
     *
     * @return void
     */
    public function testDisabledIsNeverUnchanged(): void
    {
        $this->assertFalse($this->createDetector(false)->isUnchanged('abc', [['sync_hash' => 'abc']]));
    }

    /**
     * One matching item among several remote items is enough
     *
     * @return void
     */
    public function testOneOfSeveralRemoteItemsMatches(): void
    {
        $remoteItems = [
            ['sync_hash' => 'other', 'store_code' => ['fr']],
            'not-an-array',
            ['sync_hash' => 123, 'store_code' => ['de']],
            ['sync_hash' => 'abc', 'store_code' => ['en']],
        ];
        $this->assertTrue($this->createDetector(true)->isUnchanged('abc', $remoteItems));
    }

    /**
     * Another remote item of overlapping store views with other content is changed by the sync: no skip
     *
     * @return void
     */
    public function testOverlappingRemoteItemWithOtherContentIsChanged(): void
    {
        $detector = $this->createDetector(true);

        $this->assertFalse($detector->isUnchanged('abc', [
            ['sync_hash' => 'abc', 'store_codes' => ['default']],
            ['sync_hash' => 'old', 'store_codes' => ['default', 'fr']],
        ]), 'widget instances whose store views overlap');
        $this->assertFalse($detector->isUnchanged('abc', [
            ['sync_hash' => 'abc', 'store_code' => ['en']],
            ['sync_hash' => 'old'],
        ]), 'a remote item without store views is taken as overlapping');
        $this->assertTrue($detector->isUnchanged('abc', [
            ['sync_hash' => 'abc', 'store_codes' => 'default'],
            ['sync_hash' => 'old', 'store_codes' => 'fr,de'],
        ]), 'store codes given as a string');
    }

    /**
     * The local hashes are not computed when the setting is disabled
     *
     * @return void
     */
    public function testGetLocalHashesDisabledDoesNotCompute(): void
    {
        $this->hashProvider = $this->createMock(HashProvider::class);
        $this->hashProvider->expects($this->never())->method('getHashes');

        $this->assertSame([], $this->createDetector(false)->getLocalHashes('page', [1, 2]));
    }

    /**
     * The local hashes come from the provider when enabled
     *
     * @return void
     */
    public function testGetLocalHashesEnabled(): void
    {
        $this->hashProvider = $this->createMock(HashProvider::class);
        $this->hashProvider->expects($this->once())->method('getHashes')
            ->with('page', [1, 2])->willReturn([1 => 'a', 2 => null]);

        $this->assertSame([1 => 'a', 2 => null], $this->createDetector(true)->getLocalHashes('page', [1, 2]));
    }

    /**
     * The local identifiers come from one batch read of the snapshots; missing items are absent
     *
     * @return void
     */
    public function testGetLocalIdentifiers(): void
    {
        $this->snapshotReader = $this->createMock(SnapshotReader::class);
        $this->snapshotReader->expects($this->never())->method('readMany');
        $this->snapshotReader->expects($this->once())->method('readIdentifiers')->with('page', [1, 2, 3])
            ->willReturn([1 => 'home']);

        $this->assertSame([1 => 'home'], $this->createDetector(true)->getLocalIdentifiers('page', [1, 2, 3]));
    }

    /**
     * Detector with the setting enabled or not
     *
     * @param bool $enabled
     * @return ChangeDetector
     */
    private function createDetector(bool $enabled): ChangeDetector
    {
        $this->config->method('isSkipUnchanged')->willReturn($enabled);

        return new ChangeDetector($this->config, $this->hashProvider, $this->snapshotReader);
    }
}
