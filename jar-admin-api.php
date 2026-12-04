<?php
require __DIR__ . '/_boot.php';
require_auth();

$body = request_body();
$action = (string)($_POST['action'] ?? ($body['action'] ?? 'list'));
$lineId = current_line_id();
$store = line_store($lineId);

function jar_url_for(string $file): string
{
    return base_url() . '/data/files/jars/' . rawurlencode($file);
}

function jar_payload(array $store): array
{
    $active = $store['jars']['active'] ?? ['line' => '', 'global' => ''];
    $items = [];
    foreach (($store['jars']['items'] ?? []) as $jar) {
        $jar['active'] = [];
        if (($active['line'] ?? '') === $jar['id']) {
            $jar['active'][] = 'line';
        }
        if (($active['global'] ?? '') === $jar['id']) {
            $jar['active'][] = 'global';
        }
        if (($jar['type'] ?? '') === 'file') {
            $path = DATA_DIR . '/files/jars/' . ($jar['file'] ?? '');
            $jar['exists'] = is_file($path);
            if ($jar['exists']) {
                $jar['size'] = filesize($path);
            }
        } else {
            $jar['exists'] = true;
        }
        $jar['deletable'] = ($jar['type'] ?? '') !== 'import';
        $items[] = $jar;
    }
    return ['jars' => $items, 'active' => $active];
}

switch ($action) {
    case 'list':
        ok(jar_payload($store));

    case 'upload': {
        if (empty($_FILES['jar']) || ($_FILES['jar']['error'] ?? 1) !== UPLOAD_ERR_OK) {
            fail('jar_file_required');
        }
        $file = $_FILES['jar'];
        if ((int)$file['size'] > 64 * 1024 * 1024) {
            fail('jar_too_large');
        }
        $orig = (string)$file['name'];
        if (strtolower(pathinfo($orig, PATHINFO_EXTENSION)) !== 'jar') {
            fail('jar_invalid_file');
        }
        $head = (string)@file_get_contents($file['tmp_name'], false, null, 0, 2);
        if ($head !== 'PK') {
            fail('jar_invalid_file');
        }
        $md5 = md5_file($file['tmp_name']);
        foreach (($store['jars']['items'] ?? []) as $jar) {
            if (($jar['md5'] ?? '') === $md5 && ($jar['type'] ?? '') === 'file') {
                ok(array_merge(jar_payload($store), ['existed' => true]));
            }
        }
        $name = trim_text($_POST['name'] ?? '', 60) ?: pathinfo($orig, PATHINFO_FILENAME);
        $target = 'j_' . substr($md5, 0, 8) . '.jar';
        if (!@move_uploaded_file($file['tmp_name'], DATA_DIR . '/files/jars/' . $target)) {
            fail('jar_upload_failed');
        }
        $store['jars']['items'][] = [
            'id' => 'j_' . rand_id(10),
            'name' => $name,
            'file' => $target,
            'url' => jar_url_for($target),
            'type' => 'file',
            'size' => (int)$file['size'],
            'md5' => $md5,
            'uploaded_at' => time(),
        ];
        if (!line_save($lineId, $store)) {
            fail('jar_store_unavailable');
        }
        ok(jar_payload($store));
    }

    case 'add_url': {
        $url = trim((string)($body['url'] ?? ''));
        if (!preg_match('#^https?://#i', $url)) {
            fail('jar_url_invalid');
        }
        $md5 = '';
        if (preg_match('/;md5;([a-f0-9]{32})$/i', $url, $match)) {
            $md5 = strtolower($match[1]);
        }
        $name = trim_text($body['name'] ?? '', 60) ?: basename(parse_url($url, PHP_URL_PATH) ?: 'jar');
        foreach (($store['jars']['items'] ?? []) as $jar) {
            if (($jar['type'] ?? '') === 'url' && ($jar['url'] ?? '') === $url) {
                ok(array_merge(jar_payload($store), ['existed' => true]));
            }
        }
        $store['jars']['items'][] = [
            'id' => 'j_' . rand_id(10),
            'name' => $name,
            'file' => '',
            'url' => $url,
            'type' => 'url',
            'size' => 0,
            'md5' => $md5,
            'uploaded_at' => time(),
        ];
        line_save($lineId, $store);
        ok(jar_payload($store));
    }

    case 'activate': {
        $id = (string)($body['id'] ?? '');
        $slot = (string)($body['slot'] ?? 'line');
        if (!in_array($slot, ['line', 'global'], true)) {
            fail('invalid_field', ['field' => 'slot']);
        }
        $found = null;
        foreach (($store['jars']['items'] ?? []) as $jar) {
            if ($jar['id'] === $id) {
                $found = $jar;
            }
        }
        if (!$found) {
            fail('jar_not_found', [], 404);
        }
        $store['jars']['active'][$slot] = $id;
        line_save($lineId, $store);
        ok(jar_payload($store));
    }

    case 'delete': {
        $id = (string)($body['id'] ?? '');
        $active = $store['jars']['active'] ?? [];
        if (($active['line'] ?? '') === $id || ($active['global'] ?? '') === $id) {
            fail('jar_in_use');
        }
        $found = null;
        $items = [];
        foreach (($store['jars']['items'] ?? []) as $jar) {
            if ($jar['id'] === $id) {
                $found = $jar;
                continue;
            }
            $items[] = $jar;
        }
        if (!$found) {
            fail('jar_not_found', [], 404);
        }
        if (($found['type'] ?? '') === 'import') {
            fail('jar_import_readonly');
        }
        $fileDeleted = false;
        if (($found['type'] ?? '') === 'file' && !empty($found['file'])) {
            $fileDeleted = @unlink(DATA_DIR . '/files/jars/' . $found['file']);
        }
        $store['jars']['items'] = $items;
        line_save($lineId, $store);
        ok(array_merge(jar_payload($store), ['file_deleted' => $fileDeleted]));
    }

    case 'copy_to_line': {
        $ids = array_map('strval', (array)($body['ids'] ?? []));
        $target = (int)($body['target_line'] ?? 0);
        if ($target === $lineId) {
            fail('copy_target_same_line');
        }
        $targetStore = line_store($target);
        $copied = 0;
        foreach (($store['jars']['items'] ?? []) as $jar) {
            if (!in_array($jar['id'], $ids, true)) {
                continue;
            }
            $copy = $jar;
            $copy['id'] = 'j_' . rand_id(10);
            $targetStore['jars']['items'][] = $copy;
            $copied++;
        }
        line_save($target, $targetStore);
        ok(['copied' => $copied]);
    }

    default:
        fail('unknown_action', [], 404);
}
