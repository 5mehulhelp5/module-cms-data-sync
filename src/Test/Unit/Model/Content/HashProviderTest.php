<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2026 Sutunam https://www.sutunam.com/
 */

declare(strict_types=1);

namespace Sutunam\CmsDataSync\Test\Unit\Model\Content;

use Magento\Framework\Exception\NoSuchEntityException;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Sutunam\CmsDataSync\Model\Content\BlockIdentifierResolver;
use Sutunam\CmsDataSync\Model\Content\HashProvider;
use Sutunam\CmsDataSync\Model\Content\SyncHash;
use Sutunam\CmsDataSync\Model\History\SnapshotReader;

#[AllowMockObjectsWithoutExpectations]
class HashProviderTest extends TestCase
{
    /**
     * @var SnapshotReader&MockObject
     */
    private $reader;

    /**
     * @var SyncHash&MockObject
     */
    private $syncHash;

    /**
     * @var BlockIdentifierResolver&MockObject
     */
    private $resolver;

    /**
     * @var LoggerInterface&MockObject
     */
    private $logger;

    /**
     * @var HashProvider
     */
    private $provider;

    /**
     * @inheritDoc
     */
    protected function setUp(): void
    {
        $this->reader = $this->createMock(SnapshotReader::class);
        $this->syncHash = $this->createMock(SyncHash::class);
        $this->resolver = $this->createMock(BlockIdentifierResolver::class);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->provider = new HashProvider($this->reader, $this->syncHash, $this->resolver, $this->logger);
    }

    public function testHashesEveryItem(): void
    {
        $this->reader->expects($this->once())->method('readMany')->with('Block', [1, 2])
            ->willReturn([1 => ['n' => 1], 2 => ['n' => 2]]);
        $this->syncHash->expects($this->once())->method('clear');
        $this->syncHash->method('getBlockIds')->willReturn([]);
        $this->syncHash->method('calculate')->willReturnCallback(
            static function (string $type, array $snapshot): string {
                return 'h' . $snapshot['n'];
            }
        );

        $this->assertSame([1 => 'h1', 2 => 'h2'], $this->provider->getHashes('Block', [1, 2, 1]));
    }

    public function testPreloadsBlockIdentifiersOnce(): void
    {
        $this->reader->method('readMany')->willReturn([1 => ['n' => 1], 2 => ['n' => 2]]);
        $this->syncHash->method('getBlockIds')->willReturnOnConsecutiveCalls([5, 6], [6, 7]);
        $this->syncHash->method('calculate')->willReturn('h');
        $this->resolver->expects($this->once())->method('preload')->with([5, 6, 6, 7]);

        $this->provider->getHashes('Page', [1, 2]);
    }

    public function testMissingItemIsNull(): void
    {
        $this->reader->method('readMany')->willReturn([1 => ['n' => 1]]);
        $this->syncHash->method('getBlockIds')->willReturn([]);
        $this->syncHash->method('calculate')->willReturn('h1');
        $this->logger->expects($this->never())->method('error');

        $this->assertSame([3 => null, 1 => 'h1'], $this->provider->getHashes('Block', [3, 1]));
    }

    public function testHashErrorIsNullAndLogged(): void
    {
        $this->reader->method('readMany')
            ->willReturn([1 => ['n' => 1], 2 => ['n' => 2], 3 => ['n' => 3]]);
        $this->syncHash->method('getBlockIds')->willReturn([]);
        $this->syncHash->method('calculate')->willReturnCallback(
            static function (string $type, array $snapshot): string {
                if ($snapshot['n'] === 2) {
                    throw new NoSuchEntityException(__('Store 9 does not exist'));
                }

                return 'h' . $snapshot['n'];
            }
        );
        $this->logger->expects($this->once())->method('error')->with(
            $this->anything(),
            $this->callback(static function (array $context): bool {
                return $context['type'] === 'Page' && $context['id'] === 2
                    && strpos($context['exception'], 'Store 9') !== false;
            })
        );

        $this->assertSame([1 => 'h1', 2 => null, 3 => 'h3'], $this->provider->getHashes('Page', [1, 2, 3]));
    }

    /**
     * An item whose blocks cannot be listed is logged with its context, the other items are hashed
     *
     * @return void
     */
    public function testBlockListFailureIsLogged(): void
    {
        $this->reader->method('readMany')->willReturn([1 => ['n' => 1], 2 => ['n' => 2]]);
        $this->syncHash->method('getBlockIds')->willReturnCallback(static function (string $type, array $snapshot) {
            if ($snapshot['n'] === 1) {
                throw new \InvalidArgumentException('Bad content');
            }

            return [7];
        });
        $this->syncHash->method('calculate')->willReturn('h');
        $this->resolver->expects($this->once())->method('preload')->with([7]);
        $this->logger->expects($this->once())->method('warning')->with(
            $this->anything(),
            $this->callback(static function (array $context): bool {
                return $context['type'] === 'Page' && $context['id'] === 1 && $context['exception'] === 'Bad content';
            })
        );

        $this->assertSame([1 => 'h', 2 => 'h'], $this->provider->getHashes('Page', [1, 2]));
    }

    public function testEmptyIdsReturnsEmptyWithoutQuery(): void
    {
        $this->reader->expects($this->never())->method('readMany');
        $this->resolver->expects($this->never())->method('preload');

        $this->assertSame([], $this->provider->getHashes('Block', []));
    }

    public function testIdsAreReadInChunks(): void
    {
        $ids = range(1, 1001);
        $calls = [];
        $this->reader->expects($this->exactly(3))->method('readMany')->willReturnCallback(
            static function (string $type, array $chunk) use (&$calls): array {
                $calls[] = count($chunk);

                return [];
            }
        );

        $hashes = $this->provider->getHashes('Block', $ids);

        $this->assertSame([500, 500, 1], $calls);
        $this->assertCount(1001, $hashes);
        $this->assertNull($hashes[1001]);
    }

    public function testReadFailureGivesNullForTheChunkAndIsLoggedOnce(): void
    {
        $ids = range(1, 501);
        $this->reader->expects($this->exactly(2))->method('readMany')->willReturnCallback(
            static function (string $type, array $chunk): array {
                if ($chunk[0] === 1) {
                    throw new \RuntimeException('Connection lost');
                }

                return [501 => ['n' => 501]];
            }
        );
        $this->syncHash->method('getBlockIds')->willReturn([]);
        $this->syncHash->method('calculate')->willReturn('h501');
        $this->logger->expects($this->once())->method('error')->with(
            $this->anything(),
            $this->callback(static function (array $context): bool {
                return $context['type'] === 'Block' && $context['ids'] === 500
                    && $context['exception'] === 'Connection lost';
            })
        );

        $hashes = $this->provider->getHashes('Block', $ids);

        $this->assertCount(501, $hashes);
        $this->assertNull($hashes[1]);
        $this->assertNull($hashes[500]);
        $this->assertSame('h501', $hashes[501]);
    }

    public function testPreloadFailureGivesNullForTheChunkAndIsLogged(): void
    {
        $this->reader->method('readMany')->willReturn([1 => ['n' => 1]]);
        $this->syncHash->method('getBlockIds')->willReturn([5]);
        $this->syncHash->expects($this->never())->method('calculate');
        $this->resolver->method('preload')->willThrowException(new NoSuchEntityException(__('Store 9')));
        $this->logger->expects($this->once())->method('error');

        $this->assertSame([1 => null, 2 => null], $this->provider->getHashes('Page', [1, 2]));
    }
}
