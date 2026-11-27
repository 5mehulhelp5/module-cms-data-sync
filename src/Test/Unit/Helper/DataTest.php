<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2025 Sutunam https://www.sutunam.com/
 */

declare(strict_types=1);

namespace Sutunam\CmsDataSync\Test\Unit\Helper;

use Magento\Cms\Model\ResourceModel\Block\Collection as BlockCollection;
use Magento\Cms\Model\ResourceModel\Block\CollectionFactory as BlockCollectionFactory;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\DataObject;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Filesystem;
use Magento\Framework\Filesystem\Directory\WriteInterface;
use Magento\Framework\Filter\FilterManager;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Store\Model\StoreRepository;
use Magento\Theme\Model\ResourceModel\Theme as ThemeResource;
use Magento\Theme\Model\Theme as ThemeModel;
use Magento\Theme\Model\ThemeFactory;
use Magento\Widget\Model\ResourceModel\Widget\Instance\Collection as InstanceCollection;
use Magento\Widget\Model\ResourceModel\Widget\Instance\CollectionFactory as InstanceCollectionFactory;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Sutunam\CmsDataSync\Helper\ApiHelper;
use Sutunam\CmsDataSync\Helper\Config;
use Sutunam\CmsDataSync\Helper\Data;

/**
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 * @SuppressWarnings(PHPMD.ExcessiveClassComplexity)
 * @SuppressWarnings(PHPMD.TooManyPublicMethods)
 */
class DataTest extends TestCase
{
    /**
     * Base URL of the remote media, read through the stream wrapper
     */
    private const REMOTE_MEDIA_URL = RemoteMediaStreamWrapper::PROTOCOL . '://remote.test/media/';

    /**
     * @var Data
     */
    private $helper;

    /**
     * Messages logged, by level
     *
     * @var array<string, string[]>
     */
    private $logs = [];

    /**
     * Store filters of the block collections: [store IDs, with admin]
     *
     * @var array<int, array{0: mixed, 1: bool}>
     */
    private $storeFilters = [];

    /**
     * Create the helper without its dependencies, unused by the tested method
     *
     * A PHP warning is an exception, as Magento's error handler does in the application: a remote file that cannot
     * be opened (e.g. the placeholder probe) is handled by the helper, not reported by PHPUnit
     *
     * @return void
     */
    protected function setUp(): void
    {
        $this->helper = (new \ReflectionClass(Data::class))->newInstanceWithoutConstructor();
        $this->logs = [];
        $this->storeFilters = [];
        RemoteMediaStreamWrapper::register();
        set_error_handler(static function (int $severity, string $message): bool {
            throw new \ErrorException($message, 0, $severity);
        }, E_WARNING);
    }

    /**
     * Unregister the stream wrapper of the remote media and the error handler
     *
     * @return void
     */
    protected function tearDown(): void
    {
        restore_error_handler();
        RemoteMediaStreamWrapper::unregister();
    }

    /**
     * A single remote item is picked even with other store views
     *
     * @return void
     */
    public function testSingleRemoteItemIsPicked(): void
    {
        $remoteItem = ['id' => 13, 'store_code' => ['vn']];

        $this->assertSame(
            $remoteItem,
            $this->helper->pickRemoteItemByStoreCodes([$remoteItem], ['vn', 'french'], 'store_code')
        );
    }

    /**
     * Among several remote items, the one of exactly the same store views is picked
     *
     * @return void
     */
    public function testRemoteItemOfSameStoreViewsIsPicked(): void
    {
        $remoteItems = [
            ['id' => 64, 'store_codes' => ['admin']],
            ['id' => 63, 'store_codes' => [3 => 'french', 2 => 'vn', 5 => 'en']],
        ];

        $picked = $this->helper->pickRemoteItemByStoreCodes(
            $remoteItems,
            [2 => 'vn', 3 => 'french', 5 => 'en'],
            'store_codes'
        );

        $this->assertSame(63, $picked['id'] ?? null);
    }

    /**
     * No remote item is picked when none has exactly the same store views
     *
     * @return void
     */
    public function testNoRemoteItemIsPickedWithoutSameStoreViews(): void
    {
        $remoteItems = [
            ['id' => 13, 'store_code' => ['vn']],
            ['id' => 23, 'store_code' => ['french']],
        ];

        $this->assertNull($this->helper->pickRemoteItemByStoreCodes($remoteItems, ['vn', 'french'], 'store_code'));
        $this->assertNull($this->helper->pickRemoteItemByStoreCodes([], ['vn'], 'store_code'));
    }

    /**
     * For a remote item of "All Store Views", my items of store views are pulled, skipped or left to their own item
     *
     * Local store views: 2 = vn and 5 = en exist on the remote host, 3 = french does not.
     *
     * @return void
     */
    public function testItemsToPullFromAllStoreViewsItemAreSorted(): void
    {
        $helper = $this->createPartialMock(
            Data::class,
            ['getMyMappedStoreIdsListByRemoteStoreCodes', 'getMappedRemoteStoreIdsListByMyStoreIds']
        );
        $helper->expects($this->atLeastOnce())->method('getMyMappedStoreIdsListByRemoteStoreCodes')->willReturnCallback(
            static function (array $codes): array {
                return array_values(array_intersect_key(['admin' => 0, 'vn' => 2, 'en' => 5], array_flip($codes)));
            }
        );
        $helper->expects($this->atLeastOnce())->method('getMappedRemoteStoreIdsListByMyStoreIds')->willReturnCallback(
            static function (array $storeIds): array {
                return array_intersect_key([0 => 0, 2 => 12, 5 => 15], array_flip($storeIds));
            }
        );

        $sorted = $helper->sortItemsToPullFromAllStoreViewsItem(
            [
                10 => [5],      // en: no remote item of its own -> content of the "All Store Views" item
                11 => ['2'],    // vn: the remote host has a vn item -> pulled from that item
                12 => [3],      // french: not on the remote host -> skipped
                13 => [3, 5],   // french + en: en is on the remote host -> pulled
            ],
            [
                ['id' => 1, 'store_code' => ['admin']],
                ['id' => 2, 'store_code' => ['vn']],
            ],
            'store_code'
        );

        $this->assertSame(['pull' => [10, 13], 'skip' => [12]], $sorted);
    }

    /**
     * The block ID of a CMS Static Block widget instance is replaced with the ID of the block on the other host
     *
     * @return void
     */
    public function testWidgetBlockIdIsMapped(): void
    {
        $helper = $this->createWidgetHelper(['1351' => '18']);

        $data = $helper->formatWidgetInstanceParams(
            $this->widgetData(\Magento\Cms\Block\Widget\Block::class, '1351'),
            'push'
        );

        $this->assertSame('18', json_decode($data['widget_parameters'], true)['block_id']);
        $this->assertSame(
            'widget/static_block/default.phtml',
            json_decode($data['widget_parameters'], true)['template']
        );
    }

    /**
     * The widget parameters are unchanged when the block is not found on the other host, when the block ID is an
     * identifier, or when the widget is not a CMS Static Block
     *
     * @return void
     */
    public function testWidgetBlockIdIsKept(): void
    {
        $helper = $this->createWidgetHelper(['1351' => '18']);

        foreach ([
            [\Magento\Cms\Block\Widget\Block::class, '999'],
            [\Magento\Cms\Block\Widget\Block::class, 'footer-links'],
            ['Magento\CatalogWidget\Block\Product\ProductsList', '1351'],
        ] as [$instanceType, $blockId]) {
            $widgetData = $this->widgetData($instanceType, $blockId);
            $data = $helper->formatWidgetInstanceParams($widgetData, 'pull');

            $this->assertSame($widgetData['widget_parameters'], $data['widget_parameters'], $instanceType . $blockId);
        }
    }

