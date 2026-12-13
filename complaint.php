<?php

session_start();

require_once __DIR__ . '/config/navigation.php';
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/customer.php';
require_once __DIR__ . '/config/action03.php';

$orderId = filter_var($_GET['order_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$order = $orderId ? action03OwnedOrder($pdo, (int) $orderId) : null;
if (!$order) {
    http_response_code(404);
    exit('Pesanan tidak ditemukan.');
}

$migrationReady = action03TablesReady($pdo);
$foodComplaintEligible = $order['order_status'] === 'completed' && $order['payment_status'] === 'paid';
$itemsStmt = $pdo->prepare('SELECT id, product_name_snapshot, variant_name_snapshot, quantity FROM order_items WHERE order_id = ? ORDER BY id');
$itemsStmt->execute([(int) $order['id']]);
$items = $itemsStmt->fetchAll();

$complaints = [];
if ($migrationReady) {
    $complaintsStmt = $pdo->prepare("
        SELECT c.id, c.category, c.description, c.created_at, r.requested_resolution,
               r.approved_resolution, r.approved_refund_amount, r.status, r.customer_response, r.resolution_note
        FROM customer_complaints c
        JOIN complaint_rma r ON r.complaint_id = c.id
        WHERE c.order_id = ?
          AND ((c.customer_id IS NOT NULL AND c.customer_id = ?) OR (c.customer_id IS NULL AND c.guest_token_hash = ?))
        ORDER BY c.created_at DESC
    ");
    $complaintsStmt->execute([
        (int) $order['id'],
        !empty($_SESSION['customer_id']) ? (int) $_SESSION['customer_id'] : 0,
        empty($_SESSION['customer_id']) ? customerGuestHash() : '',
    ]);
    $complaints = $complaintsStmt->fetchAll();

    if ($complaints) {
        $complaintIds = array_map(static fn(array $complaint): int => (int) $complaint['id'], $complaints);
        $placeholders = implode(',', array_fill(0, count($complaintIds), '?'));
        $attachmentsStmt = $pdo->prepare("
            SELECT complaint_id, id, mime_type, file_size
            FROM complaint_attachments
            WHERE complaint_id IN ($placeholders)
            ORDER BY id
        ");
        $attachmentsStmt->execute($complaintIds);
        $attachmentsByComplaint = [];
        foreach ($attachmentsStmt->fetchAll() as $attachment) {
            $attachmentsByComplaint[(int) $attachment['complaint_id']][] = $attachment;
        }
    }
}

$flash = $_SESSION['action03_flash'] ?? null;
unset($_SESSION['action03_flash']);
$categoryLabels = [
    'incorrect_order' => 'Pesanan tidak sesuai',
    'missing_item' => 'Item kurang',
    'food_quality' => 'Makanan rusak / tidak layak',
    'payment_issue' => 'Masalah pembayaran',
    'other' => 'Lainnya',
];
$statusLabels = [
    'submitted' => 'Diajukan',
    'reviewing' => 'Ditinjau',
    'approved' => 'Disetujui',
    'rejected' => 'Ditolak',
    'completed' => 'Selesai',
];
$resolutionLabels = ['replacement' => 'Penggantian', 'refund' => 'Refund', 'other' => 'Solusi lain'];

?>
<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Komplain Pesanan - WASIBU</title>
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
        <a class="btn btn-outline-dark rounded-pill mb-3" href="pesanan-saya.php">Kembali ke Pesanan Saya</a>
        <h1 class="h2 fw-bold">Komplain Pesanan</h1>
        <p class="text-secondary">Pesanan <?= action03Esc($order['order_code']) ?> · <?= action03Esc(action03Date($order['created_at'])) ?></p>
        <?php if ($flash): ?>
            <div class="alert alert-<?= action03Esc($flash['type'] ?? 'info') ?>" role="status"><?= action03Esc($flash['message'] ?? '') ?></div>
        <?php endif; ?>
        <?php if (!$migrationReady): ?>
            <div class="alert alert-warning" role="alert">Fitur Komplain &amp; Refund menunggu instalasi <code>action-03-migration.sql</code>.</div>
        <?php else: ?>
            <div class="card border-0 shadow-sm rounded-4 mb-4">
                <div class="card-body p-4">
                    <h2 class="h5 fw-bold">Ajukan Komplain</h2>
                    <?php if ($order['order_status'] === 'cancelled'): ?>
                        <div class="alert alert-secondary mb-0">Pesanan yang dibatalkan tidak dapat digunakan untuk komplain.</div>
                    <?php else: ?>
                        <form method="post" action="complaint-submit.php" enctype="multipart/form-data" class="row g-3">
                            <input type="hidden" name="csrf_token" value="<?= action03Esc(action03CsrfToken('customer')) ?>">
                            <input type="hidden" name="order_id" value="<?= (int) $order['id'] ?>">
                            <input type="hidden" name="idempotency_key" value="<?= bin2hex(random_bytes(32)) ?>">
                            <div class="col-md-6">
                                <label class="form-label" for="complaint-category">Kategori</label>
                                <select class="form-select" name="category" id="complaint-category" required>
                                    <?php if ($foodComplaintEligible): ?>
                                        <?php foreach (['incorrect_order','missing_item','food_quality','payment_issue','other'] as $category): ?>
                                            <option value="<?= action03Esc($category) ?>"><?= action03Esc($categoryLabels[$category]) ?></option>
                                        <?php endforeach; ?>
                                    <?php else: ?>
                                        <option value="payment_issue">Masalah pembayaran</option>
                                    <?php endif; ?>
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label" for="requested-resolution">Solusi yang diminta</label>
                                <select class="form-select" name="requested_resolution" id="requested-resolution" required>
                                    <?php foreach ($resolutionLabels as $value => $label): ?>
                                        <option value="<?= action03Esc($value) ?>"><?= action03Esc($label) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-8">
                                <label class="form-label" for="order-item">Item terdampak (opsional)</label>
                                <select class="form-select" name="order_item_id" id="order-item">
                                    <option value="">Tidak memilih item tertentu</option>
                                    <?php foreach ($items as $item): ?>
                                        <option value="<?= (int) $item['id'] ?>"><?= action03Esc($item['product_name_snapshot']) ?><?= !empty($item['variant_name_snapshot']) ? ' — ' . action03Esc($item['variant_name_snapshot']) : '' ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label" for="affected-quantity">Jumlah terdampak</label>
                                <input class="form-control" type="number" min="1" name="affected_quantity" id="affected-quantity" inputmode="numeric">
                            </div>
                            <div class="col-12">
                                <label class="form-label" for="complaint-description">Ceritakan masalahnya</label>
                                <textarea class="form-control" name="description" id="complaint-description" rows="4" minlength="10" maxlength="2000" required></textarea>
                            </div>
                            <div class="col-12">
                                <label class="form-label" for="complaint-evidence">Bukti gambar (opsional, maks. 5 MB)</label>
                                <input class="form-control" type="file" name="evidence" id="complaint-evidence" accept="image/jpeg,image/png,image/webp">
                            </div>
                            <div class="col-12">
                                <button class="btn btn-dark rounded-pill px-4" type="submit">Kirim Komplain</button>
                                <p class="small text-secondary mt-2 mb-0">Pengajuan refund ditinjau admin. Persetujuan bukan bukti uang telah dikirim; refund hanya dicatat setelah admin mengonfirmasi pembayaran manual.</p>
                            </div>
                        </form>
                    <?php endif; ?>
                </div>
            </div>
        <?php endif; ?>
        <?php if ($complaints): ?>
            <section aria-labelledby="complaint-history-title">
                <h2 class="h4 fw-bold mb-3" id="complaint-history-title">Riwayat Komplain</h2>
                <?php foreach ($complaints as $complaint): ?>
                    <article class="card border-0 shadow-sm rounded-4 mb-3">
                        <div class="card-body p-4">
                            <div class="d-flex justify-content-between gap-3 flex-wrap">
                                <strong><?= action03Esc($categoryLabels[$complaint['category']] ?? $complaint['category']) ?></strong>
                                <span class="badge text-bg-secondary"><?= action03Esc($statusLabels[$complaint['status']] ?? $complaint['status']) ?></span>
                            </div>
                            <p class="small text-secondary mt-2"><?= action03Esc(action03Date($complaint['created_at'])) ?> · Solusi diminta: <?= action03Esc($resolutionLabels[$complaint['requested_resolution']] ?? $complaint['requested_resolution']) ?></p>
                            <p class="mb-2"><?= nl2br(action03Esc($complaint['description'])) ?></p>
                            <?php if (!empty($complaint['customer_response'])): ?><p class="mb-1"><strong>Respons WASIBU:</strong> <?= nl2br(action03Esc($complaint['customer_response'])) ?></p><?php endif; ?>
                            <?php if (!empty($complaint['resolution_note'])): ?><p class="mb-0"><strong>Catatan solusi:</strong> <?= nl2br(action03Esc($complaint['resolution_note'])) ?></p><?php endif; ?>
                            <?php if (!empty($attachmentsByComplaint[(int) $complaint['id']])): ?>
                                <hr>
                                <strong>Bukti gambar:</strong>
                                <?php foreach ($attachmentsByComplaint[(int) $complaint['id']] as $attachment): ?>
                                    <a class="d-block" href="complaint-attachment.php?id=<?= (int) $attachment['id'] ?>" target="_blank" rel="noopener noreferrer">Lihat bukti <?= action03Esc($attachment['mime_type']) ?> (<?= number_format((int) $attachment['file_size'] / 1024, 0) ?> KB)</a>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </div>
                    </article>
                <?php endforeach; ?>
            </section>
        <?php endif; ?>
    </div>
</main>
<?php require __DIR__ . '/config/customer-footer.php'; ?>
</body>
</html>
