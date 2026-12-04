<?php
/** 订阅 JSON 生成：按卡号权限过滤站源、直播、外观。 */
require_once __DIR__ . '/_boot.php';

function cards_read(): array
{
    return store_read('cards', ['items' => []]);
}

function card_find(string $value): ?array
{
    foreach (cards_read()['items'] as $card) {
        if (strcasecmp((string)($card['card_value'] ?? ''), $value) === 0) {
            return $card;
        }
    }
    return null;
}

function card_assigned_lines(array $card): array
{
    $ids = array_map('strval', $card['main_lines'] ?? ['1']);
    return $ids ?: ['1'];
}

function line_name_by_id(int $id): string
{
    foreach (lines_read()['items'] as $line) {
        if ((int)$line['id'] === $id) {
            return (string)$line['name'];
        }
    }
    return '线路' . $id;
}

function line_enabled(int $id): bool
{
    foreach (lines_read()['items'] as $line) {
        if ((int)$line['id'] === $id) {
            return !empty($line['enabled']);
        }
    }
    return false;
}

/** 选择卡号可用的线路：优先指定，其次第一条启用的已分配线路。 */
function card_pick_line(array $card, int $preferred = 0): ?int
{
    $assigned = card_assigned_lines($card);
    if ($preferred > 0) {
        if (!in_array((string)$preferred, $assigned, true) || !line_enabled($preferred)) {
            return null;
        }
        return $preferred;
    }
    foreach ($assigned as $id) {
        if (line_enabled((int)$id)) {
            return (int)$id;
        }
    }
    return null;
}

function site_allowed_for_card(array $site, array $card, int $lineId): bool
{
    if (empty($site['enabled'])) {
        return false;
    }
    $group = trim((string)($site['group'] ?? ''));
    $config = is_array($card['line_configs'] ?? null) ? ($card['line_configs'][(string)$lineId] ?? []) : [];
    $lineGroups = array_map('strval', $config['main_groups'] ?? ($card['main_groups'] ?? []));
    $section = (string)($site['section'] ?? '');

    if ($group !== '') {
        return in_array($group, $lineGroups, true);
    }

    if ($section === 'lines') {
        return !empty($card['include_emby']);
    }

    if ($section === 'common') {
        $ids = $card['common_sites'] ?? null;
        if (is_array($ids)) {
            return in_array((string)($site['record_id'] ?? ''), array_map('strval', $ids), true);
        }
        return true;
    }

    if ($section === 'resources') {
        if (empty($card['include_resources'])) {
            return false;
        }
        $groups = array_map('strval', $card['resource_groups'] ?? []);
        return $group === '' || in_array($group, $groups, true);
    }

    return true;
}

/** 组装一条线路下这张卡能拿到的 sites。 */
function build_card_sites(array $card, int $lineId, array $lineStore): array
{
    if (!function_exists('build_sites_for_line')) {
        require_once __DIR__ . '/_sites.php';
    }
    $sites = build_sites_for_line($lineId, $lineStore);
    $jarGlobal = '';
    $activeGlobal = $lineStore['jars']['active']['global'] ?? '';
    foreach (($lineStore['jars']['items'] ?? []) as $jar) {
        if ($jar['id'] === $activeGlobal) {
            $jarGlobal = (string)($jar['url'] ?? '');
        }
    }

    $out = [];
    foreach ($sites as $site) {
        if (!site_allowed_for_card($site, $card, $lineId)) {
            continue;
        }
        $entry = [
            'key' => (string)$site['key'],
            'name' => (string)$site['name'],
            'type' => (int)$site['type'],
            'api' => (string)$site['api'],
            'searchable' => 1,
            'quickSearch' => 1,
            'filterable' => 0,
        ];
        if (!empty($site['jar'])) {
            $entry['jar'] = (string)$site['jar'];
        } elseif ($jarGlobal !== '' && strpos((string)$site['api'], 'csp_') === 0) {
            $entry['jar'] = $jarGlobal;
        }
        if (!empty($site['jar_id'])) {
            foreach (($lineStore['jars']['items'] ?? []) as $jar) {
                if ($jar['id'] === $site['jar_id']) {
                    $entry['jar'] = (string)$jar['url'];
                }
            }
        }
        if (($site['section'] ?? '') === 'lines') {
            foreach ($lineStore['emby'] as $row) {
                if (($row['key'] ?? '') === $site['key']) {
                    $mode = (($row['route_mode'] ?? 'direct') === 'proxy') ? 'proxy' : 'direct';
                    if ($mode === 'proxy') {
                        $entry['api'] = base_url() . '/emby_proxy.php/' . $lineId . '/' . rawurlencode((string)$row['key']);
                        $entry['ext'] = new stdClass();
                    } else {
                        $entry['ext'] = [
                            'username' => (string)($row['username'] ?? ''),
                            'password' => (string)($row['password'] ?? ''),
                        ];
                    }
                    break;
                }
            }
        }
        $out[] = ['entry' => $entry, 'section' => (string)($site['section'] ?? 'common')];
    }
    $order = store_read('subscription_order', ['order' => ['common', 'lines', 'resources']])['order'];
    $rank = ['common' => 0, 'lines' => 1, 'resources' => 2];
    foreach ((array)$order as $index => $name) {
        if (isset($rank[$name])) {
            $rank[$name] = (int)$index;
        }
    }
    $groupRank = ['common' => 'common', 'apis' => 'common', 'lines' => 'lines', 'resources' => 'resources'];
    usort($out, function ($a, $b) use ($rank, $groupRank) {
        $ra = $rank[$groupRank[$a['section']] ?? 'common'] ?? 9;
        $rb = $rank[$groupRank[$b['section']] ?? 'common'] ?? 9;
        return $ra <=> $rb;
    });
    return array_map(fn($row) => $row['entry'], $out);
}

