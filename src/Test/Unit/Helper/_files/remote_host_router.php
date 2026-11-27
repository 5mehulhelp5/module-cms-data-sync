<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2025 Sutunam https://www.sutunam.com/
 */

// phpcs:ignoreFile -- router script of the PHP built-in web server that stands for the remote host in ApiConnectionTest

declare(strict_types=1);

/*
 * The first path segment is the scenario, the rest is the Web API path, e.g. "/unauthorized/rest/V1/sync/configs".
 * The admin token is "token-<scenario>", returned for the user "api-user" with the password "s3cret-pass".
 */
$path = (string)parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
[$scenario, $apiPath] = explode('/', ltrim($path, '/'), 2) + [1 => ''];
$body = json_decode((string)file_get_contents('php://input'), true);
$headers = array_change_key_case(getallheaders());

/**
 * Send a JSON response
 *
 * @param int $code
 * @param mixed $data
 * @return void
 */
$json = static function (int $code, $data): void {
    http_response_code($code);
    header('Content-Type: application/json');
    echo json_encode($data);
};

if ($apiPath === 'rest/V1/integration/admin/token') {
    if ($scenario === 'bad-credentials'
        || ($body['username'] ?? null) !== 'api-user'
        || ($body['password'] ?? null) !== 's3cret-pass'
    ) {
        $json(401, ['message' => 'The account sign-in was incorrect or your account is disabled temporarily.']);
        return true;
    }
    $json(200, 'token-' . $scenario);
    return true;
}

switch ($scenario) {
    case 'unauthorized':
        $json(401, [
            'message' => "The consumer isn't authorized to access %resources.",
            'parameters' => ['resources' => 'Magento_Cms::block'],
        ]);
        break;
    case 'not-found':
        $json(404, ['message' => 'Item %1 of store %2 not found', 'parameters' => ['footer', 'en']]);
        break;
    case 'gateway':
        http_response_code(502);
        header('Content-Type: text/html');
        echo "<html>\n<head><title>502 Bad Gateway</title></head>\n<body>\n<h1>502 Bad Gateway</h1>\n"
            . "<hr><center>nginx</center>\n</body>\n</html>";
        break;
    default:
        $json(200, [
            'method' => $_SERVER['REQUEST_METHOD'],
            'path' => $apiPath,
            'query' => $_GET,
            'authorized' => ($headers['authorization'] ?? '') === 'Bearer token-' . $scenario,
            'content_type' => $headers['content-type'] ?? '',
            'source' => $headers['x-sutunam-cms-sync-source'] ?? '',
            'requested_by' => $headers['x-sutunam-cms-sync-requested-by'] ?? '',
            'body' => $body,
        ]);
}

return true;
