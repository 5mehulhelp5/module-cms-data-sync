<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2026 Sutunam https://www.sutunam.com/
 */

declare(strict_types=1);

namespace Sutunam\CmsDataSync\Test\Unit\ViewModel;

use Magento\Cms\Api\BlockRepositoryInterface as CmsBlockRepositoryInterface;
use Magento\Cms\Api\Data\BlockInterface;
use Magento\Cms\Block\Widget\Block as CmsBlockWidget;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Sutunam\CmsDataSync\Helper\ApiHelper;
use Sutunam\CmsDataSync\Model\History\HistoryRecorder;
use Sutunam\CmsDataSync\Model\ResourceModel\History as HistoryResource;
use Sutunam\CmsDataSync\ViewModel\SyncHistory;

/**
 * The mocks of setUp() have expectations in some tests only
 */
#[AllowMockObjectsWithoutExpectations]
class SyncHistoryTest extends TestCase
{
    /**
     * @var HistoryResource&MockObject
     */
    private $historyResource;

    /**
     * @var CmsBlockRepositoryInterface&MockObject
     */
    private $cmsBlockRepository;

    /**
     * @var SyncHistory
     */
    private $viewModel;

    /**
     * Create the view model with its mocks
     *
     * @return void
     */
    protected function setUp(): void
    {
        $this->historyResource = $this->createMock(HistoryResource::class);
        $this->cmsBlockRepository = $this->createMock(CmsBlockRepositoryInterface::class);

        $this->viewModel = new SyncHistory(
            $this->historyResource,
            $this->createMock(RequestInterface::class),
            $this->createMock(AuthorizationInterface::class),
            $this->createMock(UrlInterface::class),
            $this->createMock(TimezoneInterface::class),
            $this->createMock(StoreManagerInterface::class),
            new Json(),
            $this->createMock(HistoryRecorder::class),
            $this->createMock(LoggerInterface::class),
            $this->cmsBlockRepository
        );
    }

    /**
     * The version of a CMS Static Block widget shows the widget title and the CMS block it showed
     *
     * @return void
     */
    public function testWidgetVersionShowsItsCmsBlock(): void
    {
        $this->givenVersions(ApiHelper::CMS_TYPE_WIDGET, [
            $this->widgetVersion(1, CmsBlockWidget::class, '{"block_id":"3"}'),
            $this->widgetVersion(2, CmsBlockWidget::class, '{"block_id":"3"}'),
        ]);
        $cmsBlock = $this->createMock(BlockInterface::class);
        $cmsBlock->method('getTitle')->willReturn('Sale Left Menu Block');
        $cmsBlock->method('getIdentifier')->willReturn('sale-left-menu-block');
        $cmsBlock->method('getId')->willReturn(3);
        // Read once for the two versions
        $this->cmsBlockRepository->expects($this->once())->method('getById')->with('3')->willReturn($cmsBlock);

        $entries = $this->viewModel->getEntries(ApiHelper::CMS_TYPE_WIDGET, 1);

        $this->assertSame('Widget: Contact us info', $entries[0]['title']);
        $this->assertSame('Sale Left Menu Block (identifier: sale-left-menu-block, ID: 3)', $entries[0]['cms_block']);
        $this->assertSame($entries[0]['cms_block'], $entries[1]['cms_block']);
    }

    /**
     * A CMS block deleted since the version was kept is shown by its stored ID
     *
     * @return void
     */
    public function testWidgetVersionOfDeletedCmsBlock(): void
    {
        $this->givenVersions(ApiHelper::CMS_TYPE_WIDGET, [
            $this->widgetVersion(1, '\\' . CmsBlockWidget::class, '{"block_id":"99"}'),
        ]);
        $this->cmsBlockRepository->method('getById')->willThrowException(new NoSuchEntityException());

        $entries = $this->viewModel->getEntries(ApiHelper::CMS_TYPE_WIDGET, 1);

        $this->assertSame('99 (deleted block)', $entries[0]['cms_block']);
    }

