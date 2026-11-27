<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2025 Sutunam https://www.sutunam.com/
 */

declare(strict_types=1);

namespace Sutunam\CmsDataSync\Test\Unit\Helper;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Magento\Framework\App\Request\DataPersistor;
use Magento\Framework\Message\ManagerInterface;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Sutunam\CmsDataSync\Helper\ApiConnection;
use Sutunam\CmsDataSync\Helper\Config;
use Sutunam\CmsDataSync\Model\Http\ClientFactory;
use Sutunam\CmsDataSync\Model\SyncResultLogger;

/**
 * The remote host of most tests is a PHP built-in web server on the loopback interface, started once for the class
 * (see _files/remote_host_router.php); the tests of the HTTP client options use a Guzzle mock handler instead
 *
 * @SuppressWarnings(PHPMD.TooManyPublicMethods)
 */
class ApiConnectionTest extends TestCase
{
    private const USERNAME = 'api-user';

    private const PASSWORD = 's3cret-pass';

    /**
     * @var resource|null
     */
    private static $server;

    /**
     * @var string
     */
    private static $baseUrl = '';

    /**
     * Data persistor content
     *
     * @var array<string, mixed>
     */
    private $persisted = [];

    /**
     * Log records: [level, message, context]
     *
     * @var array<int, array{0: string, 1: string, 2: array}>
     */
    private $logs = [];