    /**
     * Page Builder blocks whose IDs swap between the hosts are each replaced once
     *
     * @return void
     */
    public function testPageBuilderBlockIdsAreReplacedOnce(): void
    {
        $helper = $this->createPartialMock(Data::class, ['mapBlockId']);
        $helper->expects($this->atLeastOnce())->method('mapBlockId')->willReturnCallback(
            static function (string $blockId): ?string {
                return ['5' => '7', '7' => '9'][$blockId] ?? null;
            }
        );
        $block = '<div data-content-type="block">'
            . '{{widget type="Magento\\Cms\\Block\\Widget\\Block" block_id="%s"}}</div>';

        $html = $helper->replaceContentBlockId(sprintf($block, '5') . sprintf($block, '7'), 'push');

        $this->assertSame(sprintf($block, '7') . sprintf($block, '9'), $html);
    }

    /**
     * A store ID is found by its code, null for an unknown code
     *
     * @return void
     */
    public function testStoreIdIsFoundByCode(): void
    {
        $repository = $this->createStoreRepository(['en' => '1', 'admin' => '0']);
        $helper = $this->createHelper(['storeRepository' => $repository]);

        $this->assertSame('1', $helper->getStoreIdByCode('en'));
        $this->assertSame('0', $helper->getStoreIdByCode('admin'));
        $this->assertNull($helper->getStoreIdByCode('de'));
    }

    /**
     * Store codes are indexed by store ID; an unknown store is logged and stops the list
     *
     * @return void
     */
    public function testStoreCodesByIds(): void
    {
        $helper = $this->createHelper(['storeManager' => $this->createStoreManager([1 => 'en', 2 => 'fr'])]);

        $this->assertSame([1 => 'en', 2 => 'fr'], $helper->getStoreCodesByIds([1, 2]));
        $this->assertSame([1 => 'en'], $helper->getStoreCodesByIds([1, 9]));
        $this->assertCount(1, $this->logs['critical'] ?? []);
    }

    /**
     * My store codes are split into the ones the remote host has (with the remote ID) and the others
     *
     * @return void
     */
    public function testRemoteStoreIdsByMyStoreCodes(): void
    {
        $apiHelper = $this->createMock(ApiHelper::class);
        $apiHelper->expects($this->once())->method('requestStoreInfo')->willReturn($this->remoteStoreViews());
        $helper = $this->createHelper(['apiHelper' => $apiHelper]);

        $this->assertSame(
            [Data::STORES_MAPPED => ['en' => 11, 'admin' => 0], Data::STORES_UNMAPPED => ['fr' => 2]],
            $helper->getRemoteStoreIdsListByMyStoreCodes([1 => 'en', 2 => 'fr', 0 => 'admin'])
        );
        $this->assertSame(
            [Data::STORES_MAPPED => [], Data::STORES_UNMAPPED => ['fr' => 2]],
            $helper->getRemoteStoreIdsListByMyStoreCodes([2 => 'fr']),
            'The remote store views are fetched once'
        );
    }

    /**
     * A failed request of the remote store views gives empty lists, and is asked again next time
     *
     * @return void
     */
    public function testRemoteStoreViewsFailure(): void
    {
        $apiHelper = $this->createMock(ApiHelper::class);
        $responses = [[], new \RuntimeException('Timeout'), $this->remoteStoreViews()];
        $apiHelper->expects($this->exactly(3))->method('requestStoreInfo')->willReturnCallback(
            static function () use (&$responses): array {
                $response = array_shift($responses);
                if ($response instanceof \Exception) {
                    throw $response;
                }

                return $response;
            }
        );
        $helper = $this->createHelper(['apiHelper' => $apiHelper]);
        $empty = [Data::STORES_MAPPED => [], Data::STORES_UNMAPPED => []];

        $this->assertSame(
            [Data::STORES_MAPPED => [], Data::STORES_UNMAPPED => ['en' => 1]],
            $helper->getRemoteStoreIdsListByMyStoreCodes([1 => 'en'])
        );
        $this->assertSame($empty, $helper->getRemoteStoreIdsListByMyStoreCodes([1 => 'en']));
        $this->assertCount(1, $this->logs['critical'] ?? []);
        $this->assertSame(['en' => 11], $helper->getRemoteStoreIdsListByMyStoreCodes([1 => 'en'])['stores_mapped']);
    }

    /**
     * The remote store IDs of remote store codes that I do not have
     *
     * @return void
     */
    public function testUnmappedRemoteStoreIds(): void
    {
        $apiHelper = $this->createMock(ApiHelper::class);
        $apiHelper->expects($this->once())->method('requestStoreInfo')->willReturn($this->remoteStoreViews());
        $helper = $this->createHelper([
            'apiHelper' => $apiHelper,
            'storeRepository' => $this->createStoreRepository(['en' => '1', 'admin' => '0']),
        ]);

        $this->assertSame([13], $helper->getUnmappedRemoteStoreIdsByRemoteStoreCodes(['en', 'de', 'admin']));
    }

    /**
     * My store IDs give the remote store IDs of the same store codes, unmapped ones are left out
     *
     * @return void
     */
    public function testMappedRemoteStoreIdsByMyStoreIds(): void
    {
        $apiHelper = $this->createMock(ApiHelper::class);
        $apiHelper->expects($this->once())->method('requestStoreInfo')->willReturn($this->remoteStoreViews());
        $helper = $this->createHelper([
            'apiHelper' => $apiHelper,
            'storeManager' => $this->createStoreManager([0 => 'admin', 1 => 'en', 2 => 'fr']),
        ]);

        $this->assertSame(['admin' => 0, 'en' => 11], $helper->getMappedRemoteStoreIdsListByMyStoreIds([0, 1, 2]));
    }

    /**
     * Remote store codes give my store IDs (as integers) of the same codes, unknown codes are left out
     *
     * @return void
     */
    public function testMyMappedStoreIdsByRemoteStoreCodes(): void
    {
        $helper = $this->createHelper([
            'storeRepository' => $this->createStoreRepository(['admin' => '0', 'en' => '1', 'fr' => '2']),
        ]);

        $this->assertSame([1, 0], $helper->getMyMappedStoreIdsListByRemoteStoreCodes(['en', 'de', 'admin']));
        $this->assertSame([], $helper->getMyMappedStoreIdsListByRemoteStoreCodes([]));
    }

    /**
     * The IDs of my store views whose code the remote host has
     *
     * @return void
     */
    public function testMyStoreIdsOnRemoteHost(): void
    {
        $apiHelper = $this->createMock(ApiHelper::class);
        $apiHelper->expects($this->once())->method('requestStoreInfo')->willReturn($this->remoteStoreViews());
        $helper = $this->createHelper([
            'apiHelper' => $apiHelper,
            'storeManager' => $this->createStoreManager([1 => 'en', 2 => 'fr', 3 => 'de']),
        ]);

        $this->assertSame([1, 3], $helper->getMyStoreIdsOnRemoteHost());
    }

    /**
     * Two remote items of exactly the same store views are ambiguous: none is picked
     *
     * @return void
     */
    public function testAmbiguousRemoteItemsAreNotPicked(): void
    {
        $remoteItems = [['id' => 1, 'store_code' => ['en', 'fr']], ['id' => 2, 'store_code' => ['fr', 'en']]];

        $this->assertNull($this->helper->pickRemoteItemByStoreCodes($remoteItems, ['en', 'fr'], 'store_code'));
    }

    /**
     * The remote sync configs are fetched once, until the cache is reset
     *
     * @return void
     */
    public function testCmsSyncConfigsAreCachedUntilReset(): void
    {
        $apiHelper = $this->createMock(ApiHelper::class);
        $apiHelper->expects($this->exactly(2))->method('getCmsSyncConfigs')->willReturn(['sync_media' => '1']);
        $apiHelper->expects($this->exactly(2))->method('requestStoreInfo')->willReturn($this->remoteStoreViews());
        $helper = $this->createHelper(['apiHelper' => $apiHelper]);

        $this->assertSame(['sync_media' => '1'], $helper->getCmsSyncConfigs());
        $this->assertSame(['sync_media' => '1'], $helper->getCmsSyncConfigs());
        $helper->getRemoteStoreIdsListByMyStoreCodes([1 => 'en']);
        $helper->resetCache();
        $this->assertSame(['sync_media' => '1'], $helper->getCmsSyncConfigs());
        $helper->getRemoteStoreIdsListByMyStoreCodes([1 => 'en']);
    }