function build_card_lives(array $card, array $lineStore, bool $preview = false): array
{
    $sources = $lineStore['live']['sources'] ?? [];
    $selected = array_map('strval', $card['live_sources'] ?? []);
    $out = [];
    foreach ($sources as $source) {
        if (empty($source['enabled'])) {
            continue;
        }
        if (!$selected || !in_array((string)$source['id'], $selected, true)) {
            continue;
        }
        $out[] = [
            'name' => (string)$source['name'],
            'type' => 0,
            'url' => (string)($source['url'] ?? ''),
            'ua' => 'okhttp/3.15',
        ];
    }
    return $out;
}

function appearance_for_line(array $lineStore): array
{
    $result = [];
    $logo = $lineStore['logo'] ?? [];
    if (!empty($logo['enabled']) && !empty($logo['file'])) {
        $result['logo'] = base_url() . '/data/files/logo/' . rawurlencode((string)$logo['file']);
    }
    $order = $lineStore['wallpapers']['order'] ?? [];
    $files = $lineStore['wallpapers']['files'] ?? [];
    if ($files) {
        $first = $order ? $order[0] : ($files[0]['file'] ?? '');
        if ($first) {
            $result['wallpaper'] = base_url() . '/data/files/wallpapers/' . rawurlencode((string)$first);
        }
    }
    return $result;
}

/**
 * 生成订阅结果。
 * @return array{subscription_url:string,subscriptions:array,json:string,line:int,name:string,card:array}
 */
function build_subscription(string $cardValue, int $preferredLine = 0, bool $preview = false, bool $enforce = true): array
{
    $card = card_find($cardValue);
    if (!$card) {
        fail('card_not_found', [], 404);
    }
    if ($enforce) {
        if (empty($card['enabled'])) {
            fail('card_rejected', [], 403);
        }
        if (!empty($card['expires_at']) && (int)$card['expires_at'] > 0 && (int)$card['expires_at'] <= time()) {
            fail('card_rejected', [], 403);
        }
    }
    $lineId = card_pick_line($card, $preferredLine);
    if ($lineId === null) {
        fail('card_no_line_available', [], 403);
    }
    $store = line_store($lineId);
    $sites = build_card_sites($card, $lineId, $store);
    $payload = ['sites' => $sites];
    $lives = build_card_lives($card, $store, $preview);
    if ($lives) {
        $payload['lives'] = $lives;
    }
    $appearance = appearance_for_line($store);
    foreach ($appearance as $key => $value) {
        $payload[$key] = $value;
    }
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $token = (string)($card['token'] ?? '');
    $url = base_url() . '/sub.php?card=' . rawurlencode((string)$card['card_value']);
    if ($preferredLine > 0) {
        $url .= '&line=' . $preferredLine;
    }
    if ($token !== '') {
        $url .= '&t=' . rawurlencode($token);
    }
    $subscriptions = [];
    if (!$preferredLine) {
        foreach (card_assigned_lines($card) as $id) {
            if (!line_enabled((int)$id)) {
                continue;
            }
            $itemUrl = base_url() . '/sub.php?card=' . rawurlencode((string)$card['card_value']) . '&line=' . $id;
            if ($token !== '') {
                $itemUrl .= '&t=' . rawurlencode($token);
            }
            $subscriptions[] = ['name' => line_name_by_id((int)$id), 'url' => $itemUrl];
        }
    }
    if (!$subscriptions) {
        $subscriptions[] = ['name' => line_name_by_id($lineId), 'url' => $url];
    }
    return [
        'subscription_url' => $url,
        'subscriptions' => $subscriptions,
        'json' => $json,
        'line' => $lineId,
        'name' => line_name_by_id($lineId),
        'card' => $card,
        'sites' => $sites,
    ];
}
