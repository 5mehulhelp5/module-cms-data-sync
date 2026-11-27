<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2025 Sutunam https://www.sutunam.com/
 */

declare(strict_types=1);

namespace Sutunam\CmsDataSync\Test\Unit\Helper;

/**
 * Stream wrapper that stands for the media files of the remote host, so file_get_contents() needs no network
 *
 * phpcs:disable PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- stream wrapper method names are set by PHP
 */
class RemoteMediaStreamWrapper
{
    public const PROTOCOL = 'cmssynctest';

    /**
     * Remote files content by URL
     *
     * @var array<string, string>
     */
    public static $files = [];

    /**
     * URLs opened, found or not
     *
     * @var string[]
     */
    public static $openedUrls = [];

    /**
     * Content served for a missing file (a Magento host serves its placeholder image), null for "not found"
     *
     * @var string|null
     */
    public static $fallback = null;

    /**
     * Options of the stream context of each opened URL
     *
     * @var array<int, array>
     */
    public static $contextOptions = [];

    /**
     * Stream context, set by PHP
     *
     * @var resource|null
     */
    public $context;

    /**
     * @var string
     */
    private $content = '';

    /**
     * @var int
     */
    private $position = 0;

    /**
     * Register the wrapper with no remote file
     *
     * @return void
     */
    public static function register(): void
    {
        self::$files = [];
        self::$openedUrls = [];
        self::$fallback = null;
        self::$contextOptions = [];
        if (!in_array(self::PROTOCOL, stream_get_wrappers(), true)) {
            stream_wrapper_register(self::PROTOCOL, self::class);
        }
    }

    /**
     * Unregister the wrapper
     *
     * @return void
     */
    public static function unregister(): void
    {
        if (in_array(self::PROTOCOL, stream_get_wrappers(), true)) {
            stream_wrapper_unregister(self::PROTOCOL);
        }
    }

    /**
     * Open a remote file: fails when the URL is not a remote file
     *
     * @param string $path
     * @param string $mode
     * @param int $options
     * @param string|null $openedPath
     * @return bool
     */
    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        self::$openedUrls[] = $path;
        self::$contextOptions[] = is_resource($this->context) ? stream_context_get_options($this->context) : [];
        if (!isset(self::$files[$path]) && self::$fallback === null) {
            return false;
        }
        $this->content = self::$files[$path] ?? self::$fallback;
        $this->position = 0;

        return true;
    }

    /**
     * Read the file content
     *
     * @param int $count
     * @return string
     */
    public function stream_read(int $count): string
    {
        $chunk = (string)substr($this->content, $this->position, $count);
        $this->position += strlen($chunk);

        return $chunk;
    }

    /**
     * Whether the file is read entirely
     *
     * @return bool
     */
    public function stream_eof(): bool
    {
        return $this->position >= strlen($this->content);
    }

    /**
     * File stats
     *
     * @return array<string, int>
     */
    public function stream_stat(): array
    {
        return ['size' => strlen($this->content)];
    }
}
