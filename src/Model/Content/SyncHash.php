<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2026 Sutunam https://www.sutunam.com/
 */

declare(strict_types=1);

namespace Sutunam\CmsDataSync\Model\Content;

use Magento\Cms\Block\Widget\Block as CmsBlockWidget;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Sutunam\CmsDataSync\Helper\ApiHelper;
use Sutunam\CmsDataSync\Model\History\SnapshotReader;

/**
 * Content hash of a CMS item, the same on two hosts when the item has the same content on both
 *
 * The hash is computed from the synced fields only, normalized so that host specific values do not count:
 * the base URL of the host is replaced by a placeholder, store views are compared by code, the Page Builder
 * blocks of a content and the block of a CMS Static Block widget by identifier and store view codes (an
 * identifier is unique per store view only), the widget theme by code.
 * Entity IDs and creation/update dates are left out. The page design fields are hashed as synced: the
 * custom_theme_from/custom_theme_to dates, and custom_theme as the raw theme ID that the push sends, so that
 * the hash matches once the page is synced. A change of this normalization must change VERSION, so that
 * hashes of two versions never match.
 */
class SyncHash
{
    /**
     * Version of the normalization, part of the hashed data
     */
    public const VERSION = '1';

    /**
     * Placeholder of the base URL of the host
     */
    private const BASE_URL_PLACEHOLDER = '{{sync_base_url}}';

    /**
     * Widget type of a CMS Static Block
     */
    private const BLOCK_WIDGET_TYPE = CmsBlockWidget::class;

    /**
     * Synced fields of a page (the fields of a push)
     */
    private const PAGE_FIELDS = [
        'identifier',
        'title',
        'page_layout',
        'meta_title',
        'meta_keywords',
        'meta_description',
        'content_heading',
        'content',
        'sort_order',
        'layout_update_xml',
        'custom_theme',
        'custom_root_template',
        'custom_layout_update_xml',
        'custom_theme_from',
        'custom_theme_to',
        'is_active',
    ];

    /**
     * Synced fields of a block
     */
    private const BLOCK_FIELDS = [
        'identifier',
        'title',
        'content',
        'is_active',
    ];

    /**
     * Synced fields of a widget instance, besides its parameters, theme, store views and page groups
     */
    private const WIDGET_FIELDS = [
        'identifier',
        'title',
        'instance_type',
        'sort_order',
    ];

    /**
     * Fields compared as numbers, so that NULL, '' and '0' saved by two hosts are the same value
     */
    private const NUMERIC_FIELDS = ['sort_order', 'is_active'];

    /**
     * Columns of a widget page group
     */
    private const PAGE_GROUP_COLUMNS = [
        'page_group',
        'layout_handle',
        'block_reference',
        'page_for',
        'entities',
        'page_template',
    ];

    /**
     * @var StoreManagerInterface
     */
    private $storeManager;

    /**
     * @var ResourceConnection
     */
    private $resourceConnection;

    /**
     * @var BlockIdentifierResolver
     */
    private $blockIdentifierResolver;

    /**
     * Theme code by theme ID
     *
     * @var array<int, string>
     */
    private $themeCodes = [];

    /**
     * Constructor
     *
     * @param StoreManagerInterface $storeManager
     * @param ResourceConnection $resourceConnection
     * @param BlockIdentifierResolver $blockIdentifierResolver
     */
    public function __construct(
        StoreManagerInterface $storeManager,
        ResourceConnection $resourceConnection,
        BlockIdentifierResolver $blockIdentifierResolver
    ) {
        $this->storeManager = $storeManager;
        $this->resourceConnection = $resourceConnection;
        $this->blockIdentifierResolver = $blockIdentifierResolver;
    }

    /**
     * Compute the hash of a CMS item snapshot
     *
     * @param string $type Page, Block or Widget
     * @param array<string,mixed> $snapshot as read by SnapshotReader::read()
     * @return string 64 hexadecimal characters
     * @throws NoSuchEntityException when a store view of the item does not exist
     * @throws \InvalidArgumentException when the type is not Page, Block or Widget
     * @throws \JsonException when the data cannot be encoded (invalid UTF-8)
     */
    public function calculate(string $type, array $snapshot): string
    {
        $this->assertType($type);
        $data = $this->normalize($type, $snapshot);

        return hash('sha256', $type . '|' . self::VERSION . '|' . json_encode(
            $data,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        ));
    }

