<?php
require __DIR__ . '/_boot.php';
require_auth();

$body = request_body();
$action = (string)($body['action'] ?? 'list');
$kind = 'common';
$lineId = current_line_id();
$store = line_store($lineId);

function site_norm($raw, string $kind): array
{
    if (!is_array($raw)) {
        fail('invalid_field', ['field' => 'site']);
    }
    if (isset($raw['sites']) && is_array($raw['sites'])) {
        $raw = $raw['sites'][0] ?? [];
    }
    $site = [];
    foreach ($raw as $key => $value) {
        if (is_string($key)) {
            $site[$key] = $value;
        }
    }
    $key = trim((string)($site['key'] ?? ''));
    if ($key === '' || !valid_key($key)) {
        fail('invalid_field', ['field' => 'key']);
    }
    $name = trim_text($site['name'] ?? '', 120);
    if ($name === '') {
        fail('invalid_field', ['field' => 'name']);
    }
    $api = trim((string)($site['api'] ?? ''));
    if ($api === '') {
        fail('invalid_field', ['field' => 'api']);
    }
    $site['key'] = $key;
    $site['name'] = $name;
    $site['api'] = $api;
    $site['type'] = (int)($site['type'] ?? 1);
    if ($kind === 'resource') {
        $site['type'] = 1;
    }
    if (isset($site['ext']) && !is_array($site['ext'])) {
        unset($site['ext']);
    }
    return $site;
}

function site_key_used(array $store, string $key, string $ignoreId = ''): bool
{
    foreach ($store[$GLOBALS['kindKey']]['sites'] as $record) {
        if ($record['id'] !== $ignoreId && ($record['site']['key'] ?? '') === $key) {
            return true;
        }
    }
    return false;
}

$kindKey = 'common';

