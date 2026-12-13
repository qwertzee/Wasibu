<?php

session_start();

require_once __DIR__ . '/auth.php';
require_once '../config/database.php';
require_once '../config/action03.php';

$customerId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$ready = action03TablesReady($pdo);
$customer = null;
$orders = [];
$complaints = [];
$ledger = [];
$balance = 0;
$settings = null;
if ($customerId && $ready) {
    $customerStmt = $pdo->prepare('SELECT id, username, name, phone, created_at FROM customers WHERE id = ? LIMIT 1');
    $customerStmt->execute([(int) $customerId]);
    $customer = $customerStmt->fetch();
    if ($customer) {
        $orderStmt = $pdo->prepare("
            SELECT o.id, o.order_code, o.created_at, o.updated_at, o.order_status, o.payment_status,
                   o.subtotal, o.total,
                   COALESCE(refunds.refunded, 0) AS refunded,
                   COALESCE(payments.method, 'Tidak diketahui') AS payment_method
            FROM orders o
            LEFT JOIN (
                SELECT order_id, SUM(amount) AS refunded
                FROM refund_records
                GROUP BY order_id
            ) refunds ON refunds.order_id = o.id
            LEFT JOIN (
                SELECT order_id, MAX(id) AS payment_id
                FROM payments
                GROUP BY order_id
            ) payment_lookup ON payment_lookup.order_id = o.id
            LEFT JOIN payments ON payments.id = payment_lookup.payment_id
            WHERE o.customer_id = ?
            ORDER BY o.created_at DESC, o.id DESC
            LIMIT 200
        ");
        $orderStmt->execute([(int) $customerId]);
        $orders = $orderStmt->fetchAll();

        $complaintStmt = $pdo->prepare("
            SELECT c.id, c.order_id, c.category, c.description, c.created_at,
                   r.status, r.requested_resolution, r.approved_resolution, r.approved_refund_amount,
                   r.customer_response, r.resolution_note,
                   o.order_code
            FROM customer_complaints c
            JOIN complaint_rma r ON r.complaint_id = c.id
            JOIN orders o ON o.id = c.order_id
            WHERE c.customer_id = ?
            ORDER BY c.created_at DESC
            LIMIT 100
        ");
        $complaintStmt->execute([(int) $customerId]);
        $complaints = $complaintStmt->fetchAll();
        $ledgerStmt = $pdo->prepare('SELECT points_change, description, created_at FROM reward_ledger WHERE customer_id = ? ORDER BY created_at DESC, id DESC LIMIT 50');
        $ledgerStmt->execute([(int) $customerId]);
        $ledger = $ledgerStmt->fetchAll();
        $balanceStmt = $pdo->prepare('SELECT COALESCE(SUM(points_change), 0) FROM reward_ledger WHERE customer_id = ?');
        $balanceStmt->execute([(int) $customerId]);
        $balance = (int) $balanceStmt->fetchColumn();
        $settings = $pdo->query('SELECT silver_min_points, gold_min_points FROM reward_settings WHERE id = 1')->fetch();
    }
}
if (!$customerId || !$ready || !$customer) {
    http_response_code($customerId && !$ready ? 503 : 404);
}
$waNumber = preg_replace('/\D+/', '', (string) ($customer['phone'] ?? ''));
if (strpos($waNumber, '0') === 0) {
    $waNumber = '62' . substr($waNumber, 1);
}
$waUrl = $waNumber !== ''
    ? 'https://wa.me/' . rawurlencode($waNumber) . '?text=' . rawurlencode('Halo ' . (string) ($customer['name'] ?? '') . ', kami dari WASIBU ingin menindaklanjuti pengalaman Anda.')
    : '';
$tier = $settings
    ? ((int) $balance >= (int) $settings['gold_min_points'] ? 'Gold' : ((int) $balance >= (int) $settings['silver_min_points'] ? 'Silver' : 'Bronze'))
    : '—';
$statusLabels = ['submitted' => 'Diajukan', 'reviewing' => 'Ditinjau', 'approved' => 'Disetujui', 'rejected' => 'Ditolak', 'completed' => 'Selesai'];

?>
<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Detail Pelanggan - Admin WASIBU</title>
    <link href="../assets/vendor/bootstrap/css/bootstrap.min.css" rel="stylesheet">
    <link href="../assets/vendor/bootstrap-icons/bootstrap-icons.css" rel="stylesheet">
    <link rel="stylesheet" href="../assets/css/style.css">
    <link rel="stylesheet" href="../assets/css/action-03.css">
</head>
<body class="admin-app admin-shell">
<?php require __DIR__ . '/navbar.php'; ?>
<main class="container admin-main">
    <div class="container-fluid px-0 py-4">
        <a class="btn btn-outline-dark rounded-pill mb-3" href="customers.php">Kembali ke Pelanggan</a>
        <?php if (!$ready): ?>
            <div class="alert alert-warning">Detail CRM menunggu instalasi <code>action-03-migration.sql</code>.</div>
        <?php elseif (!$customer): ?>
            <div class="alert alert-secondary">Pelanggan tidak ditemukan.</div>
        <?php else: ?>
            <div class="d-flex justify-content-between align-items-start flex-wrap gap-3 mb-4">
                <div>
                    <h1 class="h3 mb-1"><?= action03Esc($customer['name']) ?></h1>
                    <p class="text-secondary mb-0">@<?= action03Esc($customer['username']) ?> · Terdaftar <?= action03Esc(action03Date($customer['created_at'])) ?></p>
                </div>
                <?php if ($waUrl !== ''): ?><a class="btn btn-outline-success rounded-pill" href="<?= action03Esc($waUrl) ?>" target="_blank" rel="noopener noreferrer">Buka WhatsApp (manual)</a><?php endif; ?>
            </div>
            <div class="row g-3 mb-4">
                <div class="col-md-4"><div class="card border-0 shadow-sm p-3"><small>Kontak tersedia</small><strong><?= $customer['phone'] ? action03Esc($customer['phone']) : 'Tidak tersedia' ?></strong></div></div>
                <div class="col-md-4"><div class="card border-0 shadow-sm p-3"><small>Membership</small><strong><?= action03Esc($tier) ?> · <?= $balance ?> poin</strong></div></div>
                <div class="col-md-4"><div class="card border-0 shadow-sm p-3"><small>Pesanan terdaftar</small><strong><?= count($orders) ?></strong></div></div>
            </div>
            <section class="mb-5" aria-labelledby="customer-transactions">
                <h2 class="h4 fw-bold mb-3" id="customer-transactions">Riwayat transaksi akun</h2>
                <div class="table-responsive card border-0 shadow-sm">
                    <table class="table align-middle mb-0">
                        <thead><tr><th>Pesanan</th><th>Tanggal</th><th>Status</th><th>Pembayaran</th><th class="text-end">Total</th><th class="text-end">Refund selesai</th><th></th></tr></thead>
                        <tbody>
                        <?php foreach ($orders as $order): ?>
                            <tr>
                                <td><?= action03Esc($order['order_code']) ?></td>
                                <td><?= action03Esc(action03Date($order['created_at'])) ?></td>
                                <td><?= action03Esc(str_replace('_', ' ', $order['order_status'])) ?></td>
                                <td><?= action03Esc($order['payment_status']) ?> · <?= action03Esc($order['payment_method']) ?></td>
                                <td class="text-end"><?= action03Esc(action03Money($order['total'])) ?></td>
                                <td class="text-end"><?= action03Esc(action03Money($order['refunded'])) ?></td>
                                <td class="text-nowrap"><a class="btn btn-sm btn-outline-dark rounded-pill" href="order-detail.php?id=<?= (int) $order['id'] ?>">Detail</a><?php if (in_array($order['payment_status'], ['paid','refunded'], true)): ?> <a class="btn btn-sm btn-outline-secondary rounded-pill" href="receipt.php?id=<?= (int) $order['id'] ?>">Nota</a><?php endif; ?></td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if (!$orders): ?><tr><td colspan="7" class="text-center text-secondary py-4">Belum ada transaksi pada akun ini.</td></tr><?php endif; ?>
                        </tbody>
                    </table>
                </div>
                <p class="small text-secondary mt-2">Pesanan tamu tidak digabungkan ke akun ini berdasarkan nama atau nomor telepon.</p>
            </section>
            <section class="mb-5" aria-labelledby="customer-complaints">
                <h2 class="h4 fw-bold mb-3" id="customer-complaints">Interaksi bantuan / RMA</h2>
                <?php if (!$complaints): ?><div class="card border-0 shadow-sm"><div class="card-body text-secondary">Belum ada komplain atau permintaan refund.</div></div><?php else: ?>
                    <div class="d-grid gap-3">
                        <?php foreach ($complaints as $complaint): ?>
                            <article class="card border-0 shadow-sm rounded-4"><div class="card-body p-4">
                                <div class="d-flex justify-content-between gap-3 flex-wrap"><strong>Pesanan <?= action03Esc($complaint['order_code']) ?></strong><span class="badge text-bg-secondary"><?= action03Esc($statusLabels[$complaint['status']] ?? $complaint['status']) ?></span></div>
                                <small class="text-secondary"><?= action03Esc(action03Date($complaint['created_at'])) ?> · <?= action03Esc($complaint['category']) ?> · Solusi diminta: <?= action03Esc($complaint['requested_resolution']) ?></small>
                                <p class="mt-2 mb-2"><?= nl2br(action03Esc($complaint['description'])) ?></p>
                                <?php if (!empty($complaint['customer_response'])): ?><p class="mb-1"><strong>Respons:</strong> <?= nl2br(action03Esc($complaint['customer_response'])) ?></p><?php endif; ?>
                                <?php if (!empty($complaint['resolution_note'])): ?><p class="mb-0"><strong>Catatan solusi:</strong> <?= nl2br(action03Esc($complaint['resolution_note'])) ?></p><?php endif; ?>
                            </div></article>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </section>
            <section aria-labelledby="customer-points">
                <h2 class="h4 fw-bold mb-3" id="customer-points">Riwayat poin</h2>
                <?php if (!$ledger): ?><div class="card border-0 shadow-sm"><div class="card-body text-secondary">Belum ada poin.</div></div><?php else: ?>
                    <div class="table-responsive card border-0 shadow-sm"><table class="table align-middle mb-0"><thead><tr><th>Tanggal</th><th>Aktivitas</th><th class="text-end">Perubahan</th></tr></thead><tbody>
                        <?php foreach ($ledger as $entry): ?><tr><td><?= action03Esc(action03Date($entry['created_at'])) ?></td><td><?= action03Esc($entry['description']) ?></td><td class="text-end"><?= (int) $entry['points_change'] > 0 ? '+' : '' ?><?= (int) $entry['points_change'] ?></td></tr><?php endforeach; ?>
                    </tbody></table></div>
                <?php endif; ?>
            </section>
        <?php endif; ?>
    </div>
</main>
</body>
</html>