    /**
     * Get the IDs of the blocks that calculate() resolves to identifiers, to preload them
     *
     * @param string $type
     * @param array<string,mixed> $snapshot as read by SnapshotReader::read()
     * @return int[] block IDs
     * @throws \InvalidArgumentException when the type is not Page, Block or Widget
     */
    public function getBlockIds(string $type, array $snapshot): array
    {
        $this->assertType($type);
        $fields = $snapshot[SnapshotReader::FIELDS] ?? [];
        if ($type !== ApiHelper::CMS_TYPE_WIDGET) {
            return $this->extractPageBuilderBlockIds((string)($fields['content'] ?? ''));
        }
        if (($fields['instance_type'] ?? null) !== self::BLOCK_WIDGET_TYPE) {
            return [];
        }
        $parameters = json_decode((string)($fields['widget_parameters'] ?? ''), true);
        $blockId = is_array($parameters) ? ($parameters['block_id'] ?? null) : null;

        return $this->isNumericId($blockId) ? [(int)$blockId] : [];
    }

    /**
     * Forget the memoized theme codes and block identifiers
     *
     * A caller clears the memos per batch: a long-lived process (the queue consumer) must not keep stale values.
     *
     * @return void
     */
    public function clear(): void
    {
        $this->themeCodes = [];
        $this->blockIdentifierResolver->clear();
    }

    /**
     * Check the type of a CMS item
     *
     * @param string $type
     * @return void
     * @throws \InvalidArgumentException
     */
    private function assertType(string $type): void
    {
        if (!in_array($type, [ApiHelper::CMS_TYPE_PAGE, ApiHelper::CMS_TYPE_BLOCK, ApiHelper::CMS_TYPE_WIDGET], true)) {
            throw new \InvalidArgumentException(sprintf('Unknown CMS type "%s".', $type));
        }
    }

    /**
     * Get the normalized synced data of a CMS item snapshot
     *
     * @param string $type
     * @param array<string,mixed> $snapshot
     * @return array<string,mixed>
     * @throws NoSuchEntityException
     */
    private function normalize(string $type, array $snapshot): array
    {
        $row = $snapshot[SnapshotReader::FIELDS] ?? [];
        $data = [];
        if ($type === ApiHelper::CMS_TYPE_WIDGET) {
            foreach (self::WIDGET_FIELDS as $field) {
                $data[$field] = $this->normalizeValue($field, $row[$field] ?? null);
            }
            $data['theme_code'] = $this->getThemeCode((int)($row['theme_id'] ?? 0));
            $data['widget_parameters'] = $this->normalizeWidgetParameters(
                (string)($row['instance_type'] ?? ''),
                $row['widget_parameters'] ?? null
            );
            $data['page_groups'] = $this->normalizePageGroups($snapshot[SnapshotReader::PAGE_GROUPS] ?? []);
            $storeIds = array_filter(
                array_map('trim', explode(',', (string)($row['store_ids'] ?? ''))),
                static function (string $value): bool {
                    return $value !== '';
                }
            );
        } else {
            $fields = $type === ApiHelper::CMS_TYPE_PAGE ? self::PAGE_FIELDS : self::BLOCK_FIELDS;
            foreach ($fields as $field) {
                $data[$field] = $this->normalizeValue($field, $row[$field] ?? null);
            }
            $data['content'] = $this->normalizeContent((string)$data['content']);
            $storeIds = $snapshot[SnapshotReader::STORE_IDS] ?? [];
        }
        $data['store_codes'] = $this->getStoreCodes($storeIds);

        return $data;
    }

    /**
     * Normalize a scalar field value
     *
     * @param string $field
     * @param mixed $value
     * @return int|string
     */
    private function normalizeValue(string $field, $value)
    {
        if (in_array($field, self::NUMERIC_FIELDS, true)) {
            return (int)$value;
        }

        return $value === null ? '' : (string)$value;
    }

    /**
     * Replace the base URL of this host and the IDs of the Page Builder blocks by identifier and store views
     *
     * @param string $content
     * @return string
     * @throws NoSuchEntityException
     */
    private function normalizeContent(string $content): string
    {
        if ($content === '') {
            return '';
        }
        $content = $this->replaceBaseUrl($content);
        $replacements = [];
        foreach ($this->extractPageBuilderBlockIds($content) as $blockId) {
            $descriptor = $this->blockIdentifierResolver->getDescriptor($blockId);
            if ($descriptor !== null) {
                $replacements['block_id="' . $blockId . '"'] = 'block_id="' . $this->toToken($descriptor) . '"';
            }
        }

        // One pass: a value written by a replacement is not replaced again by another one
        return $replacements ? strtr($content, $replacements) : $content;
    }

    /**
     * Get the numeric block IDs of the Page Builder blocks of a content
     *
     * Same selection as Helper\Data::replaceContentBlockId(): the div[data-content-type="block"] nodes only.
     *
     * @param string $content
     * @return int[]
     */
    private function extractPageBuilderBlockIds(string $content): array
    {
        if ($content === '' || strpos($content, 'block_id=') === false) {
            return [];
        }
        $dom = new \DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);
        $dom->loadHTML($content, LIBXML_NOWARNING | LIBXML_NOERROR);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $nodes = (new \DOMXPath($dom))->query('//div[@data-content-type="block"]');

