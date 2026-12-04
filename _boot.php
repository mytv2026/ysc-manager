<?php
/**
 * 影视仓订阅管理台 —— 公共引导文件
 * 所有接口文件都从这里取存储、鉴权、JSON 输出等基础能力。
 */
declare(strict_types=1);

const APP_NAME = '影视仓管理台';
const DATA_DIR = __DIR__ . '/data';
const SESSION_NAME = 'ysc_admin_sid';

date_default_timezone_set('Asia/Shanghai');
if (function_exists('mb_internal_encoding')) {
    mb_internal_encoding('UTF-8');
}

ini_set('display_errors', '0');
error_reporting(E_ALL);

@mkdir(DATA_DIR, 0755, true);
@mkdir(DATA_DIR . '/lines', 0755, true);
@mkdir(DATA_DIR . '/files/jars', 0755, true);
@mkdir(DATA_DIR . '/files/py', 0755, true);
@mkdir(DATA_DIR . '/files/logo', 0755, true);
@mkdir(DATA_DIR . '/files/wallpapers', 0755, true);
@mkdir(DATA_DIR . '/calls', 0755, true);

session_name(SESSION_NAME);
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

/* ---------------------------------------------------------------- 输出 */

function json_out($data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    exit;
}

function fail(string $error, array $extra = [], int $status = 400): void
{
    json_out(array_merge(['error' => $error], $extra), $status);
}

function ok(array $data = []): void
{
    json_out(array_merge(['ok' => true], $data));
}

/** 读取 JSON 请求体（同时兼容表单与 multipart）。 */
function request_body(): array
{
    static $cache = null;
    if ($cache !== null) {
        return $cache;
    }
    $type = $_SERVER['CONTENT_TYPE'] ?? '';
    if (stripos($type, 'application/json') !== false) {
        $raw = file_get_contents('php://input');
        $decoded = json_decode($raw, true);
        $cache = is_array($decoded) ? $decoded : [];
    } else {
        $cache = $_POST ?: [];
        $raw = file_get_contents('php://input');
        if (!$cache && $raw) {
            $decoded = json_decode($raw, true);
            $cache = is_array($decoded) ? $decoded : [];
        }
    }
    return $cache;
}

function param(string $key, $default = null)
{
    $body = request_body();
    return array_key_exists($key, $body) ? $body[$key] : ($_GET[$key] ?? $default);
}

function header_value(string $name): string
{
    $key = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
    return (string)($_SERVER[$key] ?? '');
}

/* ---------------------------------------------------------------- 存储 */

function store_path(string $name): string
{
    return DATA_DIR . '/' . $name . '.json';
}

function store_read(string $name, array $default = []): array
{
    $path = store_path($name);
    if (!is_file($path)) {
        return $default;
    }
    $raw = @file_get_contents($path);
    if ($raw === false || $raw === '') {
        return $default;
    }
    $data = json_decode($raw, true);
    return is_array($data) ? $data : $default;
}

function store_write(string $name, array $data): bool
{
    $path = store_path($name);
    $tmp = $path . '.tmp' . bin2hex(random_bytes(4));
    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    if ($json === false) {
        return false;
    }
    if (@file_put_contents($tmp, $json, LOCK_EX) === false) {
        return false;
    }
    if (!@rename($tmp, $path)) {
        @unlink($tmp);
        return false;
    }
    @chmod($path, 0644);
    return true;
}

/** 取线路存储（每条线路一份文件，互不影响）。 */
function line_store(int $lineId, bool $create = true): array
{
    $name = 'lines/' . $lineId;
    $blank = [
        'emby' => [],
        'common' => ['sites' => [], 'parse' => [], 'order' => []],
        'resources' => ['sites' => []],
        'apis' => ['sites' => []],
        'live' => ['sources' => []],
        'jars' => ['items' => [], 'active' => ['line' => '', 'global' => '']],
        'py' => ['files' => []],
        'logo' => ['file' => '', 'enabled' => false, 'meta' => null],
        'wallpapers' => ['files' => [], 'order' => []],
        'mainline' => ['order' => [], 'groups' => [], 'saved_at' => 0],
    ];
    $data = store_read($name, $blank);
    foreach ($blank as $key => $value) {
        if (!isset($data[$key]) || !is_array($data[$key])) {
            $data[$key] = $value;
        }
    }
    return $data;
}

function line_save(int $lineId, array $data): bool
{
    return store_write('lines/' . $lineId, $data);
}

/* ---------------------------------------------------------------- 线路清单 */

function lines_read(): array
{
    $data = store_read('lines', ['next' => 2, 'items' => [['id' => 1, 'name' => '线路1', 'enabled' => true]]]);
    if (empty($data['items'])) {
        $data = ['next' => 2, 'items' => [['id' => 1, 'name' => '线路1', 'enabled' => true]]];
    }
    return $data;
}