    /**
     * Another widget type, or a widget without a block, has no CMS block line
     *
     * @return void
     */
    public function testOtherWidgetHasNoCmsBlock(): void
    {
        $this->givenVersions(ApiHelper::CMS_TYPE_WIDGET, [
            $this->widgetVersion(1, 'Vendor\\Module\\Block\\Widget\\Slider', '{"block_id":"3"}'),
            $this->widgetVersion(2, CmsBlockWidget::class, '{"title":""}'),
        ]);
        $this->cmsBlockRepository->expects($this->never())->method('getById');

        $entries = $this->viewModel->getEntries(ApiHelper::CMS_TYPE_WIDGET, 1);

        $this->assertSame('', $entries[0]['cms_block']);
        $this->assertSame('', $entries[1]['cms_block']);
    }

    /**
     * The version of a block keeps its own title, without a CMS block line
     *
     * @return void
     */
    public function testBlockVersionKeepsItsTitle(): void
    {
        $this->givenVersions(ApiHelper::CMS_TYPE_BLOCK, [[
            HistoryResource::HISTORY_ID => 1,
            HistoryResource::ACTION => HistoryRecorder::ACTION_PULL,
            HistoryResource::SNAPSHOT => '{"fields":{"title":"Footer","content":"<p>x</p>"},"store_ids":[]}',
        ]]);
        $this->cmsBlockRepository->expects($this->never())->method('getById');

        $entries = $this->viewModel->getEntries(ApiHelper::CMS_TYPE_BLOCK, 1);

        $this->assertSame('Footer', $entries[0]['title']);
        $this->assertSame('', $entries[0]['cms_block']);
    }

    /**
     * The label of a version names the remote host of a pull, and of a received push when its sender sent it
     *
     * @return void
     */
    public function testActionLabelNamesTheRemoteHost(): void
    {
        $snapshot = '{"fields":{"title":"Footer"},"store_ids":[]}';
        $this->givenVersions(ApiHelper::CMS_TYPE_BLOCK, [
            [HistoryResource::HISTORY_ID => 1, HistoryResource::ACTION => HistoryRecorder::ACTION_PULL,
                HistoryResource::SOURCE => 'DEV', HistoryResource::SNAPSHOT => $snapshot],
            [HistoryResource::HISTORY_ID => 2, HistoryResource::ACTION => HistoryRecorder::ACTION_PUSH,
                HistoryResource::SOURCE => 'DEV', HistoryResource::SNAPSHOT => $snapshot],
            [HistoryResource::HISTORY_ID => 3, HistoryResource::ACTION => HistoryRecorder::ACTION_PUSH,
                HistoryResource::SOURCE => null, HistoryResource::SNAPSHOT => $snapshot],
        ]);

        $entries = $this->viewModel->getEntries(ApiHelper::CMS_TYPE_BLOCK, 1);

        $this->assertSame(
            [
                'Before the pull from DEV',
                'Before a push received from DEV',
                'Before a push received from the remote host',
            ],
            array_column($entries, 'label')
        );
    }

    /**
     * Make the history resource return the given versions of the item 1
     *
     * @param string $type
     * @param array<int, array<string, mixed>> $versions
     * @return void
     */
    private function givenVersions(string $type, array $versions): void
    {
        $this->historyResource->method('getEntries')->with($type, 1)->willReturn($versions);
    }

    /**
     * Get a stored version of the widget instance "Contact us info"
     *
     * @param int $historyId
     * @param string $instanceType
     * @param string $parameters
     * @return array<string, mixed>
     */
    private function widgetVersion(int $historyId, string $instanceType, string $parameters): array
    {
        return [
            HistoryResource::HISTORY_ID => $historyId,
            HistoryResource::ACTION => HistoryRecorder::ACTION_PULL,
            HistoryResource::SNAPSHOT => (string)json_encode([
                'fields' => [
                    'instance_type' => $instanceType,
                    'title' => 'Contact us info',
                    'store_ids' => '',
                    'widget_parameters' => $parameters,
                ],
                'page_groups' => [],
            ]),
        ];
    }
}
