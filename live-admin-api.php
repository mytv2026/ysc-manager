<?php
require __DIR__ . '/_boot.php';
require_once __DIR__ . '/_live.php';
require_auth();

$body = request_body();
$action = (string)($body['action'] ?? 'list');
$lineId = current_line_id();
$store = line_store($lineId);

function live_index(array $store, string $id): int
{
    foreach ($store['live']['sources'] as $index => $source) {
        if ((string)$source['id'] === $id) {
            return $index;
        }
    }
    return -1;
}

function live_public(array $store, array $source): array
{
    $source['public_url'] = base_url() . '/live.php?id=' . rawurlencode((string)$source['id']) . '&p=' . rawurlencode((string)($source['access_password'] ?? ''));
    $source['device_count'] = (int)($source['device_count'] ?? 0);
    if (!isset($source['channel_count'])) {
        $source['channel_count'] = 0;
    }
    return $source;
}

function live_payload(array $store): array
{
    $items = [];
    foreach ($store['live']['sources'] as $source) {
        $items[] = live_public($store, $source);
    }
    return $items;
}

switch ($action) {
    case 'list':
        ok(['sources' => live_payload($store)]);

    case 'create': {
        $name = trim_text($body['name'] ?? '', 80);
        $url = trim((string)($body['url'] ?? ''));
        if ($name === '' || $url === '') {
            fail('invalid_field', ['field' => 'url']);
        }
        foreach ($store['live']['sources'] as $source) {
            if (($source['url'] ?? '') === $url) {
                fail('live_source_exists');
            }
        }
        $password = trim((string)($body['access_password'] ?? ''));
        if ($password === '') {
            $password = substr(bin2hex(random_bytes(8)), 0, 16);
        }
        $source = [
            'id' => 'l_' . rand_id(10),
            'name' => $name,
            'url' => $url,
            'fetch_url' => trim((string)($body['fetch_url'] ?? '')),
            'access_password' => $password,
            'enabled' => bool_value($body['enabled'] ?? true),
            'channels' => ['disabled' => [], 'order' => [], 'cache' => [], 'fetched_at' => 0],
            'manual_output' => '',
            'created_at' => time(),
            'updated_at' => time(),
        ];
        $store['live']['sources'][] = $source;
        line_save($lineId, $store);
        ok(['sources' => live_payload($store)]);
    }

    case 'update': {
        $id = (string)($body['id'] ?? '');
        $index = live_index($store, $id);
        if ($index < 0) {
            fail('live_source_not_found', [], 404);
        }
        $source = $store['live']['sources'][$index];
        $source['name'] = trim_text($body['name'] ?? $source['name'], 80);
        $source['url'] = trim((string)($body['url'] ?? $source['url']));
        $source['fetch_url'] = trim((string)($body['fetch_url'] ?? $source['fetch_url']));
        $source['enabled'] = bool_value($body['enabled'] ?? $source['enabled']);
        if (!empty($body['access_password'])) {
            $source['access_password'] = trim((string)$body['access_password']);
        }
        $source['updated_at'] = time();
        $store['live']['sources'][$index] = $source;
        line_save($lineId, $store);
        ok(['sources' => live_payload($store)]);
    }

    case 'delete': {
        $id = (string)($body['id'] ?? '');
        $store['live']['sources'] = array_values(array_filter($store['live']['sources'], fn($source) => (string)$source['id'] !== $id));
        line_save($lineId, $store);
        ok(['sources' => live_payload($store)]);
    }

    case 'reorder': {
        $ids = array_map('strval', (array)($body['ids'] ?? []));
        $map = [];
        foreach ($store['live']['sources'] as $source) {
            $map[(string)$source['id']] = $source;
        }
        $rows = [];
        foreach ($ids as $id) {
            if (isset($map[$id])) {
                $rows[] = $map[$id];
                unset($map[$id]);
            }
        }
        foreach ($map as $source) {
            $rows[] = $source;
        }
        $store['live']['sources'] = $rows;
        line_save($lineId, $store);
        ok(['sources' => live_payload($store)]);
    }

    case 'set_enabled': {
        $ids = array_map('strval', (array)($body['ids'] ?? []));
        $enabled = bool_value($body['enabled'] ?? false);
        foreach ($store['live']['sources'] as $index => $source) {
            if (in_array((string)$source['id'], $ids, true)) {
                $store['live']['sources'][$index]['enabled'] = $enabled;
            }
        }
        line_save($lineId, $store);
        ok(['sources' => live_payload($store)]);
    }

    case 'batch_delete': {
        $ids = array_map('strval', (array)($body['ids'] ?? []));
        $store['live']['sources'] = array_values(array_filter($store['live']['sources'], fn($source) => !in_array((string)$source['id'], $ids, true)));
        line_save($lineId, $store);
        ok(['sources' => live_payload($store)]);
    }

    case 'copy_to_line': {
        $ids = array_map('strval', (array)($body['ids'] ?? []));
        $target = (int)($body['target_line'] ?? 0);
        if ($target === $lineId) {
            fail('copy_target_same_line');
        }
        $targetStore = line_store($target);
        $used = array_map(fn($source) => (string)($source['url'] ?? ''), $targetStore['live']['sources']);
        $copied = 0;
        foreach ($store['live']['sources'] as $source) {
            if (!in_array((string)$source['id'], $ids, true) || in_array((string)$source['url'], $used, true)) {
                continue;
            }
            $copy = $source;
            $copy['id'] = 'l_' . rand_id(10);
            $targetStore['live']['sources'][] = $copy;
            $copied++;
        }
        line_save($target, $targetStore);
        ok(['copied' => $copied]);
    }

    case 'channels': {
        $id = (string)($body['id'] ?? '');
        $index = live_index($store, $id);
        if ($index < 0) {
            fail('live_source_not_found', [], 404);
        }
        $refresh = bool_value($body['refresh'] ?? false);
        try {
            $channels = live_channels($store['live']['sources'][$index], $refresh);
        } catch (Throwable $error) {
            fail('live_source_fetch_failed');
        }
        $source = $store['live']['sources'][$index];
        $store['live']['sources'][$index]['channels']['cache'] = $channels;
        $store['live']['sources'][$index]['channels']['fetched_at'] = time();
        line_save($lineId, $store);
        $disabled = array_map('strval', $source['channels']['disabled'] ?? []);
        $rows = [];
        foreach ($channels as $channel) {
            $rows[] = [
                'key' => $channel['key'],
                'name' => $channel['name'],
                'group' => $channel['group'],
                'enabled' => !in_array($channel['key'], $disabled, true),
                'draftEnabled' => !in_array($channel['key'], $disabled, true),
            ];
        }
        ok(['channels' => $rows, 'group_order' => array_values($source['channels']['order'] ?? [])]);
    }

    case 'save_channels': {
        $id = (string)($body['id'] ?? '');
        $index = live_index($store, $id);
        if ($index < 0) {
            fail('live_source_not_found', [], 404);
        }
        $disabled = array_map('strval', (array)($body['disabled_keys'] ?? []));
        $order = array_map(fn($value) => trim_text($value, 60), (array)($body['group_order'] ?? []));
        $store['live']['sources'][$index]['channels']['disabled'] = $disabled;
        $store['live']['sources'][$index]['channels']['order'] = $order;
        $store['live']['sources'][$index]['updated_at'] = time();
        line_save($lineId, $store);
        ok(['sources' => live_payload($store)]);
    }

    case 'output': {
        $id = (string)($body['id'] ?? '');
        $index = live_index($store, $id);
        if ($index < 0) {
            fail('live_source_not_found', [], 404);
        }
        $source = $store['live']['sources'][$index];
        $manual = trim((string)($source['manual_output'] ?? ''));
        if ($manual !== '') {
            ok(['output' => $manual, 'manual' => true]);
        }
        try {
            $channels = live_channels($source, false);
        } catch (Throwable $error) {
            fail('live_source_fetch_failed');
        }
        $output = live_build_m3u($source, $channels);
        ok(['output' => $output, 'manual' => false]);
    }

    case 'save_output': {
        $id = (string)($body['id'] ?? '');
        $index = live_index($store, $id);
        if ($index < 0) {
            fail('live_source_not_found', [], 404);
        }
        $output = (string)($body['output'] ?? '');
        if (strpos(ltrim($output), '#EXTM3U') !== 0) {
            fail('invalid_field', ['field' => 'output']);
        }
        if (strlen($output) > 5 * 1024 * 1024) {
            fail('invalid_field', ['field' => 'output']);
        }
        $store['live']['sources'][$index]['manual_output'] = $output;
        $store['live']['sources'][$index]['updated_at'] = time();
        line_save($lineId, $store);
        ok(['sources' => live_payload($store)]);
    }

    case 'reset_output': {
        $id = (string)($body['id'] ?? '');
        $index = live_index($store, $id);
        if ($index < 0) {
            fail('live_source_not_found', [], 404);
        }
        $store['live']['sources'][$index]['manual_output'] = '';
        line_save($lineId, $store);
        ok(['sources' => live_payload($store)]);
    }

    default:
        fail('unknown_action', [], 404);
}
