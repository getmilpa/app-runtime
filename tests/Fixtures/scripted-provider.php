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

// A model provider for tests, served by `php -S`: it keeps every request it is sent, byte for byte, and answers the next
// line of its script (the last one from then on). Nothing here is a model, and nothing leaves the machine.
$home = (string) getenv('SCRIPTED_PROVIDER');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(404);

    return;
}
$seen = is_file($home . '/requests.jsonl') ? count((array) file($home . '/requests.jsonl')) : 0;
file_put_contents($home . '/requests.jsonl', file_get_contents('php://input') . "\n", FILE_APPEND);
$script = (array) json_decode((string) file_get_contents($home . '/replies.json'), true);
$message = $script[min($seen, count($script) - 1)];
header('Content-Type: application/json');
echo json_encode([
    'id' => 'scripted-' . $seen,
    'model' => 'scripted',
    'choices' => [['index' => 0, 'finish_reason' => isset($message['tool_calls']) ? 'tool_calls' : 'stop', 'message' => ['role' => 'assistant'] + $message]],
    'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5, 'total_tokens' => 15],
]);
