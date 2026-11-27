<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2026 Sutunam https://www.sutunam.com/
 */

declare(strict_types=1);

namespace Sutunam\CmsDataSync\Test\Unit\Plugin\Widget\Controller\Adminhtml\Widget\Instance;

use Magento\Framework\App\RequestInterface;
use Magento\Widget\Controller\Adminhtml\Widget\Instance\MassDelete as MassDeleteController;
use PHPUnit\Framework\TestCase;
use Sutunam\CmsDataSync\Plugin\Widget\Controller\Adminhtml\Widget\Instance\MassDelete;

class MassDeleteTest extends TestCase
{
    /**
     * Run the plugin on a request with the given parameters and return the parameters set back
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function runPlugin(array $params): array
    {
        $setParams = null;
        $request = $this->createMock(RequestInterface::class);
        $request->method('getParams')->willReturn($params);
        $request->method('getParam')->willReturnCallback(
            static function ($key, $default = null) use ($params) {
                return $params[$key] ?? $default;
            }
        );
        $request->expects($this->once())->method('setParams')->willReturnCallback(
            static function (array $newParams) use (&$setParams, $request) {
                $setParams = $newParams;
                return $request;
            }
        );
        $subject = $this->createStub(MassDeleteController::class);
        $subject->method('getRequest')->willReturn($request);

        $this->assertSame($subject, (new MassDelete())->beforeExecute($subject));

        return $setParams;
    }

    /**
     * The ids selected in the widget grid (with the sync mass actions) are passed as the ids to delete
     *
     * @return void
     */
    public function testGridIdsAreDeleted(): void
    {
        $this->assertSame(
            ['ids' => ['3', '5'], 'key' => 'form-key', 'delete' => ['3', '5']],
            $this->runPlugin(['ids' => ['3', '5'], 'key' => 'form-key'])
        );
    }

    /**
     * Without grid ids the request is unchanged
     *
     * @return void
     */
    public function testRequestWithoutIdsIsUnchanged(): void
    {
        $this->assertSame(['delete' => ['7']], $this->runPlugin(['delete' => ['7']]));
    }
}
