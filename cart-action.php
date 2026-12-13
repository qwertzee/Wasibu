<?php

session_start();

require 'config/database.php';
require_once 'config/customer.php';
require_once 'config/promos.php';


/*
|--------------------------------------------------------------------------
| Pastikan request POST
|--------------------------------------------------------------------------
*/

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: cart.php');
    exit;
}

if (!customerCsrfValidate($_POST['csrf_token'] ?? null)) {
    $_SESSION['cart_error'] = 'Sesi keranjang tidak valid. Silakan coba lagi.';
    header('Location: cart.php');
    exit;
}


/*
|--------------------------------------------------------------------------
| Ambil action
|--------------------------------------------------------------------------
*/

$action = $_POST['action'] ?? '';

$productId = isset($_POST['product_id'])
    ? (int) $_POST['product_id']
    : 0;
$variantId = isset($_POST['variant_id']) ? (int) $_POST['variant_id'] : 0;
$promoId = isset($_POST['promo_id']) ? (int) $_POST['promo_id'] : 0;


/*
|--------------------------------------------------------------------------
| Pastikan cart tersedia
|--------------------------------------------------------------------------
*/

if (!isset($_SESSION['cart'])) {
    $_SESSION['cart'] = [];
}
if (!isset($_SESSION['variant_cart'])) {
    $_SESSION['variant_cart'] = [];
}

if ($promoId > 0 && in_array($action, ['increase_promo', 'decrease_promo', 'remove_promo'], true)) {
    if (!isset($_SESSION['promo_cart'])) {
        $_SESSION['promo_cart'] = [];
    }
    $current = (int) ($_SESSION['promo_cart'][$promoId] ?? 0);

    if ($action === 'increase_promo') {
        $next = $current + 1;
        $promoUsageByProduct = customerPromoCartUsage($pdo);
        $variantUsageByProduct = customerVariantCartUsage($pdo);
        $linkedStmt = $pdo->prepare("
            SELECT pp.product_id, pp.quantity, p.name, p.stock, p.is_available
            FROM promo_products pp
            INNER JOIN products p ON p.id = pp.product_id
            WHERE pp.promo_id = ?
        ");
        $linkedStmt->execute([$promoId]);
        foreach ($linkedStmt->fetchAll() as $linked) {
            $productId = (int) $linked['product_id'];
            $componentQuantity = (int) $linked['quantity'];
            $otherPromoQuantity = (int) ($promoUsageByProduct[$productId] ?? 0)
                - ($current * $componentQuantity);
            $required = (int) ($_SESSION['cart'][$productId] ?? 0)
                + (int) ($variantUsageByProduct[$productId] ?? 0)
                + $otherPromoQuantity
                + ($next * $componentQuantity);
            if ((int) $linked['is_available'] !== 1 || $linked['stock'] === null || $required > (int) $linked['stock']) {
                $_SESSION['cart_error'] = 'Stok komponen promo tidak mencukupi.';
                header('Location: cart.php');
                exit;
            }
        }
        $_SESSION['promo_cart'][$promoId] = $next;
    } elseif ($action === 'decrease_promo' && $current > 1) {
        $_SESSION['promo_cart'][$promoId] = $current - 1;
    } elseif ($action === 'remove_promo') {
        unset($_SESSION['promo_cart'][$promoId]);
    }
    header('Location: cart.php');
    exit;
}

if ($variantId > 0 && in_array($action, ['increase_variant', 'decrease_variant', 'remove_variant'], true)) {
    $variantStmt = $pdo->prepare("
        SELECT pv.id, pv.product_id, p.stock, p.is_available
        FROM product_variants pv
        INNER JOIN products p ON p.id = pv.product_id
        WHERE pv.id = ? AND pv.is_available = 1
        LIMIT 1
    ");
    $variantStmt->execute([$variantId]);
    $variant = $variantStmt->fetch();
    $currentVariantQuantity = (int) ($_SESSION['variant_cart'][$variantId] ?? 0);

    if (!$variant || $currentVariantQuantity < 1) {
        unset($_SESSION['variant_cart'][$variantId]);
        $_SESSION['cart_error'] = 'Varian produk tidak tersedia.';
        header('Location: cart.php');
        exit;
    }

    if ($action === 'increase_variant') {
        $inCart = (int) ($_SESSION['cart'][(int) $variant['product_id']] ?? 0)
            + (int) (customerVariantCartUsage($pdo)[(int) $variant['product_id']] ?? 0)
            + (int) (customerPromoCartUsage($pdo)[(int) $variant['product_id']] ?? 0);
        if ((int) $variant['is_available'] !== 1 || $variant['stock'] === null || $inCart >= (int) $variant['stock']) {
            $_SESSION['cart_error'] = 'Stok menu tidak mencukupi.';
            header('Location: cart.php');
            exit;
        }
        $_SESSION['variant_cart'][$variantId]++;
    } elseif ($action === 'decrease_variant') {
        if ($currentVariantQuantity > 1) {
            $_SESSION['variant_cart'][$variantId]--;
        }
    } else {
        unset($_SESSION['variant_cart'][$variantId]);
    }
    header('Location: cart.php');
    exit;
}


if ($productId > 0 && $action === 'increase') {
    $stockStmt = $pdo->prepare("SELECT stock, is_available FROM products WHERE id = ?");
    $stockStmt->execute([$productId]);
    $product = $stockStmt->fetch();

    if (!$product || (int) $product['is_available'] !== 1) {
        $_SESSION['cart_error'] = 'Produk tidak tersedia.';
        header('Location: cart.php');
        exit;
    }

    $inCart = (int) ($_SESSION['cart'][$productId] ?? 0)
        + (int) (customerVariantCartUsage($pdo)[$productId] ?? 0)
        + (int) (customerPromoCartUsage($pdo)[$productId] ?? 0);
    if ((int) ($product['stock'] ?? 0) <= $inCart) {
        $_SESSION['cart_error'] = 'Jumlah produk di keranjang sudah mencapai stok yang tersedia.';
        header('Location: cart.php');
        exit;
    }
}


/*
|--------------------------------------------------------------------------
| Tambah quantity
|--------------------------------------------------------------------------
*/

if ($action === 'increase') {

    if (isset($_SESSION['cart'][$productId])) {
        $_SESSION['cart'][$productId]++;
    }

}


/*
|--------------------------------------------------------------------------
| Kurangi quantity
|--------------------------------------------------------------------------
*/

elseif ($action === 'decrease') {

    if (isset($_SESSION['cart'][$productId])) {

        if ($_SESSION['cart'][$productId] > 1) {

            $_SESSION['cart'][$productId]--;

        }

    }

}


/*
|--------------------------------------------------------------------------
| Batal / hapus satu produk
|--------------------------------------------------------------------------
*/

elseif ($action === 'remove') {

    if (isset($_SESSION['cart'][$productId])) {
        unset($_SESSION['cart'][$productId]);
    }

}


/*
|--------------------------------------------------------------------------
| Kosongkan seluruh keranjang
|--------------------------------------------------------------------------
*/

elseif ($action === 'clear') {

    $_SESSION['cart'] = [];
    $_SESSION['variant_cart'] = [];
    $_SESSION['promo_cart'] = [];

}


header('Location: cart.php');
exit;