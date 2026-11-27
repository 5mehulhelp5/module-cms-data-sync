<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2026 Sutunam https://www.sutunam.com/
 */

declare(strict_types=1);

namespace Sutunam\CmsDataSync\Test\Unit\Controller;

use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\Auth;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\Response\RedirectInterface;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Message\ManagerInterface;
use Magento\User\Model\User;

/**
 * Build a stub admin action context which records the added messages and the redirect target
 */
trait BackendContextTrait
{
    /**
     * Messages added to the message manager, as [type, text]
     *
     * @var array<int, array{0: string, 1: string}>
     */
    private $messages = [];

    /**
     * Redirect target set on the redirect result, as [method, value]
     *
     * @var array<int, array{0: string, 1: string}>
     */
    private $redirectCalls = [];

    /**
     * Result types requested from the result factory
     *
     * @var string[]
     */
    private $resultTypes = [];

    /**
     * Create the stub context of an admin action
     *
     * @param array<string, mixed> $params request parameters
     * @param User|null $user logged-in admin user
     * @param object|null $result result returned by the result factory, a recording redirect if null
     * @param AuthorizationInterface|null $authorization
     * @return Context
     */
    private function createContext(
        array $params = [],
        ?User $user = null,
        ?object $result = null,
        ?AuthorizationInterface $authorization = null
    ): Context {
        $this->messages = [];
        $this->redirectCalls = [];
        $this->resultTypes = [];

        $request = $this->createStub(RequestInterface::class);
        $request->method('getParam')->willReturnCallback(
            static function ($key, $default = null) use ($params) {
                return $params[$key] ?? $default;
            }
        );
        $request->method('getParams')->willReturn($params);

        $result = $result ?? $this->createRecordingRedirect();
        $resultFactory = $this->createStub(ResultFactory::class);
        $resultFactory->method('create')->willReturnCallback(
            function ($type) use ($result) {
                $this->resultTypes[] = (string)$type;
                return $result;
            }
        );

        $messageManager = $this->createStub(ManagerInterface::class);
        foreach (['Error', 'Success', 'Notice', 'Warning'] as $type) {
            $messageManager->method('add' . $type . 'Message')->willReturnCallback(
                function ($message) use ($type, $messageManager) {
                    $this->messages[] = [strtolower($type), (string)$message];
                    return $messageManager;
                }
            );
        }

        $auth = $this->createStub(Auth::class);
        $auth->method('getUser')->willReturn($user);

        $redirect = $this->createStub(RedirectInterface::class);
        $redirect->method('getRefererUrl')->willReturn('https://admin.test/referer');

        $context = $this->createStub(Context::class);
        $context->method('getRequest')->willReturn($request);
        $context->method('getResultFactory')->willReturn($resultFactory);
        $context->method('getMessageManager')->willReturn($messageManager);
        $context->method('getAuth')->willReturn($auth);
        $context->method('getRedirect')->willReturn($redirect);
        $context->method('getAuthorization')->willReturn(
            $authorization ?? $this->createStub(AuthorizationInterface::class)
        );

        return $context;
    }

    /**
     * Create a redirect result recording its target
     *
     * @return Redirect
     */
    private function createRecordingRedirect(): Redirect
    {
        $redirect = $this->createStub(Redirect::class);
        $redirect->method('setUrl')->willReturnCallback(
            function ($url) use ($redirect) {
                $this->redirectCalls[] = ['url', (string)$url];
                return $redirect;
            }
        );
        $redirect->method('setPath')->willReturnCallback(
            function ($path) use ($redirect) {
                $this->redirectCalls[] = ['path', (string)$path];
                return $redirect;
            }
        );

        return $redirect;
    }

    /**
     * Create a logged-in admin user
     *
     * @param string $userName
     * @param string $locale
     * @param int $id
     * @return User
     */
    private function createAdminUser(string $userName = 'admin', string $locale = 'fr_FR', int $id = 5): User
    {
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn($id);
        $user->method('getUserName')->willReturn($userName);
        $user->method('getInterfaceLocale')->willReturn($locale);

        return $user;
    }
}
