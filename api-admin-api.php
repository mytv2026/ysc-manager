<?php
require __DIR__ . '/_boot.php';
require_auth();

$body = request_body();
$action = (string)($body['action'] ?? 'list');
$lineId = current_line_id();
$store = line_store($lineId);

function http_get(string $url, int $timeout = 12): ?string
{
    if (!preg_match('#^https?://#i', $url)) {
        return null;
    }
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => 6,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => false,
            CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) TVBox/1.0',
        ]);
        $result = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($result !== false && $code >= 200 && $code < 400) {
            return (string)$result;
        }
        return null;
    }
    $context = stream_context_create(['http' => ['timeout' => $timeout, 'user_agent' => 'TVBox/1.0']]);
    $result = @file_get_contents($url, false, $context);
    return $result === false ? null : (string)$result;
}

/** 解析上游配置：支持 JSON、base64、图片伪装地址。 */
function fetch_upstream(string $url): array
{
    $url = trim($url);
    $pk = '';
    if (strpos($url, ';pk;') !== false) {
        [$url, $pk] = explode(';pk;', $url, 2);
    }
    $raw = http_get($url);
    if ($raw === null || $raw === '') {
        fail('api_upstream_fetch_failed');
    }
    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        $maybe = base64_decode(preg_replace('/\s+/', '', $raw), true);
        if ($maybe !== false) {
            $decoded = json_decode($maybe, true);
        }
    }
    if (!is_array($decoded)) {
        fail('api_source_config_invalid');
    }
    $sites = $decoded['sites'] ?? [];
    if (!is_array($sites) || !$sites) {
        fail('api_sources_not_found');
    }
    $rows = [];
    foreach ($sites as $site) {
        if (!is_array($site) || empty($site['key'])) {
            continue;
        }
        $rows[] = [
            'key' => (string)$site['key'],
            'name' => (string)($site['name'] ?? $site['key']),
            'api' => (string)($site['api'] ?? ''),
            'type' => (int)($site['type'] ?? 3),
        ];
    }
    if (!$rows) {
        fail('api_sources_not_found');
    }
    return [$decoded, $rows];
}

function api_record_index(array $store, string $id): int
{
    foreach ($store['apis']['sites'] as $index => $record) {
        if ($record['id'] === $id) {
            return $index;
        }
    }
    return -1;
}

