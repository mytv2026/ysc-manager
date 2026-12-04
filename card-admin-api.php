<?php
require __DIR__ . '/_boot.php';
require_once __DIR__ . '/_subscription.php';
require_auth();

$body = request_body();
$action = (string)($body['action'] ?? 'list');

function cards_write(array $data): bool
{
    return store_write('cards', $data);
}

function card_row(array $input, array $base = []): array
{
    $card = $base;
    $card['card_value'] = strtoupper(trim_text($input['card_value'] ?? ($base['card_value'] ?? ''), 64));
    if ($card['card_value'] === '') {
        $card['card_value'] = rand_card();
    }
    if (!preg_match('/^[A-Z0-9][A-Z0-9_-]{3,63}$/', $card['card_value'])) {
        fail('invalid_field', ['field' => 'card_value']);
    }
    $card['label'] = trim_text($input['label'] ?? ($base['label'] ?? ''), 80);
    $card['group'] = trim_text($input['group'] ?? ($base['group'] ?? ''), 60);
    $card['enabled'] = array_key_exists('enabled', $input) ? bool_value($input['enabled']) : (bool)($base['enabled'] ?? true);
    $card['include_resources'] = array_key_exists('include_resources', $input) ? bool_value($input['include_resources']) : (bool)($base['include_resources'] ?? false);
    $card['include_emby'] = array_key_exists('include_emby', $input) ? bool_value($input['include_emby']) : (bool)($base['include_emby'] ?? true);
    $card['allow_unbind'] = array_key_exists('allow_unbind', $input) ? bool_value($input['allow_unbind']) : (bool)($base['allow_unbind'] ?? true);
    $card['can_report_invalid'] = array_key_exists('can_report_invalid', $input) ? bool_value($input['can_report_invalid']) : (bool)($base['can_report_invalid'] ?? true);

    foreach (['line_groups', 'common_groups', 'resource_groups', 'main_groups', 'main_lines', 'live_sources', 'common_sites'] as $field) {
        if (array_key_exists($field, $input) && is_array($input[$field])) {
            $card[$field] = array_values(array_unique(array_filter(array_map(fn($value) => trim_text($value, 80), $input[$field]), fn($value) => $value !== '')));
        } elseif (!array_key_exists($field, $card)) {
            $card[$field] = $field === 'common_sites' ? null : [];
        }
    }
    if (empty($card['main_lines'])) {
        $lines = lines_read()['items'];
        $card['main_lines'] = [(string)($lines[0]['id'] ?? 1)];
    }
    if (array_key_exists('line_configs', $input) && is_array($input['line_configs'])) {
        $configs = [];
        foreach ($input['line_configs'] as $lineId => $config) {
            if (!is_array($config)) {
                continue;
            }
            $configs[(string)$lineId] = [
                'main_groups' => array_values(array_filter(array_map(fn($value) => trim_text($value, 60), (array)($config['main_groups'] ?? [])))),
                'live_sources' => array_values(array_filter(array_map(fn($value) => trim_text($value, 80), (array)($config['live_sources'] ?? [])))),
            ];
        }
        $card['line_configs'] = $configs;
    } elseif (!isset($card['line_configs'])) {
        $card['line_configs'] = new stdClass();
    }

    // 线路1 的分组 / 直播源保存在主字段里，同时同步到 line_configs['1']
    if (!is_array($card['line_configs'])) {
        $card['line_configs'] = [];
    }
    $card['line_configs']['1'] = [
        'main_groups' => $card['main_groups'] ?? [],
        'live_sources' => $card['live_sources'] ?? [],
    ];

    $preset = (string)($input['expiry_preset'] ?? '');
    if ($preset === 'permanent') {
        $card['expires_at'] = 0;
    } elseif (array_key_exists('expires_at', $input)) {
        $card['expires_at'] = max(0, (int)$input['expires_at']);
    } elseif (!isset($card['expires_at'])) {
        $card['expires_at'] = strtotime('+1 year');
    }

    $card['max_devices'] = max(1, min(100, (int)($input['max_devices'] ?? ($base['max_devices'] ?? 1))));
    $card['max_ips'] = $card['max_devices'];
    $card['max_calls'] = max(0, (int)($input['max_calls'] ?? ($base['max_calls'] ?? 20)));
    $card['max_device_calls'] = max(0, (int)($input['max_device_calls'] ?? ($base['max_device_calls'] ?? 0)));
    $card['max_activations'] = max(0, (int)($input['max_activations'] ?? ($base['max_activations'] ?? 5)));
    return $card;
}

