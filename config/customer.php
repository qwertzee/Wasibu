<?php

require_once __DIR__ . '/database.php';

function customerCsrfToken(): string
{
    if (empty($_SESSION['customer_csrf'])) {
        $_SESSION['customer_csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['customer_csrf'];
}

function customerCsrfValidate(?string $token): bool
{
    return is_string($token)
        && isset($_SESSION['customer_csrf'])
        && hash_equals($_SESSION['customer_csrf'], $token);
}

function customerEnsureGuestToken(): string
{
    $token = $_COOKIE['wasibu_guest'] ?? '';
    if (!is_string($token) || !preg_match('/\A[a-f0-9]{64}\z/D', $token)) {
        $token = bin2hex(random_bytes(32));
        $secure = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
        setcookie('wasibu_guest', $token, [
            'expires' => time() + (365 * 24 * 60 * 60),
            'path' => '/',
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        $_COOKIE['wasibu_guest'] = $token;
    }
    return $token;
}

function customerGuestHash(): string
{
    return hash('sha256', customerEnsureGuestToken());
}

function customerWishlistSchemaReady(PDO $pdo): bool
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }

    try {
        $table = $pdo->query("SHOW TABLES LIKE 'customer_wishlist'");
        $ready = (bool) $table->fetchColumn();
    } catch (PDOException $exception) {
        error_log('Customer Wishlist schema check failed: ' . $exception->getMessage());
        throw $exception;
    }

    return $ready;
}

function customerVariantCartUsage(PDO $pdo): array
{
    $variantCart = $_SESSION['variant_cart'] ?? [];
    if (!$variantCart) {
        return [];
    }

    $quantities = [];
    foreach ($variantCart as $variantId => $quantity) {
        $variantId = filter_var($variantId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $quantity = filter_var($quantity, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($variantId && $quantity) {
            $quantities[$variantId] = $quantity;
        }
    }
    if (!$quantities) {
        return [];
    }

    $placeholders = implode(',', array_fill(0, count($quantities), '?'));
    $stmt = $pdo->prepare("SELECT id, product_id FROM product_variants WHERE id IN ($placeholders)");
    $stmt->execute(array_keys($quantities));
    $rows = [];
    foreach ($stmt->fetchAll() as $variant) {
        $productId = (int) $variant['product_id'];
        $rows[$productId] = ($rows[$productId] ?? 0) + $quantities[(int) $variant['id']];
    }

    return $rows;
}

function customerAvailableVariants(PDO $pdo, int $productId): array
{
    static $cache = [];
    if (isset($cache[$productId])) {
        return $cache[$productId];
    }

    $stmt = $pdo->prepare("
        SELECT id, name, price
        FROM product_variants
        WHERE product_id = ? AND is_available = 1
        ORDER BY sort_order, id
    ");
    $stmt->execute([$productId]);
    $cache[$productId] = $stmt->fetchAll();
    return $cache[$productId];
}

function customerPromoCartUsage(PDO $pdo): array
{
    $promoCart = $_SESSION['promo_cart'] ?? [];
    if (!$promoCart) {
        return [];
    }

    try {
        if (!$pdo->query("SHOW COLUMNS FROM promo_products LIKE 'quantity'")->fetch()) {
            return [];
        }
        $stmt = $pdo->prepare('SELECT product_id, quantity FROM promo_products WHERE promo_id = ?');
        $usage = [];
        foreach ($promoCart as $promoId => $promoQuantity) {
            $promoId = filter_var($promoId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $promoQuantity = filter_var($promoQuantity, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if (!$promoId || !$promoQuantity) {
                continue;
            }
            $stmt->execute([$promoId]);
            foreach ($stmt->fetchAll() as $component) {
                $productId = (int) $component['product_id'];
                $usage[$productId] = ($usage[$productId] ?? 0)
                    + ($promoQuantity * (int) $component['quantity']);
            }
        }
        return $usage;
    } catch (PDOException $exception) {
        if ($exception->getCode() === '42S02') {
            return [];
        }
        error_log('Customer promo stock check failed: ' . $exception->getMessage());
        throw $exception;
    }
}

function customerCartStockError(PDO $pdo): ?string
{
    $requiredByProduct = [];
    foreach ([
        $_SESSION['cart'] ?? [],
        customerVariantCartUsage($pdo),
        customerPromoCartUsage($pdo),
    ] as $usage) {
        foreach ($usage as $productId => $quantity) {
            $productId = filter_var($productId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $quantity = filter_var($quantity, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($productId && $quantity) {
                $requiredByProduct[$productId] = ($requiredByProduct[$productId] ?? 0) + $quantity;
            }
        }
    }
    if (!$requiredByProduct) {
        return null;
    }

    $placeholders = implode(',', array_fill(0, count($requiredByProduct), '?'));
    $stmt = $pdo->prepare("SELECT id, name, stock, is_available FROM products WHERE id IN ($placeholders)");
    $stmt->execute(array_keys($requiredByProduct));
    $products = $stmt->fetchAll();
    if (count($products) !== count($requiredByProduct)) {
        return 'Salah satu menu pada keranjang sudah tidak tersedia.';
    }
    foreach ($products as $product) {
        $productId = (int) $product['id'];
        if (
            (int) $product['is_available'] !== 1
            || $product['stock'] === null
            || $requiredByProduct[$productId] > (int) $product['stock']
        ) {
            return 'Stok ' . $product['name'] . ' berubah atau tidak mencukupi. Periksa kembali keranjang.';
        }
    }

    return null;
}

function customerOrdersColumnsExist(PDO $pdo): bool
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }
    try {
        $columns = $pdo->query("SHOW COLUMNS FROM orders")->fetchAll(PDO::FETCH_COLUMN);
        $ready = in_array('customer_id', $columns, true)
            && in_array('guest_token_hash', $columns, true);
    } catch (Throwable $e) {
        $ready = false;
    }
    return $ready;
}
