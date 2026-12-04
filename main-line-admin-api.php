<?php
require __DIR__ . '/_boot.php';
require_once __DIR__ . '/_sites.php';
require_auth();

$body = request_body();
$action = (string)($body['action'] ?? 'lines');
$lineId = current_line_id();
$store = line_store($lineId);
$linesData = lines_read();

function line_def(int $id): ?array
{
    foreach (lines_read()['items'] as $item) {
        if ((int)$item['id'] === $id) {
            return $item;
        }
    }
    return null;
}

function line_cards_count(int $id): int
{
    $cards = store_read('cards', ['items' => []])['items'];
    $count = 0;
    foreach ($cards as $card) {
        $assigned = $card['main_lines'] ?? ['1'];
        if (in_array((string)$id, array_map('strval', $assigned), true)) {
            $count++;
        }
    }
    return $count;
}

function emby_api(array $row): string
{
    $scheme = strtolower(norm_protocol_value($row['protocol'] ?? 'HTTP'));
    $host = trim((string)($row['address'] ?? ''));
    $port = trim((string)($row['port'] ?? ''));
    $url = $scheme . '://' . $host;
    if ($port !== '') {
        $url .= ':' . $port;
    }
    return $url;
}

function norm_protocol_value($value): string
{
    return strtoupper(trim((string)$value)) === 'HTTPS' ? 'HTTPS' : 'HTTP';
}

/** 汇总一条线路的全部站源（普通接口 / 线路导入 / EMBY / 资源站）。 */
function build_sites(int $lineId, array $store): array
{
    return build_sites_for_line($lineId, $store);
}

function counts_for_line(int $lineId, array $store): array
{
    return [
        'common' => count($store['common']['sites']),
        'resource' => count($store['resources']['sites']),
        'api' => count($store['apis']['sites']),
        'emby' => count($store['emby']),
        'live' => count($store['live']['sources']),
    ];
}

function lines_payload(): array
{
    $items = [];
    foreach (lines_read()['items'] as $line) {
        $id = (int)$line['id'];
        $store = line_store($id);
        $disabled = 0;
        foreach (build_sites($id, $store) as $site) {
            if (empty($site['enabled'])) {
                $disabled++;
            }
        }
        $items[] = [
            'id' => (string)$id,
            'name' => (string)$line['name'],
            'enabled' => !empty($line['enabled']),
            'cards' => line_cards_count($id),
            'disabled_sites' => $disabled,
            'counts' => counts_for_line($id, $store),
        ];
    }
    return $items;
}

function preview_payload(int $lineId, array $store): array
{
    return [
        'sites' => build_sites($lineId, $store),
        'lines' => lines_payload(),
        'groups' => array_values($store['mainline']['groups'] ?? []),
        'line' => (string)$lineId,
        'custom_order' => !empty($store['mainline']['order']),
        'saved_at' => (int)($store['mainline']['saved_at'] ?? 0),
    ];
}

function find_line_index(array $linesData, int $id): int
{
    foreach ($linesData['items'] as $index => $item) {
        if ((int)$item['id'] === $id) {
            return $index;
        }
    }
    return -1;
}

