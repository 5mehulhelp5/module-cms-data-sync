<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2025 Sutunam https://www.sutunam.com/
 */

declare(strict_types=1);

namespace Sutunam\CmsDataSync\Test\Unit\Model\Processors\Cms;

use Magento\Framework\AuthorizationInterface;
use Psr\Log\NullLogger;
use Sutunam\CmsDataSync\Helper\ApiConnection;
use Sutunam\CmsDataSync\Helper\ApiHelper;
use Sutunam\CmsDataSync\Helper\Config as ConfigHelper;
use Sutunam\CmsDataSync\Model\ContentCodec;
use Sutunam\CmsDataSync\Model\SyncResultLogger;

/**
 * Tests of push() and pushAll() shared by the Block and Page processors
 *
 * Used by the test cases that extend BlockPageTestCase.
 */
trait BlockPagePushTestsTrait
{
    /**
     * An item that cannot be loaded is not pushed
     *
     * @return void
     */
    public function testPushFailsWhenItemCannotBeLoaded(): void
    {
        $result = $this->processor->push('999');

        $this->assertFalse($result['success']);
        $this->assertSame($this->msg('load_failed'), $this->text($result, 'error_message'));
        $this->assertSame([], $this->requests);
    }

    /**
     * Without the configs of the remote host, nothing is pushed
     *
     * @return void
     */
    public function testPushFailsWithoutRemoteConfigs(): void
    {
        $this->remoteConfigs = [];
        $this->addLocalItem(10, [1]);

        $result = $this->processor->push('10');

        $this->assertFalse($result['success']);
        $this->assertSame(
            $this->msg('config_failed', self::SITE_NAME, 'no answer, see var/log/cms-sync.log'),
            $this->text($result, 'error_message')
        );
        $this->assertSame([], $this->lookupCalls);
        $this->assertSame([], $this->requests);
    }

    /**
     * The error of a push without the configs of the remote host gives the reason (permission, connection...)
     *
     * @return void
     */
    public function testPushWithoutRemoteConfigsGivesTheReason(): void
    {
        $this->remoteConfigs = [];
        $this->remoteConfigsError = 'Error: 401 The consumer isn\'t authorized to access Magento_Config::config.';
        $this->addLocalItem(10, [1]);

        $result = $this->processor->push('10');

        $this->assertFalse($result['success']);
        $this->assertSame(
            $this->msg('config_failed', self::SITE_NAME, $this->remoteConfigsError),
            $this->text($result, 'error_message')
        );
        $this->assertSame([], $this->requests);
    }

    /**
     * An item of store views that the remote host does not have is not pushed
     *
     * @return void
     */
    public function testPushFailsWithoutRemoteStoreView(): void
    {
        $this->addLocalItem(10, [3]);

        $result = $this->processor->push('10');

        $this->assertFalse($result['success']);
        $this->assertSame($this->msg('no_remote_store', 10), $this->text($result, 'error_message'));
        $this->assertSame([], $this->requests);
    }

