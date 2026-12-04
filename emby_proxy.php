<?php
require __DIR__ . '/_boot.php';

/** Emby 反向代理：隐藏上游地址与真实凭据，按需自动登录取 token。 */

$pathInfo = (string)($_SERVER['PATH_INFO'] ?? '');
$segments = array_values(array_filter(explode('/', $pathInfo), fn($value) => $value !== ''));
$lineId = (int)($segments[0] ?? ($_GET['line'] ?? 0));
$key = (string)($segments[1] ?? ($_GET['key'] ?? ''));
$rest = array_slice($segments, 2);
$query = $_GET['q'] ?? '';
$targetPath = '/' . implode('/', $rest);

if ($lineId <= 0 || $key === '') {
    http_response_code(404);
    exit('not found');
}

$store = line_store($lineId);
$row = null;
$rowIndex = -1;
foreach ($store['emby'] as $index => $item) {
    if ((string)$item['key'] === $key) {
        $row = $item;
        $rowIndex = $index;
        break;
    }
}
if (!$row) {
    http_response_code(404);
    exit('not found');
}

function emby_base(array $row): string
{
    $scheme = strtoupper(trim((string)($row['protocol'] ?? 'HTTP'))) === 'HTTPS' ? 'https' : 'http';
    $url = $scheme . '://' . trim((string)$row['address']);
    $port = trim((string)($row['port'] ?? ''));
    if ($port !== '') {
        $url .= ':' . $port;
    }
    return rtrim($url, '/');
}

function emby_request(string $url, string $method = 'GET', string $body = '', array $headers = []): array
{
    if (!function_exists('curl_init')) {
        return ['code' => 0, 'body' => '', 'type' => ''];
    }
    $ch = curl_init($url);
    $default = ['Accept: application/json'];
    $options = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => array_merge($default, $headers),
        CURLOPT_TIMEOUT => 20,
        CURLOPT_CONNECTTIMEOUT => 6,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => false,
        CURLOPT_FOLLOWLOCATION => false,
    ];
    if ($body !== '') {
        $options[CURLOPT_POSTFIELDS] = $body;
    }
    curl_setopt_array($ch, $options);
    $result = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $type = (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
    curl_close($ch);
    return ['code' => $code, 'body' => $result === false ? '' : (string)$result, 'type' => $type];
}

function emby_token(array $row): string
{
    $base = emby_base($row);
    if (!empty($row['token']) && (int)($row['token_expires'] ?? 0) > time()) {
        return (string)$row['token'];
    }
    $deviceId = 'ysc-' . substr(hash('sha256', $base . '|' . ($row['username'] ?? '')), 0, 16);
    $auth = 'MediaBrowser Client="影视仓", Device="TVBox", DeviceId="' . $deviceId . '", Version="1.0.0"';
    $body = json_encode([
        'Username' => (string)($row['username'] ?? ''),
        'Password' => (string)($row['password'] ?? ''),
    ], JSON_UNESCAPED_UNICODE);
    $response = emby_request($base . '/Users/AuthenticateByName', 'POST', $body, [
        'Content-Type: application/json',
        'X-Emby-Authorization: ' . $auth,
    ]);
    $data = json_decode($response['body'], true);
    return is_array($data) ? (string)($data['AccessToken'] ?? '') : '';
}

$token = (string)($_SERVER['HTTP_X_EMBY_TOKEN'] ?? '');
if ($token === '') {
    $token = emby_token($row);
    if ($token === '') {
        http_response_code(502);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => 'upstream_auth_failed']);
        exit;
    }
}

$base = emby_base($row);
$queryString = $_SERVER['QUERY_STRING'] ?? '';
$params = [];
parse_str($queryString, $params);
unset($params['line'], $params['key'], $params['q']);
$targetQuery = $params ? ('?' . http_build_query($params)) : '';
$targetUrl = $base . $targetPath . $targetQuery;

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$requestBody = in_array($method, ['POST', 'PUT', 'PATCH'], true) ? (string)file_get_contents('php://input') : '';
$contentType = (string)($_SERVER['CONTENT_TYPE'] ?? 'application/json');

$response = emby_request($targetUrl, $method, $requestBody, [
    'X-Emby-Token: ' . $token,
    'Content-Type: ' . $contentType,
]);

http_response_code($response['code'] ?: 502);
header('Content-Type: ' . ($response['type'] ?: 'application/json'));
header('Cache-Control: no-store');
echo $response['body'];
