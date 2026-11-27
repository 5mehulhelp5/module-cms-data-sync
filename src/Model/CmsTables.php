<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2026 Sutunam https://www.sutunam.com/
 */

declare(strict_types=1);

namespace Sutunam\CmsDataSync\Model;

use Sutunam\CmsDataSync\Helper\ApiHelper;

/**
 * Database tables of each CMS type (Magento Open Source tables, ID link field)
 */
class CmsTables
{
    /**
     * Main table, ID field, store table (null when the store views are a column of the main table)
     *
     * @var array<string, array{0: string, 1: string, 2: string|null}>
     */
    public const MAP = [
        ApiHelper::CMS_TYPE_PAGE => ['cms_page', 'page_id', 'cms_page_store'],
        ApiHelper::CMS_TYPE_BLOCK => ['cms_block', 'block_id', 'cms_block_store'],
        ApiHelper::CMS_TYPE_WIDGET => ['widget_instance', 'instance_id', null],
    ];
}