function card_public(array $card): array
{
    $binding = $card['binding'] ?? [];
    if (is_object($binding)) {
        $binding = (array)$binding;
    }
    $ips = is_array($binding['ips'] ?? null) ? $binding['ips'] : [];
    $devices = is_array($binding['devices'] ?? null) ? $binding['devices'] : [];
    $card['ip_count'] = count($ips);
    $card['device_count'] = count($devices);
    if (!is_array($card['line_configs'] ?? null)) {
        $card['line_configs'] = [];
    }
    return $card;
}

function cards_payload(): array
{
    $items = [];
    foreach (cards_read()['items'] as $card) {
        $items[] = card_public($card);
    }
    return $items;
}

function find_card_index(array $data, string $id): int
{
    foreach ($data['items'] as $index => $card) {
        if ((string)($card['id'] ?? '') === $id) {
            return $index;
        }
    }
    return -1;
}

switch ($action) {
    case 'list':
        ok(['cards' => cards_payload()]);

    case 'create':
    case 'update': {
        $data = cards_read();
        $base = [];
        if ($action === 'update') {
            $id = (string)($body['id'] ?? '');
            $index = find_card_index($data, $id);
            if ($index < 0) {
                fail('card_not_found', [], 404);
            }
            $base = $data['items'][$index];
            $body['card_value'] = $body['card_value'] ?? $base['card_value'];
        }
        $card = card_row($body, $base);
        foreach ($data['items'] as $index => $item) {
            if (($item['id'] ?? '') !== ($base['id'] ?? '') && strcasecmp((string)$item['card_value'], $card['card_value']) === 0) {
                fail('card_exists');
            }
        }
        if ($action === 'create') {
            $card['id'] = 'c_' . rand_id(12);
            $card['created_at'] = time();
            $card['token'] = rand_id(24);
            $card['activations_used'] = 0;
            $card['activation_month'] = date('Ym');
            $card['binding'] = ['ips' => [], 'devices' => []];
            $data['items'][] = $card;
        } else {
            $card['id'] = $base['id'];
            $card['created_at'] = $base['created_at'] ?? time();
            $card['token'] = $base['token'] ?? rand_id(24);
            $card['activations_used'] = (int)($base['activations_used'] ?? 0);
            $card['activation_month'] = $base['activation_month'] ?? date('Ym');
            $card['binding'] = $base['binding'] ?? ['ips' => [], 'devices' => []];
            $data['items'][$index] = $card;
        }
        if (!cards_write($data)) {
            fail('config_write_failed');
        }
        ok(['record' => card_public($card), 'cards' => cards_payload()]);
    }

    case 'delete': {
        $id = (string)($body['id'] ?? '');
        $data = cards_read();
        $data['items'] = array_values(array_filter($data['items'], fn($card) => (string)$card['id'] !== $id));
        cards_write($data);
        @unlink(DATA_DIR . '/calls/' . preg_replace('/[^A-Za-z0-9_-]/', '_', $id) . '.json');
        ok(['cards' => cards_payload()]);
    }

    case 'batch_create': {
        $rows = $body['cards'] ?? [];
        if (!is_array($rows) || !$rows) {
            fail('invalid_card_row');
        }
        if (count($rows) > 500) {
            fail('batch_too_large');
        }
        $data = cards_read();
        $existing = array_map(fn($card) => strtoupper((string)$card['card_value']), $data['items']);
        $created = [];
        foreach ($rows as $index => $row) {
            $value = strtoupper(trim_text($row['card_value'] ?? '', 64));
            if (in_array($value, $existing, true)) {
                fail('card_exists', ['row' => $index + 1, 'card_value' => $value]);
            }
            $input = $body;
            $input['card_value'] = $value;
            $input['label'] = $row['label'] ?? '';
            $card = card_row($input);
            $card['id'] = 'c_' . rand_id(12);
            $card['created_at'] = time();
            $card['token'] = rand_id(24);
            $card['activations_used'] = 0;
            $card['activation_month'] = date('Ym');
            $card['binding'] = ['ips' => [], 'devices' => []];
            $created[] = $card;
            $existing[] = $value;
        }
        foreach ($created as $card) {
            $data['items'][] = $card;
        }
        cards_write($data);
        ok(['created' => count($created), 'cards' => cards_payload()]);
    }

    case 'bulk_update': {
        $ids = array_map('strval', (array)($body['ids'] ?? []));
        if (!$ids) {
            fail('invalid_ids');
        }
        $patch = is_array($body['patch'] ?? null) ? $body['patch'] : [];
        $data = cards_read();
        foreach ($data['items'] as $index => $card) {
            if (!in_array((string)$card['id'], $ids, true)) {
                continue;
            }
            foreach (['enabled', 'allow_unbind', 'include_resources', 'include_emby', 'can_report_invalid'] as $field) {
                if (array_key_exists($field, $patch)) {
                    $data['items'][$index][$field] = bool_value($patch[$field]);
                }
            }
            foreach (['group', 'main_groups', 'line_groups', 'common_groups', 'resource_groups', 'main_lines', 'live_sources', 'common_sites', 'line_configs'] as $field) {
                if (array_key_exists($field, $patch)) {
                    $data['items'][$index][$field] = $patch[$field];
                }
            }
            foreach (['expires_at', 'max_devices', 'max_calls', 'max_device_calls', 'max_activations'] as $field) {
                if (array_key_exists($field, $patch)) {
                    $data['items'][$index][$field] = (int)$patch[$field];
                }
            }
            if (isset($patch['max_devices'])) {
                $data['items'][$index]['max_ips'] = max(1, (int)$patch['max_devices']);
            }
            if (isset($patch['line_configs']) && is_array($patch['line_configs'])) {
                if (isset($patch['line_configs']['1'])) {
                    $data['items'][$index]['main_groups'] = (array)($patch['line_configs']['1']['main_groups'] ?? []);
                    $data['items'][$index]['live_sources'] = (array)($patch['line_configs']['1']['live_sources'] ?? []);
                }
            }
        }
        cards_write($data);
        ok(['cards' => cards_payload()]);
    }

    case 'batch_delete': {
        $ids = array_map('strval', (array)($body['ids'] ?? []));
        $data = cards_read();
        $data['items'] = array_values(array_filter($data['items'], fn($card) => !in_array((string)$card['id'], $ids, true)));
        cards_write($data);
        ok(['cards' => cards_payload()]);
    }

    case 'clear_binding': {
        $id = (string)($body['id'] ?? '');
        $data = cards_read();
        $index = find_card_index($data, $id);
        if ($index < 0) {
            fail('card_not_found', [], 404);
        }
        $data['items'][$index]['binding'] = ['ips' => [], 'devices' => []];
        cards_write($data);
        ok(['record' => card_public($data['items'][$index])]);
    }

    case 'batch_clear_binding': {
        $ids = array_map('strval', (array)($body['ids'] ?? []));
        $data = cards_read();
        foreach ($data['items'] as $index => $card) {
            if (in_array((string)$card['id'], $ids, true)) {
                $data['items'][$index]['binding'] = ['ips' => [], 'devices' => []];
            }
        }
        cards_write($data);
        ok(['cards' => cards_payload()]);
    }

    case 'subscription': {
        $id = (string)($body['id'] ?? '');
        $data = cards_read();
        $index = find_card_index($data, $id);
        if ($index < 0) {
            fail('card_not_found', [], 404);
        }
        $card = $data['items'][$index];
        $preferred = (int)($body['line'] ?? 0);
        $result = build_subscription((string)$card['card_value'], $preferred, true, false);
        ok([
            'subscription_url' => $result['subscription_url'],
            'subscriptions' => $result['subscriptions'],
            'json' => $result['json'],
        ]);
    }

    case 'reset_activations': {
        $id = (string)($body['id'] ?? '');
        $data = cards_read();
        $index = find_card_index($data, $id);
        if ($index < 0) {
            fail('card_not_found', [], 404);
        }
        $data['items'][$index]['activations_used'] = 0;
        cards_write($data);
        ok(['record' => card_public($data['items'][$index])]);
    }

    case 'unbind_password_status':
        ok(['is_set' => (string)store_read('settings', [])['unbind_password'] !== '']);

    case 'set_unbind_password': {
        $password = (string)($body['password'] ?? '');
        $settings = store_read('settings', []);
        if ($password === '') {
            $settings['unbind_password'] = '';
        } else {
            if (strlen($password) < 4 || strlen($password) > 64) {
                fail('invalid_field', ['field' => 'password']);
            }
            $settings['unbind_password'] = password_hash($password, PASSWORD_DEFAULT);
        }
        store_write('settings', $settings);
        ok(['is_set' => $settings['unbind_password'] !== '']);
    }

    default:
        fail('unknown_action', [], 404);
}
