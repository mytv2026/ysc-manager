<?php
require __DIR__ . '/_boot.php';
require_auth();

$body = request_body();
$action = (string)($body['action'] ?? 'list');

switch ($action) {
    case 'list': {
        $data = store_read('ip_blacklist', ['items' => []]);
        ok(['items' => array_values($data['items'])]);
    }

    case 'add': {
        $ip = trim((string)($body['ip'] ?? ''));
        $scope = (string)($body['scope'] ?? 'single');
        $prefix = (int)($body['prefix'] ?? 0);
        if (!filter_var($ip, FILTER_VALIDATE_IP)) {
            fail('invalid_ip');
        }
        if (!in_array($scope, ['single', 'subnet-8', 'subnet-16', 'subnet-24'], true)) {
            fail('invalid_scope');
        }
        if ($scope !== 'single' && strpos($ip, ':') !== false) {
            fail('invalid_ip');
        }
        $data = store_read('ip_blacklist', ['items' => []]);
        foreach ($data['items'] as $item) {
            if ($item['ip'] === $ip && $item['scope'] === $scope) {
                ok(['items' => array_values($data['items'])]);
            }
        }
        $parts = explode('.', $ip);
        if ($scope === 'subnet-8') {
            $prefix = 1;
        } elseif ($scope === 'subnet-16') {
            $prefix = 2;
        } elseif ($scope === 'subnet-24') {
            $prefix = 3;
        }
        $masked = $ip;
        if ($scope !== 'single') {
            $masked = implode('.', array_slice($parts, 0, $prefix)) . str_repeat('.*', 4 - $prefix);
            $masked = rtrim($masked, '.');
        }
        $data['items'][] = [
            'ip' => $ip,
            'scope' => $scope,
            'prefix' => $prefix,
            'pattern' => $masked,
            'source' => '后台添加',
            'created_at' => time(),
        ];
        store_write('ip_blacklist', $data);
        ok(['items' => array_values($data['items'])]);
    }

    case 'delete': {
        $ip = trim((string)($body['ip'] ?? ''));
        $scope = (string)($body['scope'] ?? 'single');
        $data = store_read('ip_blacklist', ['items' => []]);
        $data['items'] = array_values(array_filter($data['items'], fn($item) => !($item['ip'] === $ip && $item['scope'] === $scope)));
        store_write('ip_blacklist', $data);
        ok(['items' => array_values($data['items'])]);
    }

    default:
        fail('unknown_action', [], 404);
}
