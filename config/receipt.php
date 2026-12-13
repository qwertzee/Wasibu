<?php

require_once __DIR__ . '/action03.php';
require_once __DIR__ . '/navigation.php';
require_once __DIR__ . '/receipt-pdf.php';

function action03ReceiptData(PDO $pdo, int $orderId): ?array
{
    $orderStmt = $pdo->prepare("
        SELECT o.*,
            COALESCE(
                (SELECT p.method FROM payments p WHERE p.order_id = o.id ORDER BY p.id DESC LIMIT 1),
                'Tidak diketahui'
            ) AS payment_method
        FROM orders o
        WHERE o.id = ?
        LIMIT 1
    ");
    $orderStmt->execute([$orderId]);
    $order = $orderStmt->fetch();
    if (!$order) {
        return null;
    }

    $itemStmt = $pdo->prepare("
        SELECT id, product_id, variant_id, promo_id, promo_name_snapshot,
               product_name_snapshot, variant_name_snapshot, quantity, unit_price, subtotal, notes
        FROM order_items
        WHERE order_id = ?
        ORDER BY id
    ");
    $itemStmt->execute([$orderId]);

    $refunds = [];
    if (!in_array('refund_records', action03MissingTables($pdo, ['refund_records']), true)) {
        $refundStmt = $pdo->prepare('SELECT amount, reference_no, created_at FROM refund_records WHERE order_id = ? ORDER BY created_at, id');
        $refundStmt->execute([$orderId]);
        $refunds = $refundStmt->fetchAll();
    }

    return ['order' => $order, 'items' => $itemStmt->fetchAll(), 'refunds' => $refunds];
}

function action03SendReceipt(PDO $pdo, int $orderId): void
{
    $data = action03ReceiptData($pdo, $orderId);
    if (!$data || !in_array($data['order']['payment_status'], ['paid', 'refunded'], true)) {
        http_response_code(404);
        echo 'Nota tidak tersedia.';
        exit;
    }

    $logoPath = dirname(__DIR__) . '/assets/images/logo/wasibu.png';
    $pdf = action03BuildReceiptPdf($data['order'], $data['items'], $data['refunds'], $logoPath);
    $safeCode = preg_replace('/[^A-Za-z0-9_-]/', '-', (string) $data['order']['order_code']);
    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="WASIBU-' . $safeCode . '.pdf"');
    header('Content-Length: ' . strlen($pdf));
    header('Cache-Control: private, no-store, max-age=0');
    header('X-Content-Type-Options: nosniff');
    echo $pdf;
    exit;
}

function action03RenderReceiptPreview(array $data, string $backUrl, string $downloadUrl): void
{
    $order = $data['order'];
    $items = $data['items'];
    $refunds = $data['refunds'];
    $refundTotal = array_sum(array_map(static fn(array $refund): float => (float) $refund['amount'], $refunds));
    $netPaid = max(0, (float) $order['total'] - $refundTotal);
    $discount = max(0, (float) $order['subtotal'] - (float) $order['total']);
    $logoUrl = htmlspecialchars(wasibuUrl('assets/images/logo/wasibu.png'), ENT_QUOTES, 'UTF-8');
    $safeBackUrl = htmlspecialchars($backUrl, ENT_QUOTES, 'UTF-8');
    $safeDownloadUrl = htmlspecialchars($downloadUrl, ENT_QUOTES, 'UTF-8');

    header('Cache-Control: private, no-store, max-age=0');
    header('X-Content-Type-Options: nosniff');
    ?>
<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Nota <?= action03Esc($order['order_code']) ?> - WASIBU</title>
    <link href="<?= action03Esc(wasibuUrl('assets/vendor/bootstrap/css/bootstrap.min.css')) ?>" rel="stylesheet">
    <link href="<?= action03Esc(wasibuUrl('assets/vendor/bootstrap-icons/bootstrap-icons.css')) ?>" rel="stylesheet">
    <link href="<?= action03Esc(wasibuUrl('assets/css/style.css')) ?>" rel="stylesheet">
    <link href="<?= action03Esc(wasibuUrl('assets/css/action-03.css')) ?>" rel="stylesheet">
    <style>
        .receipt-preview-page { max-width: 860px; margin: 0 auto; padding: 32px 16px 48px; }
        .receipt-preview-card { background: #fff; border: 1px solid #e5ded9; border-radius: 18px; padding: 32px; }
        .receipt-preview-logo { width: 96px; height: auto; }
        .receipt-preview-table th, .receipt-preview-table td { vertical-align: middle; }
        .receipt-preview-table .item-name { min-width: 220px; }
        @media print {
            body { background: #fff !important; }
            .receipt-preview-page { max-width: none; padding: 0; }
            .receipt-preview-card { border: 0; border-radius: 0; padding: 0; }
            .receipt-actions, .receipt-back-link { display: none !important; }
        }
        @media (max-width: 575.98px) {
            .receipt-preview-card { padding: 20px 16px; }
            .receipt-preview-table { font-size: 0.875rem; }
        }
    </style>
</head>
<body class="customer-app">
<main class="receipt-preview-page">
    <div class="d-flex flex-wrap align-items-center justify-content-between gap-3 receipt-actions mb-3">
        <a class="btn btn-outline-dark rounded-pill receipt-back-link" href="<?= $safeBackUrl ?>"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>Kembali</a>
        <div class="d-flex flex-wrap gap-2">
            <a class="btn btn-outline-dark rounded-pill" href="<?= $safeDownloadUrl ?>"><i class="bi bi-download me-1" aria-hidden="true"></i>Unduh PDF</a>
            <button class="btn btn-dark rounded-pill" type="button" onclick="window.print()"><i class="bi bi-printer me-1" aria-hidden="true"></i>Cetak Nota</button>
        </div>
    </div>
    <article class="receipt-preview-card">
        <header class="d-flex flex-wrap justify-content-between gap-3 align-items-start border-bottom pb-4 mb-4">
            <div>
                <img class="receipt-preview-logo" src="<?= $logoUrl ?>" alt="WASIBU">
                <h1 class="h4 fw-bold mt-3 mb-1">WASIBU — WARUNG SI BUNGSU</h1>
                <p class="text-secondary mb-0">Nota Pembayaran</p>
            </div>
            <div class="text-md-end">
                <strong><?= action03Esc($order['order_code']) ?></strong>
                <div class="text-secondary"><?= action03Esc(action03Date($order['created_at'])) ?></div>
            </div>
        </header>
        <dl class="row mb-4">
            <dt class="col-sm-4">Pelanggan</dt><dd class="col-sm-8"><?= action03Esc($order['customer_name']) ?></dd>
            <dt class="col-sm-4">Telepon</dt><dd class="col-sm-8"><?= action03Esc($order['phone'] ?: '—') ?></dd>
            <dt class="col-sm-4">Metode pembayaran</dt><dd class="col-sm-8"><?= action03Esc($order['payment_method']) ?></dd>
            <dt class="col-sm-4">Status pembayaran</dt><dd class="col-sm-8"><?= action03Esc($order['payment_status']) ?></dd>
        </dl>
        <div class="table-responsive">
            <table class="table receipt-preview-table">
                <thead><tr><th>Item</th><th class="text-center">Qty</th><th class="text-end">Harga</th><th class="text-end">Subtotal</th></tr></thead>
                <tbody>
                <?php foreach ($items as $item): ?>
                    <?php
                    $isPromoComponent = $item['promo_id'] !== null
                        && $item['product_id'] !== null
                        && (float) $item['unit_price'] === 0.0
                        && (float) $item['subtotal'] === 0.0;
                    if ($isPromoComponent) {
                        continue;
                    }
                    $name = trim((string) (!empty($item['promo_name_snapshot']) ? $item['promo_name_snapshot'] : $item['product_name_snapshot']));
                    if (!empty($item['variant_name_snapshot'])) {
                        $name .= ' — ' . (string) $item['variant_name_snapshot'];
                    }
                    ?>
                    <tr>
                        <td class="item-name"><strong><?= action03Esc($name) ?></strong><?php if (!empty($item['notes'])): ?><div class="small text-secondary"><?= action03Esc($item['notes']) ?></div><?php endif; ?></td>
                        <td class="text-center"><?= (int) $item['quantity'] ?></td>
                        <td class="text-end"><?= action03Esc(action03Money($item['unit_price'])) ?></td>
                        <td class="text-end"><?= action03Esc(action03Money($item['subtotal'])) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <div class="ms-auto" style="max-width: 360px;">
            <div class="d-flex justify-content-between py-1"><span>Subtotal</span><strong><?= action03Esc(action03Money($order['subtotal'])) ?></strong></div>
            <?php if ($discount > 0): ?>
                <div class="d-flex justify-content-between py-1"><span>Diskon</span><strong>-<?= action03Esc(action03Money($discount)) ?></strong></div>
            <?php endif; ?>
            <div class="d-flex justify-content-between border-top pt-2 mt-2"><span>Total transaksi</span><strong><?= action03Esc(action03Money($order['total'])) ?></strong></div>
        </div>
        <?php if ($refunds): ?>
            <section class="mt-4 border-top pt-4">
                <h2 class="h6 fw-bold">Refund selesai</h2>
                <ul class="mb-3">
                    <?php foreach ($refunds as $refund): ?>
                        <li><?= action03Esc(action03Date($refund['created_at'])) ?> — <?= action03Esc(action03Money($refund['amount'])) ?><?= !empty($refund['reference_no']) ? ' — ' . action03Esc($refund['reference_no']) : '' ?></li>
                    <?php endforeach; ?>
                </ul>
                <div class="d-flex justify-content-between"><span>Total refund</span><strong><?= action03Esc(action03Money($refundTotal)) ?></strong></div>
                <div class="d-flex justify-content-between fw-bold"><span>Sisa pembayaran bersih</span><strong><?= action03Esc(action03Money($netPaid)) ?></strong></div>
            </section>
        <?php endif; ?>
        <p class="small text-secondary mt-4 mb-0">Nota ini menggunakan data dan harga historis pesanan.</p>
    </article>
</main>
</body>
</html>
    <?php
    exit;
}

