<?php
session_start();
require_once 'config/navigation.php';
require 'config/database.php';

$articles = [];
$ready = false;
try {
    $ready = (bool) $pdo->query("SHOW TABLES LIKE 'articles'")->fetchColumn();
    if ($ready) {
        $stmt = $pdo->prepare("
            SELECT id, title, slug, category, excerpt, thumbnail, published_at
            FROM articles
            WHERE status = 'published' AND published_at IS NOT NULL
            ORDER BY published_at DESC, id DESC
        ");
        $stmt->execute();
        $articles = $stmt->fetchAll();
    }
} catch (PDOException $exception) {
    $ready = false;
}
?>
<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title>Cerita Wasibu</title>
    <link href="assets/vendor/bootstrap/css/bootstrap.min.css" rel="stylesheet">
    <link href="assets/vendor/bootstrap-icons/bootstrap-icons.css" rel="stylesheet">
    <link rel="stylesheet" href="assets/css/style.css?v=<?= filemtime(__DIR__ . '/assets/css/style.css') ?>">
    <link rel="stylesheet" href="assets/css/articles.css?v=<?= filemtime(__DIR__ . '/assets/css/articles.css') ?>">
</head>
<body class="customer-app article-layout">
<nav class="navbar customer-navbar" aria-label="Navigasi customer WASIBU">
    <div class="container customer-navbar-inner">
        <?= wasibuLogoLink('customer-navbar-brand') ?>
        <div class="customer-nav-track">
            <nav class="customer-nav-links" aria-label="Menu utama">
                <a href="index.php">Beranda</a>
                <a href="index.php#tentang">Tentang Kami</a>
                <a href="index.php#kontak">Kontak</a>
                <a href="menu.php">Menu</a>
            </nav>
            <nav class="customer-nav-actions" aria-label="Akun dan keranjang"><?= wasibuCustomerNavActions() ?></nav>
        </div>
    </div>
    <?= wasibuCustomerMobileNavbar() ?>
</nav>
<main class="container py-5 customer-article-page">
    <span class="wasibu-eyebrow">Kabar dari Wasibu</span>
    <h1 class="customer-article-list-title">Cerita Wasibu</h1>
    <?php if (!$ready): ?>
        <p class="customer-empty-state">Fitur artikel belum siap. Jalankan migration Action 02 terlebih dahulu.</p>
    <?php elseif (!$articles): ?>
        <p class="customer-empty-state">Belum ada artikel yang dipublikasikan.</p>
    <?php else: ?>
        <div class="row g-4">
            <?php foreach ($articles as $article): ?>
                <div class="col-12 col-md-6 col-lg-4">
                    <article class="customer-story-card">
                        <?php if (!empty($article['thumbnail'])): ?>
                            <img src="<?= htmlspecialchars($article['thumbnail'], ENT_QUOTES, 'UTF-8') ?>" alt="<?= htmlspecialchars($article['title'], ENT_QUOTES, 'UTF-8') ?>" loading="lazy">
                        <?php else: ?>
                            <div class="customer-story-placeholder" aria-hidden="true"><i class="bi bi-journal-text"></i></div>
                        <?php endif; ?>
                        <div class="customer-story-body">
                            <span class="product-category"><?= htmlspecialchars($article['category'], ENT_QUOTES, 'UTF-8') ?></span>
                            <h2><?= htmlspecialchars($article['title'], ENT_QUOTES, 'UTF-8') ?></h2>
                            <time datetime="<?= htmlspecialchars((string) $article['published_at'], ENT_QUOTES, 'UTF-8') ?>">
                                <?= date('d M Y, H:i', strtotime((string) $article['published_at'])) ?> WIB
                            </time>
                            <p><?= htmlspecialchars((string) $article['excerpt'], ENT_QUOTES, 'UTF-8') ?></p>
                            <a href="article.php?slug=<?= urlencode((string) $article['slug']) ?>" class="customer-story-link">Baca Selengkapnya <i class="bi bi-arrow-right" aria-hidden="true"></i></a>
                        </div>
                    </article>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</main>
<?php require __DIR__ . '/config/customer-footer.php'; ?>
<script src="assets/js/app.js?v=<?= filemtime(__DIR__ . '/assets/js/app.js') ?>"></script>
</body>
</html>
