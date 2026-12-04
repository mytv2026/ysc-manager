<?php
require __DIR__ . '/_boot.php';
require_once __DIR__ . '/_subscription.php';

$cardValue = trim((string)($_GET['card'] ?? ''));
$lineParam = (int)($_GET['line'] ?? 0);
$token = (string)($_GET['t'] ?? '');

function deny(string $error, int $status = 403): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => $error], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($cardValue === '') {
    deny('card_not_found', 404);
}
$card = card_find($cardValue);
if (!$card) {
    deny('card_not_found', 404);
}

// IP 黑名单
$ip = client_ip();
$blacklist = store_read('ip_blacklist', ['items' => []])['items'];
foreach ($blacklist as $item) {
    $scope = (string)($item['scope'] ?? 'single');
    $target = (string)($item['ip'] ?? '');
    if ($scope === 'single') {
        if ($ip === $target) {
            deny('ip_blocked');
        }
        continue;
    }
    $parts = explode('.', $ip);
    $last = (int)($item['prefix'] ?? 0);
    $prefix = implode('.', array_slice($parts, 0, $last));
    if ($prefix !== '' && strpos($target, $prefix . '.') === 0) {
        deny('ip_blocked');
    }
}

if (empty($card['enabled'])) {
    deny('card_rejected');
}
if (!empty($card['expires_at']) && (int)$card['expires_at'] > 0 && (int)$card['expires_at'] <= time()) {
    deny('card_rejected');
}
$expectedToken = (string)($card['token'] ?? '');
if ($expectedToken !== '' && !hash_equals($expectedToken, $token)) {
    deny('token_invalid');
}

// 设备与 IP 绑定
$binding = is_array($card['binding'] ?? null) ? $card['binding'] : ['ips' => [], 'devices' => []];
$ips = is_array($binding['ips'] ?? null) ? $binding['ips'] : [];
$devices = is_array($binding['devices'] ?? null) ? $binding['devices'] : [];
$maxDevices = max(1, (int)($card['max_devices'] ?? 1));
$device = device_hash();
$isNewDevice = !isset($devices[$device]);
$isNewIp = !isset($ips[$ip]);
if ($isNewDevice && count($devices) >= $maxDevices) {
    deny('device_limit_reached');
}
if ($isNewIp && count($ips) >= $maxDevices) {
    deny('ip_limit_reached');
}
$now = time();
$ips[$ip] = [
    'first' => (int)($ips[$ip]['first'] ?? $now),
    'last' => $now,
    'device_count' => (int)($ips[$ip]['device_count'] ?? 0) + ($isNewDevice ? 1 : 0),
    'location' => (string)($ips[$ip]['location'] ?? ''),
    'is_primary' => empty($ips),
];
$devices[$device] = [
    'ip' => $ip,
    'ua' => substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 200),
    'first' => (int)($devices[$device]['first'] ?? $now),
    'last' => $now,
];

// 每日调用限制
$maxCalls = max(0, (int)($card['max_calls'] ?? 0));
$maxDeviceCalls = max(0, (int)($card['max_device_calls'] ?? 0));
$rows = [];
$path = DATA_DIR . '/calls/' . preg_replace('/[^A-Za-z0-9_-]/', '_', (string)$card['id']) . '.json';
if (is_file($path)) {
    $rows = json_decode((string)@file_get_contents($path), true) ?: [];
}
$today = date('Y-m-d');
$todayTotal = 0;
$todayDevice = 0;
foreach ($rows as $row) {
    if (date('Y-m-d', (int)($row['at'] ?? 0)) !== $today) {
        continue;
    }
    $todayTotal++;
    if ((string)($row['device'] ?? '') === $device) {
        $todayDevice++;
    }
}
if ($maxCalls > 0 && $todayTotal >= $maxCalls) {
    deny('call_limit_reached');
}
if ($maxDeviceCalls > 0 && $todayDevice >= $maxDeviceCalls) {
    deny('device_call_limit_reached');
}

$lineId = card_pick_line($card, $lineParam);
if ($lineId === null) {
    deny('card_line_not_assigned');
}
$store = line_store($lineId);
$sites = build_card_sites($card, $lineId, $store);
$payload = ['sites' => $sites];
$lives = build_card_lives($card, $store);
if ($lives) {
    $payload['lives'] = $lives;
}
foreach (appearance_for_line($store) as $key => $value) {
    $payload[$key] = $value;
}

// 记录绑定与调用
$cards = cards_read();
foreach ($cards['items'] as $index => $item) {
    if ((string)$item['id'] === (string)$card['id']) {
        $cards['items'][$index]['binding'] = ['ips' => $ips, 'devices' => $devices];
        break;
    }
}
store_write('cards', $cards);

tail_log((string)$card['id'], [
    'at' => $now,
    'type' => 'sub',
    'line' => (string)$lineId,
    'line_name' => line_name_by_id($lineId),
    'ip' => $ip,
    'location' => '',
    'device' => $device,
    'device_name' => substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 40),
    'client' => 'TVBox',
    'client_version' => '',
]);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