    /**
     * A remote media file that I do not have is saved under the same path in my media directory, its URL encoded,
     * with a download timeout
     *
     * @return void
     */
    public function testRemoteMediaIsSaved(): void
    {
        RemoteMediaStreamWrapper::$files[self::REMOTE_MEDIA_URL . 'wysiwyg/home/summer%20sale%20%281%29.jpg'] = 'JPG';
        $mediaDirectory = $this->createMock(WriteInterface::class);
        $mediaDirectory->expects($this->once())->method('getAbsolutePath')->willReturn('/var/www/pub/media/');
        $mediaDirectory->expects($this->once())->method('isFile')
            ->with('wysiwyg/home/summer sale (1).jpg')->willReturn(false);
        $mediaDirectory->expects($this->once())->method('isExist')->with('wysiwyg/home/')->willReturn(false);
        $mediaDirectory->expects($this->once())->method('create')->with('wysiwyg/home/');
        $mediaDirectory->expects($this->once())->method('writeFile')
            ->with('wysiwyg/home/summer sale (1).jpg', 'JPG');

        $path = $this->createMediaHelper($mediaDirectory)->saveMediaFromRemoteHost('wysiwyg/home/summer sale (1).jpg');

        $this->assertSame('/var/www/pub/media/wysiwyg/home/summer sale (1).jpg', $path);
        $this->assertSame(30, RemoteMediaStreamWrapper::$contextOptions[0]['http']['timeout'] ?? null);
    }

    /**
     * A media file that I already have is kept as it is, without downloading it
     *
     * @return void
     */
    public function testExistingMediaIsNotDownloaded(): void
    {
        RemoteMediaStreamWrapper::$files[self::REMOTE_MEDIA_URL . 'wysiwyg/logo.png'] = 'PNG';
        $mediaDirectory = $this->createMock(WriteInterface::class);
        $mediaDirectory->method('getAbsolutePath')->willReturn('/media/');
        $mediaDirectory->expects($this->once())->method('isFile')->with('wysiwyg/logo.png')->willReturn(true);
        $mediaDirectory->expects($this->never())->method('writeFile');

        $this->assertSame(
            '/media/wysiwyg/logo.png',
            $this->createMediaHelper($mediaDirectory)->saveMediaFromRemoteHost('wysiwyg/logo.png')
        );
        $this->assertSame([], RemoteMediaStreamWrapper::$openedUrls);
    }

    /**
     * A media file is handled once per sync run, also when several items use it
     *
     * @return void
     */
    public function testMediaIsHandledOncePerRun(): void
    {
        RemoteMediaStreamWrapper::$files[self::REMOTE_MEDIA_URL . 'wysiwyg/a.jpg'] = 'JPG';
        $mediaDirectory = $this->createMock(WriteInterface::class);
        $mediaDirectory->method('getAbsolutePath')->willReturn('/media/');
        $mediaDirectory->method('isExist')->willReturn(true);
        $mediaDirectory->expects($this->exactly(2))->method('isFile')->willReturn(false);
        $mediaDirectory->expects($this->exactly(2))->method('writeFile')->with('wysiwyg/a.jpg', 'JPG');
        $helper = $this->createMediaHelper($mediaDirectory);

        $this->assertSame('/media/wysiwyg/a.jpg', $helper->saveMediaFromRemoteHost('wysiwyg/a.jpg'));
        $this->assertSame('/media/wysiwyg/a.jpg', $helper->saveMediaFromRemoteHost('wysiwyg/a.jpg'));
        $this->assertFalse($helper->saveMediaFromRemoteHost('wysiwyg/..%2Fx.jpg'));
        $this->assertFalse($helper->saveMediaFromRemoteHost('wysiwyg/..%2Fx.jpg'));
        $this->assertCount(1, $this->logs['error'] ?? [], 'A refused path is logged once per run');

        $helper->resetCache();
        $helper->saveMediaFromRemoteHost('wysiwyg/a.jpg');
    }

    /**
     * An already encoded path is not encoded twice in the remote URL
     *
     * @return void
     */
    public function testEncodedMediaPathIsNotEncodedTwice(): void
    {
        RemoteMediaStreamWrapper::$files[self::REMOTE_MEDIA_URL . 'wysiwyg/summer%20sale.jpg'] = 'JPG';
        $mediaDirectory = $this->createMock(WriteInterface::class);
        $mediaDirectory->expects($this->once())->method('getAbsolutePath')->willReturn('/var/www/pub/media/');
        $mediaDirectory->expects($this->once())->method('isFile')->with('wysiwyg/summer sale.jpg')
            ->willReturn(false);
        $mediaDirectory->expects($this->once())->method('isExist')->willReturn(true);
        $mediaDirectory->expects($this->once())->method('writeFile')->with('wysiwyg/summer sale.jpg', 'JPG');

        $path = $this->createMediaHelper($mediaDirectory)->saveMediaFromRemoteHost('wysiwyg/summer%20sale.jpg');

        $this->assertSame(
            self::REMOTE_MEDIA_URL . 'wysiwyg/summer%20sale.jpg',
            RemoteMediaStreamWrapper::$openedUrls[0]
        );
        $this->assertSame('/var/www/pub/media/wysiwyg/summer sale.jpg', $path);
    }

    /**
     * Only the file types of the "Media Type" setting are saved, never a script or a hidden file, before any download
     *
     * @return void
     */
    public function testMediaFileTypeOutsideSettingIsRefused(): void
    {
        $refusedPaths = [
            'wysiwyg/x.phtml',
            'wysiwyg/.htaccess',
            'wysiwyg/.hidden.jpg',
            'wysiwyg/shell.php',
            'wysiwyg/image.jpg.php',
            'wysiwyg/noextension',
            'wysiwyg/x.php%00.jpg',
        ];
        foreach ($refusedPaths as $remotePath) {
            RemoteMediaStreamWrapper::$files[self::REMOTE_MEDIA_URL . $remotePath] = 'X';
        }
        $mediaDirectory = $this->createMock(WriteInterface::class);
        $mediaDirectory->expects($this->never())->method('isFile');
        $mediaDirectory->expects($this->never())->method('writeFile');
        $helper = $this->createMediaHelper($mediaDirectory);

        foreach ($refusedPaths as $remotePath) {
            $this->assertFalse($helper->saveMediaFromRemoteHost($remotePath), $remotePath);
        }
        $this->assertSame([], RemoteMediaStreamWrapper::$openedUrls);
        $this->assertCount(count($refusedPaths), $this->logs['error'] ?? []);
    }

    /**
     * The extension is compared without case, so an upper case extension of the setting is saved
     *
     * @return void
     */
    public function testMediaFileTypeIsCaseInsensitive(): void
    {
        RemoteMediaStreamWrapper::$files[self::REMOTE_MEDIA_URL . 'wysiwyg/LOGO.PNG'] = 'PNG';
        $mediaDirectory = $this->createMock(WriteInterface::class);
        $mediaDirectory->method('getAbsolutePath')->willReturn('/media/');
        $mediaDirectory->method('isFile')->willReturn(false);
        $mediaDirectory->method('isExist')->willReturn(true);
        $mediaDirectory->expects($this->once())->method('writeFile')->with('wysiwyg/LOGO.PNG', 'PNG');

        $this->assertSame(
            '/media/wysiwyg/LOGO.PNG',
            $this->createMediaHelper($mediaDirectory)->saveMediaFromRemoteHost('wysiwyg/LOGO.PNG')
        );
    }

