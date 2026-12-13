<?php
require_once 'config/navigation.php';
$sections = [
    'Data akun customer' => 'Saat customer mendaftar, website menyimpan username, hash password, dan nomor HP bila diberikan. Nama akun saat ini menggunakan username.',
    'Data pemesanan dan kontak' => 'Nama pembeli, nomor HP, isi pesanan, pembayaran, dan status pesanan digunakan untuk membuat serta mengelola transaksi dan menghubungi customer bila diperlukan.',
    'Penggunaan data' => 'Informasi tersebut digunakan untuk autentikasi akun, pemrosesan pemesanan, penanganan transaksi, dan tampilan riwayat pesanan.',
    'Session dan cookies' => 'Website menggunakan session untuk menjaga status login, keranjang, dan proses pemesanan. Cookie guest digunakan untuk mengenali pesanan tamu di sesi browser yang sama.',
    'Riwayat transaksi dan Wishlist' => 'Riwayat transaksi disimpan pada database website. Wishlist disimpan berdasarkan akun customer setelah fitur database Wishlist tersedia; Wishlist tidak dibuat untuk guest.',
    'Perlindungan data akun' => 'Akses akun memerlukan username dan password. Jaga kerahasiaan kredensial dan logout setelah menggunakan perangkat bersama. Website tidak menyatakan penghapusan data otomatis.',
    'Koreksi atau penghapusan data' => 'Untuk meminta koreksi atau membahas penghapusan data pribadi, hubungi WASIBU melalui +62 852-1189-4007 atau Instagram @wasibu.cafe. Permintaan akan ditangani oleh pihak WASIBU.'
];
?>
<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Kebijakan Privasi - WASIBU</title>
    <link href="assets/vendor/bootstrap/css/bootstrap.min.css" rel="stylesheet">
    <link href="assets/vendor/bootstrap-icons/bootstrap-icons.css" rel="stylesheet">
    <link rel="stylesheet" href="assets/css/style.css?v=<?= filemtime(__DIR__ . '/assets/css/style.css') ?>">
</head>
<body class="customer-app">
<nav class="navbar customer-navbar" aria-label="Navigasi customer WASIBU">
    <div class="container customer-navbar-inner">
        <?= wasibuLogoLink('customer-navbar-brand') ?>
        <div class="customer-nav-track">
            <nav class="customer-nav-links" aria-label="Menu utama">
                <a href="index.php" data-customer-nav="home">Beranda</a><a href="menu.php" data-customer-nav="menu">Menu</a>
                <a href="index.php#tentang" data-customer-nav="about">Tentang Kami</a><a href="index.php#kontak" data-customer-nav="contact">Kontak</a>
            </nav>
            <nav class="customer-nav-actions" aria-label="Akun dan keranjang"><?= wasibuCustomerNavActions() ?></nav>
        </div>
    </div>
    <?= wasibuCustomerMobileNavbar() ?>
</nav>
<main class="container py-5 customer-info-page">
    <a href="index.php" class="customer-info-back">← Kembali ke Beranda</a>
    <h1 class="h2 fw-bold mt-3 mb-4">Kebijakan Privasi</h1>
    <div class="customer-policy-content">
        <?php foreach ($sections as $title => $text): ?>
            <section><h2><?= htmlspecialchars($title, ENT_QUOTES, 'UTF-8') ?></h2><p><?= htmlspecialchars($text, ENT_QUOTES, 'UTF-8') ?></p></section>
        <?php endforeach; ?>
    </div>
</main>
<?php require __DIR__ . '/config/customer-footer.php'; ?>
<script src="assets/js/app.js?v=<?= filemtime(__DIR__ . '/assets/js/app.js') ?>"></script>
</body>
</html>
