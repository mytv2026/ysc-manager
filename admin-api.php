<?php
require __DIR__ . '/_boot.php';
require_auth();

$body = request_body();
$action = (string)($body['action'] ?? 'list');
$lineId = current_line_id();
$store = line_store($lineId);

function norm_protocol($value): string
{
    $p = strtoupper(trim((string)$value));
    return $p === 'HTTPS' ? 'HTTPS' : 'HTTP';
}

function norm_route($value): string
{
    return strtolower(trim((string)$value)) === 'proxy' ? 'proxy' : 'direct';
}

function norm_date($value): string
{
    $date = trim((string)$value);
    if ($date === '') {
        return date('m-d');
    }
    if (preg_match('/^(0[1-9]|1[0-2])-(0[1-9]|[12][0-9]|3[01])$/', $date)) {
        return $date;
    }
    $ts = strtotime($date);
    return $ts ? date('m-d', $ts) : '';
}

function line_row(array $row): array
{
    return [
        'key' => (string)($row['key'] ?? ''),
        'date' => (string)($row['date'] ?? ''),
        'group' => (string)($row['group'] ?? ''),
        'name' => (string)($row['name'] ?? ''),
        'route_mode' => norm_route($row['route_mode'] ?? 'direct'),
        'protocol' => norm_protocol($row['protocol'] ?? 'HTTP'),
        'address' => trim((string)($row['address'] ?? '')),
        'port' => (string)($row['port'] ?? ''),
        'username' => (string)($row['username'] ?? ''),
        'password' => (string)($row['password'] ?? ''),
        'jar' => (string)($row['jar'] ?? ''),
        'created_at' => (int)($row['created_at'] ?? time()),
    ];
}

function validate_line(array $row, int $index = -1): array
{
    $key = (string)($row['key'] ?? '');
    if (!valid_key($key)) {
        fail('invalid_batch_item', ['index' => $index, 'field' => 'key'], $index >= 0 ? 400 : 422);
    }
    $name = trim_text($row['name'] ?? '', 80);
    if ($name === '') {
        fail('invalid_batch_item', ['index' => $index, 'field' => 'name']);
    }
    $address = trim((string)($row['address'] ?? ''));
    if ($address === '') {
        fail('invalid_batch_item', ['index' => $index, 'field' => 'address']);
    }
    $address = preg_replace('#^https?://#i', '', $address) ?? $address;
    $address = rtrim($address, '/');
    $port = trim((string)($row['port'] ?? ''));
    if ($port !== '' && !preg_match('/^[0-9]{1,5}$/', $port)) {
        fail('invalid_batch_item', ['index' => $index, 'field' => 'port']);
    }
    $username = trim_text($row['username'] ?? '', 200);
    if ($username === '') {
        fail('invalid_batch_item', ['index' => $index, 'field' => 'username']);
    }
    return line_row([
        'key' => $key,
        'date' => norm_date($row['date'] ?? ''),
        'group' => trim_text($row['group'] ?? '', 60),
        'name' => $name,
        'route_mode' => $row['route_mode'] ?? 'direct',
        'protocol' => $row['protocol'] ?? 'HTTP',
        'address' => $address,
        'port' => $port,
        'username' => $username,
        'password' => (string)($row['password'] ?? ''),
        'jar' => (string)($row['jar'] ?? ''),
        'created_at' => (int)($row['created_at'] ?? time()),
    ]);
}