    /**
     * A path that decodes to a parent directory or another separator is refused before it is downloaded
     *
     * @return void
     */
    public function testMediaPathOutsideMediaDirectoryIsRefused(): void
    {
        foreach (['wysiwyg/..%2F..%2Fapp/etc/env.php', 'wysiwyg/%2E%2E/evil.php', 'wysiwyg/a%5Cb.jpg'] as $remotePath) {
            RemoteMediaStreamWrapper::$files[self::REMOTE_MEDIA_URL . $remotePath] = 'X';
        }
        $mediaDirectory = $this->createMock(WriteInterface::class);
        $mediaDirectory->expects($this->never())->method('isFile');
        $mediaDirectory->expects($this->never())->method('writeFile');
        $helper = $this->createMediaHelper($mediaDirectory);

        $this->assertFalse($helper->saveMediaFromRemoteHost('wysiwyg/..%2F..%2Fapp/etc/env.php'));
        $this->assertFalse($helper->saveMediaFromRemoteHost('wysiwyg/%2E%2E/evil.php'));
        $this->assertFalse($helper->saveMediaFromRemoteHost('wysiwyg/a%5Cb.jpg'));
        $this->assertSame([], RemoteMediaStreamWrapper::$openedUrls);
    }

    /**
     * The placeholder image that the remote host serves for a missing file is not saved; the remote host is asked
     * for its placeholder once per sync run, with the download timeout
     *
     * @return void
     */
    public function testRemotePlaceholderIsNotSaved(): void
    {
        // The remote host answers any missing media file with its placeholder
        RemoteMediaStreamWrapper::$fallback = 'PLACEHOLDER';
        RemoteMediaStreamWrapper::$files[self::REMOTE_MEDIA_URL . 'wysiwyg/real.png'] = 'REAL';
        $mediaDirectory = $this->createMock(WriteInterface::class);
        $mediaDirectory->method('getAbsolutePath')->willReturn('/media/');
        $mediaDirectory->method('isFile')->willReturn(false);
        $mediaDirectory->method('isExist')->willReturn(true);
        $mediaDirectory->expects($this->once())->method('writeFile')->with('wysiwyg/real.png', 'REAL');
        $helper = $this->createMediaHelper($mediaDirectory);

        $this->assertFalse($helper->saveMediaFromRemoteHost('wysiwyg/missing.png'));
        $this->assertSame('/media/wysiwyg/real.png', $helper->saveMediaFromRemoteHost('wysiwyg/real.png'));

        $isProbe = static function (string $url): bool {
            return strpos($url, 'cms-sync-missing-') !== false;
        };
        $probes = array_filter(RemoteMediaStreamWrapper::$openedUrls, $isProbe);
        $this->assertCount(1, $probes, 'One probe per sync run');
        $this->assertSame(30, RemoteMediaStreamWrapper::$contextOptions[key($probes)]['http']['timeout'] ?? null);

        $helper->resetCache();
        $this->assertFalse($helper->saveMediaFromRemoteHost('wysiwyg/missing.png'));
        $this->assertCount(2, array_filter(RemoteMediaStreamWrapper::$openedUrls, $isProbe), 'A new run asks again');
    }

    /**
     * A remote media file that cannot be read is logged and nothing is saved
     *
     * @return void
     */
    public function testUnreadableRemoteMedia(): void
    {
        $mediaDirectory = $this->createMock(WriteInterface::class);
        $mediaDirectory->method('isFile')->willReturn(false);
        $mediaDirectory->expects($this->never())->method('writeFile');
        $helper = $this->createMediaHelper($mediaDirectory);

        // The "failed to open stream" warning is an exception (see setUp())
        $path = $helper->saveMediaFromRemoteHost('wysiwyg/missing.jpg');

        $this->assertFalse($path);
        $this->assertCount(1, $this->logs['critical'] ?? []);
        $this->assertSame([self::REMOTE_MEDIA_URL . 'wysiwyg/missing.jpg'], RemoteMediaStreamWrapper::$openedUrls);
    }

    /**
     * The media of the configured types are found in every form of CMS content
     *
     * @return void
     */
    public function testImagesAreFoundInCmsContent(): void
    {
        $content = implode("\n", [
            '<p>{{media url=wysiwyg/banners/home.jpg}}</p>',
            '<img src="{{media url="wysiwyg/my image.png"}}" alt="">',
            '<img src="https://remote.test/media/wysiwyg/products/a.PNG">',
            '&lt;img src=&quot;/media/wysiwyg/encoded.jpg&quot;&gt;',
            '<div data-background-images="{\&quot;desktop_image\&quot;:\&quot;{{media url=wysiwyg/bg.jpg}}\&quot;}">',
            '{"image":"https:\/\/local.test\/media\/wysiwyg\/slider\/s1.jpg"}',
            '{{widget type="Banner" `image`:`wysiwyg|banners|b.jpg`}}',
            '<img src="https://remote.test/media/wysiwyg/anim.gif">',
            '<img src="https://remote.test/media/catalog/product/p.jpg">',
            '<p>{{media url=wysiwyg/banners/home.jpg}}</p>',
            '<img src="https://remote.test/media/.renditions/wysiwyg/4-3 ratio.jpg" alt="">',
            '<img src="{{media url=.renditions/wysiwyg/rendition.png}}">',
            '<div data-background-images="{\&quot;desktop_image\&quot;:'
                . '\&quot;{{media url=.renditions/wysiwyg/bg2.jpg}}\&quot;}">',
            '{"image":"https:\/\/local.test\/media\/.renditions\/wysiwyg\/slider\/s2.jpg"}',
        ]);

        $images = $this->createMediaHelper($this->createStub(WriteInterface::class))
            ->getAllImageFromCmsContent($content);

        $this->assertEqualsCanonicalizing(
            [
                'wysiwyg/banners/home.jpg',
                'wysiwyg/my image.png',
                'wysiwyg/products/a.PNG',
                'wysiwyg/encoded.jpg',
                'wysiwyg/bg.jpg',
                'wysiwyg/slider/s1.jpg',
                'wysiwyg/banners/b.jpg',
                '.renditions/wysiwyg/4-3 ratio.jpg',
                '.renditions/wysiwyg/rendition.png',
                '.renditions/wysiwyg/bg2.jpg',
                '.renditions/wysiwyg/slider/s2.jpg',
            ],
            $images
        );
        $this->assertSame(array_values(array_unique($images)), $images, 'Each image once');
    }

    /**
     * Content without media, or without content, has no image
     *
     * @return void
     */
    public function testNoImageInContent(): void
    {
        $helper = $this->createMediaHelper($this->createStub(WriteInterface::class));

        $this->assertSame([], $helper->getAllImageFromCmsContent('<p>Hello</p>'));
        $this->assertSame([], $helper->getAllImageFromCmsContent(null));
    }

    /**
     * Every image of the content is saved from the remote host
     *
     * @return void
     */
    public function testAllImagesOfContentAreSaved(): void
    {
        $helper = $this->getMockBuilder(Data::class)
            ->setConstructorArgs($this->createArguments([
                'configHelper' => $this->createSiteConfig('https://remote.test/'),
                'storeManager' => $this->createStoreManager([]),
            ]))
            ->onlyMethods(['saveMediaFromRemoteHost'])
            ->getMock();
        $saved = [];
        $helper->expects($this->exactly(2))->method('saveMediaFromRemoteHost')->willReturnCallback(
            static function (string $path) use (&$saved): string {
                $saved[] = $path;

                return '/media/' . $path;
            }
        );

        $helper->saveAllImageFromCmsContent('{{media url=wysiwyg/a.jpg}} <img src="{{media url="wysiwyg/b c.png"}}">');

        $this->assertEqualsCanonicalizing(['wysiwyg/a.jpg', 'wysiwyg/b c.png'], $saved);
    }

