<?php
session_start();
require_once 'config/navigation.php';
require 'config/database.php';

$slug = trim((string) ($_GET['slug'] ?? ''));
$article = null;
if ($slug !== '') {
    try {
        $stmt = $pdo->prepare("
            SELECT title, slug, category, excerpt, content, thumbnail, published_at
            FROM articles
            WHERE slug = ? AND status = 'published' AND published_at IS NOT NULL
            LIMIT 1
        ");
        $stmt->execute([$slug]);
        $article = $stmt->fetch();
    } catch (PDOException $exception) {
        $article = null;
    }
}
http_response_code($article ? 200 : 404);
?>
<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title><?= $article ? htmlspecialchars($article['title'], ENT_QUOTES, 'UTF-8') : 'Artikel tidak ditemukan' ?> - WASIBU</title>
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
<main class="container py-5 customer-article-detail">
    <?php if (!$article): ?>
        <h1>Artikel tidak ditemukan</h1>
        <a href="articles.php">Kembali ke daftar artikel</a>
    <?php else: ?>
        <a href="articles.php" class="customer-info-back">← Kembali ke daftar artikel</a>
        <article class="customer-article-reading">
            <header class="customer-article-heading">
                <span class="product-category"><?= htmlspecialchars($article['category'], ENT_QUOTES, 'UTF-8') ?></span>
                <h1><?= htmlspecialchars($article['title'], ENT_QUOTES, 'UTF-8') ?></h1>
                <time datetime="<?= htmlspecialchars((string) $article['published_at'], ENT_QUOTES, 'UTF-8') ?>">
                    <?= date('d M Y, H:i', strtotime((string) $article['published_at'])) ?> WIB
                </time>
            </header>
            <?php if (!empty($article['thumbnail'])): ?>
                <img class="customer-article-image" src="<?= htmlspecialchars($article['thumbnail'], ENT_QUOTES, 'UTF-8') ?>" alt="<?= htmlspecialchars($article['title'], ENT_QUOTES, 'UTF-8') ?>">
            <?php endif; ?>
            <div class="customer-article-content">
                <?php
                // Render paragraphs and standalone **subheadings** as escaped text, never raw HTML.
                $paragraph = [];
                $flushParagraph = static function () use (&$paragraph): void {
                    if ($paragraph !== []) {
                        echo '<p>' . nl2br(htmlspecialchars(implode("\n", $paragraph), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')) . '</p>';
                        $paragraph = [];
                    }
                };
                foreach (preg_split('/\R/u', (string) $article['content']) ?: [] as $line) {
                    $line = trim($line);
                    if ($line === '') {
                        $flushParagraph();
                    } elseif (preg_match('/^\*\*(.+?)\*\*$/u', $line, $heading)) {
                        $flushParagraph();
                        echo '<h2>' . htmlspecialchars($heading[1], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</h2>';
                    } else {
                        $paragraph[] = $line;
                    }
                }
                $flushParagraph();
                ?>
            </div>
        </article>
    <?php endif; ?>
</main>
<?php require __DIR__ . '/config/customer-footer.php'; ?>
<script src="assets/js/app.js?v=<?= filemtime(__DIR__ . '/assets/js/app.js') ?>"></script>
</body>
</html>