switch ($action) {
    case 'list': {
        $sites = [];
        foreach ($store['common']['sites'] as $record) {
            $sites[] = $record;
        }
        ok([
            'sites' => $sites,
            'parse_servers' => array_values($store['common']['parse']),
            'spider' => (string)($store['jars']['active']['global'] ?? ''),
        ]);
    }

    case 'get': {
        $id = (string)param('id', '');
        foreach ($store['common']['sites'] as $record) {
            if ($record['id'] === $id) {
                ok(['record' => $record]);
            }
        }
        fail('common_site_not_found', [], 404);
    }

    case 'create': {
        $site = site_norm($body['site'] ?? [], 'common');
        if (site_key_used($store, $site['key'])) {
            fail('site_key_exists');
        }
        $record = [
            'id' => 's_' . rand_id(10),
            'site' => $site,
            'enabled' => bool_value($body['enabled'] ?? true),
            'parse_enabled' => bool_value($body['parse_enabled'] ?? false),
            'group' => trim_text($body['group'] ?? '', 60),
            'updated_at' => time(),
        ];
        remember_group($store, (string)$record['group']);
        $store['common']['sites'][] = $record;
        if (!line_save($lineId, $store)) {
            fail('common_site_store_unavailable');
        }
        ok(['record' => $record, 'sites' => $store['common']['sites']]);
    }

    case 'update': {
        $id = (string)($body['id'] ?? '');
        $site = site_norm($body['site'] ?? [], 'common');
        foreach ($store['common']['sites'] as $index => $record) {
            if ($record['id'] !== $id) {
                continue;
            }
            if (($record['site']['key'] ?? '') !== $site['key']) {
                fail('common_site_key_immutable');
            }
            $record['site'] = $site;
            $record['enabled'] = bool_value($body['enabled'] ?? $record['enabled']);
            $record['parse_enabled'] = bool_value($body['parse_enabled'] ?? $record['parse_enabled']);
            $record['group'] = trim_text($body['group'] ?? ($record['group'] ?? ''), 60);
            $record['updated_at'] = time();
            remember_group($store, (string)$record['group']);
            $store['common']['sites'][$index] = $record;
            line_save($lineId, $store);
            ok(['record' => $record, 'sites' => $store['common']['sites']]);
        }
        fail('common_site_not_found', [], 404);
    }

    case 'delete': {
        $id = (string)($body['id'] ?? '');
        $store['common']['sites'] = array_values(array_filter($store['common']['sites'], fn($record) => $record['id'] !== $id));
        line_save($lineId, $store);
        ok(['sites' => $store['common']['sites']]);
    }

    case 'set_parse': {
        $id = (string)($body['id'] ?? '');
        $enabled = bool_value($body['parse_enabled'] ?? false);
        foreach ($store['common']['sites'] as $index => $record) {
            if ($record['id'] === $id) {
                $store['common']['sites'][$index]['parse_enabled'] = $enabled;
                line_save($lineId, $store);
                ok(['record' => $store['common']['sites'][$index]]);
            }
        }
        fail('common_site_not_found', [], 404);
    }

    case 'save_parse_config': {
        $servers = $body['parse_servers'] ?? [];
        if (!is_array($servers)) {
            fail('invalid_field', ['field' => 'parse_servers']);
        }
        $rows = [];
        foreach ($servers as $server) {
            $name = trim_text($server['name'] ?? '', 80);
            $url = trim((string)($server['url'] ?? ''));
            if ($name === '' || $url === '') {
                fail('invalid_field', ['field' => 'parse']);
            }
            $rows[] = [
                'id' => (string)($server['id'] ?? '') ?: 'p_' . rand_id(8),
                'name' => $name,
                'url' => $url,
                'enabled' => bool_value($server['enabled'] ?? true),
            ];
        }
        $store['common']['parse'] = $rows;
        line_save($lineId, $store);
        ok(['parse_servers' => $rows]);
    }

    case 'batch_create': {
        $sites = $body['sites'] ?? $body['site'] ?? [];
        if (isset($sites['sites']) && is_array($sites['sites'])) {
            $sites = $sites['sites'];
        }
        if (!is_array($sites)) {
            fail('invalid_field', ['field' => 'sites']);
        }
        if (count($sites) > 200) {
            fail('batch_too_large');
        }
        $results = [];
        $added = 0;
        foreach ($sites as $index => $raw) {
            try {
                $site = site_norm($raw, 'common');
                if (site_key_used($store, $site['key'])) {
                    $results[] = ['index' => $index, 'ok' => false, 'error' => 'duplicate_key', 'key' => $site['key']];
                    continue;
                }
                $record = [
                    'id' => 's_' . rand_id(10),
                    'site' => $site,
                    'enabled' => bool_value($body['enabled'] ?? true),
                    'parse_enabled' => false,
                    'group' => trim_text($body['group'] ?? '', 60),
                    'updated_at' => time(),
                ];
                $store['common']['sites'][] = $record;
                $added++;
                $results[] = ['index' => $index, 'ok' => true, 'key' => $site['key'], 'name' => $site['name']];
            } catch (Throwable $error) {
                $results[] = ['index' => $index, 'ok' => false, 'error' => 'invalid'];
            }
        }
        line_save($lineId, $store);
        ok(['added' => $added, 'results' => $results, 'sites' => $store['common']['sites']]);
    }

    case 'reorder': {
        $ids = array_map('strval', (array)($body['ids'] ?? []));
        $map = [];
        foreach ($store['common']['sites'] as $record) {
            $map[$record['id']] = $record;
        }
        $rows = [];
        foreach ($ids as $id) {
            if (isset($map[$id])) {
                $rows[] = $map[$id];
                unset($map[$id]);
            }
        }
        foreach ($map as $record) {
            $rows[] = $record;
        }
        $store['common']['sites'] = $rows;
        line_save($lineId, $store);
        ok(['sites' => $rows]);
    }

    case 'set_enabled': {
        $ids = array_map('strval', (array)($body['ids'] ?? []));
        $enabled = bool_value($body['enabled'] ?? false);
        foreach ($store['common']['sites'] as $index => $record) {
            if (in_array($record['id'], $ids, true)) {
                $store['common']['sites'][$index]['enabled'] = $enabled;
                $store['common']['sites'][$index]['updated_at'] = time();
            }
        }
        line_save($lineId, $store);
        ok(['sites' => $store['common']['sites']]);
    }

    case 'batch_delete': {
        $ids = array_map('strval', (array)($body['ids'] ?? []));
        $store['common']['sites'] = array_values(array_filter($store['common']['sites'], fn($record) => !in_array($record['id'], $ids, true)));
        line_save($lineId, $store);
        ok(['sites' => $store['common']['sites']]);
    }

    case 'copy_to_line': {
        $ids = array_map('strval', (array)($body['ids'] ?? []));
        $target = (int)($body['target_line'] ?? 0);
        if ($target === $lineId) {
            fail('copy_target_same_line');
        }
        $targetStore = line_store($target);
        $used = array_map(fn($record) => $record['site']['key'] ?? '', $targetStore['common']['sites']);
        $copied = 0;
        foreach ($store['common']['sites'] as $record) {
            if (!in_array($record['id'], $ids, true)) {
                continue;
            }
            if (in_array($record['site']['key'] ?? '', $used, true)) {
                continue;
            }
            $copy = $record;
            $copy['id'] = 's_' . rand_id(10);
            $targetStore['common']['sites'][] = $copy;
            $copied++;
        }
        line_save($target, $targetStore);
        ok(['copied' => $copied]);
    }

    default:
        fail('unknown_action', [], 404);
}
