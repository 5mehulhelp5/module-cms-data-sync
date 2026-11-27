<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2026 Sutunam https://www.sutunam.com/
 */

declare(strict_types=1);

namespace Sutunam\CmsDataSync\Test\Unit\Controller\Adminhtml\Action;

use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use PHPUnit\Framework\TestCase;
use Sutunam\CmsDataSync\Controller\Adminhtml\Action\TestConnection;
use Sutunam\CmsDataSync\Helper\ApiConnection;
use Sutunam\CmsDataSync\Helper\Config;
use Sutunam\CmsDataSync\Test\Unit\Controller\BackendContextTrait;

class TestConnectionTest extends TestCase
{
    use BackendContextTrait;

    /**
     * JSON data set on the result
     *
     * @var array<string, mixed>|null
     */
    private $jsonData;

    /**
     * Create the controller
     *
     * @param array<string, mixed> $params
     * @param ApiConnection $apiConnection
     * @param Config $config
     * @return TestConnection
     */
    private function createController(array $params, ApiConnection $apiConnection, Config $config): TestConnection
    {
        $this->jsonData = null;
        $json = $this->createStub(Json::class);
        $json->method('setData')->willReturnCallback(
            function ($data) use ($json) {
                $this->jsonData = $data;
                return $json;
            }
        );
        $jsonFactory = $this->createStub(JsonFactory::class);
        $jsonFactory->method('create')->willReturn($json);

        return new TestConnection($this->createContext($params), $jsonFactory, $apiConnection, $config);
    }

    /**
     * The posted credentials are checked against the posted host, with a fresh token
     *
     * @return void
     */
    public function testPostedCredentialsAreChecked(): void
    {
        $api = $this->createMock(ApiConnection::class);
        $api->expects($this->once())
            ->method('getAdminToken')
            ->with(true, 'api-user', 'secret', 'https://remote.test/')
            ->willReturn('token');
        $config = $this->createMock(Config::class);
        $config->expects($this->never())->method('getPassword');

        $result = $this->createController(
            ['username' => 'api-user', 'password' => 'secret', 'url' => 'https://remote.test/'],
            $api,
            $config
        )->execute();

        $this->assertInstanceOf(Json::class, $result);
        $this->assertSame(['success' => true, 'errorMessage' => ''], $this->jsonData);
    }

    /**
     * The obscured password of the config form is replaced by the saved password
     *
     * @return void
     */
    public function testObscuredPasswordUsesSavedPassword(): void
    {
        $api = $this->createMock(ApiConnection::class);
        $api->expects($this->once())
            ->method('getAdminToken')
            ->with(true, 'api-user', 'saved-secret', 'https://remote.test/')
            ->willReturn('token');
        $config = $this->createMock(Config::class);
        $config->expects($this->once())->method('getPassword')->willReturn('saved-secret');

        $this->createController(
            ['username' => 'api-user', 'password' => '******', 'url' => 'https://remote.test/'],
            $api,
            $config
        )->execute();

        $this->assertSame(['success' => true, 'errorMessage' => ''], $this->jsonData);
    }

    /**
     * No token or an API error is reported as a failed connection
     *
     * @return void
     */
    public function testFailedConnection(): void
    {
        $cases = [
            'no token' => [null, ['success' => false, 'errorMessage' => '']],
            'empty token' => ['', ['success' => false, 'errorMessage' => '']],
            'api error' => [
                new \RuntimeException('Unauthorized'),
                ['success' => false, 'errorMessage' => 'Unauthorized'],
            ],
        ];

        foreach ($cases as $case => [$response, $expected]) {
            $api = $this->createStub(ApiConnection::class);
            if ($response instanceof \Exception) {
                $api->method('getAdminToken')->willThrowException($response);
            } else {
                $api->method('getAdminToken')->willReturn($response);
            }

            $this->createController(
                ['username' => 'api-user', 'password' => 'wrong', 'url' => 'https://remote.test/'],
                $api,
                $this->createStub(Config::class)
            )->execute();

            $this->assertSame($expected, $this->jsonData, $case);
        }
    }
}
