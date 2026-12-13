<?php

session_start();

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/customer.php';
require_once __DIR__ . '/config/action03.php';
require_once __DIR__ . '/config/receipt.php';

$orderId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$order = $orderId ? action03OwnedOrder($pdo, (int) $orderId) : null;
if (!$order || !in_array($order['payment_status'], ['paid', 'refunded'], true)) {
    http_response_code(404);
    echo 'Nota tidak tersedia.';
    exit;
}

if (($_GET['download'] ?? '') === '1') {
    action03SendReceipt($pdo, (int) $order['id']);
}

$data = action03ReceiptData($pdo, (int) $order['id']);
if (!$data) {
    http_response_code(404);
    echo 'Nota tidak tersedia.';
    exit;
}

action03RenderReceiptPreview(
    $data,
    wasibuUrl('pesanan-saya.php'),
    wasibuUrl('receipt.php?id=' . (int) $order['id'] . '&download=1')
);

