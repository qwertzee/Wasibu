<?php

session_start();

require_once __DIR__ . '/auth.php';
require_once '../config/database.php';
require_once '../config/receipt.php';

$orderId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if (!$orderId) {
    http_response_code(404);
    echo 'Nota tidak tersedia.';
    exit;
}

if (($_GET['download'] ?? '') === '1') {
    action03SendReceipt($pdo, $orderId);
}

$data = action03ReceiptData($pdo, $orderId);
if (!$data) {
    http_response_code(404);
    echo 'Nota tidak tersedia.';
    exit;
}

action03RenderReceiptPreview(
    $data,
    wasibuUrl('admin/order-detail.php?id=' . $orderId),
    wasibuUrl('admin/receipt.php?id=' . $orderId . '&download=1')
);