    /**
     * A script tag is pushed encoded in the content only, and only to a remote host that decodes it
     *
     * @return void
     */
    public function testPushOfScriptTag(): void
    {
        $script = '<script>alert(1)</script>';
        $cases = [
            'content, remote host without encoding' => [['content' => $script], false, 'script_old_remote'],
            'title, remote host with encoding' => [['title' => 'Title ' . $script], true, 'script_outside'],
            'title, remote host without encoding' => [['title' => 'Title ' . $script], false, 'script_outside'],
            'content, remote host with encoding' => [['content' => $script], true, null],
        ];
        foreach ($cases as $case => [$data, $remoteEncoding, $refusal]) {
            $pushed = $refusal === null;
            $this->resetWorld();
            if (!$remoteEncoding) {
                unset($this->remoteConfigs[ContentCodec::CONFIG_KEY]);
            }
            $this->buildProcessor();
            $this->addLocalItem(10, [1], $data);

            $result = $this->processor->push('10');

            if (!$pushed) {
                $this->assertFalse($result['success'], $case);
                $this->assertSame(
                    $this->msg((string)$refusal, self::SITE_NAME),
                    $this->text($result, 'error_message'),
                    $case
                );
                $this->assertSame([], $this->lookupCalls, $case);
                $this->assertSame([], $this->requests, $case);
                continue;
            }
            $this->assertTrue($result['success'], $case);
            $this->assertCount(1, $this->requests, $case);
            $content = $this->requests[0]['data'][$this->getDataKey()]['content'];
            $this->assertSame(
                $script,
                (new ContentCodec(
                    $this->createConfiguredStub(AuthorizationInterface::class, ['isAllowed' => true]),
                    new NullLogger()
                ))->decode($content),
                $case . ': the content is sent encoded'
            );
            $this->assertStringStartsWith(ContentCodec::MARKER, $content, $case);
        }
    }

    /**
     * A push does not create a remote item when the remote items cannot be asked
     *
     * @return void
     */
    public function testPushFailsWhenRemoteItemsCannotBeAsked(): void
    {
        $this->addLocalItem(10, [1]);
        $this->remoteLookup['footer'] = ['failed' => true];

        $result = $this->processor->push('10');

        $this->assertFalse($result['success']);
        $this->assertSame(
            $this->msg('lookup_failed', 'footer', self::SITE_NAME),
            $this->text($result, 'error_message')
        );
        $this->assertSame([], $this->requests);
    }

    /**
     * Without a remote item, the item is created on the remote host for its mapped store views
     *
     * @return void
     */
    public function testPushCreatesRemoteItem(): void
    {
        $this->addLocalItem(10, [1, 2], [
            'title' => 'My title',
            'content' => 'My content ' . self::LOCAL_URL . 'img.png',
        ]);

        $result = $this->processor->push('10');

        $this->assertTrue($result['success']);
        $this->assertSame('created', $result['type']);
        $this->assertSame($this->msg('create_success', 901), $this->text($result, 'success_message'));
        $this->assertSame([['identifier' => 'footer', 'store_ids' => [11, 12]]], $this->lookupCalls);
        $this->assertCount(1, $this->requests);
        $request = $this->requests[0];
        $this->assertSame(ApiConnection::METHOD_POST, $request['method']);
        $this->assertSame($this->getEndpoint(), $request['endpoint']);
        $this->assertSame([11, 12], $this->requestStores($request));
        $item = $request['data'][$this->getDataKey()];
        $this->assertArrayNotHasKey('id', $item);
        $this->assertSame('footer', $item['identifier']);
        $this->assertSame('My title', $item['title']);
        $this->assertSame('My content ' . self::REMOTE_URL . 'img.png', $item['content'], 'Local URL replaced');
        $this->assertTrue($item['active']);
        $this->assertSame(['wysiwyg/img.png'], $item['media']);
    }

    /**
     * One remote item of the store views is updated and gets the store views of the item
     *
     * @return void
     */
    public function testPushUpdatesSingleRemoteItem(): void
    {
        $this->addLocalItem(10, [1, 2]);
        $this->remoteLookup['footer'] = ['items' => [$this->remoteItem(55, ['default'])]];

        $result = $this->processor->push('10');

        $this->assertTrue($result['success']);
        $this->assertSame('updated', $result['type']);
        $this->assertSame($this->msg('update_success', 55), $this->text($result, 'success_message'));
        $this->assertCount(1, $this->requests, 'No remote item is created for the store view added');
        $request = $this->requests[0];
        $this->assertSame(ApiConnection::METHOD_PUT, $request['method']);
        $this->assertSame($this->getEndpoint() . '55', $request['endpoint']);
        $this->assertSame(55, $request['data'][$this->getDataKey()]['id']);
        $this->assertSame([11, 12], $this->requestStores($request));
    }

