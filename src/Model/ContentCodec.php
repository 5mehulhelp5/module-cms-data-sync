<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2025 Sutunam https://www.sutunam.com/
 */

declare(strict_types=1);

namespace Sutunam\CmsDataSync\Model;

use Magento\Framework\AuthorizationInterface;
use Magento\Framework\DataObject;
use Magento\Framework\Exception\CouldNotSaveException;
use Magento\Framework\Model\AbstractModel;
use Psr\Log\LoggerInterface;

/**
 * Transport encoding of the CMS content that the Magento Web API rejects
 *
 * The Web API refuses every string input that contains a <script> tag
 * ("%field_name" does not contains valid value), so CMS content with a script cannot be pushed as is.
 * The content fields only (page and block content, widget parameters) are sent base64 encoded behind a marker,
 * and decoded by the remote repositories before saving. A script in any other field is still refused.
 * Only the remote hosts that announce the encoding in their sync configs receive encoded values.
 *
 * Decoding bypasses the <script> filter of the Web API, so a received entity is decoded only for a caller allowed
 * to use CMS Data Sync (ACL resource below), not for any token that can save CMS content, and every decoded value
 * is logged in var/log/cms-sync.log.
 */
class ContentCodec
{
    /**
     * ACL resource required to send encoded content
     */
    public const ACL_RESOURCE = 'Sutunam_CmsDataSync::cms_data_sync';

    /**
     * Key of the remote sync configs that announces the supported encoding
     */
    public const CONFIG_KEY = 'content_encoding';

    /**
     * Encoding announced by the remote host
     */
    public const ENCODING = 'base64';

    /**
     * Prefix of an encoded value
     */
    public const MARKER = '__sutunam_cms_sync_base64__:';

    /**
     * Fields that can be encoded: the content of pages and blocks, the parameters of widgets
     */
    public const ENCODED_FIELDS = ['content', 'widget_parameters'];

    /**
     * Same pattern as \Magento\Framework\Webapi\ServiceInputProcessor::validateParamsValue()
     */
    private const REJECTED_PATTERN = '/<script\b[^>]*>(.*?)<\/script>/is';

    /**
     * @var AuthorizationInterface
     */
    private $authorization;

    /**
     * @var LoggerInterface
     */
    private $logger;

    /**
     * Constructor
     *
     * @param AuthorizationInterface $authorization
     * @param LoggerInterface $logger
     */
    public function __construct(AuthorizationInterface $authorization, LoggerInterface $logger)
    {
        $this->authorization = $authorization;
        $this->logger = $logger;
    }

    /**
     * Whether the remote host decodes the encoded values
     *
     * @param array $remoteCmsSyncConfigs
     * @return bool
     */
    public function isSupportedBy(array $remoteCmsSyncConfigs): bool
    {
        return ($remoteCmsSyncConfigs[self::CONFIG_KEY] ?? '') === self::ENCODING;
    }

    /**
     * Prepare the request data of a push for the remote host
     *
     * @param array $data
     * @param array $remoteCmsSyncConfigs
     * @return array<string, mixed>|null null when the data still has a value that the remote host cannot receive
     */
    public function encodeForRemote(array $data, array $remoteCmsSyncConfigs): ?array
    {
        if (!$this->hasRejectedValue($data)) {
            return $data;
        }
        if (!$this->isSupportedBy($remoteCmsSyncConfigs)) {
            return null;
        }

        $data = $this->encode($data);

        // A script outside the content fields
        return $this->hasRejectedValue($data) ? null : $data;
    }

    /**
     * Whether the request data has a value that the Web API rejects also once encoded
     *
     * Only the content fields are encoded: a script tag in another field (title, meta data...) cannot be pushed to
     * any remote host.
     *
     * @param array $data
     * @return bool
     */
    public function hasRejectedValueOutsideEncodedFields(array $data): bool
    {
        return $this->hasRejectedValue($this->encode($data));
    }

    /**
     * Whether the request data has a value that the Web API rejects
     *
     * @param mixed $data
     * @return bool
     */
    public function hasRejectedValue($data): bool
    {
        if (is_string($data)) {
            return (bool)preg_match(self::REJECTED_PATTERN, $data);
        }
        if (!is_array($data)) {
            return false;
        }
        foreach ($data as $value) {
            if ($this->hasRejectedValue($value)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Encode the content fields that the Web API rejects, at any depth of the request data
     *
     * The other values are kept as is.
     *
     * @param mixed $data
     * @return mixed
     */
    public function encode($data)
    {
        if (!is_array($data)) {
            return $data;
        }
        foreach ($data as $key => $value) {
            if (is_string($value)) {
                $data[$key] = $this->isEncodedField($key) && preg_match(self::REJECTED_PATTERN, $value)
                    // phpcs:ignore Magento2.Functions.DiscouragedFunction
                    ? self::MARKER . base64_encode($value)
                    : $value;
                continue;
            }
            $data[$key] = $this->encode($value);
        }

        return $data;
    }

    /**
     * Decode the encoded content fields of a received entity
     *
     * @param DataObject $entity
     * @return void
     * @throws CouldNotSaveException when the caller is not allowed to send encoded content
     */
    public function decodeEntity(DataObject $entity): void
    {
        $entityId = $entity instanceof AbstractModel ? $entity->getId() : null;
        foreach (self::ENCODED_FIELDS as $field) {
            $value = $entity->getData($field);
            $decoded = $this->decode($value);
            if ($decoded === $value) {
                continue;
            }
            if (!$this->authorization->isAllowed(self::ACL_RESOURCE)) {
                $this->logger->warning('Encoded CMS content refused: the caller is not allowed to use CMS Data Sync', [
                    'field' => $field,
                    'entity' => get_class($entity),
                    'id' => $entityId,
                ]);
                // Not an authorization error (401): the pushing host would renew its token and send it again
                throw new CouldNotSaveException(
                    __('Encoded content can only be sent by a user allowed to use CMS Data Sync.')
                );
            }
            $this->logger->info('Encoded CMS content decoded', [
                'field' => $field,
                'entity' => get_class($entity),
                'id' => $entityId,
            ]);
            $entity->setData($field, $decoded);
        }
    }

    /**
     * Decode an encoded value, any other value is kept as is
     *
     * @param mixed $value
     * @return mixed
     */
    public function decode($value)
    {
        if (!is_string($value) || strpos($value, self::MARKER) !== 0) {
            return $value;
        }
        // phpcs:ignore Magento2.Functions.DiscouragedFunction
        $decoded = base64_decode(substr($value, strlen(self::MARKER)), true);

        return $decoded === false ? $value : $decoded;
    }

    /**
     * Whether a request data key is a content field that can be encoded
     *
     * @param int|string $key
     * @return bool
     */
    private function isEncodedField($key): bool
    {
        return in_array((string)$key, self::ENCODED_FIELDS, true);
    }
}
