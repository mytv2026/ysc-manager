<?php
/**
 * 数据备份 / 恢复
 *   GET  backup.php?action=export           下载 data 目录打包（.tar.gz）
 *   POST backup.php?action=import  file=…   上传备份包并覆盖恢复
 * 仅登录后的站长可用。
 */
require __DIR__ . '/_boot.php';

$user = require_auth();
if (($user['role'] ?? 'admin') !== 'admin') {
    fail('unauthorized', [], 403);
}

$action = (string)param('action', 'export');

if ($action === 'export') {
    $name = 'ysc-backup-' . date('Ymd-His') . '.tar.gz';
    header('Content-Type: application/gzip');
    header('Content-Disposition: attachment; filename="' . $name . '"');
    header('Cache-Control: no-store');
    header('X-Accel-Buffering: no');
    $cmd = 'tar czf - -C ' . escapeshellarg(DATA_DIR) . ' . 2>/dev/null';
    passthru($cmd);
    exit;
}

if ($action === 'import') {
    if (empty($_FILES['file']['tmp_name']) || !is_uploaded_file($_FILES['file']['tmp_name'])) {
        fail('缺少上传文件 file');
    }
    $tmp = $_FILES['file']['tmp_name'];
    exec('tar xzf ' . escapeshellarg($tmp) . ' -C ' . escapeshellarg(DATA_DIR) . ' 2>&1', $out, $code);
    if ($code !== 0) {
        fail('解压失败：' . implode(' ', $out));
    }
    ok(['restored' => true]);
}

fail('未知操作');