switch ($action) {
    case 'lines':
        ok(['lines' => lines_payload()]);

    case 'preview':
        ok(preview_payload($lineId, $store));

    case 'add_line': {
        $name = trim_text($body['name'] ?? '', 30);
        if ($name === '') {
            fail('invalid_field', ['field' => 'name']);
        }
        $linesData = lines_read();
        $next = max(2, (int)($linesData['next'] ?? 2));
        if ($next > 500) {
            fail('main_line_too_many_lines');
        }
        $linesData['items'][] = ['id' => $next, 'name' => $name, 'enabled' => true];
        $linesData['next'] = $next + 1;
        lines_write($linesData);
        line_save($next, line_store($next));
        ok(['lines' => lines_payload()]);
    }

    case 'update_line': {
        $id = (int)($body['line'] ?? 0);
        $linesData = lines_read();
        $index = find_line_index($linesData, $id);
        if ($index < 0) {
            fail('main_line_line_not_found', [], 404);
        }
        if (array_key_exists('enabled', $body)) {
            $linesData['items'][$index]['enabled'] = bool_value($body['enabled']);
        }
        if (array_key_exists('name', $body)) {
            $name = trim_text($body['name'], 30);
            if ($name === '') {
                fail('invalid_field', ['field' => 'name']);
            }
            $linesData['items'][$index]['name'] = $name;
        }
        lines_write($linesData);
        ok(['lines' => lines_payload()]);
    }

    case 'delete_line': {
        $id = (int)($body['line'] ?? 0);
        $linesData = lines_read();
        $index = find_line_index($linesData, $id);
        if ($index < 0) {
            fail('main_line_line_not_found', [], 404);
        }
        if ($index === 0) {
            fail('main_line_default_line');
        }
        array_splice($linesData['items'], $index, 1);
        lines_write($linesData);
        @unlink(DATA_DIR . '/lines/' . $id . '.json');
        $cardsData = store_read('cards', ['items' => []]);
        $updated = 0;
        foreach ($cardsData['items'] as $ci => $card) {
            $assigned = array_map('strval', $card['main_lines'] ?? ['1']);
            if (!in_array((string)$id, $assigned, true)) {
                continue;
            }
            $assigned = array_values(array_filter($assigned, fn($value) => $value !== (string)$id));
            if (!$assigned) {
                $assigned = ['1'];
            }
            $cardsData['items'][$ci]['main_lines'] = $assigned;
            $cardsData['items'][$ci]['line_configs'] = array_diff_key(
                is_array($card['line_configs'] ?? null) ? $card['line_configs'] : [],
                [(string)$id => true]
            );
            $updated++;
        }
        if ($updated) {
            store_write('cards', $cardsData);
        }
        ok(['lines' => lines_payload(), 'cards' => $updated]);
    }

    case 'groups':
        ok(['groups' => array_values($store['mainline']['groups'] ?? []), 'line' => (string)$lineId]);

    case 'add_group': {
        $name = trim_text($body['name'] ?? '', 60);
        if ($name === '') {
            fail('invalid_field', ['field' => 'name']);
        }
        $groups = $store['mainline']['groups'] ?? [];
        if (!in_array($name, $groups, true)) {
            $groups[] = $name;
        }
        $store['mainline']['groups'] = array_values($groups);
        line_save($lineId, $store);
        ok(['groups' => $store['mainline']['groups']]);
    }

    case 'rename_group': {
        $from = trim_text($body['from'] ?? '', 60);
        $to = trim_text($body['to'] ?? '', 60);
        if ($from === '' || $to === '') {
            fail('invalid_field', ['field' => 'name']);
        }
        $groups = $store['mainline']['groups'] ?? [];
        foreach ($groups as $index => $group) {
            if ($group === $from) {
                $groups[$index] = $to;
            }
        }
        foreach (($store['mainline']['meta'] ?? []) as $key => $patch) {
            if (($patch['group'] ?? '') === $from) {
                $store['mainline']['meta'][$key]['group'] = $to;
            }
        }
        $store['mainline']['groups'] = array_values(array_unique($groups));
        line_save($lineId, $store);
        ok(['groups' => $store['mainline']['groups']]);
    }

    case 'delete_group': {
        $name = trim_text($body['name'] ?? '', 60);
        $store['mainline']['groups'] = array_values(array_filter($store['mainline']['groups'] ?? [], fn($group) => $group !== $name));
        foreach (($store['mainline']['meta'] ?? []) as $key => $patch) {
            if (($patch['group'] ?? '') === $name) {
                $store['mainline']['meta'][$key]['group'] = '';
            }
        }
        line_save($lineId, $store);
        ok(['groups' => $store['mainline']['groups']]);
    }

    case 'reorder_groups': {
        $names = array_map(fn($value) => trim_text($value, 60), (array)($body['names'] ?? []));
        $current = $store['mainline']['groups'] ?? [];
        $allowed = array_values(array_intersect($names, $current));
        foreach ($current as $group) {
            if (!in_array($group, $allowed, true)) {
                $allowed[] = $group;
            }
        }
        $store['mainline']['groups'] = $allowed;
        line_save($lineId, $store);
        ok(['groups' => $allowed]);
    }

    case 'set_group': {
        $keys = array_map('strval', (array)($body['keys'] ?? []));
        $group = trim_text($body['group'] ?? '', 60);
        foreach ($keys as $key) {
            if (!isset($store['mainline']['meta'][$key])) {
                $store['mainline']['meta'][$key] = [];
            }
            $store['mainline']['meta'][$key]['group'] = $group;
        }
        if ($group !== '') {
            $groups = $store['mainline']['groups'] ?? [];
            if (!in_array($group, $groups, true)) {
                $groups[] = $group;
                $store['mainline']['groups'] = $groups;
            }
        }
        line_save($lineId, $store);
        ok(preview_payload($lineId, $store));
    }

    case 'set_enabled': {
        $keys = array_map('strval', (array)($body['keys'] ?? []));
        $enabled = bool_value($body['enabled'] ?? false);
        foreach ($keys as $key) {
            if (!isset($store['mainline']['meta'][$key])) {
                $store['mainline']['meta'][$key] = [];
            }
            $store['mainline']['meta'][$key]['enabled'] = $enabled;
        }
        line_save($lineId, $store);
        ok(preview_payload($lineId, $store));
    }

    case 'save_order': {
        $keys = array_map('strval', (array)($body['keys'] ?? []));
        $sites = build_sites($lineId, $store);
        $known = array_map(fn($site) => $site['key'], $sites);
        $order = array_values(array_intersect($keys, $known));
        foreach ($known as $key) {
            if (!in_array($key, $order, true)) {
                $order[] = $key;
            }
        }
        $store['mainline']['order'] = $order;
        $store['mainline']['saved_at'] = time();
        line_save($lineId, $store);
        ok(preview_payload($lineId, $store));
    }

    case 'reset_order': {
        $store['mainline']['order'] = [];
        $store['mainline']['saved_at'] = time();
        line_save($lineId, $store);
        ok(preview_payload($lineId, $store));
    }

    case 'rename': {
        $key = (string)($body['key'] ?? '');
        $name = trim_text($body['name'] ?? '', 120);
        if ($key === '' || $name === '') {
            fail('invalid_field', ['field' => 'name']);
        }
        $sites = build_sites($lineId, $store);
        $hit = null;
        foreach ($sites as $site) {
            if ($site['key'] === $key) {
                $hit = $site;
            }
        }
        if (!$hit) {
            fail('main_line_site_not_found', [], 404);
        }
        if (($hit['section'] ?? '') !== 'apis') {
            fail('main_line_rename_not_import');
        }
        if (!isset($store['mainline']['meta'][$key])) {
            $store['mainline']['meta'][$key] = [];
        }
        $store['mainline']['meta'][$key]['name'] = $name;
        line_save($lineId, $store);
        ok(preview_payload($lineId, $store));
    }

    case 'set_jar': {
        $key = (string)($body['key'] ?? '');
        $jarId = (string)($body['jar_id'] ?? '');
        $sites = build_sites($lineId, $store);
        $hit = null;
        foreach ($sites as $site) {
            if ($site['key'] === $key) {
                $hit = $site;
            }
        }
        if (!$hit) {
            fail('main_line_site_not_found', [], 404);
        }
        if (($hit['section'] ?? '') !== 'apis') {
            fail('main_line_jar_not_import');
        }
        if (!isset($store['mainline']['meta'][$key])) {
            $store['mainline']['meta'][$key] = [];
        }
        $store['mainline']['meta'][$key]['jar_id'] = $jarId;
        line_save($lineId, $store);
        ok(preview_payload($lineId, $store));
    }

    case 'card_json': {
        $cardValue = trim_text($body['card_value'] ?? '', 64);
        $targetLine = (int)($body['line'] ?? 0);
        if ($cardValue === '') {
            fail('invalid_field', ['field' => 'card_value']);
        }
        require_once __DIR__ . '/_subscription.php';
        $result = build_subscription($cardValue, $targetLine, true);
        ok($result);
    }

    default:
        fail('unknown_action', [], 404);
}
