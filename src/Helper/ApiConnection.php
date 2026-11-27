<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2025 Sutunam https://www.sutunam.com/
 */

namespace Sutunam\CmsDataSync\Helper;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\RequestException;
use Magento\Framework\App\Request\DataPersistor;
use Magento\Framework\Message\ManagerInterface;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Sutunam\CmsDataSync\Helper\Config as ConfigHelper;
use Sutunam\CmsDataSync\Model\Http\ClientFactory;
use Sutunam\CmsDataSync\Model\SyncResultLogger;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UriInterface;
use Psr\Log\LoggerInterface;

/**
 * REST client of the remote host
 *
 * One Guzzle client is kept for the whole run: its cURL handles keep the connection to the remote host open
 * between requests, instead of a new TCP and TLS connection for each request.
 */
class ApiConnection
{
    public const METHOD_GET = 'GET';

    public const METHOD_POST = 'POST';

    public const METHOD_PUT = 'PUT';

    public const METHOD_DELETE = 'DELETE';

    public const REQUEST_RESPONSE_CODE_OK = 200;

    public const REQUEST_RESPONSE_CODE_UNAUTHORIZED = 401;

    public const API_INTEGRATION_ADMIN_TOKEN = 'integration/admin/token';

    public const RESTRICT_GET_ADMIN_TOKEN_RETRY_TIME = 3;

    /**
     * Maximum length of a response body copied into the log when debug log is disabled
     */
    private const LOG_BODY_MAX_LENGTH = 1000;

    /**
     * Seconds of an API request
     */
    private const REQUEST_TIMEOUT = 180;

    /**
     * Seconds of the admin token request
     */
    private const TOKEN_TIMEOUT = 30;

    /**
     * Seconds to open the connection to the remote host
     */
    private const CONNECT_TIMEOUT = 10;

    /**
     * Request header: host name of the site that sends the request (the source of a push in the sync history)
     */
    public const HEADER_SOURCE = 'X-Sutunam-Cms-Sync-Source';

    /**
     * Request header: admin user who started the sync on the site that sends the request
     */
    public const HEADER_REQUESTED_BY = 'X-Sutunam-Cms-Sync-Requested-By';

    /**
     * @var Config
     */
    protected $configHelper;

    /**
     * @var ManagerInterface
     */
    protected $messageManager;

    /**
     * @var UrlInterface
     */
    protected $url;

    /**
     * @var DataPersistor
     */
    protected $dataPersistor;

    /**
     * @var LoggerInterface
     */
    protected $logger;

    /**
     * @var SyncResultLogger
     */
    private $resultLogger;

    /**
     * @var StoreManagerInterface
     */
    private $storeManager;

    /**
     * @var ClientFactory
     */
    private $clientFactory;

    /**
     * @var ClientInterface|null created on the first request, then reused
     */
    private $client;

    /**
     * @var Json
     */
    private $json;

    /**
     * Constructor
     *
     * @param Config $configHelper
     * @param ManagerInterface $messageManager
     * @param UrlInterface $url
     * @param DataPersistor $dataPersistor
     * @param LoggerInterface $logger
     * @param SyncResultLogger $resultLogger
     * @param StoreManagerInterface $storeManager
     * @param ClientFactory $clientFactory
     * @param Json $json
     */
    public function __construct(
        ConfigHelper $configHelper,
        ManagerInterface $messageManager,
        UrlInterface $url,
        DataPersistor $dataPersistor,
        LoggerInterface $logger,
        SyncResultLogger $resultLogger,
        StoreManagerInterface $storeManager,
        ClientFactory $clientFactory,
        Json $json
    ) {
        $this->configHelper = $configHelper;
        $this->messageManager = $messageManager;
        $this->url = $url;
        $this->dataPersistor = $dataPersistor;
        $this->logger = $logger;
        $this->resultLogger = $resultLogger;
        $this->storeManager = $storeManager;
        $this->clientFactory = $clientFactory;
        $this->json = $json;
    }

