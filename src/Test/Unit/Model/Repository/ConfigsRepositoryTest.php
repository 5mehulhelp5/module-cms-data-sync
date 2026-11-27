<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2026 Sutunam https://www.sutunam.com/
 */

declare(strict_types=1);

namespace Sutunam\CmsDataSync\Test\Unit\Model\Repository;

use Magento\Framework\AuthorizationInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Sutunam\CmsDataSync\Helper\Config;
use Sutunam\CmsDataSync\Model\ConfigsRepository;
use Sutunam\CmsDataSync\Model\ContentCodec;

/**
 * Sync configs behind /V1/sync/configs, read by the other host before a push
 */
class ConfigsRepositoryTest extends TestCase
{
    /**
     * The configs are JSON with 0 for disabled flags and the supported content encoding
     *
     * @return void
     */
    public function testGetSyncCmsConfigs(): void
    {
        $cases = [
            'all enabled' => [['1', '1', '1'], ['1', '1', '1']],
            'all disabled' => [[false, null, '0'], [0, 0, 0]],
            'mixed' => [[true, false, '1'], [true, 0, '1']],
        ];
        foreach ($cases as $name => [[$enabled, $overwrite, $syncMedia], [$expEnabled, $expOverwrite, $expMedia]]) {
            $config = $this->createStub(Config::class);
            $config->method('isEnabled')->willReturn($enabled);
            $config->method('isOverwrite')->willReturn($overwrite);
            $config->method('isSyncMedia')->willReturn($syncMedia);

            $json = (new ConfigsRepository($config))->getSyncCmsConfigs();

            $this->assertSame([
                Config::XML_CMS_DATA_SYNC_ENABLED => $expEnabled,
                Config::XML_CMS_DATA_SYNC_IS_OVERWRITE => $expOverwrite,
                Config::XML_CMS_DATA_SYNC_SYNC_MEDIA => $expMedia,
                ContentCodec::CONFIG_KEY => ContentCodec::ENCODING,
            ], json_decode($json, true), $name);
            $this->assertTrue(
                (new ContentCodec(
                    $this->createConfiguredStub(AuthorizationInterface::class, ['isAllowed' => true]),
                    new NullLogger()
                ))->isSupportedBy(json_decode($json, true)),
                $name . ': the pushing host sees that encoded content is decoded here'
            );
        }
    }
}