    /**
     * HTML entities are decoded, even when encoded several times
     *
     * @return void
     */
    public function testCmsContentIsDecoded(): void
    {
        $this->assertSame('<p class="a">Tom & Jerry\'s</p>', $this->helper->decodingCmsContent(
            '&amp;lt;p class=&amp;quot;a&amp;quot;&amp;gt;Tom &amp;amp; Jerry&#039;s&amp;lt;/p&amp;gt;'
        ));
        $this->assertSame('plain', $this->helper->decodingCmsContent('plain'));
        $this->assertSame('', $this->helper->decodingCmsContent(null));
    }

    /**
     * The identifier is the transliterated title, with a time suffix when several widgets have the title
     *
     * @return void
     */
    public function testIdentifierIsGeneratedFromTitle(): void
    {
        foreach ([1 => '/^summer-sale$/', 2 => '/^summer-sale-\d{10,}$/'] as $size => $pattern) {
            $collection = $this->createMock(InstanceCollection::class);
            $collection->expects($this->once())->method('addFieldToFilter')
                ->with('title', ['eq' => 'Summer Sale'])->willReturnSelf();
            $collection->expects($this->once())->method('getSize')->willReturn($size);
            $factory = $this->createMock(InstanceCollectionFactory::class);
            $factory->expects($this->once())->method('create')->willReturn($collection);
            $filter = $this->createMock(FilterManager::class);
            $filter->expects($this->once())->method('__call')->with('translitUrl', ['summer sale'])
                ->willReturn('summer-sale');
            $helper = $this->createHelper(['instanceCollectionFactory' => $factory, 'filter' => $filter]);

            $this->assertMatchesRegularExpression($pattern, $helper->generateIdentifier('Summer Sale'), (string)$size);
        }
    }

    /**
     * The theme code is loaded by theme ID
     *
     * @return void
     */
    public function testThemeCodeById(): void
    {
        $theme = $this->createMock(ThemeModel::class);
        $theme->expects($this->once())->method('load')->with(5)->willReturnSelf();
        $theme->expects($this->once())->method('getCode')->willReturn('Hyva/default');
        $themeFactory = $this->createMock(ThemeFactory::class);
        $themeFactory->expects($this->once())->method('create')->willReturn($theme);

        $this->assertSame('Hyva/default', $this->createHelper(['theme' => $themeFactory])->getThemeCodeById(5));
    }

    /**
     * The theme ID is read by theme code with a bound parameter
     *
     * @return void
     */
    public function testThemeIdByCode(): void
    {
        $select = $this->createMock(Select::class);
        $select->expects($this->once())->method('from')->with('theme', 'theme_id')->willReturnSelf();
        $select->expects($this->once())->method('where')->with('code = :code')->willReturnSelf();
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects($this->once())->method('select')->willReturn($select);
        $connection->expects($this->once())->method('fetchOne')
            ->with($select, [':code' => 'Hyva/default'])->willReturn('4');
        $themeResource = $this->createMock(ThemeResource::class);
        $themeResource->expects($this->once())->method('getConnection')->willReturn($connection);
        $themeResource->expects($this->once())->method('getMainTable')->willReturn('theme');

        $helper = $this->createHelper(['themeResource' => $themeResource]);

        $this->assertSame('4', $helper->getThemeIdByCode('Hyva/default'));
    }

    /**
     * API page groups are converted to the page groups of the widget instance form
     *
     * @return void
     */
    public function testPageGroupsAreFormattedToSave(): void
    {
        $this->assertSame(
            [
                [
                    'page_group' => 'all_pages',
                    'pages' => ['layout_handle' => ''],
                    'page_layouts' => ['layout_handle' => ''],
                    'all_pages' => [
                        'page_id' => 0,
                        'layout_handle' => 'cms_index_index',
                        'for' => 'all',
                        'block' => 'content',
                        'template' => 'widget/static_block/default.phtml',
                        'entities' => '',
                    ],
                ],
                [
                    'page_group' => 'anchor_categories',
                    'pages' => ['layout_handle' => ''],
                    'page_layouts' => ['layout_handle' => ''],
                    'anchor_categories' => [
                        'page_id' => 0,
                        'layout_handle' => '',
                        'for' => 'specific',
                        'block' => '',
                        'template' => '',
                        'entities' => '3,4',
                    ],
                ],
            ],
            $this->helper->formatPageGroupsToSave([
                [
                    'page_group' => 'all_pages',
                    'layout_handle' => 'cms_index_index',
                    'page_for' => 'all',
                    'block_reference' => 'content',
                    'page_template' => 'widget/static_block/default.phtml',
                ],
                ['page_group' => 'anchor_categories', 'page_for' => 'specific', 'entities' => '3,4'],
            ])
        );
        $this->assertSame([], $this->helper->formatPageGroupsToSave([]));
    }

    /**
     * Page groups are converted to the API format, with a new page ID and empty missing values
     *
     * @return void
     */
    public function testPageGroupsAreFormattedToParams(): void
    {
        $this->assertSame(
            [
                [
                    'page_id' => 0,
                    'page_group' => 'pages',
                    'layout_handle' => 'cms_index_index',
                    'block_reference' => 'content',
                    'page_for' => 'all',
                    'entities' => '',
                    'page_template' => 'widget/static_block/default.phtml',
                ],
                [
                    'page_id' => 0,
                    'page_group' => '',
                    'layout_handle' => '',
                    'block_reference' => '',
                    'page_for' => '',
                    'entities' => '',
                    'page_template' => '',
                ],
            ],
            $this->helper->formatPageGroupsToParams([
                [
                    'page_id' => 12,
                    'page_group' => 'pages',
                    'layout_handle' => 'cms_index_index',
                    'block_reference' => 'content',
                    'page_for' => 'all',
                    'page_template' => 'widget/static_block/default.phtml',
                ],
                [],
            ])
        );
    }

    /**
     * A widget instance object is formatted like its data, with its theme code and empty missing values
     *
     * @return void
     */
    public function testWidgetInstanceObjectIsFormatted(): void
    {
        $helper = $this->createPartialMock(Data::class, ['replaceDomainInContentByAction', 'getThemeCodeById']);
        $helper->expects($this->once())->method('replaceDomainInContentByAction')->willReturnArgument(0);
        $helper->expects($this->once())->method('getThemeCodeById')->with(5)->willReturn('frontend/Hyva/default');
        $parameters = '{"products_count":"5"}';

        $data = $helper->formatWidgetInstanceParams(
            new DataObject(['theme_id' => 5, 'widget_parameters' => $parameters, 'instance_type' => 'Some\Widget']),
            'push'
        );

        $this->assertSame(
            [
                'identifier' => '',
                'title' => '',
                'instance_type' => 'Some\Widget',
                'theme_code' => 'frontend/Hyva/default',
                'widget_parameters' => $parameters,
                'sort_order' => '',
            ],
            $data
        );
    }

    /**
     * Content without Page Builder block, or with blocks not found on the other host, is unchanged
     *
     * @return void
     */
    public function testContentWithoutMappedBlockIsUnchanged(): void
    {
        $helper = $this->createPartialMock(Data::class, ['mapBlockId']);
        $helper->expects($this->exactly(2))->method('mapBlockId')->willReturn(null);
        $html = '<p>{{widget type="Magento\Cms\Block\Widget\Block" block_id="5"}}</p>'
            . '<div data-content-type="block">{{widget type="Magento\Cms\Block\Widget\Block" block_id="footer"}}</div>'
            . '<div data-content-type="block">{{widget type="Magento\Cms\Block\Widget\Block" block_id="8"}}</div>';

        $this->assertSame($html, $helper->replaceContentBlockId($html, 'pull'));
    }

