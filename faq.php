<?php
require_once 'config/navigation.php';
$questions = [
    'Bagaimana cara memesan makanan?' => 'Buka Menu, pilih jumlah untuk menu yang tidak memerlukan pilihan varian, lalu tekan ikon keranjang. Periksa keranjang, lengkapi data pembeli, pilih QRIS atau tunai di kasir, dan lanjutkan proses pemesanan.',
    'Apakah saya dapat memesan tanpa akun?' => 'Ya. Pemesanan reguler dan checkout tamu dapat digunakan tanpa login. Isi nama dan nomor HP pada checkout.',
    'Bagaimana cara login atau mendaftar?' => 'Gunakan ikon profil untuk membuka Login atau Daftar. Pendaftaran memerlukan username dan password; nomor HP bersifat opsional.',
    'Siapa yang dapat menggunakan Wishlist?' => 'Wishlist hanya tersedia bagi customer yang login. Tekan ikon hati untuk menyimpan atau menghapus menu favorit; menu tersimpan pada akun.',
    'Metode pembayaran apa yang tersedia?' => 'Checkout menyediakan QRIS dan Tunai di Kasir. Ikuti petunjuk pembayaran yang ditampilkan setelah pesanan dibuat.',
    'Bagaimana cara menggunakan promo?' => 'Buka halaman Promo Harian atau Paket Hemat, periksa keterangan dan ketentuan promo yang tampil, lalu tambahkan paket yang tersedia ke keranjang.',
    'Bagaimana cara melihat status pesanan?' => 'Buka Pesanan Saya untuk melihat pesanan yang terhubung dengan akun atau sesi customer yang sedang digunakan.',
    'Bagaimana menghubungi WASIBU jika ada masalah pesanan?' => 'Hubungi WASIBU melalui telepon/WhatsApp di +62 852-1189-4007 atau Instagram @wasibu.cafe.'
];
?>
<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Pertanyaan yang Sering Diajukan - WASIBU</title>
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
    <h1 class="h2 fw-bold mt-3 mb-4">Pertanyaan yang Sering Diajukan</h1>
    <div class="customer-faq-list">
        <?php foreach ($questions as $question => $answer): ?>
            <details class="customer-faq-item">
                <summary><?= htmlspecialchars($question, ENT_QUOTES, 'UTF-8') ?></summary>
                <p><?= htmlspecialchars($answer, ENT_QUOTES, 'UTF-8') ?></p>
            </details>
        <?php endforeach; ?>
    </div>
</main>
<?php require __DIR__ . '/config/customer-footer.php'; ?>
<script src="assets/js/app.js?v=<?= filemtime(__DIR__ . '/assets/js/app.js') ?>"></script>
</body>
</html>
