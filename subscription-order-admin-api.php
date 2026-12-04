<?php
require __DIR__ . '/_boot.php';
require_auth();

$body = request_body();
$action = (string)($body['action'] ?? 'list');
$default = ['order' => ['common', 'lines', 'resources']];

switch ($action) {
    case 'list': {
        $data = store_read('subscription_order', $default);
        $order = $data['order'] ?? $default['order'];
        $allowed = ['common', 'lines', 'resources'];
        if (!is_array($order) || count($order) !== 3 || array_diff($order, $allowed) || count(array_unique($order)) !== 3) {
            $order = $default['order'];
        }
        ok(['order' => array_values($order)]);
    }

    case 'save': {
        $order = (array)($body['order'] ?? []);
        $allowed = ['common', 'lines', 'resources'];
        if (count($order) !== 3 || array_diff($order, $allowed) || count(array_unique($order)) !== 3) {
            fail('invalid_field', ['field' => 'order']);
        }
        store_write('subscription_order', ['order' => array_values($order)]);
        ok(['order' => array_values($order)]);
    }

    default:
        fail('unknown_action', [], 404);
}