    /**
     * The same Page Builder block used twice is replaced everywhere
     *
     * @return void
     */
    public function testSameBlockIsReplacedEverywhere(): void
    {
        $helper = $this->createPartialMock(Data::class, ['mapBlockId']);
        $helper->expects($this->atLeastOnce())->method('mapBlockId')->with('5', 'pull')->willReturn('50');
        $block = '<div data-content-type="block">{{widget type="Magento\Cms\Block\Widget\Block" block_id="%s"}}</div>';

        $this->assertSame(
            sprintf($block, '50') . '<p>x</p>' . sprintf($block, '50'),
            $helper->replaceContentBlockId(sprintf($block, '5') . '<p>x</p>' . sprintf($block, '5'), 'pull')
        );
    }

    /**
     * A block ID that is not a number is an identifier, the same on both hosts: nothing is looked up
     *
     * @return void
     */
    public function testBlockIdentifierIsNotMapped(): void
    {
        $factory = $this->createMock(BlockCollectionFactory::class);
        $factory->expects($this->never())->method('create');
        $apiHelper = $this->createMock(ApiHelper::class);
        $apiHelper->expects($this->never())->method('getAllCms');
        $helper = $this->createHelper(['blockCollectionFactory' => $factory, 'apiHelper' => $apiHelper]);

        foreach (['footer-links', '', '-5', '5.0', ' 5'] as $blockId) {
            $this->assertNull($helper->mapBlockId($blockId, 'push'), $blockId);
            $this->assertNull($helper->mapBlockId($blockId, 'pull'), $blockId);
        }
        $this->assertSame([], $this->logs);
    }

    /**
     * Push: the local block gives the ID of the remote block of its identifier and store views, then cached
     *
     * @return void
     */
    public function testPushMapsLocalBlockToRemoteBlock(): void
    {
        $apiHelper = $this->createMock(ApiHelper::class);
        $apiHelper->expects($this->once())->method('requestStoreInfo')->willReturn($this->remoteStoreViews());
        $apiHelper->expects($this->once())->method('getDataByIdentifierForStores')
            ->with('footer', 'Block', [11])
            ->willReturn($this->remoteBlockResult(42));
        $helper = $this->createHelper([
            'apiHelper' => $apiHelper,
            'storeManager' => $this->createStoreManager([1 => 'en', 2 => 'fr']),
            'blockCollectionFactory' => $this->createBlockCollectionFactory(
                [$this->localBlock(7, 'footer', [1, 2])],
                1
            ),
        ]);

        $this->assertSame('42', $helper->mapBlockId('7', 'push'));
        $this->assertSame('42', $helper->mapBlockId('7', 'push'), 'Cached');
        $this->assertSame([], $this->logs);
    }

    /**
     * Push: no remote ID for a missing local block, a block of store views the remote host does not have, a failed
     * request or a missing remote block; the miss is logged and not cached
     *
     * @return void
     */
    public function testPushMissIsLoggedAndNotCached(): void
    {
        $apiHelper = $this->createMock(ApiHelper::class);
        $apiHelper->expects($this->once())->method('requestStoreInfo')->willReturn($this->remoteStoreViews());
        $apiHelper->expects($this->exactly(2))->method('getDataByIdentifierForStores')->willReturnOnConsecutiveCalls(
            ['items' => [], 'all_store_views' => false, 'store_ids' => [11], 'failed' => true],
            ['items' => [], 'all_store_views' => false, 'store_ids' => [11], 'failed' => false]
        );
        $helper = $this->createHelper([
            'apiHelper' => $apiHelper,
            'storeManager' => $this->createStoreManager([1 => 'en', 2 => 'fr']),
            'blockCollectionFactory' => $this->createBlockCollectionFactory(
                [$this->localBlock(7, 'footer', [1]), $this->localBlock(8, 'header', [2])],
                4
            ),
        ]);

        $this->assertNull($helper->mapBlockId('99', 'push'), 'No local block');
        $this->assertNull($helper->mapBlockId('8', 'push'), 'Store view "fr" not on the remote host');
        $this->assertNull($helper->mapBlockId('7', 'push'), 'Failed request');
        $this->assertNull($helper->mapBlockId('7', 'push'), 'No remote block, not cached');
        $this->assertCount(4, $this->logs['warning'] ?? []);
        $this->assertSame(
            'CMS block ID 99 has no block on the remote host (push): the ID is kept',
            $this->logs['warning'][0]
        );
    }

    /**
     * Pull: the remote block gives the ID of my block of its identifier and store views
     *
     * @return void
     */
    public function testPullMapsRemoteBlockToLocalBlockOfSameStoreViews(): void
    {
        $helper = $this->createPullHelper(
            [['id' => 42, 'identifier' => 'footer', 'store_code' => ['en']]],
            [$this->localBlock(3, 'footer', [0]), $this->localBlock(7, 'footer', [1]), $this->localBlock(8, 'x', [1])],
            1
        );

        $this->assertSame('7', $helper->mapBlockId('42', 'pull'));
        $this->assertSame([[[1], false]], $this->storeFilters);
    }

    /**
     * Pull: without my block of the store views, my block of "All Store Views", else any block of the identifier
     *
     * @return void
     */
    public function testPullFallsBackToAllStoreViewsThenAnyBlock(): void
    {
        $remoteBlocks = [['id' => '42', 'identifier' => 'footer', 'store_code' => ['en']]];

        $localBlocks = [$this->localBlock(9, 'footer', [2]), $this->localBlock(3, 'footer', [0])];
        $helper = $this->createPullHelper($remoteBlocks, $localBlocks, 2);
        $this->assertSame('3', $helper->mapBlockId('42', 'pull'));
        $this->assertSame([[[1], false], [[0], false]], $this->storeFilters);

        $localBlocks = [$this->localBlock(9, 'footer', [2]), $this->localBlock(4, 'footer', [3])];
        $helper = $this->createPullHelper($remoteBlocks, $localBlocks, 3);
        $this->assertSame('4', $helper->mapBlockId('42', 'pull'), 'Lowest block ID of any store view');
        $this->assertSame([[[1], false], [[0], false]], $this->storeFilters);
    }

    /**
     * Pull: the remote block of "All Store Views" gives my block of "All Store Views", else any block
     *
     * @return void
     */
    public function testPullOfAllStoreViewsBlock(): void
    {
        $remoteBlocks = [['id' => 42, 'identifier' => 'footer', 'store_code' => ['admin']]];

        $localBlocks = [$this->localBlock(9, 'footer', [2]), $this->localBlock(3, 'footer', [0])];
        $helper = $this->createPullHelper($remoteBlocks, $localBlocks, 1);
        $this->assertSame('3', $helper->mapBlockId('42', 'pull'));

        $localBlocks = [$this->localBlock(9, 'footer', [2]), $this->localBlock(5, 'footer', [1])];
        $helper = $this->createPullHelper($remoteBlocks, $localBlocks, 2);
        $this->assertSame('5', $helper->mapBlockId('42', 'pull'));
    }

    /**
     * Pull: no local ID when the remote block is unknown or my host has no block of its identifier
     *
     * @return void
     */
    public function testPullMiss(): void
    {
        $remoteBlocks = [['id' => 42, 'identifier' => 'footer', 'store_code' => ['en']], ['id' => 43]];
        $helper = $this->createPullHelper($remoteBlocks, [$this->localBlock(9, 'header', [1])], 3);

        $this->assertNull($helper->mapBlockId('41', 'pull'), 'Unknown remote block');
        $this->assertNull($helper->mapBlockId('43', 'pull'), 'Remote block without identifier');
        $this->assertNull($helper->mapBlockId('42', 'pull'), 'No local block');
        $this->assertSame(
            'CMS block ID 42 has no block on the local host (pull): the ID is kept',
            $this->logs['warning'][2] ?? null
        );
    }

