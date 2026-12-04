<?php
require __DIR__ . '/_boot.php';
require_once __DIR__ . '/_subscription.php';
require_auth();

$body = request_body();
$action = (string)($_POST['action'] ?? ($body['action'] ?? 'list'));
$lineId = current_line_id();
$store = line_store($lineId);

function py_payload(array $store, int $lineId): array
{
    $files = [];
    foreach (($store['py']['files'] ?? []) as $item) {
        $sites = [];
        foreach ($store['common']['sites'] as $record) {
            $api = (string)($record['site']['api'] ?? '');
            if (strpos($api, 'py://') === 0 && substr($api, 5) === $item['file']) {
                $sites[] = [
                    'line' => (string)$lineId,
                    'line_name' => line_name_by_id($lineId),
                    'name' => (string)($record['site']['name'] ?? ''),
                    'key' => (string)($record['site']['key'] ?? ''),
                ];
            }
        }
        $path = DATA_DIR . '/files/py/' . $item['file'];
        $item['size'] = is_file($path) ? filesize($path) : (int)($item['size'] ?? 0);
        $item['sites'] = $sites;
        $files[] = $item;
    }
    return ['files' => $files];
}

function py_unique_slug(string $name, array $existing): string
{
    $base = strtolower(preg_replace('/[^A-Za-z0-9]+/', '_', $name) ?? 'py');
    $base = trim($base, '_') ?: 'py';
    $slug = $base;
    $i = 1;
    while (in_array($slug, $existing, true)) {
        $slug = $base . '_' . $i++;
    }
    return $slug;
}

switch ($action) {
    case 'list':
        ok(py_payload($store, $lineId));

    case 'upload': {
        if (empty($_FILES['py']) || ($_FILES['py']['error'] ?? 1) !== UPLOAD_ERR_OK) {
            fail('py_file_required');
        }
        $file = $_FILES['py'];
        if ((int)$file['size'] > 16 * 1024 * 1024) {
            fail('py_too_large');
        }
        if (strtolower(pathinfo((string)$file['name'], PATHINFO_EXTENSION)) !== 'py') {
            fail('py_invalid_file');
        }
        $content = (string)@file_get_contents($file['tmp_name']);
        if (strpos($content, 'class Spider') === false) {
            fail('py_invalid_file');
        }
        $md5 = md5($content);
        foreach (($store['py']['files'] ?? []) as $item) {
            if (($item['md5'] ?? '') === $md5) {
                ok(array_merge(py_payload($store, $lineId), ['existed' => true]));
            }
        }
        $name = trim_text($_POST['name'] ?? '', 160) ?: pathinfo((string)$file['name'], PATHINFO_FILENAME);
        $target = 'py_' . substr($md5, 0, 8) . '.py';
        if (!@move_uploaded_file($file['tmp_name'], DATA_DIR . '/files/py/' . $target)) {
            fail('py_store_unavailable');
        }
        $item = [
            'file' => $target,
            'name' => $name,
            'original' => (string)$file['name'],
            'size' => (int)$file['size'],
            'md5' => $md5,
            'uploaded_at' => time(),
        ];
        $store['py']['files'][] = $item;
        $site = null;
        if (bool_value($_POST['add_site'] ?? '0')) {
            $keys = array_map(fn($record) => (string)($record['site']['key'] ?? ''), $store['common']['sites']);
            $slug = py_unique_slug($name, $keys);
            $site = [
                'id' => 's_' . rand_id(10),
                'site' => [
                    'key' => $slug,
                    'name' => $name,
                    'type' => 3,
                    'api' => 'py://' . $target,
                    'searchable' => bool_value($_POST['searchable'] ?? '1') ? 1 : 0,
                ],
                'enabled' => true,
                'parse_enabled' => false,
                'group' => '',
                'updated_at' => time(),
            ];
            $store['common']['sites'][] = $site;
        }
        line_save($lineId, $store);
        ok(array_merge(py_payload($store, $lineId), ['site' => $site]));
    }

    case 'add_site': {
        $file = trim((string)($body['file'] ?? ''));
        $found = null;
        foreach (($store['py']['files'] ?? []) as $item) {
            if ($item['file'] === $file) {
                $found = $item;
            }
        }
        if (!$found) {
            fail('py_not_found', [], 404);
        }
        $keys = array_map(fn($record) => (string)($record['site']['key'] ?? ''), $store['common']['sites']);
        $slug = py_unique_slug($found['name'], $keys);
        $site = [
            'id' => 's_' . rand_id(10),
            'site' => ['key' => $slug, 'name' => $found['name'], 'type' => 3, 'api' => 'py://' . $file, 'searchable' => 1],
            'enabled' => true,
            'parse_enabled' => false,
            'group' => '',
            'updated_at' => time(),
        ];
        $store['common']['sites'][] = $site;
        line_save($lineId, $store);
        ok(array_merge(py_payload($store, $lineId), ['site' => $site]));
    }

    case 'rename': {
        $file = trim((string)($body['file'] ?? ''));
        $name = trim_text($body['name'] ?? '', 160);
        if ($name === '') {
            fail('invalid_field', ['field' => 'name']);
        }
        foreach (($store['py']['files'] ?? []) as $index => $item) {
            if ($item['file'] === $file) {
                $store['py']['files'][$index]['name'] = $name;
                line_save($lineId, $store);
                ok(py_payload($store, $lineId));
            }
        }
        fail('py_not_found', [], 404);
    }

    case 'delete': {
        $file = trim((string)($body['file'] ?? ''));
        $withSites = bool_value($body['with_sites'] ?? false);
        $found = null;
        $files = [];
        foreach (($store['py']['files'] ?? []) as $item) {
            if ($item['file'] === $file) {
                $found = $item;
                continue;
            }
            $files[] = $item;
        }
        if (!$found) {
            fail('py_not_found', [], 404);
        }
        $sitesDeleted = 0;
        if ($withSites) {
            $keep = [];
            foreach ($store['common']['sites'] as $record) {
                $api = (string)($record['site']['api'] ?? '');
                if ($api === 'py://' . $file) {
                    $sitesDeleted++;
                    continue;
                }
                $keep[] = $record;
            }
            $store['common']['sites'] = $keep;
        } else {
            foreach ($store['common']['sites'] as $record) {
                if ((string)($record['site']['api'] ?? '') === 'py://' . $file) {
                    fail('py_in_use');
                }
            }
        }
        @unlink(DATA_DIR . '/files/py/' . $file);
        $store['py']['files'] = $files;
        line_save($lineId, $store);
        ok(array_merge(py_payload($store, $lineId), ['sites_deleted' => $sitesDeleted]));
    }

    default:
        fail('unknown_action', [], 404);
}