    /**
     * Request Api
     *
     * @param string $requestType
     * @param string $endpoint
     * @param array $requestParams
     * @param array $requestBody
     * @return array
     * @throws \Exception
     */
    public function request(
        $requestType = self::METHOD_GET,
        $endpoint = null,
        $requestParams = [],
        $requestBody = []
    ) {
        $response = [
            'success' => false,
            'data' => [],
            'message' => '',
        ];

        if (!$this->configHelper->isEnabled()) {
            $response['message'] = __('SyncCmsData is disabled');
            $this->logger->info($response['message']);
            return $response;
        }

        if (!$this->settingCheck()) {
            $response['message'] = __('Extension settings are misconfigured');
            $this->logger->info($response['message']);
            return $response;
        }

        $accessToken = $this->getAdminToken();
        if (!$accessToken) {
            $response['message'] = __('Unable to generate remote host access token');
            $this->logger->info($response['message']);
            return $response;
        }

        $requestEndpoint = $this->configHelper->getSiteUrl() . ConfigHelper::API_PREFIX . $endpoint;
        $headers = [
            'Authorization' => 'Bearer ' . $accessToken,
            'Content-Type'  => 'application/json',
        ];
        // Only a push needs them, for the sync history of the remote host: a read sends no admin user name
        if ($requestType !== self::METHOD_GET) {
            $headers = array_merge($headers, $this->getSyncContextHeaders());
        }
        $options = [
            'headers' => $headers,
            'timeout' => self::REQUEST_TIMEOUT,
        ];
        if ($requestParams) {
            $options['query'] = $requestParams;
        }
        if ($requestBody) {
            $options['body'] = $this->json->serialize($requestBody);
        }

        $startedAt = microtime(true);
        $responseRequest = $this->send($requestType, $requestEndpoint, $options, $startedAt);
        $statusCode = $responseRequest->getStatusCode();
        $responseBody = (string)$responseRequest->getBody();
        $this->logResponse(
            $requestType,
            $requestEndpoint,
            $statusCode,
            $startedAt,
            ['params' => $requestParams, 'body' => $requestBody],
            $responseBody
        );

        if (!$this->isSuccess($statusCode)) {
            $response['message'] = __(
                'Error: %1 %2',
                $statusCode,
                $this->getErrorMessage($responseBody)
            );

            if ($statusCode != self::REQUEST_RESPONSE_CODE_UNAUTHORIZED) {
                return $response;
            }

            $retry_time = $this->dataPersistor->get('retry_time') ?: 0;
            if ($retry_time < self::RESTRICT_GET_ADMIN_TOKEN_RETRY_TIME) {
                $this->getAdminToken(true);
                $this->dataPersistor->set('retry_time', ++$retry_time);
                return $this->request($requestType, $endpoint, $requestParams, $requestBody);
            }
            return $response;
        }

        $response['data'] = $this->decode($responseBody, $requestEndpoint);
        $response['success'] = true;
        $this->dataPersistor->clear('retry_time');
        return $response;
    }

    /**
     * Check config for button sync on edit page
     *
     * @return bool
     */
    protected function settingCheck()
    {
        if (!$this->configHelper->getSiteName()) {
            $settingUrl = $this->url->getUrl('adminhtml/system_config/edit', ['section'=>'cms_data_sync']);
            $this->messageManager->addErrorMessage(
                "Extension settings are misconfigured "
                . "Please <a href='$settingUrl'>click here</a> to configure them."
            );
            return false;
        }
        return true;
    }

    /**
     * Get Admin token
     *
     * @param bool $refresh
     * @param string|null $username
     * @param string|null $password
     * @param string|null $host_url
     * @return mixed
     * @throws \Exception
     */
    public function getAdminToken($refresh = false, $username = null, $password = null, $host_url = null)
    {
        if (!$refresh) {
            if ($currentToken = $this->dataPersistor->get('cmsdatasync/admin_token')) {
                return $currentToken;
            }
        }

        $requestBody = [
            'username' => $username ?: $this->configHelper->getUsername(),
            'password' => $password ?: $this->configHelper->getPassword()
        ];

        $requestEndpoint = ($host_url ?: $this->configHelper->getSiteUrl())
            . ConfigHelper::API_PREFIX
            . self::API_INTEGRATION_ADMIN_TOKEN;

        $startedAt = microtime(true);
        // Never redirected: a redirect would send the password again, maybe to another host or over plain HTTP
        $responseRequest = $this->send(self::METHOD_POST, $requestEndpoint, [
            'headers' => ['Content-Type' => 'application/json'],
            'body' => $this->json->serialize($requestBody),
            'timeout' => self::TOKEN_TIMEOUT,
            'allow_redirects' => false,
        ], $startedAt);
        $responseBody = (string)$responseRequest->getBody();
        $isSuccess = $this->isSuccess($responseRequest->getStatusCode());
        // Never log the password nor the returned token
        $this->logResponse(
            self::METHOD_POST,
            $requestEndpoint,
            $responseRequest->getStatusCode(),
            $startedAt,
            ['username' => $requestBody['username'], 'password' => '******'],
            $isSuccess ? '******' : $responseBody
        );
        if (!$isSuccess) {
            return false;
        }

        $token = $this->decode($responseBody, $requestEndpoint);
        if (!is_string($token) || $token === '') {
            $this->logger->warning('The remote host returned no admin token: ' . $requestEndpoint);
            return false;
        }
        $this->dataPersistor->set('cmsdatasync/admin_token', $token);
        return $token;
    }