    /**
     * Push and pull mappings are cached apart, and forgotten when the cache is reset
     *
     * @return void
     */
    public function testMappedBlockIdsAreCachedByAction(): void
    {
        $apiHelper = $this->createMock(ApiHelper::class);
        $apiHelper->expects($this->exactly(2))->method('requestStoreInfo')->willReturn($this->remoteStoreViews());
        $apiHelper->expects($this->exactly(2))->method('getDataByIdentifierForStores')
            ->willReturn($this->remoteBlockResult(42));
        $apiHelper->expects($this->once())->method('getAllCms')->with('Block')
            ->willReturn([['id' => 7, 'identifier' => 'other', 'store_code' => ['en']]]);
        $helper = $this->createHelper([
            'apiHelper' => $apiHelper,
            'storeManager' => $this->createStoreManager([1 => 'en']),
            'storeRepository' => $this->createStoreRepository(['en' => '1']),
            'blockCollectionFactory' => $this->createBlockCollectionFactory(
                [$this->localBlock(7, 'footer', [1]), $this->localBlock(12, 'other', [1])],
                3
            ),
        ]);

        $this->assertSame('42', $helper->mapBlockId('7', 'push'));
        $this->assertSame('12', $helper->mapBlockId('7', 'pull'));
        $this->assertSame('42', $helper->mapBlockId('7', 'push'));
        $helper->resetCache();
        $this->assertSame('42', $helper->mapBlockId('7', 'push'));
    }

    /**
     * A store view that disappears while the block is mapped is logged, and the ID is kept
     *
     * @return void
     */
    public function testMissingEntityWhileMappingIsLogged(): void
    {
        $factory = $this->createMock(BlockCollectionFactory::class);
        $factory->expects($this->once())->method('create')
            ->willThrowException(new NoSuchEntityException(__('The store that was requested wasn\'t found.')));
        $helper = $this->createHelper(['blockCollectionFactory' => $factory]);

        $this->assertNull($helper->mapBlockId('7', 'push'));
        $this->assertSame(
            'Cannot map CMS block ID 7 for push: The store that was requested wasn\'t found.',
            $this->logs['warning'][0] ?? null
        );
        $this->assertCount(2, $this->logs['warning']);
    }

    /**
     * An unknown sync action maps nothing
     *
     * @return void
     */
    public function testUnknownActionMapsNothing(): void
    {
        $factory = $this->createMock(BlockCollectionFactory::class);
        $factory->expects($this->never())->method('create');

        $this->assertNull($this->createHelper(['blockCollectionFactory' => $factory])->mapBlockId('7', 'sync'));
    }

    /**
     * Push replaces my site URL with the remote one, pull the remote one with mine, also as escaped JSON URLs
     *
     * @return void
     */
    public function testDomainIsReplacedByAction(): void
    {
        $local = '<a href="https://local.test/about">About</a> {"url":"https:\/\/local.test\/contact"}';
        $remote = '<a href="https://remote.test/about">About</a> {"url":"https:\/\/remote.test\/contact"}';
        $helper = $this->createDomainHelper('https://remote.test/');

        $this->assertSame($remote, $helper->replaceDomainInContentByAction($local, 'push'));
        $this->assertSame($local, $helper->replaceDomainInContentByAction($remote, 'pull'));
        $this->assertSame($local, $helper->replaceDomainInContentByAction($local, 'pull'), 'No remote URL');
        $this->assertSame($local, $helper->replaceDomainInContentByAction($local, 'other'));
    }

    /**
     * Without content or without a site URL, there is no content to save
     *
     * @return void
     */
    public function testDomainReplacementWithoutInput(): void
    {
        $helper = $this->createDomainHelper('https://remote.test/');
        $this->assertNull($helper->replaceDomainInContentByAction('', 'push'));
        $this->assertNull($helper->replaceDomainInContentByAction(null, 'pull'));

        $this->assertNull($this->createDomainHelper(null)->replaceDomainInContentByAction('<p>x</p>', 'push'));

        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStore')->willThrowException(new NoSuchEntityException(__('No store')));
        $helper = $this->createHelper([
            'configHelper' => $this->createSiteConfig('https://remote.test/'),
            'storeManager' => $storeManager,
        ]);
        $this->assertNull($helper->replaceDomainInContentByAction('<p>x</p>', 'push'));
    }

    /**
     * The Page Builder block IDs of the content are mapped after the domain replacement
     *
     * @return void
     */
    public function testDomainReplacementMapsBlockIds(): void
    {
        $helper = $this->getMockBuilder(Data::class)
            ->setConstructorArgs($this->createArguments([
                'configHelper' => $this->createSiteConfig('https://remote.test/'),
                'storeManager' => $this->createStoreManager([]),
            ]))
            ->onlyMethods(['mapBlockId'])
            ->getMock();
        $helper->expects($this->once())->method('mapBlockId')->with('5', 'push')->willReturn('9');
        $block = '<div data-content-type="block">{{widget type="Magento\Cms\Block\Widget\Block" block_id="%s"}}</div>'
            . '<a href="%s">x</a>';

        $this->assertSame(
            sprintf($block, '9', 'https://remote.test/x'),
            $helper->replaceDomainInContentByAction(sprintf($block, '5', 'https://local.test/x'), 'push')
        );
    }

    /**
     * Helper with the given dependencies, stubs for the others
     *
     * @param array<string, object> $dependencies By constructor argument name
     * @return Data
     */
    private function createHelper(array $dependencies = []): Data
    {
        return new Data(...$this->createArguments($dependencies));
    }

    /**
     * Constructor arguments: the given dependencies, stubs for the others, a logger that records the logs
     *
     * @param array<string, object> $dependencies By constructor argument name
     * @return array<int, object>
     */
    private function createArguments(array $dependencies): array
    {
        $logger = $this->createStub(LoggerInterface::class);
        foreach (['critical', 'error', 'warning', 'info'] as $level) {
            $logger->method($level)->willReturnCallback(function ($message) use ($level): void {
                $this->logs[$level][] = $message instanceof \Throwable ? $message->getMessage() : (string)$message;
            });
        }
        $classes = [
            'apiHelper' => ApiHelper::class,
            'storeManager' => StoreManagerInterface::class,
            'blockCollectionFactory' => BlockCollectionFactory::class,
            'storeRepository' => StoreRepository::class,
            'fileSystem' => Filesystem::class,
            'configHelper' => Config::class,
            'filter' => FilterManager::class,
            'instanceCollectionFactory' => InstanceCollectionFactory::class,
            'theme' => ThemeFactory::class,
            'themeResource' => ThemeResource::class,
        ];
        $arguments = [];
        foreach ($classes as $name => $class) {
            $arguments[] = $dependencies[$name] ?? $this->createStub($class);
        }
        $arguments[] = $logger;

        return $arguments;
    }

    /**
     * Store repository of my store views
     *
     * @param array<string, string> $idsByCode
     * @return StoreRepository
     */
    private function createStoreRepository(array $idsByCode): StoreRepository
    {
        $repository = $this->createStub(StoreRepository::class);
        $repository->method('get')->willReturnCallback(function (string $code) use ($idsByCode): Store {
            if (!isset($idsByCode[$code])) {
                throw new NoSuchEntityException(__('The store that was requested wasn\'t found.'));
            }

            return $this->createStore($idsByCode[$code], $code);
        });

        return $repository;
    }

    /**
     * Store manager of my store views; the current store has the base URLs of https://local.test/
     *
     * @param array<int, string> $codesById
     * @return StoreManagerInterface
     */
    private function createStoreManager(array $codesById): StoreManagerInterface
    {
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturnCallback(function ($storeId = null) use ($codesById): Store {
            if ($storeId === null) {
                return $this->createStore('1', 'default');
            }
            if (!isset($codesById[$storeId])) {
                throw new NoSuchEntityException(__('The store that was requested wasn\'t found.'));
            }

            return $this->createStore((string)$storeId, $codesById[$storeId]);
        });
        $stores = [];
        foreach ($codesById as $storeId => $code) {
            $stores[$storeId] = $this->createStore((string)$storeId, $code);
        }
        $storeManager->method('getStores')->willReturn($stores);

        return $storeManager;
    }