switch ($action) {
    case 'list':
        ok(['sites' => array_values($store['apis']['sites'])]);

    case 'get': {
        $id = (string)param('id', '');
        $index = api_record_index($store, $id);
        if ($index < 0) {
            fail('api_not_found', [], 404);
        }
        ok(['record' => $store['apis']['sites'][$index]]);
    }

    case 'create': {
        $key = trim_text($body['key'] ?? '', 64);
        if ($key === '') {
            $key = 'api_' . substr(bin2hex(random_bytes(5)), 0, 8);
        }
        if (!valid_key($key)) {
            fail('invalid_field', ['field' => 'key']);
        }
        $name = trim_text($body['name'] ?? '', 160);
        $url = trim((string)($body['url'] ?? ''));
        if ($name === '' || $url === '') {
            fail('invalid_field', ['field' => 'name']);
        }
        foreach ($store['apis']['sites'] as $record) {
            if (($record['site']['key'] ?? '') === $key) {
                fail('site_key_exists');
            }
        }
        $record = [
            'id' => 'a_' . rand_id(10),
            'site' => ['key' => $key, 'name' => $name, 'api' => $url],
            'enabled' => bool_value($body['enabled'] ?? true),
            'group' => trim_text($body['group'] ?? '', 60),
            'source_ids' => [],
            'upstream_sites' => [],
            'synced_at' => 0,
            'selected_source_count' => 0,
        ];
        remember_group($store, (string)($record['group'] ?? ''));
        $store['apis']['sites'][] = $record;
        line_save($lineId, $store);
        ok(['record' => $record, 'sites' => $store['apis']['sites']]);
    }

    case 'update': {
        $id = (string)($body['id'] ?? '');
        $index = api_record_index($store, $id);
        if ($index < 0) {
            fail('api_not_found', [], 404);
        }
        $record = $store['apis']['sites'][$index];
        $name = trim_text($body['name'] ?? ($record['site']['name'] ?? ''), 160);
        $url = trim((string)($body['url'] ?? ($record['site']['api'] ?? '')));
        if ($name === '' || $url === '') {
            fail('invalid_field', ['field' => 'name']);
        }
        $record['site']['name'] = $name;
        $record['site']['api'] = $url;
        $record['enabled'] = bool_value($body['enabled'] ?? $record['enabled']);
        if (array_key_exists('group', $body)) {
            $record['group'] = trim_text($body['group'], 60);
        }
        remember_group($store, (string)($record['group'] ?? ''));
        $store['apis']['sites'][$index] = $record;
        line_save($lineId, $store);
        ok(['record' => $record]);
    }

    case 'delete': {
        $id = (string)($body['id'] ?? '');
        $store['apis']['sites'] = array_values(array_filter($store['apis']['sites'], fn($record) => $record['id'] !== $id));
        line_save($lineId, $store);
        ok(['sites' => $store['apis']['sites']]);
    }

    case 'sources': {
        $id = (string)($body['id'] ?? param('id', ''));
        $index = api_record_index($store, $id);
        if ($index < 0) {
            fail('api_not_found', [], 404);
        }
        $record = $store['apis']['sites'][$index];
        [$config, $sources] = fetch_upstream((string)$record['site']['api']);
        $record['upstream_sites'] = $sources;
        $record['synced_at'] = time();
        $known = array_map(fn($row) => $row['key'], $sources);
        $record['source_ids'] = array_values(array_filter($record['source_ids'], fn($key) => in_array($key, $known, true)));
        $record['selected_source_count'] = count($record['source_ids']);
        $store['apis']['sites'][$index] = $record;
        line_save($lineId, $store);
        ok(['sources' => $sources, 'selected' => $record['source_ids'], 'record' => $record]);
    }

    case 'save_sources': {
        $id = (string)($body['id'] ?? '');
        $index = api_record_index($store, $id);
        if ($index < 0) {
            fail('api_not_found', [], 404);
        }
        $ids = array_map('strval', (array)($body['source_ids'] ?? []));
        $record = $store['apis']['sites'][$index];
        if (empty($record['upstream_sites'])) {
            [, $sources] = fetch_upstream((string)$record['site']['api']);
            $record['upstream_sites'] = $sources;
        }
        $known = array_map(fn($row) => $row['key'], $record['upstream_sites']);
        foreach ($ids as $key) {
            if (!in_array($key, $known, true)) {
                fail('api_source_not_found');
            }
        }
        $record['source_ids'] = array_values(array_unique($ids));
        $record['selected_source_count'] = count($record['source_ids']);
        $record['synced_at'] = time();
        $store['apis']['sites'][$index] = $record;
        line_save($lineId, $store);
        ok(['record' => $record]);
    }

    case 'sync': {
        $id = (string)($body['id'] ?? '');
        $index = api_record_index($store, $id);
        if ($index < 0) {
            fail('api_not_found', [], 404);
        }
        $record = $store['apis']['sites'][$index];
        [, $sources] = fetch_upstream((string)$record['site']['api']);
        $record['upstream_sites'] = $sources;
        $record['synced_at'] = time();
        $known = array_map(fn($row) => $row['key'], $sources);
        $record['source_ids'] = array_values(array_filter($record['source_ids'], fn($key) => in_array($key, $known, true)));
        $record['selected_source_count'] = count($record['source_ids']);
        $store['apis']['sites'][$index] = $record;
        line_save($lineId, $store);
        ok(['record' => $record]);
    }

    case 'reorder': {
        $ids = array_map('strval', (array)($body['ids'] ?? []));
        $map = [];
        foreach ($store['apis']['sites'] as $record) {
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
        $store['apis']['sites'] = $rows;
        line_save($lineId, $store);
        ok(['sites' => $rows]);
    }

    case 'set_enabled': {
        $ids = array_map('strval', (array)($body['ids'] ?? []));
        $enabled = bool_value($body['enabled'] ?? false);
        foreach ($store['apis']['sites'] as $index => $record) {
            if (in_array($record['id'], $ids, true)) {
                $store['apis']['sites'][$index]['enabled'] = $enabled;
            }
        }
        line_save($lineId, $store);
        ok(['sites' => $store['apis']['sites']]);
    }

    case 'batch_delete': {
        $ids = array_map('strval', (array)($body['ids'] ?? []));
        $store['apis']['sites'] = array_values(array_filter($store['apis']['sites'], fn($record) => !in_array($record['id'], $ids, true)));
        line_save($lineId, $store);
        ok(['sites' => $store['apis']['sites']]);
    }

    case 'copy_to_line': {
        $ids = array_map('strval', (array)($body['ids'] ?? []));
        $target = (int)($body['target_line'] ?? 0);
        if ($target === $lineId) {
            fail('copy_target_same_line');
        }
        $targetStore = line_store($target);
        $used = array_map(fn($record) => $record['site']['key'] ?? '', $targetStore['apis']['sites']);
        $copied = 0;
        foreach ($store['apis']['sites'] as $record) {
            if (!in_array($record['id'], $ids, true) || in_array($record['site']['key'] ?? '', $used, true)) {
                continue;
            }
            $copy = $record;
            $copy['id'] = 'a_' . rand_id(10);
            $targetStore['apis']['sites'][] = $copy;
            $copied++;
        }
        line_save($target, $targetStore);
        ok(['copied' => $copied]);
    }

    default:
        fail('unknown_action', [], 404);
}