    /**
     * Log request header
     *
     * @deprecated 1.2.0 Requests are logged with their response status and duration; bodies only in debug log
     * @see self::logResponse()
     * @param string $requestType
     * @param string|null $url
     * @param array $requestParams
     * @param array $requestBody
     * @return void
     */
    public function logRequest(
        $requestType = self::METHOD_GET,
        $url = null,
        $requestParams = [],
        $requestBody = []
    ) {
        $this->logger->info(sprintf('%s %s', $requestType, (string)$url));
    }

    /**
     * Reset the admin token retry counter, at the start of a sync run
     *
     * @return void
     */
    public function resetRetryCount(): void
    {
        $this->dataPersistor->clear('retry_time');
    }

    /**
     * Send a request, and log it when no response comes back (timeout, DNS, connection refused...)
     *
     * HTTP error statuses are returned as responses, not thrown.
     *
     * @param string $method
     * @param string $url
     * @param array $options Guzzle request options
     * @param float $startedAt
     * @return ResponseInterface
     * @throws \Exception the transport error, after it is logged
     */
    private function send(string $method, string $url, array $options, float $startedAt): ResponseInterface
    {
        try {
            return $this->getClient()->request($method, $url, $options);
        } catch (\Exception $e) {
            $this->logger->warning(
                sprintf(
                    '%s %s -> no response (%d ms): %s',
                    $method,
                    $url,
                    (microtime(true) - $startedAt) * 1000,
                    $e->getMessage()
                ),
                ['exception' => get_class($e)]
            );
            throw $e;
        }
    }

    /**
     * Get the HTTP client, created once so that its connections are reused
     *
     * Redirects keep the method and the body of the request (strict), as cURL did with the Laminas client: a PUT
     * redirected as a GET would read the remote item and report a push that changed nothing. As they also keep the
     * body (the content pushed), they are followed only on the same host, and never from HTTPS to HTTP.
     *
     * @return ClientInterface
     */
    private function getClient(): ClientInterface
    {
        if ($this->client === null) {
            $this->client = $this->clientFactory->create([
                'allow_redirects' => [
                    'max' => 5,
                    'strict' => true,
                    'referer' => false,
                    'protocols' => ['https', 'http'],
                    'on_redirect' => function (
                        RequestInterface $request,
                        ResponseInterface $response,
                        UriInterface $uri
                    ): void {
                        $this->checkRedirect($request, $response, $uri);
                    },
                ],
                'connect_timeout' => self::CONNECT_TIMEOUT,
                'http_errors' => false,
            ]);
        }

        return $this->client;
    }

    /**
     * Refuse a redirect to another host, or from HTTPS to plain HTTP
     *
     * A redirect from HTTP to HTTPS on the same host is followed.
     *
     * @param RequestInterface $request the request that was redirected
     * @param ResponseInterface $response the redirect response
     * @param UriInterface $target the redirect target
     * @return void
     * @throws RequestException when the redirect is refused, so the request fails
     */
    private function checkRedirect(RequestInterface $request, ResponseInterface $response, UriInterface $target): void
    {
        $source = $request->getUri();
        $sameHost = strtolower($source->getHost()) === strtolower($target->getHost());
        $downgrade = $source->getScheme() === 'https' && $target->getScheme() !== 'https';
        // The port may change only with the scheme (http:80 -> https:443)
        $samePort = $source->getScheme() !== $target->getScheme() || $source->getPort() === $target->getPort();
        if ($sameHost && !$downgrade && $samePort) {
            return;
        }

        throw new RequestException(
            sprintf('Redirect from %s to %s refused: only the same host is followed', $source, $target),
            $request,
            $response
        );
    }

