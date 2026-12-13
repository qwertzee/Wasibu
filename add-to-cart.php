<?php
session_start();
require 'config/database.php';
require_once 'config/customer.php';

$isAjax = strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'xmlhttprequest'
    || strpos($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json') !== false;

function cartResponse(int $status, array $data): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: menu.php');
    exit;
}

if (!customerCsrfValidate($_POST['csrf_token'] ?? null)) {
    if ($isAjax) {
        cartResponse(419, ['success' => false, 'message' => 'Sesi keranjang tidak valid. Muat ulang halaman dan coba lagi.']);
    }
    $_SESSION['cart_error'] = 'Sesi keranjang tidak valid. Silakan coba lagi.';
    header('Location: cart.php');
    exit;
}

$productId = filter_var($_POST['product_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$quantity = filter_var($_POST['quantity'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if (!$productId || !$quantity) {
    if ($isAjax) {
        cartResponse(422, ['success' => false, 'message' => 'Produk atau jumlah tidak valid.']);
    }
    $_SESSION['cart_error'] = 'Produk atau jumlah tidak valid.';
    header('Location: menu.php');
    exit;
}

$stmt = $pdo->prepare("
    SELECT p.id, p.stock, p.base_price, COUNT(pv.id) AS variant_count
    FROM products p
    LEFT JOIN product_variants pv ON pv.product_id = p.id AND pv.is_available = 1
    WHERE p.id = ? AND p.is_available = 1
    GROUP BY p.id
    LIMIT 1
");
$stmt->execute([$productId]);
$product = $stmt->fetch();
if (!$product) {
    if ($isAjax) {
        cartResponse(404, ['success' => false, 'message' => 'Menu tidak tersedia.']);
    }
    $_SESSION['cart_error'] = 'Produk tidak tersedia.';
    header('Location: menu.php');
    exit;
}

$productCartQuantity = (int) ($_SESSION['cart'][$productId] ?? 0);

if (array_key_exists('variant_id', $_POST)) {
    $variantId = filter_var($_POST['variant_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if (!$variantId) {
        if ($isAjax) {
            cartResponse(422, ['success' => false, 'message' => 'Varian produk tidak valid.']);
        }
        $_SESSION['cart_error'] = 'Varian produk tidak valid.';
        header('Location: product.php?id=' . $productId);
        exit;
    }

    $variantQuery = $pdo->prepare("
        SELECT id, name, price
        FROM product_variants
        WHERE id = ? AND product_id = ? AND is_available = 1
        LIMIT 1
    ");
    $variantQuery->execute([$variantId, $productId]);
    $variant = $variantQuery->fetch();
    if (!$variant || (float) $variant['price'] <= 0) {
        if ($isAjax) {
            cartResponse(422, ['success' => false, 'message' => 'Varian tidak tersedia atau harganya belum ditetapkan.']);
        }
        $_SESSION['cart_error'] = 'Varian tidak tersedia atau harganya belum ditetapkan.';
        header('Location: product.php?id=' . $productId);
        exit;
    }

    $currentQuantity = $productCartQuantity
        + (int) (customerVariantCartUsage($pdo)[$productId] ?? 0)
        + (int) (customerPromoCartUsage($pdo)[$productId] ?? 0);
    $availableStock = $product['stock'] === null ? 0 : (int) $product['stock'];
    if ($quantity > $availableStock - $currentQuantity) {
        if ($isAjax) {
            cartResponse(409, ['success' => false, 'message' => 'Stok menu tidak mencukupi untuk jumlah yang diminta.']);
        }
        $_SESSION['cart_error'] = 'Stok menu tidak mencukupi untuk jumlah yang diminta.';
        header('Location: product.php?id=' . $productId);
        exit;
    }

    if (!isset($_SESSION['variant_cart'])) {
        $_SESSION['variant_cart'] = [];
    }
    $_SESSION['variant_cart'][$variantId] = (int) ($_SESSION['variant_cart'][$variantId] ?? 0) + $quantity;
    if ($isAjax) {
        cartResponse(200, [
            'success' => true,
            'cart_count' => array_sum($_SESSION['cart'] ?? []) + array_sum($_SESSION['variant_cart']),
            'remaining_stock' => max(0, $availableStock - ($currentQuantity + $quantity)),
            'message' => 'Berhasil ditambahkan ke keranjang',
        ]);
    }
    header('Location: cart.php');
    exit;
}

if ((int) $product['variant_count'] > 0) {
    $message = 'Pilih varian menu sebelum menambahkannya ke keranjang.';
    if ($isAjax) {
        cartResponse(422, ['success' => false, 'message' => $message, 'detail_url' => 'product.php?id=' . $productId]);
    }
    $_SESSION['cart_error'] = $message;
    header('Location: product.php?id=' . $productId);
    exit;
}

if ($product['base_price'] === null || (float) $product['base_price'] <= 0) {
    if ($isAjax) {
        cartResponse(422, ['success' => false, 'message' => 'Harga menu belum tersedia.']);
    }
    $_SESSION['cart_error'] = 'Harga menu belum tersedia.';
    header('Location: product.php?id=' . $productId);
    exit;
}

$currentQuantity = (int) ($_SESSION['cart'][$productId] ?? 0)
    + (int) (customerVariantCartUsage($pdo)[$productId] ?? 0)
    + (int) (customerPromoCartUsage($pdo)[$productId] ?? 0);
$availableStock = $product['stock'] === null ? 0 : (int) $product['stock'];
if ($quantity > $availableStock - $currentQuantity) {
    $message = 'Stok menu tidak mencukupi untuk jumlah yang diminta.';
    if ($isAjax) {
        cartResponse(409, ['success' => false, 'message' => $message]);
    }
    $_SESSION['cart_error'] = $message;
    header('Location: cart.php');
    exit;
}

if (!isset($_SESSION['cart'])) {
    $_SESSION['cart'] = [];
}
$_SESSION['cart'][$productId] = $productCartQuantity + $quantity;

if ($isAjax) {
    cartResponse(200, [
        'success' => true,
        'cart_count' => array_sum($_SESSION['cart'] ?? []) + array_sum($_SESSION['variant_cart'] ?? []),
        'remaining_stock' => max(0, $availableStock - ($currentQuantity + $quantity)),
        'message' => 'Berhasil ditambahkan ke keranjang',
    ]);
}

header('Location: cart.php');
exit;
