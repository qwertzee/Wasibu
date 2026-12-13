<?php
$cardProductId = (int) $product['id'];
$cardStock = $product['stock'] === null ? 0 : (int) $product['stock'];
$cardInCart = (int) ($_SESSION['cart'][$cardProductId] ?? 0)
    + (int) ($variantCartUsageByProduct[$cardProductId] ?? 0)
    + (int) ($promoCartUsageByProduct[$cardProductId] ?? 0);
$cardRemainingStock = max(0, $cardStock - $cardInCart);
$cardOutOfStock = (int) ($product['is_available'] ?? 1) !== 1 || $cardStock < 1;
$cardCartLimitReached = !$cardOutOfStock && $cardRemainingStock < 1;
$cardNeedsVariant = (int) ($product['variant_count'] ?? 0) > 0;
$cardVariants = $cardNeedsVariant ? customerAvailableVariants($pdo, $cardProductId) : [];
$cardNeedsVariantSelector = count($cardVariants) > 1;
$cardSelectedVariant = count($cardVariants) === 1 ? $cardVariants[0] : null;
$cardImage = !empty($product['image'])
    ? 'assets/images/products/' . $product['image']
    : 'assets/images/products/' . $product['slug'] . '.jpg';
$cardWishlisted = in_array($cardProductId, $wishlistProductIds ?? [], true);
$cardDescription = trim((string) ($product['description'] ?? ''));
?>
<article class="card product-card customer-product-card h-100 <?= $cardOutOfStock ? 'is-stock-out' : '' ?>" data-product-id="<?= $cardProductId ?>" data-stock="<?= $cardRemainingStock ?>">
    <div class="product-media">
        <?php if (is_file(__DIR__ . '/../' . $cardImage)): ?>
            <img src="<?= htmlspecialchars($cardImage, ENT_QUOTES, 'UTF-8') ?>" class="product-image" alt="<?= htmlspecialchars($product['name'], ENT_QUOTES, 'UTF-8') ?>" loading="lazy">
        <?php else: ?>
            <div class="product-placeholder" aria-hidden="true"><i class="bi bi-cup-hot"></i></div>
        <?php endif; ?>
        <?php if ((int) ($product['is_featured'] ?? 0) === 1): ?>
            <span class="customer-favorite-badge">Favorit</span>
        <?php endif; ?>
        <button type="button" class="customer-wishlist-toggle <?= $cardWishlisted ? 'is-wishlisted' : '' ?>"
            data-wishlist-toggle data-product-id="<?= $cardProductId ?>" data-csrf-token="<?= htmlspecialchars(customerCsrfToken(), ENT_QUOTES, 'UTF-8') ?>"
            aria-label="<?= $cardWishlisted ? 'Hapus dari' : 'Simpan ke' ?> Menu Favorit Saya"
            aria-pressed="<?= $cardWishlisted ? 'true' : 'false' ?>">
            <i class="bi <?= $cardWishlisted ? 'bi-heart-fill' : 'bi-heart' ?>" aria-hidden="true"></i>
        </button>
    </div>
    <div class="card-body d-flex flex-column">
        <span class="product-category"><?= htmlspecialchars($product['category_name'] ?? 'Menu', ENT_QUOTES, 'UTF-8') ?></span>
        <h3 class="card-title fw-bold"><?= htmlspecialchars($product['name'], ENT_QUOTES, 'UTF-8') ?></h3>
        <p class="product-description"><?= htmlspecialchars($cardDescription, ENT_QUOTES, 'UTF-8') ?></p>
        <a class="customer-product-detail-link" href="product.php?id=<?= $cardProductId ?>">Lihat Detail</a>

        <?php if ($cardOutOfStock): ?>
            <span class="favorite-stock-badge customer-product-stock-badge">Stok Habis</span>
        <?php elseif ($cardCartLimitReached): ?>
            <span class="customer-product-stock-badge">Batas stok di keranjang</span>
        <?php endif; ?>

        <?php if ($cardNeedsVariantSelector): ?>
            <label class="visually-hidden" for="variant-<?= $cardProductId ?>">Pilih varian <?= htmlspecialchars($product['name'], ENT_QUOTES, 'UTF-8') ?></label>
            <select class="customer-card-variant-select" id="variant-<?= $cardProductId ?>" form="quick-add-<?= $cardProductId ?>" data-card-variant required>
                <option value="" selected disabled>Pilih varian</option>
                <?php foreach ($cardVariants as $variant): ?>
                    <option value="<?= (int) $variant['id'] ?>" data-price="<?= htmlspecialchars((string) $variant['price'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($variant['name'], ENT_QUOTES, 'UTF-8') ?> — Rp<?= number_format((float) $variant['price'], 0, ',', '.') ?></option>
                <?php endforeach; ?>
            </select>
        <?php endif; ?>
        <div class="customer-product-buy-row mt-auto">
            <div class="customer-product-price">
                <?php if ($cardNeedsVariant): ?>
                    <span class="small text-secondary">Mulai dari</span>
                    <strong data-card-price>Rp<?= number_format((float) ($cardSelectedVariant['price'] ?? $product['min_variant_price'] ?? $product['base_price']), 0, ',', '.') ?></strong>
                <?php else: ?>
                    <?php if (!empty($product['compare_at_price']) && (float) $product['compare_at_price'] > (float) $product['base_price']): ?>
                        <del>Rp<?= number_format((float) $product['compare_at_price'], 0, ',', '.') ?></del>
                    <?php endif; ?>
                    <strong>Rp<?= number_format((float) $product['base_price'], 0, ',', '.') ?></strong>
                <?php endif; ?>
            </div>
            <?php if ($cardOutOfStock): ?>
                <div class="customer-product-cart-row">
                    <span class="customer-product-stock-note">Stok Habis</span>
                    <button type="button" class="customer-cart-icon-button" disabled aria-label="Stok habis"><i class="bi bi-cart3" aria-hidden="true"></i></button>
                </div>
            <?php elseif ($cardCartLimitReached): ?>
                <div class="customer-product-cart-row">
                    <span class="customer-product-stock-note">Batas stok di keranjang</span>
                    <button type="button" class="customer-cart-icon-button" disabled aria-label="Jumlah maksimum di keranjang"><i class="bi bi-cart3" aria-hidden="true"></i></button>
                </div>
            <?php else: ?>
                <form class="customer-product-cart-row" id="quick-add-<?= $cardProductId ?>" action="add-to-cart.php" method="post" data-quick-add-form>
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(customerCsrfToken(), ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="product_id" value="<?= $cardProductId ?>">
                    <?php if ($cardSelectedVariant): ?>
                        <input type="hidden" name="variant_id" value="<?= (int) $cardSelectedVariant['id'] ?>" data-variant-value>
                    <?php elseif ($cardNeedsVariantSelector): ?>
                        <input type="hidden" name="variant_id" value="" data-variant-value>
                    <?php endif; ?>
                    <input type="hidden" name="quantity" value="1" data-quantity-value>
                    <div class="customer-quantity-control" aria-label="Jumlah">
                        <button type="button" data-quantity-step="-1" aria-label="Kurangi jumlah">−</button>
                        <output data-quantity-output aria-live="polite">1</output>
                        <button type="button" data-quantity-step="1" aria-label="Tambah jumlah" <?= $cardRemainingStock <= 1 ? 'disabled' : '' ?>>+</button>
                    </div>
                    <button type="submit" class="customer-cart-icon-button" aria-label="Tambah <?= htmlspecialchars($product['name'], ENT_QUOTES, 'UTF-8') ?> ke keranjang">
                        <i class="bi bi-cart3" aria-hidden="true"></i>
                    </button>
                </form>
            <?php endif; ?>
        </div>
    </div>
</article>
