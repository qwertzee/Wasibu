<?php
require_once 'config/navigation.php';
require_once 'config/customer.php';
require 'config/database.php';

if (empty($_SESSION['customer_id'])) {
    header('Location: login.php');
    exit;
}

$wishlistReady = customerWishlistSchemaReady($pdo);
$variantCartUsageByProduct = customerVariantCartUsage($pdo);
$promoCartUsageByProduct = customerPromoCartUsage($pdo);
$products = [];
$wishlistProductIds = [];
if ($wishlistReady) {
    $query = $pdo->prepare("
        SELECT p.*, c.name AS category_name, COUNT(pv.id) AS variant_count,
               MIN(pv.price) AS min_variant_price, MAX(pv.price) AS max_variant_price
        FROM customer_wishlist w
        INNER JOIN products p ON p.id = w.product_id
        LEFT JOIN categories c ON c.id = p.category_id
        LEFT JOIN product_variants pv ON pv.product_id = p.id AND pv.is_available = 1
        WHERE w.customer_id = ?
        GROUP BY p.id
        ORDER BY w.created_at DESC
    ");
    $query->execute([(int) $_SESSION['customer_id']]);
    $products = $query->fetchAll();
    $wishlistProductIds = array_map('intval', array_column($products, 'id'));
}
?>
<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Menu Favorit Saya - WASIBU</title>
    <link href="assets/vendor/bootstrap/css/bootstrap.min.css" rel="stylesheet">
    <link href="assets/vendor/bootstrap-icons/bootstrap-icons.css" rel="stylesheet">
    <link rel="stylesheet" href="assets/css/style.css?v=<?= filemtime(__DIR__ . '/assets/css/style.css') ?>">
    <link rel="stylesheet" href="assets/css/action-04.css">
</head>
<body class="customer-app">
<nav class="navbar customer-navbar" aria-label="Navigasi customer WASIBU">
    <div class="container customer-navbar-inner">
        <?= wasibuLogoLink('customer-navbar-brand') ?>
        <div class="customer-nav-track">
            <nav class="customer-nav-links" aria-label="Menu utama">
                <a href="index.php" data-customer-nav="home">Beranda</a>
                <a href="menu.php" data-customer-nav="menu">Menu</a>
                <a href="index.php#tentang" data-customer-nav="about">Tentang Kami</a>
                <a href="index.php#kontak" data-customer-nav="contact">Kontak</a>
            </nav>
            <nav class="customer-nav-actions" aria-label="Akun dan keranjang"><?= wasibuCustomerNavActions() ?></nav>
        </div>
    </div>
    <?= wasibuCustomerMobileNavbar() ?>
</nav>
<main class="container py-5">
    <a href="index.php" class="text-decoration-none text-secondary d-inline-block mb-3">← Kembali ke Beranda</a>
    <h1 class="h2 fw-bold mb-4">Menu Favorit Saya</h1>
    <?php if (!$wishlistReady): ?>
        <div class="customer-empty-state">
            <p class="mb-2">Wishlist belum tersedia karena migration database belum dijalankan.</p>
            <a href="menu.php" class="btn btn-dark">Lihat Menu</a>
        </div>
    <?php elseif (!$products): ?>
        <div class="customer-empty-state">
            <i class="bi bi-heart fs-1" aria-hidden="true"></i>
            <h2 class="h5 mt-3">Belum ada menu favorit</h2>
            <p class="text-secondary">Simpan menu dengan menekan ikon hati.</p>
            <a href="menu.php" class="btn btn-dark">Jelajahi Menu</a>
        </div>
    <?php else: ?>
        <div class="row g-3 g-lg-4 customer-product-grid">
            <?php foreach ($products as $product): ?>
                <div class="col-6 col-md-4 col-lg-3"><?php include __DIR__ . '/components/customer-product-card.php'; ?></div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</main>
<?php require __DIR__ . '/config/customer-footer.php'; ?>
<div class="customer-action-toast" role="status" aria-live="polite" data-customer-toast></div>
<script src="assets/js/app.js?v=<?= filemtime(__DIR__ . '/assets/js/app.js') ?>"></script>
</body>
</html>
