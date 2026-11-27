<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2025 Sutunam https://www.sutunam.com/
 */

declare(strict_types=1);

namespace Sutunam\CmsDataSync\Test\Unit\Helper;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;
use PHPUnit\Framework\TestCase;
use Sutunam\CmsDataSync\Helper\Config;

class ConfigTest extends TestCase
{
    /**
     * Each getter reads its setting under "cms_data_sync/connection/" in the website scope by default
     *
     * @return void
     */
    public function testGettersReadTheirSettingInWebsiteScope(): void
    {
        $values = [
            'cms_data_sync/connection/enabled' => '1',
            'cms_data_sync/connection/site_name' => 'Staging',
            'cms_data_sync/connection/site_url' => 'https://remote.test/',
            'cms_data_sync/connection/username' => 'api-user',
            'cms_data_sync/connection/password' => 's3cret',
            'cms_data_sync/connection/sync_media' => '1',
            'cms_data_sync/connection/remote_media_subdir' => 'media/',
            'cms_data_sync/connection/is_overwrite' => '0',
        ];
        $scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $scopeConfig->expects($this->exactly(count($values)))->method('getValue')->willReturnCallback(
            function (string $path, string $scope) use ($values) {
                $this->assertSame(ScopeInterface::SCOPE_WEBSITE, $scope, $path);

                return $values[$path] ?? null;
            }
        );
        $config = new Config($scopeConfig);

        $this->assertSame('1', $config->isEnabled());
        $this->assertSame('Staging', $config->getSiteName());
        $this->assertSame('https://remote.test/', $config->getSiteUrl());
        $this->assertSame('api-user', $config->getUsername());
        $this->assertSame('s3cret', $config->getPassword());
        $this->assertSame('1', $config->isSyncMedia());
        $this->assertSame('media/', $config->getRemoteMediaSubdir());
        $this->assertSame('0', $config->isOverwrite());
    }

    /**
     * A getter reads its setting in the given scope
     *
     * @return void
     */
    public function testGetterUsesGivenScope(): void
    {
        $scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $scopeConfig->expects($this->once())->method('getValue')
            ->with('cms_data_sync/connection/site_url', ScopeConfigInterface::SCOPE_TYPE_DEFAULT)
            ->willReturn('https://remote.test/');

        $this->assertSame(
            'https://remote.test/',
            (new Config($scopeConfig))->getSiteUrl(ScopeConfigInterface::SCOPE_TYPE_DEFAULT)
        );
    }

    /**
     * The media types are a comma-separated list, empty when not set
     *
     * @return void
     */
    public function testMediaTypesAreSplit(): void
    {
        $this->assertSame(['jpg', 'png', 'svg'], $this->createConfig('media_type', 'jpg,png,svg')->getMediaType());
        $this->assertSame([], $this->createConfig('media_type', null)->getMediaType());
        $this->assertSame([], $this->createConfig('media_type', '')->getMediaType());
    }

    /**
     * The items per bulk operation come from the default scope, with a default when empty or invalid
     *
     * @return void
     */
    public function testItemsPerMessage(): void
    {
        $cases = [['50', 50], ['1', 1], [null, 30], ['', 30], ['0', 30], ['-5', 30], ['abc', 30]];
        foreach ($cases as [$value, $expected]) {
            $this->assertSame(
                $expected,
                $this->createConfig('items_per_message', $value, ScopeConfigInterface::SCOPE_TYPE_DEFAULT)
                    ->getItemsPerMessage(),
                var_export($value, true)
            );
        }
        $this->assertSame(30, Config::DEFAULT_ITEMS_PER_MESSAGE);
    }

    /**
     * The debug log setting comes from the default scope as a boolean
     *
     * @return void
     */
    public function testDebugLog(): void
    {
        $scope = ScopeConfigInterface::SCOPE_TYPE_DEFAULT;
        $this->assertTrue($this->createConfig('debug_log', '1', $scope)->isDebugLog());
        $this->assertFalse($this->createConfig('debug_log', '0', $scope)->isDebugLog());
        $this->assertFalse($this->createConfig('debug_log', null, $scope)->isDebugLog());
    }

    /**
     * The skip unchanged setting comes from the default scope as a boolean
     *
     * @return void
     */
    public function testIsSkipUnchanged(): void
    {
        $scope = ScopeConfigInterface::SCOPE_TYPE_DEFAULT;
        $this->assertTrue($this->createConfig('skip_unchanged', '1', $scope)->isSkipUnchanged());
        $this->assertFalse($this->createConfig('skip_unchanged', '0', $scope)->isSkipUnchanged());
        $this->assertFalse($this->createConfig('skip_unchanged', null, $scope)->isSkipUnchanged());
    }

    /**
     * Config helper whose scope config has a single setting, read once in the expected scope
     *
     * @param string $setting
     * @param mixed $value
     * @param string $scope
     * @return Config
     */
    private function createConfig(string $setting, $value, string $scope = ScopeInterface::SCOPE_WEBSITE): Config
    {
        $scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $scopeConfig->expects($this->once())->method('getValue')
            ->with(Config::XML_BASE_PATH . $setting, $scope)
            ->willReturn($value);

        return new Config($scopeConfig);
    }
}