    /**
     * Start the web server of the remote host
     *
     * @return void
     */
    public static function setUpBeforeClass(): void
    {
        // phpcs:disable Magento2.Functions.DiscouragedFunction,Magento2.Security.InsecureFunction
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        if ($socket === false) {
            return;
        }
        $port = (int)substr((string)strrchr((string)stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);

        $process = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . $port, __DIR__ . '/_files/remote_host_router.php'],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes
        );
        if (!is_resource($process)) {
            return;
        }
        self::$server = $process;
        for ($attempt = 0; $attempt < 50; $attempt++) {
            // "Connection refused" while the server starts: a warning, not an error of the test
            set_error_handler(static function (): bool {
                return true;
            });
            try {
                $connection = fsockopen('127.0.0.1', $port, $errorCode, $errorMessage, 0.1);
            } finally {
                restore_error_handler();
            }
            if ($connection !== false) {
                fclose($connection);
                self::$baseUrl = 'http://127.0.0.1:' . $port . '/';
                return;
            }
            usleep(100000);
        }
        // phpcs:enable
    }

    /**
     * Stop the web server of the remote host
     *
     * @return void
     */
    public static function tearDownAfterClass(): void
    {
        if (is_resource(self::$server)) {
            // phpcs:disable Magento2.Functions.DiscouragedFunction,Magento2.Security.InsecureFunction
            proc_terminate(self::$server);
            proc_close(self::$server);
            // phpcs:enable
        }
        self::$server = null;
    }

    /**
     * Skip when the web server of the remote host could not start
     *
     * @return void
     */
    protected function setUp(): void
    {
        $this->persisted = [];
        $this->logs = [];
        if (self::$baseUrl === '') {
            $this->markTestSkipped('The PHP built-in web server standing for the remote host could not start');
        }
    }

    /**
     * Nothing is requested when the sync is disabled
     *
     * @return void
     */
    public function testDisabledSyncSendsNoRequest(): void
    {
        $config = $this->createMock(Config::class);
        $config->expects($this->once())->method('isEnabled')->willReturn('0');
        $config->expects($this->never())->method('getSiteUrl');

        $response = $this->createConnection($config)->request('GET', 'sync/configs');

        $this->assertFalse($response['success']);
        $this->assertSame('SyncCmsData is disabled', (string)$response['message']);
        $this->assertSame([], $this->persisted);
    }

    /**
     * Without remote site name, an admin message links to the settings and nothing is requested
     *
     * @return void
     */
    public function testMisconfiguredSettingsAddAnAdminMessage(): void
    {
        $config = $this->createConfig('ok', ['getSiteName' => null]);
        $url = $this->createMock(UrlInterface::class);
        $url->expects($this->once())->method('getUrl')
            ->with('adminhtml/system_config/edit', ['section' => 'cms_data_sync'])
            ->willReturn('https://local.test/admin/config/cms_data_sync');
        $messageManager = $this->createMock(ManagerInterface::class);
        $messageManager->expects($this->once())->method('addErrorMessage')
            ->with($this->stringContains("href='https://local.test/admin/config/cms_data_sync'"));

        $response = $this->createConnection($config, $messageManager, $url)->request('GET', 'sync/configs');

        $this->assertFalse($response['success']);
        $this->assertSame('Extension settings are misconfigured', (string)$response['message']);
        $this->assertSame(0, $this->countLogs(' -> '), 'No request is sent');
    }

    /**
     * A request sends the bearer token, the query parameters and the JSON body, and returns the decoded data
     *
     * @return void
     */
    public function testSuccessfulRequest(): void
    {
        $this->persisted['retry_time'] = 2;
        $connection = $this->createConnection($this->createConfig('ok'));

        $response = $connection->request('POST', 'sync/cmsBlock', ['store_ids' => '1,2'], ['block' => ['id' => 5]]);

        $this->assertTrue($response['success']);
        $this->assertSame('', $response['message']);
        $this->assertSame(
            [
                'method' => 'POST',
                'path' => 'rest/V1/sync/cmsBlock',
                'query' => ['store_ids' => '1,2'],
                'authorized' => true,
                'content_type' => 'application/json',
                'source' => '',
                'requested_by' => '',
                'body' => ['block' => ['id' => 5]],
            ],
            $response['data']
        );
        $this->assertSame('token-ok', $this->persisted['cmsdatasync/admin_token']);
        $this->assertArrayNotHasKey('retry_time', $this->persisted, 'A success resets the retry counter');
    }

    /**
     * A push tells the remote host its sender host and the admin user who started the sync (URL-encoded)
     *
     * @return void
     */
    public function testRequestSendsSyncContextHeaders(): void
    {
        // The admin URL has its own domain: the storefront host of the default store view is sent
        $url = $this->createStub(UrlInterface::class);
        $url->method('getBaseUrl')->willReturn('https://admin.local.test/');
        $store = $this->createStub(Store::class);
        $store->method('getBaseUrl')->willReturn('https://local.test/');
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getDefaultStoreView')->willReturn($store);
        $resultLogger = $this->createStub(SyncResultLogger::class);
        $resultLogger->method('getRequestedBy')->willReturn('admin ü');
        $connection = $this->createConnection($this->createConfig('ok'), null, $url, $resultLogger, $storeManager);

        $response = $connection->request('PUT', 'sync/cmsBlock/1', ['block' => ['title' => 'Footer']]);

        $this->assertTrue($response['success']);
        $this->assertSame('local.test', $response['data']['source']);
        $this->assertSame('admin%20%C3%BC', $response['data']['requested_by']);

        // A read does not send the admin user name
        $response = $connection->request('GET', 'sync/configs');

        $this->assertTrue($response['success']);
        $this->assertSame('', $response['data']['source']);
        $this->assertSame('', $response['data']['requested_by']);
    }

    /**
     * One HTTP client is created for all the requests of a connection, so its connections to the remote host are
     * reused, with redirects that keep the method, HTTP errors returned as responses and a connection timeout
     *
     * @return void
     */
    public function testHttpClientIsCreatedOnceWithItsOptions(): void
    {
        $handler = new MockHandler([
            new Response(200, [], '"token-ok"'),
            new Response(404, [], '{"message":"Not found"}'),
            new Response(200, [], '{"id":1}'),
        ]);
        $clientFactory = $this->createMock(ClientFactory::class);
        $clientFactory->expects($this->once())->method('create')
            ->with($this->callback(static function (array $config): bool {
                return $config['allow_redirects']['strict'] === true
                    && $config['allow_redirects']['max'] === 5
                    && $config['connect_timeout'] === 10
                    && $config['http_errors'] === false;
            }))
            ->willReturnCallback(static function (array $config) use ($handler): Client {
                return new Client(['handler' => HandlerStack::create($handler)] + $config);
            });
        $connection = $this->createConnection($this->createConfig('ok'), null, null, null, null, $clientFactory);

        $this->assertFalse($connection->request('GET', 'sync/configs')['success']);
        $this->assertTrue($connection->request('PUT', 'sync/cmsBlock/1', [], ['block' => ['id' => 1]])['success']);
        $this->assertSame(0, $handler->count(), 'Token and 2 API requests through the same client');
    }

    /**
     * A redirected push stays a PUT with its body: a GET on the same URL would read the remote item and report a
     * push that changed nothing
     *
     * @return void
     */
    public function testRedirectedPushKeepsItsMethodAndBody(): void
    {
        $this->persisted['cmsdatasync/admin_token'] = 'token-ok';
        $history = [];
        $handler = HandlerStack::create(new MockHandler([
            new Response(301, ['Location' => self::$baseUrl . 'ok/rest/V1/sync/cmsBlock/1/']),
            new Response(200, [], '{"id":1}'),
        ]));
        $handler->push(Middleware::history($history));
        $clientFactory = $this->createStub(ClientFactory::class);
        $clientFactory->method('create')->willReturnCallback(static function (array $config) use ($handler): Client {
            return new Client(['handler' => $handler] + $config);
        });
        $connection = $this->createConnection($this->createConfig('ok'), null, null, null, null, $clientFactory);

        $response = $connection->request('PUT', 'sync/cmsBlock/1', [], ['block' => ['title' => 'Footer']]);

        $this->assertTrue($response['success']);
        $this->assertCount(2, $history);
        $this->assertSame('PUT', $history[1]['request']->getMethod());
        $this->assertSame('{"block":{"title":"Footer"}}', (string)$history[1]['request']->getBody());
    }

    /**
     * A redirected token request is not followed: the password is never sent again, to another host or over HTTP
     *
     * @return void
     */
    public function testTokenRequestIsNotRedirected(): void
    {
        $history = [];
        $connection = $this->createMockedConnection(
            [new Response(302, ['Location' => 'http://evil.test/rest/V1/integration/admin/token'])],
            $history
        );

        $this->assertFalse($connection->getAdminToken());
        $this->assertCount(1, $history);
        $this->assertArrayNotHasKey('cmsdatasync/admin_token', $this->persisted);
    }

    /**
     * A redirect of an API request to another host, or from HTTPS to HTTP, is refused: the pushed content is not sent
     * there
     *
     * @return void
     */
    public function testRedirectToAnotherHostOrToHttpIsRefused(): void
    {
        $targets = [
            'https://evil.test/rest/V1/sync/cmsBlock/1',
            'http://remote.test/rest/V1/sync/cmsBlock/1',
            'https://remote.test:8443/rest/V1/sync/cmsBlock/1',
        ];
        foreach ($targets as $target) {
            $this->persisted['cmsdatasync/admin_token'] = 'token-ok';
            $history = [];
            $connection = $this->createMockedConnection(
                [new Response(301, ['Location' => $target]), new Response(200, [], '{"id":1}')],
                $history
            );

            try {
                $connection->request('PUT', 'sync/cmsBlock/1', [], ['block' => ['title' => 'Footer']]);
                $this->fail('The redirect to ' . $target . ' must be refused');
            } catch (\Exception $e) {
                $this->assertStringContainsString('refused', $e->getMessage());
            }
            $this->assertCount(1, $history, $target);
        }
    }

    /**
     * A redirect on the same host, also from HTTP to HTTPS, is followed
     *
     * @return void
     */
    public function testRedirectOnTheSameHostIsFollowed(): void
    {
        $this->persisted['cmsdatasync/admin_token'] = 'token-ok';
        $history = [];
        $connection = $this->createMockedConnection(
            [
                new Response(301, ['Location' => 'https://REMOTE.test/rest/V1/sync/cmsBlock/1/']),
                new Response(200, [], '{"id":1}'),
            ],
            $history
        );

        $response = $connection->request('PUT', 'sync/cmsBlock/1', [], ['block' => ['title' => 'Footer']]);

        $this->assertTrue($response['success']);
        $this->assertSame(['id' => 1], $response['data']);
        $this->assertCount(2, $history);
    }

    /**
     * A token response that is not a JSON string gives no token
     *
     * @return void
     */
    public function testInvalidTokenResponseGivesNoToken(): void
    {
        $history = [];
        $connection = $this->createMockedConnection([new Response(200, [], '<html>maintenance</html>')], $history);

        $this->assertFalse($connection->getAdminToken());
        $this->assertArrayNotHasKey('cmsdatasync/admin_token', $this->persisted);
        $warnings = array_values(array_filter($this->logs, static function (array $log): bool {
            return $log[0] === 'warning';
        }));
        $this->assertStringStartsWith('The remote host answered with a body that is not JSON', $warnings[0][1]);
        $this->assertSame('https://remote.test/rest/V1/integration/admin/token', $warnings[0][2]['url']);
        $this->assertSame('<html>maintenance</html>', $warnings[0][2]['response']);
    }

    /**
     * An HTML error page is not logged as a body that is not JSON: it is logged with its response
     *
     * @return void
     */
    public function testHtmlErrorPageIsNotLoggedAsInvalidJson(): void
    {
        $this->persisted['cmsdatasync/admin_token'] = 'token-ok';
        $history = [];
        $connection = $this->createMockedConnection([new Response(502, [], '<html>Bad Gateway</html>')], $history);

        $this->assertFalse($connection->request('GET', 'sync/configs')['success']);
        $this->assertSame([], array_filter($this->logs, static function (array $log): bool {
            return strpos($log[1], 'not JSON') !== false;
        }));
    }

    /**
     * The admin token is fetched once, then reused from the data persistor
     *
     * @return void
     */
    public function testTokenIsCached(): void
    {
        $connection = $this->createConnection($this->createConfig('ok'));

        $this->assertSame('token-ok', $connection->getAdminToken());
        $this->assertSame('token-ok', $connection->getAdminToken());
        $this->assertCount(1, $this->logs, 'One token request');

        $this->persisted['cmsdatasync/admin_token'] = 'token-stale';
        $this->assertSame('token-stale', $connection->getAdminToken());
        $this->assertSame('token-ok', $connection->getAdminToken(true), 'A refresh requests a new token');
        $this->assertSame('token-ok', $this->persisted['cmsdatasync/admin_token']);
        $this->assertCount(2, $this->logs);
    }

    /**
     * The token can be requested with other credentials and host than the configured ones
     *
     * @return void
     */
    public function testTokenWithGivenCredentials(): void
    {
        $config = $this->createMock(Config::class);
        $config->expects($this->never())->method('getUsername');
        $config->expects($this->never())->method('getPassword');
        $config->expects($this->never())->method('getSiteUrl');
        $config->expects($this->once())->method('isDebugLog')->willReturn(false);
        $connection = $this->createConnection($config);

        $token = $connection->getAdminToken(true, self::USERNAME, self::PASSWORD, self::$baseUrl . 'other-host/');

        $this->assertSame('token-other-host', $token);
        $this->assertStringContainsString('/other-host/rest/V1/integration/admin/token -> 200', $this->logs[0][1]);
    }

    /**
     * Wrong credentials give no token, and the request is not sent
     *
     * @return void
     */
    public function testWrongCredentialsGiveNoToken(): void
    {
        $connection = $this->createConnection($this->createConfig('bad-credentials'));

        $this->assertFalse($connection->getAdminToken());
        $this->assertArrayNotHasKey('cmsdatasync/admin_token', $this->persisted);

        $response = $connection->request('GET', 'sync/configs');
        $this->assertFalse($response['success']);
        $this->assertSame('Unable to generate remote host access token', (string)$response['message']);
        $this->assertCount(2, array_filter($this->logs, static function (array $log): bool {
            return strpos($log[1], 'integration/admin/token -> 401') !== false;
        }));
    }

    /**
     * An unauthorized request refreshes the token and is retried, up to the retry limit
     *
     * @return void
     */
    public function testUnauthorizedRequestIsRetriedUpToTheLimit(): void
    {
        $connection = $this->createConnection($this->createConfig('unauthorized'));

        $response = $connection->request('GET', 'sync/configs');

        $this->assertFalse($response['success']);
        $this->assertSame(
            "Error: 401 The consumer isn't authorized to access Magento_Cms::block.",
            (string)$response['message']
        );
        $retries = ApiConnection::RESTRICT_GET_ADMIN_TOKEN_RETRY_TIME;
        $this->assertSame($retries + 1, $this->countLogs('integration/admin/token -> 200'), 'Token requests');
        $this->assertSame($retries + 1, $this->countLogs('rest/V1/sync/configs -> 401'), 'API requests');
        $this->assertSame($retries, $this->persisted['retry_time']);

        $this->logs = [];
        $connection->request('GET', 'sync/configs');
        $this->assertSame(1, $this->countLogs('rest/V1/sync/configs -> 401'), 'No retry once the limit is reached');

        $connection->resetRetryCount();
        $this->assertArrayNotHasKey('retry_time', $this->persisted);
    }

    /**
     * Another error is not retried; the message of a JSON error has its parameters
     *
     * @return void
     */
    public function testJsonErrorIsNotRetried(): void
    {
        $connection = $this->createConnection($this->createConfig('not-found'));

        $response = $connection->request('GET', 'sync/cmsBlock/identifier/footer');

        $this->assertFalse($response['success']);
        $this->assertSame([], $response['data']);
        $this->assertSame('Error: 404 Item footer of store en not found', (string)$response['message']);
        $this->assertSame(1, $this->countLogs('-> 404'));
        $this->assertArrayNotHasKey('retry_time', $this->persisted);
    }

    /**
     * The message of an HTML error page (gateway error) is its text, and the body is logged
     *
     * @return void
     */
    public function testHtmlErrorPage(): void
    {
        $connection = $this->createConnection($this->createConfig('gateway'));

        $response = $connection->request('GET', 'sync/configs');

        $this->assertSame('Error: 502 502 Bad Gateway 502 Bad Gateway nginx', (string)$response['message']);
        $errorLog = $this->logs[1];
        $this->assertStringContainsString(
            'GET ' . self::$baseUrl . 'gateway/rest/V1/sync/configs -> 502',
            $errorLog[1]
        );
        $this->assertStringContainsString('<h1>502 Bad Gateway</h1>', $errorLog[2]['response'] ?? '');
    }

    /**
     * A request without response (connection refused, timeout) is logged as a warning and the error is thrown
     *
     * @return void
     */
    public function testRequestWithoutResponseIsLoggedAndThrown(): void
    {
        $this->persisted['cmsdatasync/admin_token'] = 'token-ok';
        $config = $this->createConfig('ok', ['getSiteUrl' => 'http://127.0.0.1:1/']);
        $connection = $this->createConnection($config);

        try {
            $connection->request('GET', 'sync/configs');
            $this->fail('The transport error is thrown');
        } catch (\Exception $exception) {
            $this->assertNotInstanceOf(\PHPUnit\Framework\AssertionFailedError::class, $exception);
        }

        $this->assertSame('warning', $this->logs[0][0]);
        $this->assertMatchesRegularExpression(
            '#^GET http://127\.0\.0\.1:1/rest/V1/sync/configs -> no response \(\d+ ms\): .+#',
            $this->logs[0][1]
        );
    }

    /**
     * Without debug log, a successful request is logged in one line without bodies
     *
     * @return void
     */
    public function testRequestLogWithoutDebug(): void
    {
        $this->createConnection($this->createConfig('ok'))->request('GET', 'sync/configs', ['a' => 'b']);

        $this->assertCount(2, $this->logs);
        foreach ($this->logs as [$level, $message, $context]) {
            $this->assertSame('info', $level);
            $this->assertMatchesRegularExpression('#^(GET|POST) http://\S+ -> 200 \(\d+ ms\)$#', $message);
            $this->assertSame([], $context);
        }
    }

    /**
     * The debug log has the request and response bodies, but never the password nor the token
     *
     * @return void
     */
    public function testDebugLogNeverHasCredentials(): void
    {
        $connection = $this->createConnection($this->createConfig('ok', ['isDebugLog' => true]));

        $connection->request('PUT', 'sync/cmsPage', [], ['page' => ['title' => 'Home']]);
        $connection->getAdminToken(true);

        $this->assertCount(3, $this->logs);
        $serialized = json_encode($this->logs);
        $this->assertStringNotContainsString(self::PASSWORD, $serialized);
        $this->assertStringNotContainsString('token-ok', $serialized);
        $this->assertSame(
            ['username' => self::USERNAME, 'password' => '******'],
            $this->logs[0][2]['request']
        );
        $this->assertSame('******', $this->logs[0][2]['response']);
        $this->assertSame(['params' => [], 'body' => ['page' => ['title' => 'Home']]], $this->logs[1][2]['request']);
        $this->assertStringContainsString('"title":"Home"', $this->logs[1][2]['response']);
    }

    /**
     * A failed token request logs the response, not the password
     *
     * @return void
     */
    public function testFailedTokenLogHasNoPassword(): void
    {
        foreach ([false, true] as $debugLog) {
            $this->logs = [];
            $config = $this->createConfig('bad-credentials', ['isDebugLog' => $debugLog]);

            $this->createConnection($config)->getAdminToken();

            $this->assertStringNotContainsString(self::PASSWORD, json_encode($this->logs), var_export($debugLog, true));
            $this->assertStringContainsString('sign-in was incorrect', $this->logs[0][2]['response']);
        }
    }

    /**
     * The deprecated request log writes the method and URL only
     *
     * @return void
     */
    public function testDeprecatedLogRequest(): void
    {
        $this->createConnection($this->createStub(Config::class))
            ->logRequest('POST', 'https://remote.test/rest/V1/x', ['a' => 1], ['password' => 'p']);

        $this->assertSame([['info', 'POST https://remote.test/rest/V1/x', []]], $this->logs);
    }

    /**
     * Count the log messages that contain the given text
     *
     * @param string $text
     * @return int
     */
    private function countLogs(string $text): int
    {
        return count(array_filter($this->logs, static function (array $log) use ($text): bool {
            return strpos($log[1], $text) !== false;
        }));
    }

    /**
     * Config of a sync enabled to the remote host of a scenario
     *
     * @param string $scenario
     * @param array<string, mixed> $overrides Return value by method
     * @return Config
     */
    private function createConfig(string $scenario, array $overrides = []): Config
    {
        $values = $overrides + [
            'isEnabled' => '1',
            'getSiteName' => 'Remote',
            'getSiteUrl' => self::$baseUrl . $scenario . '/',
            'getUsername' => self::USERNAME,
            'getPassword' => self::PASSWORD,
            'isDebugLog' => false,
        ];
        $config = $this->createStub(Config::class);
        foreach ($values as $method => $value) {
            $config->method($method)->willReturn($value);
        }

        return $config;
    }

    /**
     * Connection with an in-memory data persistor and a logger that records the logs
     *
     * @param Config $config
     * @param ManagerInterface|null $messageManager
     * @param UrlInterface|null $url
     * @param SyncResultLogger|null $resultLogger
     * @param StoreManagerInterface|null $storeManager
     * @param ClientFactory|null $clientFactory
     * @return ApiConnection
     */
    private function createConnection(
        Config $config,
        ?ManagerInterface $messageManager = null,
        ?UrlInterface $url = null,
        ?SyncResultLogger $resultLogger = null,
        ?StoreManagerInterface $storeManager = null,
        ?ClientFactory $clientFactory = null
    ): ApiConnection {
        if ($clientFactory === null) {
            $clientFactory = $this->createStub(ClientFactory::class);
            $clientFactory->method('create')->willReturnCallback(static function (array $config): Client {
                return new Client($config);
            });
        }

        $persistor = $this->createStub(DataPersistor::class);
        $persistor->method('get')->willReturnCallback(function (string $key) {
            return $this->persisted[$key] ?? null;
        });
        $persistor->method('set')->willReturnCallback(function (string $key, $value): void {
            $this->persisted[$key] = $value;
        });
        $persistor->method('clear')->willReturnCallback(function (string $key): void {
            unset($this->persisted[$key]);
        });

        $logger = $this->createStub(LoggerInterface::class);
        foreach (['critical', 'error', 'warning', 'info', 'debug'] as $level) {
            $logger->method($level)->willReturnCallback(function ($message, array $context = []) use ($level): void {
                $this->logs[] = [$level, (string)$message, $context];
            });
        }

        return new ApiConnection(
            $config,
            $messageManager ?? $this->createStub(ManagerInterface::class),
            $url ?? $this->createStub(UrlInterface::class),
            $persistor,
            $logger,
            $resultLogger ?? $this->createStub(SyncResultLogger::class),
            $storeManager ?? $this->createStub(StoreManagerInterface::class),
            $clientFactory,
            new Json()
        );
    }

    /**
     * Connection whose HTTP client answers with the given responses and records the requests in the history
     *
     * @param Response[] $responses
     * @param array $history
     * @return ApiConnection
     */
    private function createMockedConnection(array $responses, array &$history): ApiConnection
    {
        $handler = HandlerStack::create(new MockHandler($responses));
        $handler->push(Middleware::history($history));
        $clientFactory = $this->createStub(ClientFactory::class);
        $clientFactory->method('create')->willReturnCallback(static function (array $config) use ($handler): Client {
            return new Client(['handler' => $handler] + $config);
        });

        return $this->createConnection(
            $this->createConfig('ok', ['getSiteUrl' => 'https://remote.test/']),
            null,
            null,
            null,
            null,
            $clientFactory
        );
    }
}
