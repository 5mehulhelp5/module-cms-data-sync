<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2026 Sutunam https://www.sutunam.com/
 */

declare(strict_types=1);

namespace Sutunam\CmsDataSync\Test\Unit\Model\Http;

use GuzzleHttp\Client;
use PHPUnit\Framework\TestCase;
use Sutunam\CmsDataSync\Model\Http\ClientFactory;

class ClientFactoryTest extends TestCase
{
    /**
     * The factory creates a plain Guzzle client with the given options, not a subclass set by a DI preference
     *
     * @return void
     */
    public function testCreatesPlainClientWithOptions(): void
    {
        $client = (new ClientFactory())->create(['connect_timeout' => 10, 'http_errors' => false]);

        $this->assertSame(Client::class, get_class($client));
        $this->assertInstanceOf(Client::class, $client);
        $this->assertSame(10, $client->getConfig('connect_timeout'));
        $this->assertFalse($client->getConfig('http_errors'));
    }
}
