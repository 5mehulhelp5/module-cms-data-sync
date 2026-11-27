<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2026 Sutunam https://www.sutunam.com/
 */

declare(strict_types=1);

namespace Sutunam\CmsDataSync\Model\History;

use Magento\Authorization\Model\UserContextInterface;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\App\RequestInterface;
use Magento\User\Model\ResourceModel\User as UserResource;
use Magento\User\Model\UserFactory;
use Psr\Log\LoggerInterface;
use Sutunam\CmsDataSync\Helper\ApiConnection;
use Sutunam\CmsDataSync\Helper\Config as ConfigHelper;
use Sutunam\CmsDataSync\Model\ContentCodec;

/**
 * Get the admin user name of the current request, and who pushed a CMS item received from the remote host
 */
class RequesterResolver
{
    /**
     * @var UserContextInterface
     */
    private $userContext;

    /**
     * @var UserFactory
     */
    private $userFactory;

    /**
     * @var UserResource
     */
    private $userResource;

    /**
     * @var LoggerInterface
     */
    private $logger;

    /**
     * @var RequestInterface
     */
    private $request;

    /**
     * @var ConfigHelper
     */
    private $configHelper;

    /**
     * @var AuthorizationInterface
     */
    private $authorization;

    /**
     * Constructor
     *
     * @param UserContextInterface $userContext
     * @param UserFactory $userFactory
     * @param UserResource $userResource
     * @param LoggerInterface $logger
     * @param RequestInterface $request
     * @param ConfigHelper $configHelper
     * @param AuthorizationInterface $authorization
     */
    public function __construct(
        UserContextInterface $userContext,
        UserFactory $userFactory,
        UserResource $userResource,
        LoggerInterface $logger,
        RequestInterface $request,
        ConfigHelper $configHelper,
        AuthorizationInterface $authorization
    ) {
        $this->userContext = $userContext;
        $this->userFactory = $userFactory;
        $this->userResource = $userResource;
        $this->logger = $logger;
        $this->request = $request;
        $this->configHelper = $configHelper;
        $this->authorization = $authorization;
    }

    /**
     * Get the admin user name of the current request, null when the request has no admin user
     *
     * @return string|null
     */
    public function getAdminUserName(): ?string
    {
        if ($this->userContext->getUserType() !== UserContextInterface::USER_TYPE_ADMIN) {
            return null;
        }
        $userId = (int)$this->userContext->getUserId();
        if ($userId <= 0) {
            return null;
        }

        try {
            $user = $this->userFactory->create();
            $this->userResource->load($user, $userId);
            $userName = (string)$user->getUserName();
        } catch (\Exception $e) {
            $this->logger->error(
                sprintf('Sync history: cannot load the admin user ID %d: %s', $userId, $e->getMessage()),
                ['exception' => get_class($e)]
            );
            return null;
        }

        return $userName !== '' ? $userName : null;
    }

    /**
     * Get who pushed the item received from the remote host: its admin user, with the API user of the request
     *
     * A remote host of an older version does not send its admin user: the API user only. So does a caller not
     * allowed to use CMS Data Sync, as it could name any admin user.
     *
     * @return string|null
     */
    public function getPushRequester(): ?string
    {
        $apiUser = $this->getAdminUserName();
        if (!$this->isSyncCaller()) {
            return $apiUser;
        }
        // phpcs:ignore Magento2.Functions.DiscouragedFunction
        $remoteAdmin = rawurldecode($this->getHeader(ApiConnection::HEADER_REQUESTED_BY));
        // One line of at most 100 characters: the value comes from the remote host
        $remoteAdmin = mb_substr(trim((string)preg_replace('/[\x00-\x1F\x7F]/u', '', $remoteAdmin)), 0, 100);
        if ($remoteAdmin === '') {
            return $apiUser;
        }

        return $apiUser !== null && $apiUser !== $remoteAdmin
            ? sprintf('%s (API: %s)', $remoteAdmin, $apiUser)
            : $remoteAdmin;
    }

    /**
     * Get the remote host that pushed the item: its name in my settings when it is my remote host, else its host
     *
     * @return string|null null when the remote host does not send it (older version), or when the caller is not
     *     allowed to use CMS Data Sync
     */
    public function getPushSource(): ?string
    {
        if (!$this->isSyncCaller()) {
            return null;
        }
        $host = strtolower(trim($this->getHeader(ApiConnection::HEADER_SOURCE)));
        if ($host === '' || !preg_match('/^[a-z0-9.\-]{1,253}$/', $host)) {
            return null;
        }

        // phpcs:ignore Magento2.Functions.DiscouragedFunction
        $myRemoteHost = strtolower((string)parse_url((string)$this->configHelper->getSiteUrl(), PHP_URL_HOST));
        $myRemoteName = trim((string)$this->configHelper->getSiteName());

        return $host === $myRemoteHost && $myRemoteName !== '' ? $myRemoteName : $host;
    }

    /**
     * Check whether the caller is allowed to use CMS Data Sync, so its sync headers can be trusted
     *
     * Any token allowed to save CMS content can call the push endpoints and send these headers.
     *
     * @return bool
     */
    private function isSyncCaller(): bool
    {
        return $this->authorization->isAllowed(ContentCodec::ACL_RESOURCE);
    }

    /**
     * Get a header of the current request, empty when it is missing
     *
     * @param string $name
     * @return string
     */
    private function getHeader(string $name): string
    {
        if (!$this->request instanceof HttpRequest) {
            return '';
        }
        $value = $this->request->getHeader($name);

        return is_string($value) ? $value : '';
    }
}
