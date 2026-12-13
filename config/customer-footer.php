<footer class="wasibu-footer customer-shared-footer">
    <div class="container">
        <div class="row g-4">
            <div class="col-12 col-md-4">
                <?= wasibuLogoLink('customer-footer-brand') ?>
                <h2>Warung Si Bungsu</h2>
                <p>Nikmati makanan dan minuman favoritmu di WASIBU.</p>
            </div>
            <div class="col-6 col-md-4">
                <h3>Jelajahi Wasibu</h3>
                <a href="<?= htmlspecialchars(wasibuUrl('index.php'), ENT_QUOTES, 'UTF-8') ?>">Beranda</a>
                <a href="<?= htmlspecialchars(wasibuUrl('index.php#tentang'), ENT_QUOTES, 'UTF-8') ?>">Tentang Kami</a>
                <a href="<?= htmlspecialchars(wasibuUrl('menu.php'), ENT_QUOTES, 'UTF-8') ?>">Menu</a>
                <a href="<?= htmlspecialchars(wasibuUrl('articles.php'), ENT_QUOTES, 'UTF-8') ?>">Cerita Wasibu</a>
                <a href="<?= htmlspecialchars(wasibuUrl('index.php#kontak'), ENT_QUOTES, 'UTF-8') ?>">Kontak</a>
            </div>
            <div class="col-6 col-md-4">
                <h3>Bantuan Pelanggan</h3>
                <a href="<?= htmlspecialchars(wasibuUrl('faq.php'), ENT_QUOTES, 'UTF-8') ?>">FAQ</a>
                <a href="<?= htmlspecialchars(wasibuUrl('terms.php'), ENT_QUOTES, 'UTF-8') ?>">Syarat &amp; Ketentuan</a>
                <a href="<?= htmlspecialchars(wasibuUrl('privacy.php'), ENT_QUOTES, 'UTF-8') ?>">Kebijakan Privasi</a>
                <a href="tel:+6285211894007">Hubungi Kami: +62 852-1189-4007</a>
                <a href="https://www.instagram.com/wasibu.cafe/" target="_blank" rel="noopener noreferrer">Instagram @wasibu.cafe</a>
            </div>
        </div>
        <p class="customer-footer-copyright mb-0">© <?= date('Y') ?> WASIBU — Warung Si Bungsu</p>
    </div>
</footer>