switch ($action) {
    case 'list':
        ok(['lines' => array_values($store['emby'])]);

    case 'get': {
        $key = (string)param('key', '');
        foreach ($store['emby'] as $row) {
            if ($row['key'] === $key) {
                ok(['line' => $row]);
            }
        }
        fail('line_not_found', [], 404);
    }

    case 'save': {
        $row = validate_line((array)($body['line'] ?? []));
        $exists = false;
        foreach ($store['emby'] as $index => $item) {
            if ($item['key'] === $row['key']) {
                $row['created_at'] = $item['created_at'] ?? time();
                $store['emby'][$index] = $row;
                $exists = true;
                break;
            }
        }
        if (!$exists) {
            $store['emby'][] = $row;
        }
        remember_group($store, (string)$row['group']);
        if (!line_save($lineId, $store)) {
            fail('config_write_failed');
        }
        ok(['line' => $row]);
    }

    case 'delete': {
        $key = (string)param('key', '');
        $store['emby'] = array_values(array_filter($store['emby'], fn($row) => $row['key'] !== $key));
        line_save($lineId, $store);
        ok();
    }

    case 'bulk_save': {
        $lines = is_array($body['lines'] ?? null) ? $body['lines'] : [];
        $expected = $body['expected_keys'] ?? null;
        $currentKeys = array_map(fn($row) => $row['key'], $store['emby']);
        if (is_array($expected)) {
            $before = array_map('strval', array_values($expected));
            $now = array_map('strval', array_values($currentKeys));
            sort($before);
            sort($now);
            if ($before !== $now) {
                fail('lines_changed', [], 409);
            }
        }
        $rows = [];
        foreach ($lines as $index => $row) {
            $rows[] = validate_line((array)$row, (int)$index);
        }
        if (!line_save($lineId, array_merge($store, ['emby' => $rows]))) {
            fail('config_write_failed');
        }
        ok(['updated' => count($rows), 'deleted' => 0]);
    }

    case 'batch_import': {
        $payload = $body['lines'] ?? [];
        if (isset($payload['lines'])) {
            $payload = $payload['lines'];
        }
        if (!is_array($payload)) {
            fail('invalid_field', ['field' => 'lines']);
        }
        $defaults = [
            'group' => trim_text($body['group'] ?? '', 60),
            'route_mode' => norm_route($body['route_mode'] ?? 'direct'),
        ];
        $overwrite = bool_value($body['overwrite'] ?? false);
        if (count($payload) > 200) {
            fail('batch_too_large');
        }
        $rows = $store['emby'];
        $indexByKey = [];
        foreach ($rows as $index => $row) {
            $indexByKey[$row['key']] = $index;
        }
        $created = 0;
        $updated = 0;
        $skipped = [];
        foreach ($payload as $index => $item) {
            if (!is_array($item)) {
                continue;
            }
            $item['group'] = $item['group'] ?? $defaults['group'];
            $item['route_mode'] = $item['route_mode'] ?? $defaults['route_mode'];
            if (empty($item['key'])) {
                $item['key'] = 'e' . substr(bin2hex(random_bytes(5)), 0, 8);
            }
            $row = validate_line($item, (int)$index);
            if (isset($indexByKey[$row['key']])) {
                if (!$overwrite) {
                    $skipped[] = $row['key'];
                    continue;
                }
                $rows[$indexByKey[$row['key']]] = $row;
                $updated++;
            } else {
                $indexByKey[$row['key']] = count($rows);
                $rows[] = $row;
                $created++;
            }
        }
        line_save($lineId, array_merge($store, ['emby' => $rows]));
        ok(['created' => $created, 'updated' => $updated, 'skipped' => $skipped]);
    }

    case 'bulk_edit': {
        $keys = array_map('strval', (array)($body['keys'] ?? []));
        $fields = (array)($body['fields'] ?? []);
        $fieldsToApply = [];
        if (!empty($fields['date'])) {
            $date = norm_date($fields['date']);
            if ($date === '') {
                fail('invalid_field', ['field' => 'date']);
            }
            $fieldsToApply['date'] = $date;
        }
        if (isset($fields['group'])) {
            $fieldsToApply['group'] = trim_text($fields['group'], 60);
        }
        if (!empty($fields['name'])) {
            $fieldsToApply['name'] = trim_text($fields['name'], 80);
        }
        if (!empty($fields['route_mode'])) {
            $fieldsToApply['route_mode'] = norm_route($fields['route_mode']);
        }
        $nameCounter = 0;
        foreach ($store['emby'] as $index => $row) {
            if (!in_array($row['key'], $keys, true)) {
                continue;
            }
            $patch = $fieldsToApply;
            if (isset($patch['name']) && count($keys) > 1) {
                $nameCounter++;
                $patch['name'] = $patch['name'] . ' ' . $nameCounter;
            }
            $store['emby'][$index] = array_merge($row, $patch);
        }
        line_save($lineId, $store);
        ok(['lines' => array_values($store['emby'])]);
    }

    case 'reorder': {
        $keys = array_map('strval', (array)($body['keys'] ?? []));
        $map = [];
        foreach ($store['emby'] as $row) {
            $map[$row['key']] = $row;
        }
        $rows = [];
        foreach ($keys as $key) {
            if (isset($map[$key])) {
                $rows[] = $map[$key];
                unset($map[$key]);
            }
        }
        foreach ($map as $row) {
            $rows[] = $row;
        }
        line_save($lineId, array_merge($store, ['emby' => $rows]));
        ok(['lines' => $rows]);
    }

    case 'copy_to_line': {
        $keys = array_map('strval', (array)($body['keys'] ?? []));
        $target = (int)($body['target_line'] ?? 0);
        if ($target <= 0) {
            fail('copy_target_line_not_found');
        }
        if ($target === $lineId) {
            fail('copy_target_same_line');
        }
        $lines = lines_read();
        $exists = false;
        foreach ($lines['items'] as $item) {
            if ((int)$item['id'] === $target) {
                $exists = true;
            }
        }
        if (!$exists) {
            fail('copy_target_line_not_found');
        }
        $targetStore = line_store($target);
        $existing = array_map(fn($row) => $row['key'], $targetStore['emby']);
        $copied = 0;
        foreach ($store['emby'] as $row) {
            if (!in_array($row['key'], $keys, true)) {
                continue;
            }
            if (in_array($row['key'], $existing, true)) {
                continue;
            }
            $targetStore['emby'][] = $row;
            $copied++;
        }
        line_save($target, $targetStore);
        ok(['copied' => $copied]);
    }

    default:
        fail('unknown_action', [], 404);
}
