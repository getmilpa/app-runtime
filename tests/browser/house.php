<?php

/**
 * This file is part of milpa/app-runtime — the agent runtime a Milpa app installs, not copies.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/app-runtime
 */

declare(strict_types=1);

use Milpa\Agent\SessionStore;
use Milpa\AppRuntime\Tests\Support\StrictPolicyHouse;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;

/*
 * The router `strict-policy.test.mjs` serves with `php -S`: every page of this package behind the header it is measured
 * against. HOUSE_ROOT is where the house keeps its files, HOUSE_CSP the policy, HOUSE_ALPINE another Alpine build.
 */
require \dirname(__DIR__, 2) . '/vendor/autoload.php';

$target = (string) $_SERVER['REQUEST_URI'];
$path = (string) parse_url($target, \PHP_URL_PATH);
$alpine = (string) getenv('HOUSE_ALPINE');
if ($path === '/vendor/alpine.min.js' && $alpine !== '') {
    header('Content-Type: application/javascript; charset=utf-8');
    readfile($alpine);

    return;
}

$house = new StrictPolicyHouse((string) getenv('HOUSE_ROOT'), 'http://' . $_SERVER['HTTP_HOST']);
$request = (new ServerRequest((string) $_SERVER['REQUEST_METHOD'], $target, getallheaders(), (string) file_get_contents('php://input')))->withCookieParams($_COOKIE);
$said = json_decode((string) $request->getBody(), true);
if ($path === '/test/enroll') { // what `identity:enroll` does once a person signs it
    $house->enroll((string) $said['credentialId'], $said['scopes']);
    $response = new Response(204);
} elseif ($path === '/agent/answer') { // the projected operation, without the policy it has suites of its own for
    $house->container->get(SessionStore::class)->answer((string) $said['session'], (string) $said['question'], (string) $said['answer']);
    $response = new Response(200, ['Content-Type' => 'application/json'], '{"ok":true}');
} else {
    $response = str_starts_with($path, '/milpa/admin') ? $house->door($request) : $house->answer($request);
}

http_response_code($response->getStatusCode());
foreach ($response->getHeaders() as $name => $values) {
    foreach ($values as $value) {
        header($name . ': ' . $value, false);
    }
}
header('Content-Security-Policy: ' . getenv('HOUSE_CSP'));
echo $response->getBody();