        $blockIds = [];
        foreach ($nodes ?: [] as $node) {
            // First block_id of the node, as the sync does: a non numeric one is an identifier, kept as it is
            if (!preg_match('/block_id="([^"]+)"/', (string)$dom->saveXML($node), $matches)
                || !ctype_digit($matches[1])
            ) {
                continue;
            }
            $blockIds[(int)$matches[1]] = (int)$matches[1];
        }

        return array_values($blockIds);
    }

    /**
     * Normalize the widget parameters: block ID of a CMS Static Block replaced, keys sorted, base URL replaced
     *
     * @param string $instanceType
     * @param mixed $parameters JSON saved in the database
     * @return string
     * @throws NoSuchEntityException
     */
    private function normalizeWidgetParameters(string $instanceType, $parameters): string
    {
        $parameters = (string)$parameters;
        $decoded = json_decode($parameters, true);
        if (is_array($decoded)) {
            if ($instanceType === self::BLOCK_WIDGET_TYPE && $this->isNumericId($decoded['block_id'] ?? null)) {
                $descriptor = $this->blockIdentifierResolver->getDescriptor((int)$decoded['block_id']);
                if ($descriptor !== null) {
                    $decoded['block_id'] = $this->toToken($descriptor);
                }
            }
            $this->sortKeys($decoded);
            $parameters = (string)json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        return $this->replaceBaseUrl($parameters);
    }

    /**
     * Check whether a value is a numeric block ID
     *
     * @param mixed $value
     * @return bool
     */
    private function isNumericId($value): bool
    {
        return (is_int($value) || is_string($value)) && ctype_digit((string)$value);
    }

    /**
     * Get the placeholder of a block: its identifier and store view codes
     *
     * @param string $descriptor as given by BlockIdentifierResolver::getDescriptor()
     * @return string
     */
    private function toToken(string $descriptor): string
    {
        return '{{block:' . $descriptor . '}}';
    }

    /**
     * Sort the keys of an array and of its sub arrays
     *
     * @param array<mixed> $data
     * @return void
     */
    private function sortKeys(array &$data): void
    {
        ksort($data);
        foreach ($data as &$value) {
            if (is_array($value)) {
                $this->sortKeys($value);
            }
        }
        unset($value);
    }

    /**
     * Normalize the page groups of a widget instance, in a stable order
     *
     * @param array<int,array<string,mixed>> $pageGroups
     * @return string[]
     */
    private function normalizePageGroups(array $pageGroups): array
    {
        $result = [];
        foreach ($pageGroups as $pageGroup) {
            $values = [];
            foreach (self::PAGE_GROUP_COLUMNS as $column) {
                $values[] = (string)($pageGroup[$column] ?? '');
            }
            $result[] = implode('|', $values);
        }
        sort($result);

        return $result;
    }

    /**
     * Replace the base URL of this host (also JSON escaped) by a placeholder
     *
     * Same URL as the sync replaces: the secure web base URL of the default store view, the current store of an
     * admin request and of the queue consumer run.
     *
     * @param string $value
     * @return string
     * @throws NoSuchEntityException
     */
    private function replaceBaseUrl(string $value): string
    {
        $store = $this->storeManager->getDefaultStoreView()
            ?? $this->storeManager->getStore(Store::DEFAULT_STORE_ID);
        $baseUrl = $store instanceof Store ? (string)$store->getBaseUrl(UrlInterface::URL_TYPE_WEB, true) : '';
        if ($baseUrl === '' || $value === '') {
            return $value;
        }

        return str_replace(
            [str_replace('/', '\/', $baseUrl), $baseUrl],
            [self::BASE_URL_PLACEHOLDER, self::BASE_URL_PLACEHOLDER],
            $value
        );
    }

    /**
     * Get the sorted store codes of store view IDs
     *
     * @param array<int,int|string> $storeIds
     * @return string[]
     * @throws NoSuchEntityException
     */
    private function getStoreCodes(array $storeIds): array
    {
        $codes = [];
        foreach ($storeIds as $storeId) {
            $codes[] = (string)$this->storeManager->getStore((int)$storeId)->getCode();
        }
        $codes = array_values(array_unique($codes));
        sort($codes);

        return $codes;
    }

    /**
     * Get the code of a theme
     *
     * @param int $themeId
     * @return string
     */
    private function getThemeCode(int $themeId): string
    {
        if (isset($this->themeCodes[$themeId])) {
            return $this->themeCodes[$themeId];
        }
        $connection = $this->resourceConnection->getConnection();
        $this->themeCodes[$themeId] = (string)$connection->fetchOne(
            $connection->select()
                ->from($this->resourceConnection->getTableName('theme'), ['code'])
                ->where('theme_id = ?', $themeId)
        );

        return $this->themeCodes[$themeId];
    }
}
