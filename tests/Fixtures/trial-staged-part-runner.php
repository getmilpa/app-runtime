<?php

/** Apache-2.0 · (c) Rodrigo Vicente - TeamX Agency */
declare(strict_types=1);

$path = 'src/Plugins/Owned/Services/TodoItemRenderer.php';
$staging = $path . '.milpa-part';
$bytes = "<?php // staged only\n";
file_put_contents(__DIR__ . '/' . $staging, $bytes);
echo json_encode(['ok' => true, 'file' => $path, 'staging' => $staging,
    'sha256' => hash('sha256', $bytes), 'partial' => 'started'], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "\n";