    /**
     * Store view with the base URLs of https://local.test/
     *
     * @param string $storeId
     * @param string $code
     * @return Store
     */
    private function createStore(string $storeId, string $code): Store
    {
        $store = $this->createStub(Store::class);
        $store->method('getId')->willReturn($storeId);
        $store->method('getCode')->willReturn($code);
        $store->method('getBaseUrl')->willReturnCallback(static function ($type = UrlInterface::URL_TYPE_LINK) {
            return $type === UrlInterface::URL_TYPE_MEDIA ? 'https://local.test/media/' : 'https://local.test/';
        });

        return $store;
    }

    /**
     * Result of the remote blocks of an identifier, with one block
     *
     * @param int $remoteBlockId
     * @return array{items: array, all_store_views: bool, store_ids: int[], failed: bool}
     */
    private function remoteBlockResult(int $remoteBlockId): array
    {
        return [
            'items' => [['id' => $remoteBlockId]],
            'all_store_views' => false,
            'store_ids' => [11],
            'failed' => false,
        ];
    }

    /**
     * Remote store views by code: admin (0), en (11), de (13)
     *
     * @return array<string, array<string, mixed>>
     */
    private function remoteStoreViews(): array
    {
        return [
            'admin' => ['id' => 0, 'code' => 'admin'],
            'en' => ['id' => 11, 'code' => 'en'],
            'de' => ['id' => 13, 'code' => 'de'],
        ];
    }

    /**
     * Config of the remote host, whose media are jpg and png files under "media/"
     *
     * @param string|null $siteUrl
     * @return Config
     */
    private function createSiteConfig(?string $siteUrl): Config
    {
        $config = $this->createStub(Config::class);
        $config->method('getSiteUrl')->willReturn($siteUrl);
        $config->method('getRemoteMediaSubdir')->willReturn('media/');
        $config->method('getMediaType')->willReturn(['jpg', 'png']);

        return $config;
    }

    /**
     * Helper that reads the remote media through the stream wrapper and writes to the given media directory
     *
     * @param WriteInterface $mediaDirectory
     * @return Data
     */
    private function createMediaHelper(WriteInterface $mediaDirectory): Data
    {
        $fileSystem = $this->createStub(Filesystem::class);
        $fileSystem->method('getDirectoryWrite')->willReturnCallback(
            function (string $code) use ($mediaDirectory): WriteInterface {
                $this->assertSame(DirectoryList::MEDIA, $code);

                return $mediaDirectory;
            }
        );

        return $this->createHelper([
            'configHelper' => $this->createSiteConfig(RemoteMediaStreamWrapper::PROTOCOL . '://remote.test/'),
            'storeManager' => $this->createStoreManager([]),
            'fileSystem' => $fileSystem,
        ]);
    }

    /**
     * Helper of https://local.test/ with the given remote site URL
     *
     * @param string|null $remoteSiteUrl
     * @return Data
     */
    private function createDomainHelper(?string $remoteSiteUrl): Data
    {
        return $this->createHelper([
            'configHelper' => $this->createSiteConfig($remoteSiteUrl),
            'storeManager' => $this->createStoreManager([]),
        ]);
    }

    /**
     * Helper that pulls the given remote blocks to my host, which has the given blocks
     *
     * @param array[] $remoteBlocks
     * @param DataObject[] $localBlocks
     * @param int $expectedCollections
     * @return Data
     */
    private function createPullHelper(array $remoteBlocks, array $localBlocks, int $expectedCollections): Data
    {
        $apiHelper = $this->createMock(ApiHelper::class);
        $apiHelper->expects($this->atLeastOnce())->method('getAllCms')->with('Block')->willReturn($remoteBlocks);

        return $this->createHelper([
            'apiHelper' => $apiHelper,
            'storeRepository' => $this->createStoreRepository(['admin' => '0', 'en' => '1', 'fr' => '2']),
            'blockCollectionFactory' => $this->createBlockCollectionFactory($localBlocks, $expectedCollections),
        ]);
    }

    /**
     * Block of my host
     *
     * @param int $blockId
     * @param string $identifier
     * @param int[] $storeIds
     * @return DataObject
     */
    private function localBlock(int $blockId, string $identifier, array $storeIds): DataObject
    {
        return new DataObject(['id' => (string)$blockId, 'identifier' => $identifier, 'stores' => $storeIds]);
    }

    /**
     * Block collection factory whose collections filter the given blocks; store filters are recorded
     *
     * @param DataObject[] $blocks
     * @param int $expectedCollections
     * @return BlockCollectionFactory
     */
    private function createBlockCollectionFactory(array $blocks, int $expectedCollections): BlockCollectionFactory
    {
        $this->storeFilters = [];
        usort($blocks, static function (DataObject $first, DataObject $second): int {
            return (int)$first->getData('id') <=> (int)$second->getData('id');
        });
        $factory = $this->createMock(BlockCollectionFactory::class);
        $factory->expects($this->exactly($expectedCollections))->method('create')->willReturnCallback(
            function () use ($blocks): BlockCollection {
                return $this->createBlockCollection($blocks);
            }
        );

        return $factory;
    }

    /**
     * Block collection that filters the given blocks by ID, identifier and store views (without admin)
     *
     * @param DataObject[] $blocks Sorted by ID
     * @return BlockCollection
     */
    private function createBlockCollection(array $blocks): BlockCollection
    {
        $filters = [];
        $storeIds = null;
        $collection = $this->createStub(BlockCollection::class);
        $collection->method('addFieldToFilter')->willReturnCallback(
            function ($field, $value) use (&$filters, $collection): BlockCollection {
                $filters[$field === 'block_id' ? 'id' : $field] = (string)$value;

                return $collection;
            }
        );
        $collection->method('addStoreFilter')->willReturnCallback(
            function ($stores, $withAdmin = true) use (&$storeIds, $collection): BlockCollection {
                $this->storeFilters[] = [$stores, $withAdmin];
                $storeIds = (array)$stores;

                return $collection;
            }
        );
        $collection->method('setOrder')->willReturnSelf();
        $collection->method('setPageSize')->willReturnSelf();
        $collection->method('getFirstItem')->willReturnCallback(
            static function () use (&$filters, &$storeIds, $blocks): DataObject {
                foreach ($blocks as $block) {
                    foreach ($filters as $field => $value) {
                        if ((string)$block->getData($field) !== $value) {
                            continue 2;
                        }
                    }
                    if ($storeIds === null || array_intersect($storeIds, $block->getData('stores'))) {
                        return $block;
                    }
                }

                return new DataObject();
            }
        );

        return $collection;
    }

    /**
     * Helper with the block IDs of the other host and no domain to replace
     *
     * @param array<string,string> $mappedBlockIds
     * @return Data
     */
    private function createWidgetHelper(array $mappedBlockIds): Data
    {
        $helper = $this->createPartialMock(
            Data::class,
            ['replaceDomainInContentByAction', 'getThemeCodeById', 'mapBlockId']
        );
        $helper->expects($this->atLeastOnce())->method('replaceDomainInContentByAction')->willReturnArgument(0);
        $helper->expects($this->atLeastOnce())->method('getThemeCodeById')->willReturn('frontend/Hyva/default');
        $helper->expects($this->atLeastOnce())->method('mapBlockId')->willReturnCallback(
            static function (string $blockId) use ($mappedBlockIds): ?string {
                return $mappedBlockIds[$blockId] ?? null;
            }
        );

        return $helper;
    }

    /**
     * Data of a widget instance as loaded from the database
     *
     * @param string $instanceType
     * @param string $blockId
     * @return array<string,mixed>
     */
    private function widgetData(string $instanceType, string $blockId): array
    {
        return [
            'identifier' => 'footer-widget',
            'title' => 'Footer widget',
            'instance_type' => $instanceType,
            'theme_id' => 5,
            'sort_order' => 0,
            'widget_parameters' => json_encode(
                ['template' => 'widget/static_block/default.phtml', 'block_id' => $blockId]
            ),
        ];
    }
}