    /**
     * The update of a single remote item keeps its store views that the local host does not have
     *
     * @return void
     */
    public function testPushUpdateKeepsRemoteStoreViewUnknownToLocalHost(): void
    {
        $this->addLocalItem(10, [1]);
        $this->remoteLookup['footer'] = ['items' => [$this->remoteItem(55, ['default', 'en'])]];

        $result = $this->processor->push('10');

        $this->assertTrue($result['success']);
        $this->assertCount(1, $this->requests);
        $stores = $this->requestStores($this->requests[0]);
        $this->assertSame([11, 13], $stores);
    }

    /**
     * Several remote items of the store views are each updated with their own store views
     *
     * @return void
     */
    public function testPushUpdatesSeveralRemoteItems(): void
    {
        $this->addLocalItem(10, [1, 2]);
        $this->remoteLookup['footer'] = [
            'items' => [$this->remoteItem(55, ['default']), $this->remoteItem(56, ['fr'])],
        ];

        $result = $this->processor->push('10');

        $this->assertTrue($result['success']);
        $this->assertSame('updated', $result['type']);
        $this->assertSame(
            $this->msg('update_success', 55) . "\n" . $this->msg('update_success', 56),
            $this->text($result, 'success_message')
        );
        $this->assertCount(2, $this->requests);
        $this->assertSame(
            [ApiConnection::METHOD_PUT, ApiConnection::METHOD_PUT],
            array_column($this->requests, 'method')
        );
        $this->assertSame([11], $this->requestStores($this->requests[0]));
        $this->assertSame([12], $this->requestStores($this->requests[1]));
        $this->assertSame($this->getEndpoint() . '56', $this->requests[1]['endpoint']);
    }

    /**
     * Without overwrite on the remote host, the remote items are not updated, with one notice
     *
     * @return void
     */
    public function testPushNoticeWhenRemoteOverwriteDisabled(): void
    {
        $this->remoteConfigs[ConfigHelper::XML_CMS_DATA_SYNC_IS_OVERWRITE] = 0;
        $this->buildProcessor();
        $this->addLocalItem(10, [1, 2]);
        $this->remoteLookup['footer'] = [
            'items' => [$this->remoteItem(55, ['default']), $this->remoteItem(56, ['fr'])],
        ];

        $result = $this->processor->push('10');

        $this->assertFalse($result['success']);
        $this->assertSame([], $this->requests);
        $notice = $this->text($result, 'notice_message');
        $this->assertSame('Overwrite disabled on the remote host ' . self::SITE_NAME, $notice, 'Shown once');
        $this->assertSame('', $this->text($result, 'error_message'));
    }

    /**
     * Another local item of the identifier in the store views of the remote item stops the push
     *
     * @return void
     */
    public function testPushFailsWhenAnotherItemUsesStoreViewsOfRemoteItem(): void
    {
        $this->addLocalItem(10, [1]);
        $this->addLocalItem(11, [2]);
        $this->remoteLookup['footer'] = ['items' => [$this->remoteItem(55, ['default', 'fr'])]];

        $result = $this->processor->push('10');

        $this->assertFalse($result['success']);
        $this->assertStringStartsWith($this->msg('update_failed', 10, ''), $this->text($result, 'error_message'));
        $this->assertSame([], $this->requests);
    }

    /**
     * A remote item of "All Store Views" gets the content only, and keeps its store views
     *
     * @return void
     */
    public function testPushToAllStoreViewsRemoteItemKeepsRemoteStoreViews(): void
    {
        $this->addLocalItem(10, [1]);
        $this->remoteLookup['footer'] = [
            'items' => [$this->remoteItem(77, ['admin'])],
            'all_store_views' => true,
        ];

        $result = $this->processor->push('10');

        $this->assertTrue($result['success']);
        $this->assertSame('updated', $result['type']);
        $this->assertCount(1, $this->requests, 'No remote item is created for the store views');
        $this->assertSame($this->getEndpoint() . '77', $this->requests[0]['endpoint']);
        $this->assertSame([0], $this->requestStores($this->requests[0]));
    }

