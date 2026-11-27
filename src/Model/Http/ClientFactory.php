<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2026 Sutunam https://www.sutunam.com/
 */

declare(strict_types=1);

namespace Sutunam\CmsDataSync\Model\Http;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;

/**
 * Creates the HTTP client of the remote host outside the object manager
 *
 * A DI preference or plugin on GuzzleHttp\Client (for example an API logger) must not see the requests of the sync:
 * the admin token request carries the remote admin password and its response is the token.
 */
class ClientFactory
{
    /**
     * Create a Guzzle client
     *
     * @param array $config Guzzle client options
     * @return ClientInterface
     */
    public function create(array $config = []): ClientInterface
    {
        return new Client($config);
    }
}
