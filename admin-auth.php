<?php
require __DIR__ . '/_boot.php';

const MAX_ATTEMPTS = 3;
const LOCK_SECONDS = 86400;

function attempts_read(): array
{
    return store_read('auth_attempts', ['items' => []]);
}

function attempts_write(array $data): void
{
    store_write('auth_attempts', $data);
}

function attempt_record(string $ip): array
{
    $data = attempts_read();
    foreach ($data['items'] as $row) {
        if (($row['ip'] ?? '') === $ip) {
            return $row;
        }
    }
    return ['ip' => $ip, 'count' => 0, 'locked_until' => 0, 'last_at' => 0];
}

function attempt_set(array $row): void
{
    $data = attempts_read();
    $found = false;
    foreach ($data['items'] as $index => $item) {
        if (($item['ip'] ?? '') === $row['ip']) {
            $data['items'][$index] = $row;
            $found = true;
            break;
        }
    }
    if (!$found) {
        $data['items'][] = $row;
    }
    // 只保留最近 200 条
    if (count($data['items']) > 200) {
        $data['items'] = array_slice($data['items'], -200);
    }
    attempts_write($data);
}

function find_admin(string $username): ?array
{
    $admins = store_read('admins', ['items' => []]);
    foreach ($admins['items'] as $item) {
        if (strcasecmp((string)($item['username'] ?? ''), $username) === 0) {
            return $item;
        }
    }
    return null;
}

function save_admin(array $admin): void
{
    $admins = store_read('admins', ['items' => []]);
    foreach ($admins['items'] as $index => $item) {
        if (($item['id'] ?? '') === ($admin['id'] ?? '')) {
            $admins['items'][$index] = $admin;
            store_write('admins', $admins);
            return;
        }
    }
    $admins['items'][] = $admin;
    store_write('admins', $admins);
}