function lines_write(array $data): bool
{
    return store_write('lines', $data);
}

function current_line_id(): int
{
    $header = header_value('X-Main-Line');
    $body = request_body();
    $value = $header !== '' ? $header : ($body['line'] ?? ($_GET['line'] ?? '1'));
    $id = (int)$value;
    return $id > 0 ? $id : 1;
}

/* ---------------------------------------------------------------- 鉴权 */

function auth_user(): ?array
{
    static $user = false;
    if ($user !== false) {
        return $user;
    }
    $id = $_SESSION['admin_id'] ?? null;
    if (!$id) {
        return $user = null;
    }
    $admins = store_read('admins', ['items' => []]);
    foreach ($admins['items'] as $item) {
        if (($item['id'] ?? '') === $id) {
            return $user = $item;
        }
    }
    return $user = null;
}

function require_auth(): array
{
    $user = auth_user();
    if (!$user) {
        fail('unauthorized', [], 401);
    }
    if (empty($user['activated'])) {
        fail('unauthorized', ['activation_required' => true], 401);
    }
    if (!empty($user['expires_at']) && (int)$user['expires_at'] > 0 && (int)$user['expires_at'] < time()) {
        fail('unauthorized', ['expired' => true], 401);
    }
    return $user;
}

function auth_status_payload(array $user): array
{
    return [
        'authorized' => true,
        'role' => 'admin',
        'permissions' => ['main_line', 'common', 'cards', 'emby', 'live', 'api', 'resource', 'appearance', 'jar', 'py'],
        'permission_labels' => new stdClass(),
        'admin' => [
            'username' => $user['username'] ?? '',
            'name' => $user['name'] ?? ($user['username'] ?? '管理'),
        ],
    ];
}

/* ---------------------------------------------------------------- 通用工具 */

function rand_id(int $len = 10): string
{
    $chars = 'abcdefghijkmnpqrstuvwxyz23456789';
    $out = '';
    for ($i = 0; $i < $len; $i++) {
        $out .= $chars[random_int(0, strlen($chars) - 1)];
    }
    return $out;
}

function rand_card(): string
{
    $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $out = '';
    for ($i = 0; $i < 16; $i++) {
        $out .= $chars[random_int(0, strlen($chars) - 1)];
        if ($i === 3 || $i === 7 || $i === 11) {
            $out .= '-';
        }
    }
    return $out;
}

function client_ip(): string
{
    return (string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
}

function base_url(): string
{
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    if (strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https') { $scheme = 'https'; }
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
    return $scheme . '://' . $host . $dir;
}

function trim_text($value, int $max = 0): string
{
    $text = trim((string)$value);
    $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text) ?? '';
    if ($max > 0) {
        $length = function_exists('mb_strlen') ? mb_strlen($text, 'UTF-8') : strlen($text);
        if ($length > $max) {
            $text = function_exists('mb_substr') ? mb_substr($text, 0, $max, 'UTF-8') : substr($text, 0, $max);
        }
    }
    return $text;
}

function valid_key(string $key): bool
{
    return (bool)preg_match('/^[A-Za-z0-9_-]{1,64}$/', $key);
}

function bool_value($value): bool
{
    if (is_bool($value)) {
        return $value;
    }
    if (is_int($value) || is_float($value)) {
        return $value != 0;
    }
    return in_array(strtolower((string)$value), ['1', 'true', 'yes', 'on'], true);
}

/** 设备指纹：UA + 语言 + 平台。 */
function device_hash(): string
{
    $parts = [
        $_SERVER['HTTP_USER_AGENT'] ?? '',
        $_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '',
        $_SERVER['HTTP_X_REQUESTED_WITH'] ?? '',
    ];
    return substr(hash('sha256', implode('|', $parts)), 0, 24);
}

function tail_log(string $file, array $row, int $keep = 400): void
{
    $path = DATA_DIR . '/calls/' . preg_replace('/[^A-Za-z0-9_-]/', '_', $file) . '.json';
    $rows = [];
    if (is_file($path)) {
        $raw = @file_get_contents($path);
        $rows = json_decode((string)$raw, true) ?: [];
    }
    array_unshift($rows, $row);
    if (count($rows) > $keep) {
        $rows = array_slice($rows, 0, $keep);
    }
    @file_put_contents($path, json_encode($rows, JSON_UNESCAPED_UNICODE), LOCK_EX);
}


/** 分组写进当前线路的分组清单，保证能在卡号里授权。 */
function remember_group(array &$store, string $group): void
{
    $group = trim($group);
    if ($group === '') {
        return;
    }
    if (!isset($store['mainline']['groups']) || !is_array($store['mainline']['groups'])) {
        $store['mainline']['groups'] = [];
    }
    if (!in_array($group, $store['mainline']['groups'], true)) {
        $store['mainline']['groups'][] = $group;
    }
}
