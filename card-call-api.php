<?php
require __DIR__ . '/_boot.php';
require_auth();

$body = request_body();
$action = (string)($body['action'] ?? 'list');

function call_file(string $cardId): string
{
    return DATA_DIR . '/calls/' . preg_replace('/[^A-Za-z0-9_-]/', '_', $cardId) . '.json';
}

function call_rows(string $cardId): array
{
    $path = call_file($cardId);
    if (!is_file($path)) {
        return [];
    }
    $rows = json_decode((string)@file_get_contents($path), true);
    return is_array($rows) ? $rows : [];
}

function call_today_count(array $rows): int
{
    $today = date('Y-m-d');
    $count = 0;
    foreach ($rows as $row) {
        if (date('Y-m-d', (int)($row['at'] ?? 0)) === $today) {
            $count++;
        }
    }
    return $count;
}

function card_by_id(string $id): ?array
{
    foreach (store_read('cards', ['items' => []])['items'] as $card) {
        if ((string)$card['id'] === $id) {
            return $card;
        }
    }
    return null;
}

switch ($action) {
    case 'list': {
        $summary = [];
        foreach (store_read('cards', ['items' => []])['items'] as $card) {
            $rows = call_rows((string)$card['id']);
            $summary[(string)$card['id']] = [
                'total' => count($rows),
                'daily_total' => call_today_count($rows),
                'last_at' => $rows ? (int)($rows[0]['at'] ?? 0) : 0,
            ];
        }
        ok(['summary' => $summary]);
    }

    case 'get': {
        $id = (string)($body['id'] ?? '');
        $card = card_by_id($id);
        if (!$card) {
            fail('card_not_found', [], 404);
        }
        $rows = call_rows($id);
        $binding = is_array($card['binding'] ?? null) ? $card['binding'] : ['ips' => [], 'devices' => []];
        $boundIps = [];
        foreach (($binding['ips'] ?? []) as $ip => $info) {
            $boundIps[] = [
                'ip' => (string)$ip,
                'location' => (string)($info['location'] ?? ''),
                'device_count' => (int)($info['device_count'] ?? 0),
                'is_primary' => !empty($info['is_primary']),
                'last_seen' => (int)($info['last'] ?? 0),
            ];
        }
        $ipMap = [];
        $lineMap = [];
        foreach ($rows as $row) {
            $ip = (string)($row['ip'] ?? '-');
            if (!isset($ipMap[$ip])) {
                $ipMap[$ip] = ['ip' => $ip, 'location' => (string)($row['location'] ?? ''), 'count' => 0, 'today_count' => 0, 'last_at' => 0];
            }
            $ipMap[$ip]['count']++;
            if (date('Y-m-d', (int)($row['at'] ?? 0)) === date('Y-m-d')) {
                $ipMap[$ip]['today_count']++;
            }
            $ipMap[$ip]['last_at'] = max($ipMap[$ip]['last_at'], (int)($row['at'] ?? 0));
            $lineName = (string)($row['line_name'] ?? ($row['line'] ?? '-'));
            if (!isset($lineMap[$lineName])) {
                $lineMap[$lineName] = ['name' => $lineName, 'count' => 0, 'last_at' => 0];
            }
            $lineMap[$lineName]['count']++;
            $lineMap[$lineName]['last_at'] = max($lineMap[$lineName]['last_at'], (int)($row['at'] ?? 0));
        }
        ok([
            'summary' => [
                'total' => count($rows),
                'daily_total' => call_today_count($rows),
                'last_at' => $rows ? (int)($rows[0]['at'] ?? 0) : 0,
            ],
            'bound_ips' => $boundIps,
            'ips' => array_values($ipMap),
            'lines' => array_values($lineMap),
            'recent' => array_slice($rows, 0, 50),
        ]);
    }

    case 'clear': {
        $id = (string)($body['id'] ?? '');
        @unlink(call_file($id));
        ok();
    }

    case 'clear_batch': {
        $ids = array_map('strval', (array)($body['ids'] ?? []));
        foreach ($ids as $id) {
            @unlink(call_file($id));
        }
        ok(['cleared' => count($ids)]);
    }

    default:
        fail('unknown_action', [], 404);
}
