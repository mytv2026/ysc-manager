<?php
require __DIR__ . '/_boot.php';
require_auth();

$body = request_body();
$action = (string)($body['action'] ?? 'list');
$lineId = current_line_id();
$store = line_store($lineId);

function resource_norm($raw): array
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
    $site['key'] = trim((string)($site['key'] ?? ''));
    if ($site['key'] === '' || !valid_key($site['key'])) {
        fail('invalid_field', ['field' => 'key']);
    }
    $site['name'] = trim_text($site['name'] ?? '', 120);
    if ($site['name'] === '') {
        fail('invalid_field', ['field' => 'name']);
    }
    $site['api'] = trim((string)($site['api'] ?? ''));
    if ($site['api'] === '') {
        fail('invalid_field', ['field' => 'api']);
    }
    $site['type'] = 1;
    return $site;
}

function resource_key_used(array $store, string $key, string $ignoreId = ''): bool
{
    foreach ($store['resources']['sites'] as $record) {
        if ($record['id'] !== $ignoreId && ($record['site']['key'] ?? '') === $key) {
            return true;
        }
    }
    return false;
}

switch ($action) {
    case 'list':
        ok(['sites' => array_values($store['resources']['sites'])]);

    case 'get': {
        $id = (string)param('id', '');
        foreach ($store['resources']['sites'] as $record) {
            if ($record['id'] === $id) {
                ok(['record' => $record]);
            }
        }
        fail('common_site_not_found', [], 404);
    }

    case 'create': {
        $site = resource_norm($body['site'] ?? []);
        if (resource_key_used($store, $site['key'])) {
            fail('site_key_exists');
        }
        $record = [
            'id' => 'r_' . rand_id(10),
            'site' => $site,
            'enabled' => bool_value($body['enabled'] ?? true),
            'group' => trim_text($body['group'] ?? '', 60),
            'updated_at' => time(),
        ];
        remember_group($store, (string)$record['group']);
        $store['resources']['sites'][] = $record;
        line_save($lineId, $store);
        ok(['record' => $record, 'sites' => $store['resources']['sites']]);
    }

    case 'update': {
        $id = (string)($body['id'] ?? '');
        $site = resource_norm($body['site'] ?? []);
        foreach ($store['resources']['sites'] as $index => $record) {
            if ($record['id'] !== $id) {
                continue;
            }
            if (($record['site']['key'] ?? '') !== $site['key']) {
                fail('common_site_key_immutable');
            }
            $record['site'] = $site;
            $record['enabled'] = bool_value($body['enabled'] ?? $record['enabled']);
            $record['group'] = trim_text($body['group'] ?? ($record['group'] ?? ''), 60);
            $record['updated_at'] = time();
            remember_group($store, (string)$record['group']);
            $store['resources']['sites'][$index] = $record;
            line_save($lineId, $store);
            ok(['record' => $record, 'sites' => $store['resources']['sites']]);
        }
        fail('common_site_not_found', [], 404);
    }

    case 'delete': {
        $id = (string)($body['id'] ?? '');
        $store['resources']['sites'] = array_values(array_filter($store['resources']['sites'], fn($record) => $record['id'] !== $id));
        line_save($lineId, $store);
        ok(['sites' => $store['resources']['sites']]);
    }

    case 'batch_create': {
        $sites = $body['sites'] ?? $body['site'] ?? [];
        if (isset($sites['sites']) && is_array($sites['sites'])) {
            $sites = $sites['sites'];
        }
        if (!is_array($sites)) {
            fail('invalid_field', ['field' => 'sites']);
        }
        $added = 0;
        $results = [];
        foreach ($sites as $index => $raw) {
            try {
                $site = resource_norm($raw);
                if (resource_key_used($store, $site['key'])) {
                    $results[] = ['index' => $index, 'ok' => false, 'error' => 'duplicate_key', 'key' => $site['key']];
                    continue;
                }
                $store['resources']['sites'][] = [
                    'id' => 'r_' . rand_id(10),
                    'site' => $site,
                    'enabled' => bool_value($body['enabled'] ?? true),
                    'group' => trim_text($body['group'] ?? '', 60),
                    'updated_at' => time(),
                ];
                $added++;
                $results[] = ['index' => $index, 'ok' => true, 'key' => $site['key']];
            } catch (Throwable $error) {
                $results[] = ['index' => $index, 'ok' => false, 'error' => 'invalid'];
            }
        }
        line_save($lineId, $store);
        ok(['added' => $added, 'results' => $results, 'sites' => $store['resources']['sites']]);
    }

    case 'reorder': {
        $ids = array_map('strval', (array)($body['ids'] ?? []));
        $map = [];
        foreach ($store['resources']['sites'] as $record) {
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
        $store['resources']['sites'] = $rows;
        line_save($lineId, $store);
        ok(['sites' => $rows]);
    }

    case 'set_enabled': {
        $ids = array_map('strval', (array)($body['ids'] ?? []));
        $enabled = bool_value($body['enabled'] ?? false);
        foreach ($store['resources']['sites'] as $index => $record) {
            if (in_array($record['id'], $ids, true)) {
                $store['resources']['sites'][$index]['enabled'] = $enabled;
                $store['resources']['sites'][$index]['updated_at'] = time();
            }
        }
        line_save($lineId, $store);
        ok(['sites' => $store['resources']['sites']]);
    }

    case 'batch_delete': {
        $ids = array_map('strval', (array)($body['ids'] ?? []));
        $store['resources']['sites'] = array_values(array_filter($store['resources']['sites'], fn($record) => !in_array($record['id'], $ids, true)));
        line_save($lineId, $store);
        ok(['sites' => $store['resources']['sites']]);
    }

    case 'copy_to_line': {
        $ids = array_map('strval', (array)($body['ids'] ?? []));
        $target = (int)($body['target_line'] ?? 0);
        if ($target === $lineId) {
            fail('copy_target_same_line');
        }
        $targetStore = line_store($target);
        $used = array_map(fn($record) => $record['site']['key'] ?? '', $targetStore['resources']['sites']);
        $copied = 0;
        foreach ($store['resources']['sites'] as $record) {
            if (!in_array($record['id'], $ids, true) || in_array($record['site']['key'] ?? '', $used, true)) {
                continue;
            }
            $copy = $record;
            $copy['id'] = 'r_' . rand_id(10);
            $targetStore['resources']['sites'][] = $copy;
            $copied++;
        }
        line_save($target, $targetStore);
        ok(['copied' => $copied]);
    }

    default:
        fail('unknown_action', [], 404);
}