    /**
     * A remote item of "All Store Views" is matched by its identifier: it gets my content and keeps its store views,
     * also when another local item has the identifier
     *
     * @return void
     */
    public function testPushToAllStoreViewsRemoteItemUpdatesItWithAnotherItem(): void
    {
        $this->addLocalItem(10, [1]);
        $this->addLocalItem(11, [2]);
        $this->remoteLookup['footer'] = [
            'items' => [$this->remoteItem(77, ['admin'])],
            'all_store_views' => true,
        ];

        $result = $this->processor->push('10');

        $this->assertTrue($result['success']);
        $this->assertSame('updated', $result['type']);
        $this->assertSame('', $this->text($result, 'error_message'));
        $this->assertCount(1, $this->requests, 'No remote item is created for the store views');
        $this->assertSame($this->getEndpoint() . '77', $this->requests[0]['endpoint']);
        $this->assertSame([0], $this->requestStores($this->requests[0]));
    }

    /**
     * An item of "All Store Views" updates the remote items of store views and creates one for the store views left
     *
     * @return void
     */
    public function testPushCreatesRemoteItemForStoreViewsLeft(): void
    {
        $this->addLocalItem(10, [0]);
        $this->remoteLookup['footer'] = [
            'items' => [$this->remoteItem(55, ['default']), $this->remoteItem(56, ['en'])],
            'store_ids' => [11, 12, 13],
        ];

        $result = $this->processor->push('10');

        $this->assertTrue($result['success']);
        $this->assertSame('updated', $result['type'], 'Reported as updated, as remote items were updated');
        $this->assertSame(
            [ApiConnection::METHOD_PUT, ApiConnection::METHOD_PUT, ApiConnection::METHOD_POST],
            array_column($this->requests, 'method')
        );
        $this->assertSame([11], $this->requestStores($this->requests[0]));
        $this->assertSame([13], $this->requestStores($this->requests[1]));
        $this->assertSame([12], $this->requestStores($this->requests[2]));
        $this->assertArrayNotHasKey('id', $this->requests[2]['data'][$this->getDataKey()]);
        $success = $this->text($result, 'success_message');
        $this->assertStringContainsString($this->msg('update_success', 55), $success);
        $this->assertStringContainsString($this->msg('update_success', 56), $success);
        $this->assertStringContainsString($this->msg('create_success', 903), $success);
    }

    /**
     * The reasons given by the remote host are reported for each failed request
     *
     * @return void
     */
    public function testPushReportsApiFailures(): void
    {
        $cases = [
            'update failed' => [
                [$this->remoteItem(55, ['default']), $this->remoteItem(56, ['fr'])],
                $this->msg('update_failed', 55, 'boom') . "\n" . $this->msg('update_failed', 56, 'boom'),
                '',
            ],
            'creation failed' => [[], $this->msg('create_failed', 10, 'boom'), ''],
        ];
        foreach ($cases as $case => [$remoteItems, $expectedError, $expectedType]) {
            $this->resetWorld();
            $this->buildProcessor();
            $this->addLocalItem(10, [1, 2]);
            $this->remoteLookup['footer'] = ['items' => $remoteItems];
            $this->apiResponder = function () {
                return ['success' => false, 'message' => 'boom'];
            };

            $result = $this->processor->push('10');

            $this->assertFalse($result['success'], $case);
            $this->assertSame($expectedError, $this->text($result, 'error_message'), $case);
            if ($remoteItems === []) {
                $this->assertSame($expectedType, $result['type'], $case);
            }
        }
    }

