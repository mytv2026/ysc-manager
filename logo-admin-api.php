<?php
require __DIR__ . '/_boot.php';
require_auth();

$body = request_body();
$action = (string)($_POST['action'] ?? ($body['action'] ?? 'status'));
$lineId = current_line_id();
$store = line_store($lineId);

function logo_payload(array $store): array
{
    $logo = $store['logo'] ?? [];
    $record = null;
    if (!empty($logo['file'])) {
        $meta = $logo['meta'] ?? [];
        $path = DATA_DIR . '/files/logo/' . $logo['file'];
        $record = [
            'url' => base_url() . '/data/files/logo/' . rawurlencode($logo['file']),
            'width' => (int)($meta['width'] ?? 0),
            'height' => (int)($meta['height'] ?? 0),
            'mime' => (string)($meta['mime'] ?? ''),
            'size' => is_file($path) ? filesize($path) : (int)($meta['size'] ?? 0),
        ];
    }
    return ['logo' => $record, 'enabled' => !empty($logo['enabled'])];
}

switch ($action) {
    case 'status':
        ok(logo_payload($store));

    case 'upload': {
        if (empty($_FILES['logo']) || ($_FILES['logo']['error'] ?? 1) !== UPLOAD_ERR_OK) {
            fail('logo_file_required');
        }
        $file = $_FILES['logo'];
        if ((int)$file['size'] > 10 * 1024 * 1024) {
            fail('logo_too_large');
        }
        $info = @getimagesize($file['tmp_name']);
        $allowed = [IMAGETYPE_GIF => 'image/gif', IMAGETYPE_JPEG => 'image/jpeg', IMAGETYPE_PNG => 'image/png', IMAGETYPE_WEBP => 'image/webp'];
        if (!$info || !isset($allowed[$info[2]])) {
            fail('logo_invalid_image');
        }
        $ext = ['image/gif' => 'gif', 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$allowed[$info[2]]];
        $target = 'logo_' . substr(md5_file($file['tmp_name']), 0, 8) . '.' . $ext;
        if (!@move_uploaded_file($file['tmp_name'], DATA_DIR . '/files/logo/' . $target)) {
            fail('logo_upload_failed');
        }
        foreach (glob(DATA_DIR . '/files/logo/*') ?: [] as $old) {
            if (is_file($old) && basename($old) !== $target) {
                @unlink($old);
            }
        }
        $store['logo'] = [
            'file' => $target,
            'enabled' => true,
            'meta' => [
                'width' => (int)$info[0],
                'height' => (int)$info[1],
                'mime' => $allowed[$info[2]],
                'size' => (int)$file['size'],
            ],
        ];
        line_save($lineId, $store);
        ok(logo_payload($store));
    }

    case 'toggle': {
        $enabled = bool_value($body['enabled'] ?? false);
        if (empty($store['logo']['file'])) {
            fail('logo_enabled_invalid');
        }
        $store['logo']['enabled'] = $enabled;
        line_save($lineId, $store);
        ok(logo_payload($store));
    }

    case 'delete': {
        if (!empty($store['logo']['file'])) {
            @unlink(DATA_DIR . '/files/logo/' . $store['logo']['file']);
        }
        $store['logo'] = ['file' => '', 'enabled' => false, 'meta' => null];
        line_save($lineId, $store);
        ok(logo_payload($store));
    }

    case 'copy_to_line': {
        $target = (int)($body['target_line'] ?? 0);
        if ($target === $lineId) {
            fail('copy_target_same_line');
        }
        if (empty($store['logo']['file'])) {
            fail('logo_file_required');
        }
        $targetStore = line_store($target);
        $source = DATA_DIR . '/files/logo/' . $store['logo']['file'];
        $targetName = 'share_' . substr(md5($lineId . $store['logo']['file']), 0, 10) . '.' . pathinfo($store['logo']['file'], PATHINFO_EXTENSION);
        if (is_file($source)) {
            @copy($source, DATA_DIR . '/files/logo/' . $targetName);
        }
        $targetStore['logo'] = ['file' => $targetName, 'enabled' => !empty($store['logo']['enabled']), 'meta' => $store['logo']['meta'] ?? null];
        line_save($target, $targetStore);
        ok(['copied' => true]);
    }

    default:
        fail('unknown_action', [], 404);
}
