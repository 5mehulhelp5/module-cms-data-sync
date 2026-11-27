<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2025 Sutunam https://www.sutunam.com/
 */

declare(strict_types=1);

namespace Sutunam\CmsDataSync\Test\Unit\Model;

use Magento\Framework\AuthorizationInterface;
use Magento\Framework\DataObject;
use Magento\Framework\Exception\CouldNotSaveException;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Sutunam\CmsDataSync\Model\ContentCodec;

class ContentCodecTest extends TestCase
{
    private const SCRIPT_CONTENT = '<script async src="https://widgets.example.com/a.js"></script><p>Text</p>';

    /**
     * @var ContentCodec
     */
    private $codec;

    /**
     * Create the codec
     *
     * @return void
     */
    protected function setUp(): void
    {
        $this->codec = new ContentCodec(
            $this->createConfiguredStub(AuthorizationInterface::class, ['isAllowed' => true]),
            new NullLogger()
        );
    }

    /**
     * Data without a script tag is sent as is, whatever the remote host supports
     *
     * @return void
     */
    public function testDataWithoutScriptIsKept(): void
    {
        $data = ['page' => ['content' => '<p>Text</p>', 'store_id' => [0], 'active' => true]];

        $this->assertSame($data, $this->codec->encodeForRemote($data, []));
    }

    /**
     * A script tag cannot be pushed to a remote host that does not decode it
     *
     * @return void
     */
    public function testScriptIsRefusedWhenRemoteDoesNotDecode(): void
    {
        $data = ['page' => ['content' => self::SCRIPT_CONTENT]];

        $this->assertNull($this->codec->encodeForRemote($data, ['enabled' => '1']));
    }

    /**
     * Only the values with a script tag are encoded, and they no longer contain one
     *
     * @return void
     */
    public function testOnlyScriptValuesAreEncoded(): void
    {
        $data = ['page' => ['content' => self::SCRIPT_CONTENT, 'title' => 'Title', 'store_id' => [2, 3]]];

        $encoded = $this->codec->encodeForRemote(
            $data,
            [ContentCodec::CONFIG_KEY => ContentCodec::ENCODING]
        );

        $this->assertIsArray($encoded);
        $this->assertStringStartsWith(ContentCodec::MARKER, $encoded['page']['content']);
        $this->assertFalse($this->codec->hasRejectedValue($encoded));
        $this->assertSame('Title', $encoded['page']['title']);
        $this->assertSame([2, 3], $encoded['page']['store_id']);
    }

    /**
     * A script outside the content fields is refused, even by a remote host that decodes the content
     *
     * @return void
     */
    public function testScriptOutsideContentIsRefused(): void
    {
        $data = ['page' => ['content' => '<p>Text</p>', 'title' => self::SCRIPT_CONTENT]];

        $this->assertNull(
            $this->codec->encodeForRemote($data, [ContentCodec::CONFIG_KEY => ContentCodec::ENCODING])
        );
    }

    /**
     * A script outside the content fields is told apart from a script in a content field
     *
     * @return void
     */
    public function testScriptOutsideEncodedFieldsIsDetected(): void
    {
        $this->assertTrue($this->codec->hasRejectedValueOutsideEncodedFields(
            ['page' => ['content' => '<p>Text</p>', 'title' => self::SCRIPT_CONTENT]]
        ));
        $this->assertFalse($this->codec->hasRejectedValueOutsideEncodedFields(
            ['page' => ['content' => self::SCRIPT_CONTENT, 'title' => 'Title']]
        ));
        $this->assertFalse($this->codec->hasRejectedValueOutsideEncodedFields(['page' => ['title' => 'Title']]));
    }

    /**
     * The widget parameters are a content field
     *
     * @return void
     */
    public function testWidgetParametersAreEncoded(): void
    {
        $data = ['widgetInstance' => ['widget_parameters' => '{"html":"' . self::SCRIPT_CONTENT . '"}']];

        $encoded = $this->codec->encodeForRemote(
            $data,
            [ContentCodec::CONFIG_KEY => ContentCodec::ENCODING]
        );

        $this->assertIsArray($encoded);
        $this->assertStringStartsWith(ContentCodec::MARKER, $encoded['widgetInstance']['widget_parameters']);
    }

    /**
     * Only the content fields of a received entity are decoded
     *
     * @return void
     */
    public function testDecodeEntityIgnoresOtherFields(): void
    {
        $encodedTitle = ContentCodec::MARKER . base64_encode(self::SCRIPT_CONTENT);
        $entity = new DataObject(['title' => $encodedTitle]);

        $this->codec->decodeEntity($entity);

        $this->assertSame($encodedTitle, $entity->getData('title'));
    }

    /**
     * The received entity gets the original values back
     *
     * @return void
     */
    public function testDecodeEntityRestoresValues(): void
    {
        $encoded = $this->codec->encode(['content' => self::SCRIPT_CONTENT, 'title' => 'Title']);
        $this->assertStringStartsWith(ContentCodec::MARKER, $encoded['content']);
        $entity = new DataObject($encoded);

        $this->codec->decodeEntity($entity);

        $this->assertSame(self::SCRIPT_CONTENT, $entity->getData('content'));
        $this->assertSame('Title', $entity->getData('title'));
    }

    /**
     * A caller not allowed to use CMS Data Sync cannot send encoded content: the Web API script filter stays on
     *
     * @return void
     */
    public function testDecodeEntityRefusesCallerWithoutSyncAcl(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning');
        $codec = new ContentCodec(
            $this->createConfiguredStub(AuthorizationInterface::class, ['isAllowed' => false]),
            $logger
        );
        $entity = new DataObject($codec->encode(['content' => self::SCRIPT_CONTENT]));

        try {
            $codec->decodeEntity($entity);
            $this->fail('Encoded content was decoded for a caller without the CMS Data Sync ACL');
        } catch (CouldNotSaveException $e) {
            $this->assertStringStartsWith(ContentCodec::MARKER, $entity->getData('content'));
        }

        // Content without the marker needs no permission
        $plain = new DataObject(['content' => '<p>Text</p>']);
        $codec->decodeEntity($plain);
        $this->assertSame('<p>Text</p>', $plain->getData('content'));
    }

    /**
     * A value that only looks like an encoded one is kept when it is not valid base64
     *
     * @return void
     */
    public function testInvalidEncodedValueIsKept(): void
    {
        $value = ContentCodec::MARKER . '%%%';

        $this->assertSame($value, $this->codec->decode($value));
    }
}
