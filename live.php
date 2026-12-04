<?php
require __DIR__ . '/_boot.php';
require_once __DIR__ . '/_live.php';

$id = (string)($_GET['id'] ?? '');
$password = (string)($_GET['p'] ?? ($_GET['password'] ?? ''));

if ($id === '') {
    http_response_code(404);
    exit('not found');
}

$linesData = lines_read();
$found = null;
foreach ($linesData['items'] as $line) {
    $store = line_store((int)$line['id']);
    foreach (($store['live']['sources'] ?? []) as $source) {
        if ((string)($source['id'] ?? '') === $id) {
            $found = ['source' => $source, 'store' => $store, 'line' => $line];
            break 2;
        }
    }
}
if (!$found) {
    http_response_code(404);
    exit('not found');
}
$source = $found['source'];
if (empty($source['enabled'])) {
    http_response_code(403);
    exit('disabled');
}
if (!empty($source['access_password']) && !hash_equals((string)$source['access_password'], $password)) {
    http_response_code(403);
    exit('password required');
}

if (!empty($source['manual_output'])) {
    $output = (string)$source['manual_output'];
} else {
    try {
        $channels = live_channels($source, false);
    } catch (Throwable $error) {
        http_response_code(502);
        exit('upstream failed');
    }
    $output = live_build_m3u($source, $channels);
}

header('Content-Type: audio/x-mpegurl; charset=utf-8');
header('Cache-Control: no-store');
echo $output;