function codes_read(): array
{
    $data = store_read('codes', ['items' => []]);
    if (empty($data['items']) && is_file(__DIR__ . '/data/codes.txt')) {
        $lines = file(__DIR__ . '/data/codes.txt', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        foreach ($lines as $line) {
            $code = trim($line);
            if ($code !== '' && strpos($code, '#') !== 0 && strpos($code, '在这里放') !== 0) {
                $data['items'][] = ['code' => $code, 'used_by' => '', 'used_at' => 0];
            }
        }
        store_write('codes', $data);
    }
    return $data;
}

$body = request_body();
$action = (string)($body['action'] ?? ($_GET['action'] ?? 'status'));

switch ($action) {
    case 'status': {
        $admins = store_read('admins', ['items' => []]);
        if (empty($admins['items'])) {
            json_out(['authorized' => false, 'needs_setup' => true, 'role' => 'admin']);
        }
        $user = auth_user();
        if (!$user) {
            json_out(['authorized' => false, 'role' => 'admin']);
        }
        if (empty($user['activated'])) {
            json_out([
                'authorized' => false,
                'activation_required' => true,
                'role' => 'admin',
                'admin' => ['username' => $user['username'], 'name' => $user['name'] ?? $user['username'], 'expired' => false],
            ]);
        }
        if (!empty($user['expires_at']) && (int)$user['expires_at'] > 0 && (int)$user['expires_at'] < time()) {
            json_out([
                'authorized' => false,
                'activation_required' => true,
                'role' => 'admin',
                'admin' => ['username' => $user['username'], 'name' => $user['name'] ?? $user['username'], 'expired' => true],
            ]);
        }
        json_out(auth_status_payload($user));
    }

    case 'setup': {
        $admins = store_read('admins', ['items' => []]);
        if (!empty($admins['items'])) {
            fail('already_installed', [], 409);
        }
        $username = trim_text($body['username'] ?? '', 32);
        $password = (string)($body['password'] ?? '');
        $name = trim_text($body['name'] ?? '站长', 40);
        if (!preg_match('/^[A-Za-z0-9_.-]{3,32}$/', $username)) {
            fail('invalid_field', ['field' => 'username']);
        }
        if (strlen($password) < 6) {
            fail('invalid_field', ['field' => 'password']);
        }
        $admin = [
            'id' => 'a_' . rand_id(12),
            'username' => $username,
            'name' => $name ?: $username,
            'password' => password_hash($password, PASSWORD_DEFAULT),
            'activated' => true,
            'created_at' => time(),
            'expires_at' => 0,
        ];
        save_admin($admin);
        $_SESSION['admin_id'] = $admin['id'];
        json_out(auth_status_payload($admin));
    }

    case 'login': {
        $ip = client_ip();
        $record = attempt_record($ip);
        if ((int)$record['locked_until'] > time()) {
            fail('login_locked', ['retry_after' => (int)$record['locked_until'] - time()], 429);
        }
        $username = trim_text($body['username'] ?? '', 64);
        $password = (string)($body['password'] ?? '');
        $admin = $username !== '' ? find_admin($username) : null;
        if (!$admin || !password_verify($password, (string)$admin['password'])) {
            $record['count'] = (int)$record['count'] + 1;
            $record['last_at'] = time();
            if ($record['count'] >= MAX_ATTEMPTS) {
                $record['locked_until'] = time() + LOCK_SECONDS;
                $record['count'] = 0;
                attempt_set($record);
                fail('login_locked', ['retry_after' => LOCK_SECONDS], 429);
            }
            attempt_set($record);
            fail('login_failed', ['attempts_left' => max(0, MAX_ATTEMPTS - (int)$record['count'])], 401);
        }
        if (empty($admin['activated'])) {
            $_SESSION['admin_id'] = $admin['id'];
            json_out(['authorized' => false, 'activation_required' => true, 'role' => 'admin',
                'admin' => ['username' => $admin['username'], 'name' => $admin['name'] ?? $admin['username'], 'expired' => false]]);
        }
        if (!empty($admin['expires_at']) && (int)$admin['expires_at'] > 0 && (int)$admin['expires_at'] < time()) {
            $_SESSION['admin_id'] = $admin['id'];
            json_out(['authorized' => false, 'activation_required' => true, 'role' => 'admin',
                'admin' => ['username' => $admin['username'], 'name' => $admin['name'] ?? $admin['username'], 'expired' => true]]);
        }
        $record['count'] = 0;
        $record['locked_until'] = 0;
        attempt_set($record);
        $_SESSION['admin_id'] = $admin['id'];
        session_regenerate_id(true);
        json_out(auth_status_payload($admin));
    }

    case 'register': {
        $username = trim_text($body['username'] ?? '', 32);
        $password = (string)($body['password'] ?? '');
        $name = trim_text($body['name'] ?? '', 40);
        if ($name === '') {
            $name = $username;
        }
        if (!preg_match('/^[A-Za-z0-9_.-]{3,32}$/', $username)) {
            fail('invalid_field', ['field' => 'username']);
        }
        if (strlen($password) < 6 || strlen($password) > 128) {
            fail('invalid_field', ['field' => 'password']);
        }
        if (find_admin($username)) {
            fail('username_exists');
        }
        $admin = [
            'id' => 'a_' . rand_id(12),
            'username' => $username,
            'name' => $name,
            'password' => password_hash($password, PASSWORD_DEFAULT),
            'activated' => false,
            'created_at' => time(),
            'expires_at' => 0,
        ];
        save_admin($admin);
        $_SESSION['admin_id'] = $admin['id'];
        json_out(['authorized' => false, 'activation_required' => true, 'role' => 'admin',
            'admin' => ['username' => $admin['username'], 'name' => $admin['name'], 'expired' => false]]);
    }

    case 'activate': {
        $user = auth_user();
        if (!$user) {
            fail('unauthorized', [], 401);
        }
        if (!empty($user['activated']) && (empty($user['expires_at']) || (int)$user['expires_at'] >= time())) {
            fail('already_active');
        }
        $code = strtoupper(trim((string)($body['code'] ?? '')));
        if ($code === '') {
            fail('activation_code_invalid');
        }
        $data = codes_read();
        $hit = -1;
        foreach ($data['items'] as $index => $item) {
            if (strcasecmp((string)$item['code'], $code) === 0) {
                $hit = $index;
                break;
            }
        }
        $renew = !empty($user['activated']);
        if ($hit < 0) {
            $wrong = store_read('activate_wrong', ['items' => []]);
            $ip = client_ip();
            $count = 0;
            foreach ($wrong['items'] as $index => $row) {
                if ($row['ip'] === $ip) {
                    if ((int)$row['at'] > time() - 3600) {
                        $count = (int)$row['count'];
                    }
                    unset($wrong['items'][$index]);
                }
            }
            $wrong['items'][] = ['ip' => $ip, 'count' => $count + 1, 'at' => time()];
            store_write('activate_wrong', $wrong);
            if ($count + 1 >= 5) {
                fail('activate_limited');
            }
            fail('activation_code_invalid');
        }
        if (!$renew && !empty($data['items'][$hit]['used_by'])) {
            fail('activation_code_invalid');
        }
        $data['items'][$hit]['used_by'] = $user['id'];
        $data['items'][$hit]['used_at'] = time();
        store_write('codes', $data);
        $user['activated'] = true;
        $user['activated_at'] = time();
        $years = (int)($body['years'] ?? 1);
        $user['expires_at'] = $years > 0 ? strtotime('+' . $years . ' year') : 0;
        save_admin($user);
        json_out(auth_status_payload($user));
    }

    case 'change_password': {
        $user = require_auth();
        $current = (string)($body['current_password'] ?? '');
        $new = (string)($body['new_password'] ?? '');
        if (!password_verify($current, (string)$user['password'])) {
            fail('current_password_wrong');
        }
        if (strlen($new) < 6) {
            fail('invalid_field', ['field' => 'password']);
        }
        $user['password'] = password_hash($new, PASSWORD_DEFAULT);
        save_admin($user);
        $_SESSION = [];
        session_destroy();
        ok();
    }

    case 'logout': {
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], (bool)$params['secure'], (bool)$params['httponly']);
        }
        session_destroy();
        ok();
    }

    case 'gen_codes': {
        require_auth();
        $count = min(50, max(1, (int)($body['count'] ?? 5)));
        $data = codes_read();
        $out = [];
        for ($i = 0; $i < $count; $i++) {
            $code = strtoupper(rand_id(4) . '-' . rand_id(4) . '-' . rand_id(4));
            $data['items'][] = ['code' => $code, 'used_by' => '', 'used_at' => 0];
            $out[] = $code;
        }
        store_write('codes', $data);
        ok(['codes' => $out]);
    }

    default:
        fail('unknown_action', [], 404);
}
