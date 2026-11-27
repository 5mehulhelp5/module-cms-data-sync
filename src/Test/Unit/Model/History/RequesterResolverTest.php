<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2026 Sutunam https://www.sutunam.com/
 */

declare(strict_types=1);

namespace Sutunam\CmsDataSync\Test\Unit\Model\History;

use Magento\Authorization\Model\UserContextInterface;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\AuthorizationInterface;
use Magento\User\Model\ResourceModel\User as UserResource;
use Magento\User\Model\User;
use Magento\User\Model\UserFactory;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Sutunam\CmsDataSync\Helper\ApiConnection;
use Sutunam\CmsDataSync\Helper\Config as ConfigHelper;
use Sutunam\CmsDataSync\Model\History\RequesterResolver;

class RequesterResolverTest extends TestCase
{
    /**
     * @var array<string, string> Headers of the current request
     */
    private $headers = [];

    /**
     * @var string API user of the current request, empty for none
     */
    private $apiUser = 'api-user';

    /**
     * @var bool Whether the caller is allowed to use CMS Data Sync
     */
    private $isSyncCaller = true;

    /**
     * Reset the request
     *
     * @return void
     */
    protected function setUp(): void
    {
        $this->headers = [];
        $this->apiUser = 'api-user';
        $this->isSyncCaller = true;
    }

    /**
     * A push of an older version, without the header, is recorded with the API user
     *
     * @return void
     */
    public function testPushRequesterWithoutHeaderIsTheApiUser(): void
    {
        $this->assertSame('api-user', $this->createResolver()->getPushRequester());
    }

    /**
     * The admin user of the remote host is decoded and recorded with the API user
     *
     * @return void
     */
    public function testPushRequesterIsTheRemoteAdminWithTheApiUser(): void
    {
        $this->headers[ApiConnection::HEADER_REQUESTED_BY] = 'jos%C3%A9';

        $this->assertSame('josé (API: api-user)', $this->createResolver()->getPushRequester());
    }

    /**
     * The same user name on both hosts is not repeated, and control characters are removed
     *
     * @return void
     */
    public function testPushRequesterSameAsApiUserIsNotRepeated(): void
    {
        $this->headers[ApiConnection::HEADER_REQUESTED_BY] = 'api-user%0A';

        $this->assertSame('api-user', $this->createResolver()->getPushRequester());
    }

    /**
     * A request without an admin user keeps the remote admin user only
     *
     * @return void
     */
    public function testPushRequesterWithoutApiUser(): void
    {
        $this->apiUser = '';
        $this->headers[ApiConnection::HEADER_REQUESTED_BY] = 'john';

        $this->assertSame('john', $this->createResolver()->getPushRequester());
    }

    /**
     * The sender that is my remote host is named as in my settings; another one by its host
     *
     * @return void
     */
    public function testPushSourceIsMyRemoteHostNameOrTheHost(): void
    {
        $this->headers[ApiConnection::HEADER_SOURCE] = 'Dev.Example.com';
        $this->assertSame('DEV', $this->createResolver()->getPushSource());

        $this->headers[ApiConnection::HEADER_SOURCE] = 'staging.example.com';
        $this->assertSame('staging.example.com', $this->createResolver()->getPushSource());
    }

    /**
     * No source without the header, or with a value that is not a host name
     *
     * @return void
     */
    public function testPushSourceWithoutValidHeaderIsNull(): void
    {
        $this->assertNull($this->createResolver()->getPushSource());

        $this->headers[ApiConnection::HEADER_SOURCE] = '<b>evil</b>';
        $this->assertNull($this->createResolver()->getPushSource());
    }

    /**
     * Another kind of request (CLI) has no header
     *
     * @return void
     */
    public function testRequestWithoutHeadersGivesNothing(): void
    {
        $this->headers[ApiConnection::HEADER_SOURCE] = 'dev.example.com';

        $resolver = $this->createResolver($this->createStub(RequestInterface::class));

        $this->assertNull($resolver->getPushSource());
        $this->assertSame('api-user', $resolver->getPushRequester());
    }

    /**
     * A caller not allowed to use CMS Data Sync cannot name another user or host: its API user only
     *
     * @return void
     */
    public function testHeadersOfCallerNotAllowedToSyncAreIgnored(): void
    {
        $this->isSyncCaller = false;
        $this->headers[ApiConnection::HEADER_REQUESTED_BY] = 'alice';
        $this->headers[ApiConnection::HEADER_SOURCE] = 'dev.example.com';

        $resolver = $this->createResolver();

        $this->assertSame('api-user', $resolver->getPushRequester());
        $this->assertNull($resolver->getPushSource());
    }

    /**
     * Create the resolver of the current request
     *
     * @param RequestInterface|null $request
     * @return RequesterResolver
     */
    private function createResolver(?RequestInterface $request = null): RequesterResolver
    {
        $userContext = $this->createStub(UserContextInterface::class);
        $userContext->method('getUserType')->willReturnCallback(function () {
            return $this->apiUser !== '' ? UserContextInterface::USER_TYPE_ADMIN : null;
        });
        $userContext->method('getUserId')->willReturn(5);

        $user = $this->createStub(User::class);
        $user->method('getUserName')->willReturnCallback(function () {
            return $this->apiUser;
        });
        $userFactory = $this->createStub(UserFactory::class);
        $userFactory->method('create')->willReturn($user);

        if ($request === null) {
            $request = $this->createStub(HttpRequest::class);
            $request->method('getHeader')->willReturnCallback(function (string $name) {
                return $this->headers[$name] ?? false;
            });
        }

        $config = $this->createStub(ConfigHelper::class);
        $config->method('getSiteUrl')->willReturn('https://dev.example.com/');
        $config->method('getSiteName')->willReturn('DEV');

        $authorization = $this->createStub(AuthorizationInterface::class);
        $authorization->method('isAllowed')->willReturnCallback(function () {
            return $this->isSyncCaller;
        });

        return new RequesterResolver(
            $userContext,
            $userFactory,
            $this->createStub(UserResource::class),
            $this->createStub(LoggerInterface::class),
            $request,
            $config,
            $authorization
        );
    }
}
