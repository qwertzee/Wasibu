<?php
session_start();
require_once 'config/navigation.php';
require_once 'config/customer.php';
require 'config/database.php';

header('Content-Type: application/json; charset=utf-8');

function wishlistResponse(int $status, array $data): void
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    wishlistResponse(405, ['success' => false, 'message' => 'Metode permintaan tidak didukung.']);
}
if (!customerCsrfValidate($_POST['csrf_token'] ?? null)) {
    wishlistResponse(419, ['success' => false, 'message' => 'Sesi tidak valid. Muat ulang halaman dan coba lagi.']);
}
if (empty($_SESSION['customer_id'])) {
    wishlistResponse(401, ['success' => false, 'message' => 'Login atau Daftar untuk menyimpan menu favorit.']);
}
if (!customerWishlistSchemaReady($pdo)) {
    wishlistResponse(503, ['success' => false, 'message' => 'Wishlist belum tersedia. Migration database perlu dijalankan terlebih dahulu.']);
}

$productId = filter_var($_POST['product_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$customerId = filter_var($_SESSION['customer_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if (!$productId || !$customerId) {
    wishlistResponse(422, ['success' => false, 'message' => 'Produk tidak valid.']);
}

$productQuery = $pdo->prepare('SELECT id FROM products WHERE id = ?');
$productQuery->execute([$productId]);
if (!$productQuery->fetchColumn()) {
    wishlistResponse(404, ['success' => false, 'message' => 'Menu tidak ditemukan.']);
}

$exists = $pdo->prepare('SELECT 1 FROM customer_wishlist WHERE customer_id = ? AND product_id = ?');
$exists->execute([$customerId, $productId]);
if ($exists->fetchColumn()) {
    $delete = $pdo->prepare('DELETE FROM customer_wishlist WHERE customer_id = ? AND product_id = ?');
    $delete->execute([$customerId, $productId]);
    wishlistResponse(200, ['success' => true, 'wishlisted' => false, 'message' => 'Menu dihapus dari Wishlist.']);
}

$insert = $pdo->prepare('INSERT INTO customer_wishlist (customer_id, product_id) VALUES (?, ?)');
$insert->execute([$customerId, $productId]);
wishlistResponse(200, ['success' => true, 'wishlisted' => true, 'message' => 'Menu disimpan ke Wishlist.']);
