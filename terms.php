<?php
require_once 'config/navigation.php';
$sections = [
    'Penggunaan website' => 'Website WASIBU menyediakan informasi menu, promo, keranjang, dan pemesanan. Gunakan fitur secara wajar dan berikan data yang benar saat membuat pesanan.',
    'Akun customer' => 'Customer bertanggung jawab menjaga username dan password akun. Pemesanan tetap dapat dilakukan sebagai tamu tanpa membuat akun.',
    'Proses pemesanan' => 'Pesanan dibuat setelah customer mengirim data checkout dan memilih metode pembayaran yang tersedia. Periksa kembali isi keranjang serta informasi pembeli sebelum melanjutkan.',
    'Ketersediaan produk dan stok' => 'Produk dan stok dapat berubah. Jika menu tidak tersedia atau stok tidak mencukupi, website akan meminta customer memperbarui keranjang atau memilih menu lain.',
    'Pembayaran' => 'Metode pembayaran yang tersedia pada checkout adalah QRIS dan Tunai di Kasir. Ikuti informasi yang ditampilkan pada alur pembayaran.',
    'Harga dan promo' => 'Harga yang berlaku adalah harga yang ditampilkan pada menu/keranjang saat pemesanan diproses. Promo mengikuti keterangan dan ketentuan yang ditampilkan pada halaman promo.',
    'Pembatalan dan masalah pesanan' => 'Ketentuan pembatalan dan penanganan situasi khusus mengikuti konfirmasi pihak WASIBU. Untuk pertanyaan atau kendala pesanan, hubungi WASIBU sebelum mengambil tindakan.',
    'Hak kekayaan intelektual' => 'Nama, logo, desain, teks, foto, dan materi visual WASIBU tetap menjadi milik WASIBU atau pemilik hak yang bekerja sama dengannya. Penggunaan ulang materi website di luar penggunaan wajar tidak diperbolehkan tanpa izin.',
    'Batasan tanggung jawab' => 'WASIBU berusaha menampilkan informasi menu, harga, promo, dan status pesanan secara akurat. Gangguan teknis, keterlambatan, atau perubahan ketersediaan dapat terjadi; kecuali kewajiban yang tidak dapat dibatasi oleh hukum yang berlaku, tanggung jawab dibatasi pada penanganan pesanan yang bersangkutan.',
    'Kontak WASIBU' => 'Hubungi +62 852-1189-4007 atau Instagram @wasibu.cafe untuk meminta informasi lebih lanjut.'
];
?>
<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Syarat &amp; Ketentuan - WASIBU</title>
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
    <h1 class="h2 fw-bold mt-3 mb-4">Syarat &amp; Ketentuan</h1>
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
