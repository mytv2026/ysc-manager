<?php
require __DIR__ . '/_boot.php';
require_auth();

$body = request_body();
$action = (string)($_POST['action'] ?? ($body['action'] ?? 'status'));
$lineId = current_line_id();
$store = line_store($lineId);

function wall_payload(array $store): array
{
    $order = $store['wallpapers']['order'] ?? [];
    $files = $store['wallpapers']['files'] ?? [];
    $byFile = [];
    foreach ($files as $file) {
        $byFile[$file['file']] = $file;
    }
    $rows = [];
    foreach ($order as $name) {
        if (isset($byFile[$name])) {
            $rows[] = $byFile[$name];
            unset($byFile[$name]);
        }
    }
    foreach ($byFile as $file) {
        $rows[] = $file;
    }
    $out = [];
    foreach ($rows as $index => $file) {
        $path = DATA_DIR . '/files/wallpapers/' . $file['file'];
        $out[] = [
            'filename' => $file['file'],
            'url' => base_url() . '/data/files/wallpapers/' . rawurlencode($file['file']),
            'width' => (int)($file['width'] ?? 0),
            'height' => (int)($file['height'] ?? 0),
            'size' => is_file($path) ? filesize($path) : (int)($file['size'] ?? 0),
            'is_default' => $index === 0,
        ];
    }
    return ['wallpapers' => $out];
}

switch ($action) {
    case 'status':
        ok(wall_payload($store));

    case 'upload': {
        $files = $_FILES['wallpapers'] ?? null;
        if (!$files || !is_array($files['name'] ?? null) || !$files['name']) {
            fail('wallpaper_file_required');
        }
        $names = $files['name'];
        $count = count($names);
        if ($count > 20) {
            fail('wallpaper_batch_too_large');
        }
        $allowed = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'];
        $added = 0;
        $rows = $store['wallpapers']['files'] ?? [];
        for ($i = 0; $i < $count; $i++) {
            if (($files['error'][$i] ?? 1) !== UPLOAD_ERR_OK) {
                continue;
            }
            if ((int)$files['size'][$i] > 10 * 1024 * 1024) {
                fail('wallpaper_too_large');
            }
            $tmp = $files['tmp_name'][$i];
            $info = @getimagesize($tmp);
            if (!$info || !isset($allowed[$info[2]])) {
                fail('wallpaper_invalid_image');
            }
            $ext = $allowed[$info[2]];
            $target = 'wp_' . substr(md5_file($tmp), 0, 10) . '.' . $ext;
            if (!@move_uploaded_file($tmp, DATA_DIR . '/files/wallpapers/' . $target)) {
                fail('wallpaper_upload_failed');
            }
            $exists = false;
            foreach ($rows as $row) {
                if ($row['file'] === $target) {
                    $exists = true;
                }
            }
            if (!$exists) {
                $rows[] = [
                    'file' => $target,
                    'width' => (int)$info[0],
                    'height' => (int)$info[1],
                    'size' => (int)$files['size'][$i],
                    'mime' => image_type_to_mime_type($info[2]),
                    'uploaded_at' => time(),
                ];
                $added++;
            }
        }
        $store['wallpapers']['files'] = $rows;
        if (empty($store['wallpapers']['order'])) {
            $store['wallpapers']['order'] = array_map(fn($row) => $row['file'], $rows);
        }
        line_save($lineId, $store);
        ok(array_merge(wall_payload($store), ['added' => $added]));
    }

    case 'delete': {
        $filename = (string)($body['filename'] ?? '');
        $files = [];
        $found = false;
        foreach (($store['wallpapers']['files'] ?? []) as $row) {
            if ($row['file'] === $filename) {
                $found = true;
                continue;
            }
            $files[] = $row;
        }
        if (!$found) {
            fail('wallpaper_delete_target_invalid');
        }
        @unlink(DATA_DIR . '/files/wallpapers/' . $filename);
        $store['wallpapers']['files'] = $files;
        $store['wallpapers']['order'] = array_values(array_filter($store['wallpapers']['order'] ?? [], fn($name) => $name !== $filename));
        line_save($lineId, $store);
        ok(wall_payload($store));
    }

    case 'reorder': {
        $filenames = array_map('strval', (array)($body['filenames'] ?? []));
        $known = array_map(fn($row) => $row['file'], $store['wallpapers']['files'] ?? []);
        $order = [];
        foreach ($filenames as $name) {
            if (in_array($name, $known, true)) {
                $order[] = $name;
            }
        }
        foreach ($known as $name) {
            if (!in_array($name, $order, true)) {
                $order[] = $name;
            }
        }
        $store['wallpapers']['order'] = $order;
        line_save($lineId, $store);
        ok(wall_payload($store));
    }

    case 'copy_to_line': {
        $target = (int)($body['target_line'] ?? 0);
        if ($target === $lineId) {
            fail('copy_target_same_line');
        }
        $selected = array_map('strval', (array)($body['filenames'] ?? []));
        $targetStore = line_store($target);
        $targetKnown = array_map(fn($row) => $row['file'], $targetStore['wallpapers']['files'] ?? []);
        $copied = 0;
        foreach (($store['wallpapers']['files'] ?? []) as $row) {
            if ($selected && !in_array($row['file'], $selected, true)) {
                continue;
            }
            if (in_array($row['file'], $targetKnown, true)) {
                continue;
            }
            $targetStore['wallpapers']['files'][] = $row;
            $targetStore['wallpapers']['order'][] = $row['file'];
            $copied++;
        }
        line_save($target, $targetStore);
        ok(['copied' => $copied]);
    }

    default:
        fail('unknown_action', [], 404);
}