    /**
     * Decode a JSON response body, null when it is not JSON
     *
     * @param string $body
     * @param string|null $url URL of the request, to log a body that is not JSON; null when it is expected (an
     *     error page, already logged with its response)
     * @return mixed
     */
    private function decode(string $body, ?string $url)
    {
        try {
            return $this->json->unserialize($body);
        } catch (\InvalidArgumentException $e) {
            if ($url !== null) {
                $this->logger->warning('The remote host answered with a body that is not JSON: ' . $e->getMessage(), [
                    'url' => $url,
                    'response' => mb_substr($body, 0, self::LOG_BODY_MAX_LENGTH),
                ]);
            }
            return null;
        }
    }

    /**
     * Check whether an HTTP status is a success (2xx)
     *
     * @param int $statusCode
     * @return bool
     */
    private function isSuccess(int $statusCode): bool
    {
        return $statusCode >= 200 && $statusCode < 300;
    }

    /**
     * Log one line per request; the bodies only when the debug log is enabled
     *
     * A failed response body is always logged, truncated, to keep the reason of the failure.
     *
     * @param string $method
     * @param string $url
     * @param int $statusCode
     * @param float $startedAt
     * @param array $request request data, without credentials
     * @param string $responseBody
     * @return void
     */
    private function logResponse(
        string $method,
        string $url,
        int $statusCode,
        float $startedAt,
        array $request,
        string $responseBody
    ): void {
        $line = sprintf('%s %s -> %d (%d ms)', $method, $url, $statusCode, (microtime(true) - $startedAt) * 1000);

        if ($this->configHelper->isDebugLog()) {
            $this->logger->info($line, ['request' => $request, 'response' => $responseBody]);
            return;
        }
        if ($statusCode >= 400) {
            $this->logger->info($line, ['response' => mb_substr($responseBody, 0, self::LOG_BODY_MAX_LENGTH)]);
            return;
        }
        $this->logger->info($line);
    }

    /**
     * Get a readable error message from an error response body
     *
     * The body is JSON for Magento API errors, but HTML for gateway errors (502, 504...).
     *
     * @param string $body
     * @return string
     */
    private function getErrorMessage(string $body): string
    {
        // An HTML error page (502, 504...) is expected here: its body is already logged with the response
        $decoded = $this->decode($body, null);
        if (is_array($decoded) && isset($decoded['message']) && is_string($decoded['message'])) {
            $message = $decoded['message'];
            foreach ((array)($decoded['parameters'] ?? []) as $key => $value) {
                if (is_scalar($value)) {
                    $placeholder = is_int($key) ? '%' . ($key + 1) : '%' . $key;
                    $message = str_replace($placeholder, (string)$value, $message);
                }
            }

            return $message;
        }

        $text = trim((string)preg_replace('/\s+/', ' ', strip_tags($body)));

        return mb_substr($text, 0, 200);
    }

    /**
     * Headers telling the remote host where a push comes from, kept in its sync history
     *
     * @return array<string, string>
     */
    private function getSyncContextHeaders(): array
    {
        $headers = [];
        // The storefront host, as configured on the remote host: the admin base URL can have its own domain
        try {
            $store = $this->storeManager->getDefaultStoreView();
            $baseUrl = $store instanceof Store ? (string)$store->getBaseUrl() : '';
        } catch (\Exception $e) {
            $this->logger->warning('Cannot get the base URL for the sync source header: ' . $e->getMessage());
            $baseUrl = '';
        }
        // phpcs:ignore Magento2.Functions.DiscouragedFunction
        $host = (string)parse_url($baseUrl, PHP_URL_HOST);
        if ($host !== '') {
            $headers[self::HEADER_SOURCE] = $host;
        }
        $requestedBy = trim($this->resultLogger->getRequestedBy());
        if ($requestedBy !== '') {
            // Encoded: a header value is ASCII, an admin user name may not be
            $headers[self::HEADER_REQUESTED_BY] = rawurlencode($requestedBy);
        }

        return $headers;
    }
}
