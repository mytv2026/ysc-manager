<?php
require_once __DIR__ . '/_boot.php';

function live_http_get(string $url, int $timeout = 15): ?string
{
    if (!preg_match('#^https?://#i', $url)) {
        return null;
    }
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => 6,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => false,
            CURLOPT_USERAGENT => 'okhttp/3.15',
        ]);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($body !== false && $code >= 200 && $code < 400) {
            return (string)$body;
        }
        return null;
    }
    $context = stream_context_create(['http' => ['timeout' => $timeout, 'user_agent' => 'okhttp/3.15']]);
    $body = @file_get_contents($url, false, $context);
    return $body === false ? null : (string)$body;
}

/** 解析 M3U 文本为频道数组。 */
function live_parse_m3u(string $text, string $sourceId): array
{
    $lines = preg_split('/\r\n|\r|\n/', $text) ?: [];
    $channels = [];
    $pending = null;
    $index = 0;
    foreach ($lines as $line) {
        $trim = trim($line);
        if ($trim === '') {
            continue;
        }
        if (stripos($trim, '#EXTINF') === 0) {
            $attributes = [];
            if (preg_match_all('/([A-Za-z0-9_-]+)="([^"]*)"/', $trim, $matches, PREG_SET_ORDER)) {
                foreach ($matches as $match) {
                    $attributes[strtolower($match[1])] = $match[2];
                }
            }
            $name = trim((string)preg_replace('/^#EXTINF:[^,]*,/', '', $trim));
            if ($name === '') {
                $name = $attributes['tvg-name'] ?? ('频道 ' . ($index + 1));
            }
            $pending = [
                'name' => $name,
                'group' => trim((string)($attributes['group-title'] ?? '')),
                'logo' => trim((string)($attributes['tvg-logo'] ?? '')),
                'tvg_id' => trim((string)($attributes['tvg-id'] ?? '')),
                'tvg_name' => trim((string)($attributes['tvg-name'] ?? '')),
            ];
            continue;
        }
        if (strpos($trim, '#') === 0) {
            continue;
        }
        if ($pending !== null) {
            $index++;
            $pending['url'] = $trim;
            $pending['key'] = substr(hash('sha256', $sourceId . '|' . $pending['group'] . '|' . $pending['name'] . '|' . $trim), 0, 16);
            $pending['order'] = $index;
            $channels[] = $pending;
            $pending = null;
        }
    }
    return $channels;
}

/** 读取直播源频道（带缓存）。 */
function live_channels(array $source, bool $refresh = false): array
{
    $url = trim((string)($source['fetch_url'] ?? '')) ?: trim((string)($source['url'] ?? ''));
    if ($url === '') {
        return [];
    }
    $cache = $source['channels']['cache'] ?? [];
    $fetchedAt = (int)($source['channels']['fetched_at'] ?? 0);
    if (!$refresh && $cache && $fetchedAt > time() - 3600) {
        return $cache;
    }
    $text = live_http_get($url);
    if ($text === null) {
        if ($cache) {
            return $cache;
        }
        throw new RuntimeException('fetch_failed');
    }
    return live_parse_m3u($text, (string)($source['id'] ?? ''));
}

/** 生成最终 M3U：隐藏频道 + 分组排序。 */
function live_build_m3u(array $source, array $channels): string
{
    $disabled = array_map('strval', $source['channels']['disabled'] ?? []);
    $groupOrder = $source['channels']['order'] ?? [];
    if (!$groupOrder) {
        $groupOrder = [];
        foreach ($channels as $channel) {
            $group = $channel['group'] !== '' ? $channel['group'] : '未分组';
            if (!in_array($group, $groupOrder, true)) {
                $groupOrder[] = $group;
            }
        }
    }
    $byGroup = [];
    foreach ($channels as $channel) {
        $group = $channel['group'] !== '' ? $channel['group'] : '未分组';
        if (in_array($channel['key'], $disabled, true)) {
            continue;
        }
        $byGroup[$group][] = $channel;
    }
    $orderMap = array_flip($groupOrder);
    $groups = array_keys($byGroup);
    usort($groups, function ($a, $b) use ($orderMap) {
        $pa = $orderMap[$a] ?? 9999;
        $pb = $orderMap[$b] ?? 9999;
        return $pa === $pb ? strcmp($a, $b) : $pa <=> $pb;
    });
    $lines = ['#EXTM3U'];
    foreach ($groups as $group) {
        foreach ($byGroup[$group] as $channel) {
            $attrs = '';
            if ($channel['tvg_id'] !== '') {
                $attrs .= ' tvg-id="' . $channel['tvg_id'] . '"';
            }
            if ($channel['tvg_name'] !== '') {
                $attrs .= ' tvg-name="' . $channel['tvg_name'] . '"';
            }
            if ($channel['logo'] !== '') {
                $attrs .= ' tvg-logo="' . $channel['logo'] . '"';
            }
            $attrs .= ' group-title="' . $group . '"';
            $lines[] = '#EXTINF:-1' . $attrs . ',' . $channel['name'];
            $lines[] = $channel['url'];
        }
    }
    return implode("\n", $lines) . "\n";
}
