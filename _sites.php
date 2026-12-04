<?php
require_once __DIR__ . '/_boot.php';

function emby_api_url(array $row): string
{
    $scheme = strtoupper(trim((string)($row['protocol'] ?? 'HTTP'))) === 'HTTPS' ? 'https' : 'http';
    $host = trim((string)($row['address'] ?? ''));
    $port = trim((string)($row['port'] ?? ''));
    $url = $scheme . '://' . $host;
    if ($port !== '') {
        $url .= ':' . $port;
    }
    return $url;
}

/** 汇总一条线路的全部站源（普通接口 / 线路导入 / EMBY / 资源站）。 */
function build_sites_for_line(int $lineId, array $store): array
{
    $sites = [];
    $meta = $store['mainline']['meta'] ?? [];

    foreach ($store['common']['sites'] as $record) {
        if (empty($record['enabled'])) {
            continue;
        }
        $site = $record['site'] ?? [];
        $key = (string)($site['key'] ?? '');
        if ($key === '' || isset($sites[$key])) {
            continue;
        }
        $sites[$key] = [
            'key' => $key,
            'name' => (string)($site['name'] ?? $key),
            'type' => (int)($site['type'] ?? 3),
            'api' => (string)($site['api'] ?? ''),
            'jar' => (string)($site['jar'] ?? ''),
            'group' => (string)($record['group'] ?? ''),
            'section' => 'common',
            'enabled' => true,
            'record_id' => $record['id'],
        ];
    }

    foreach ($store['apis']['sites'] as $record) {
        if (empty($record['enabled'])) {
            continue;
        }
        $selected = array_map('strval', $record['source_ids'] ?? []);
        foreach (($record['upstream_sites'] ?? []) as $source) {
            if (!in_array((string)$source['key'], $selected, true)) {
                continue;
            }
            $key = (string)$source['key'];
            if ($key === '' || isset($sites[$key])) {
                continue;
            }
            $sites[$key] = [
                'key' => $key,
                'name' => (string)($source['name'] ?? $key),
                'type' => (int)($source['type'] ?? 3),
                'api' => (string)($source['api'] ?? ''),
                'jar' => (string)($record['site']['jar'] ?? ''),
                'group' => (string)($record['group'] ?? ''),
                'section' => 'apis',
                'enabled' => true,
                'record_id' => $record['id'],
            ];
        }
    }

    foreach ($store['emby'] as $row) {
        $key = (string)($row['key'] ?? '');
        if ($key === '' || isset($sites[$key])) {
            continue;
        }
        $sites[$key] = [
            'key' => $key,
            'name' => (string)($row['name'] ?? $key),
            'type' => 3,
            'api' => emby_api_url($row),
            'jar' => (string)($row['jar'] ?? ''),
            'group' => (string)($row['group'] ?? ''),
            'section' => 'lines',
            'enabled' => true,
            'record_id' => $key,
        ];
    }

    foreach ($store['resources']['sites'] as $record) {
        if (empty($record['enabled'])) {
            continue;
        }
        $site = $record['site'] ?? [];
        $key = (string)($site['key'] ?? '');
        if ($key === '' || isset($sites[$key])) {
            continue;
        }
        $sites[$key] = [
            'key' => $key,
            'name' => (string)($site['name'] ?? $key),
            'type' => 1,
            'api' => (string)($site['api'] ?? ''),
            'jar' => '',
            'group' => (string)($record['group'] ?? ''),
            'section' => 'resources',
            'enabled' => true,
            'record_id' => $record['id'],
        ];
    }

    foreach ($sites as $key => $site) {
        if (!isset($meta[$key])) {
            continue;
        }
        $patch = $meta[$key];
        if (array_key_exists('group', $patch)) {
            $sites[$key]['group'] = (string)$patch['group'];
        }
        if (array_key_exists('enabled', $patch)) {
            $sites[$key]['enabled'] = (bool)$patch['enabled'];
        }
        if (!empty($patch['name'])) {
            $sites[$key]['original_name'] = $sites[$key]['name'];
            $sites[$key]['name'] = (string)$patch['name'];
        }
        if (!empty($patch['jar_id'])) {
            $sites[$key]['jar_id'] = (string)$patch['jar_id'];
        }
    }

    $order = $store['mainline']['order'] ?? [];
    $custom = !empty($order);
    $positioned = [];
    $byKey = $sites;
    if ($custom) {
        foreach ($order as $key) {
            if (isset($byKey[$key])) {
                $positioned[] = $byKey[$key];
                unset($byKey[$key]);
            }
        }
        foreach ($byKey as $site) {
            $site['saved'] = false;
            $positioned[] = $site;
        }
    } else {
        foreach ($byKey as $site) {
            $positioned[] = $site;
        }
    }
    foreach ($positioned as $index => $site) {
        if (!isset($site['saved'])) {
            $positioned[$index]['saved'] = $custom;
        }
    }
    return $positioned;
}