    /**
     * A failed creation after an update reports both, and the item as updated
     *
     * @return void
     */
    public function testPushReportsFailedCreationAfterUpdate(): void
    {
        $this->addLocalItem(10, [0]);
        $this->remoteLookup['footer'] = [
            'items' => [$this->remoteItem(55, ['default']), $this->remoteItem(56, ['en'])],
            'store_ids' => [11, 12, 13],
        ];
        $this->apiResponder = function ($method) {
            return $method === ApiConnection::METHOD_POST ? ['success' => false, 'message' => 'nope'] : null;
        };

        $result = $this->processor->push('10');

        $this->assertTrue($result['success']);
        $this->assertSame('updated', $result['type']);
        $this->assertSame($this->msg('create_failed', 10, 'nope'), $this->text($result, 'error_message'));
    }

    /**
     * "Push All" without local items reports it
     *
     * @return void
     */
    public function testPushAllWithoutItems(): void
    {
        $result = $this->processor->pushAll();

        $this->assertCounters($result, 0, 0, 0, 0);
        $this->assertNotSame('', $this->text($result, 'error_message'));
        $this->assertSame([], $this->requests);
    }

    /**
     * "Push All" counts the created, updated, failed and skipped items, and records each one
     *
     * @return void
     */
    public function testPushAllCountsResults(): void
    {
        $this->addLocalItem(10, [1], ['identifier' => 'new-one']);
        $this->addLocalItem(11, [1], ['identifier' => 'existing']);
        $this->addLocalItem(12, [1], ['identifier' => 'unreachable']);
        $this->remoteLookup['existing'] = [
            'items' => [$this->remoteItem(55, ['default'], ['identifier' => 'existing'])],
        ];
        $this->remoteLookup['unreachable'] = ['failed' => true];

        $result = $this->processor->pushAll();

        $this->assertCounters($result, 1, 1, 1, 0);
        $success = $this->text($result, 'success_message');
        $this->assertStringContainsString($this->msg('push_line', 10, 'Create successfully'), $success);
        $this->assertStringContainsString($this->msg('push_line', 11, 'Update successfully'), $success);
        $this->assertStringContainsString(
            $this->msg('push_line', 12, $this->msg('lookup_failed', 'unreachable', self::SITE_NAME)),
            $this->text($result, 'error_message')
        );
        $statuses = array_column($this->recordedOf('result'), 'status', 'id');
        $this->assertSame(
            [
                10 => SyncResultLogger::STATUS_SYNCED,
                11 => SyncResultLogger::STATUS_SYNCED,
                12 => SyncResultLogger::STATUS_FAILED,
            ],
            $statuses
        );
        $this->assertSame(
            [ApiHelper::REQUEST_SYNC_TYPE_PUSH],
            array_values(array_unique(array_column($this->recordedOf('result'), 'action')))
        );
    }

    /**
     * "Push All" counts the items not updated because of the remote overwrite setting as skipped
     *
     * @return void
     */
    public function testPushAllCountsSkippedItems(): void
    {
        $this->remoteConfigs[ConfigHelper::XML_CMS_DATA_SYNC_IS_OVERWRITE] = 0;
        $this->buildProcessor();
        $this->addLocalItem(10, [1], ['identifier' => 'new-one']);
        $this->addLocalItem(11, [1], ['identifier' => 'existing']);
        $this->remoteLookup['existing'] = [
            'items' => [$this->remoteItem(55, ['default'], ['identifier' => 'existing'])],
        ];

        $result = $this->processor->pushAll();

        $this->assertCounters($result, 0, 1, 0, 1);
        $this->assertStringContainsString(
            $this->msg('push_line', 11, 'Overwrite disabled on the remote host ' . self::SITE_NAME),
            $this->text($result, 'notice_message')
        );
        $statuses = array_column($this->recordedOf('result'), 'status', 'id');
        $this->assertSame([10 => SyncResultLogger::STATUS_SYNCED, 11 => SyncResultLogger::STATUS_SKIPPED], $statuses);
    }
}
