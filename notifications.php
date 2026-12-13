<?php

session_start();

require_once __DIR__ . '/config/navigation.php';
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/action03.php';

if (empty($_SESSION['customer_id'])) {
    header('Location: login.php');
    exit;
}

$customerId = (int) $_SESSION['customer_id'];
$ready = !in_array('customer_notifications', action03MissingTables($pdo, ['customer_notifications']), true);
$message = '';
$error = '';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!action03CsrfValid('customer', $_POST['csrf_token'] ?? null)) {
        $error = 'Sesi formulir tidak valid.';
    } elseif (!$ready) {
        $error = 'Notifikasi menunggu instalasi action-03-migration.sql.';
    } else {
        $notificationId = filter_var($_POST['notification_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (($_POST['action'] ?? '') === 'mark_all') {
            $stmt = $pdo->prepare('UPDATE customer_notifications SET read_at = NOW() WHERE customer_id = ? AND read_at IS NULL');
            $stmt->execute([$customerId]);
            $message = 'Semua notifikasi ditandai telah dibaca.';
        } elseif (($_POST['action'] ?? '') === 'mark_read' && $notificationId) {
            $stmt = $pdo->prepare('UPDATE customer_notifications SET read_at = NOW() WHERE id = ? AND customer_id = ? AND read_at IS NULL');
            $stmt->execute([(int) $notificationId, $customerId]);
            $message = 'Notifikasi diperbarui.';
        } else {
            $error = 'Aksi notifikasi tidak valid.';
        }
    }
}

$notifications = [];
$unreadCount = 0;
if ($ready) {
    $countStmt = $pdo->prepare('SELECT COUNT(*) FROM customer_notifications WHERE customer_id = ? AND read_at IS NULL');
    $countStmt->execute([$customerId]);
    $unreadCount = (int) $countStmt->fetchColumn();
    $listStmt = $pdo->prepare('SELECT id, notification_type, title, body, target_url, read_at, created_at FROM customer_notifications WHERE customer_id = ? ORDER BY created_at DESC, id DESC LIMIT 100');
    $listStmt->execute([$customerId]);
    $notifications = $listStmt->fetchAll();
}

?>
<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Notifikasi - WASIBU</title>
    <link href="assets/vendor/bootstrap/css/bootstrap.min.css" rel="stylesheet">
    <link href="assets/vendor/bootstrap-icons/bootstrap-icons.css" rel="stylesheet">
    <link rel="stylesheet" href="assets/css/style.css">
    <link rel="stylesheet" href="assets/css/action-03.css">
</head>
<body class="customer-app customer-action03">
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
<main class="container py-5 a03-main">
    <div class="a03-content">
        <h1 class="h2 fw-bold">Notifikasi</h1>
        <p class="text-secondary">Kabar pesanan, komplain, dan poin Wasibu Rewards.</p>
        <?php if ($message): ?><div class="alert alert-success" role="status"><?= action03Esc($message) ?></div><?php endif; ?>
        <?php if ($error): ?><div class="alert alert-danger" role="alert"><?= action03Esc($error) ?></div><?php endif; ?>
        <?php if (!$ready): ?>
            <div class="alert alert-warning">Notifikasi menunggu instalasi <code>action-03-migration.sql</code>.</div>
        <?php else: ?>
            <div class="d-flex justify-content-between align-items-center gap-3 flex-wrap mb-3">
                <span class="text-secondary"><?= $unreadCount ?> belum dibaca</span>
                <?php if ($unreadCount > 0): ?>
                    <form method="post">
                        <input type="hidden" name="csrf_token" value="<?= action03Esc(action03CsrfToken('customer')) ?>">
                        <input type="hidden" name="action" value="mark_all">
                        <button class="btn btn-outline-dark rounded-pill" type="submit">Tandai semua dibaca</button>
                    </form>
                <?php endif; ?>
            </div>
            <?php if (!$notifications): ?>
                <div class="card border-0 shadow-sm rounded-4"><div class="card-body p-4 text-secondary">Belum ada notifikasi.</div></div>
            <?php else: ?>
                <div class="d-grid gap-3">
                    <?php foreach ($notifications as $notification): ?>
                        <article class="card border-0 shadow-sm rounded-4 <?= $notification['read_at'] === null ? 'a03-unread' : '' ?>">
                            <div class="card-body p-4 d-flex justify-content-between gap-3 flex-wrap">
                                <div>
                                    <h2 class="h5 fw-bold mb-1"><?= action03Esc($notification['title']) ?></h2>
                                    <p class="mb-2"><?= action03Esc($notification['body']) ?></p>
                                    <small class="text-secondary"><?= action03Esc(action03Date($notification['created_at'])) ?><?= $notification['read_at'] === null ? ' · Belum dibaca' : ' · Dibaca' ?></small>
                                    <div class="mt-2"><a href="<?= action03Esc(wasibuUrl($notification['target_url'])) ?>">Lihat detail</a></div>
                                </div>
                                <?php if ($notification['read_at'] === null): ?>
                                    <form method="post" class="align-self-center">
                                        <input type="hidden" name="csrf_token" value="<?= action03Esc(action03CsrfToken('customer')) ?>">
                                        <input type="hidden" name="action" value="mark_read">
                                        <input type="hidden" name="notification_id" value="<?= (int) $notification['id'] ?>">
                                        <button class="btn btn-sm btn-outline-secondary rounded-pill" type="submit">Tandai dibaca</button>
                                    </form>
                                <?php endif; ?>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</main>
<?php require __DIR__ . '/config/customer-footer.php'; ?>
</body>
</html>
