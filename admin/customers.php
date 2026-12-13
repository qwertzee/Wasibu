<?php

session_start();

require_once __DIR__ . '/auth.php';
require_once '../config/database.php';
require_once '../config/action03.php';

$ready = action03TablesReady($pdo);
$page = max(1, (int) ($_GET['page'] ?? 1));
$pageSize = 25;
$search = trim((string) ($_GET['q'] ?? ''));
$segment = (string) ($_GET['segment'] ?? '');
$tier = (string) ($_GET['tier'] ?? '');
$customers = [];
$totalPages = 1;
$summary = ['registered' => 0, 'active' => 0, 'at_risk' => 0, 'guest_orders' => 0];

if ($ready) {
    $customerMetrics = "
        LEFT JOIN (
            SELECT o.customer_id,
                   COUNT(DISTINCT o.id) AS completed_orders,
                   SUM(GREATEST(o.total - COALESCE(refund_totals.refunded, 0), 0)) AS completed_spend,
                   MAX(COALESCE(payment_dates.paid_at, o.updated_at, o.created_at)) AS latest_transaction
            FROM orders o
            LEFT JOIN (
                SELECT order_id, SUM(amount) AS refunded
                FROM refund_records
                GROUP BY order_id
            ) refund_totals ON refund_totals.order_id = o.id
            LEFT JOIN (
                SELECT order_id, MAX(paid_at) AS paid_at
                FROM payments
                WHERE status IN ('paid','refunded')
                GROUP BY order_id
            ) payment_dates ON payment_dates.order_id = o.id
            WHERE o.order_status = 'completed'
              AND o.payment_status IN ('paid','refunded')
              AND o.customer_id IS NOT NULL
            GROUP BY o.customer_id
        ) metrics ON metrics.customer_id = c.id
        LEFT JOIN (
            SELECT customer_id, SUM(points_change) AS points_balance
            FROM reward_ledger
            GROUP BY customer_id
        ) rewards ON rewards.customer_id = c.id
    ";

    $summaryStmt = $pdo->query("
        SELECT COUNT(*) AS registered,
               SUM(CASE WHEN metrics.latest_transaction >= DATE_SUB(NOW(), INTERVAL 90 DAY) THEN 1 ELSE 0 END) AS active,
               SUM(CASE WHEN metrics.completed_orders > 0 AND metrics.latest_transaction < DATE_SUB(NOW(), INTERVAL 90 DAY) THEN 1 ELSE 0 END) AS at_risk
        FROM customers c
        $customerMetrics
    ");
    $summary = array_merge($summary, $summaryStmt->fetch() ?: []);
    $guestStmt = $pdo->query("SELECT COUNT(*) FROM orders WHERE customer_id IS NULL AND order_status='completed' AND payment_status IN ('paid','refunded')");
    $summary['guest_orders'] = (int) $guestStmt->fetchColumn();

    $where = [];
    $params = [];
    if ($search !== '') {
        $where[] = '(c.username LIKE ? OR c.name LIKE ? OR c.phone LIKE ?)';
        $needle = '%' . $search . '%';
        array_push($params, $needle, $needle, $needle);
    }
    if ($segment === 'active') {
        $where[] = 'metrics.latest_transaction >= DATE_SUB(NOW(), INTERVAL 90 DAY)';
    } elseif ($segment === 'at_risk') {
        $where[] = 'metrics.completed_orders > 0 AND metrics.latest_transaction < DATE_SUB(NOW(), INTERVAL 90 DAY)';
    } elseif ($segment === 'new') {
        $where[] = 'COALESCE(metrics.completed_orders, 0) = 0';
    }

    $settings = $pdo->query('SELECT silver_min_points, gold_min_points FROM reward_settings WHERE id = 1')->fetch();
    if (!$settings) {
        throw new RuntimeException('Pengaturan membership belum tersedia.');
    }
    $tierPoints = 'COALESCE(rewards.points_balance, 0)';
    if ($tier === 'bronze') {
        $where[] = $tierPoints . ' < ' . (int) $settings['silver_min_points'];
    } elseif ($tier === 'silver') {
        $where[] = $tierPoints . ' >= ' . (int) $settings['silver_min_points']
            . ' AND ' . $tierPoints . ' < ' . (int) $settings['gold_min_points'];
    } elseif ($tier === 'gold') {
        $where[] = $tierPoints . ' >= ' . (int) $settings['gold_min_points'];
    }

    $filterSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';
    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM customers c $customerMetrics $filterSql");
    $countStmt->execute($params);
    $totalRows = (int) $countStmt->fetchColumn();
    $totalPages = max(1, (int) ceil($totalRows / $pageSize));
    $page = min($page, $totalPages);
    $offset = ($page - 1) * $pageSize;
    $listStmt = $pdo->prepare("
        SELECT c.id, c.username, c.name, c.phone, c.created_at,
               COALESCE(metrics.completed_orders, 0) AS completed_orders,
               COALESCE(metrics.completed_spend, 0) AS completed_spend,
               metrics.latest_transaction,
               COALESCE(rewards.points_balance, 0) AS points_balance
        FROM customers c
        $customerMetrics
        $filterSql
        ORDER BY metrics.latest_transaction DESC, c.created_at DESC, c.id DESC
        LIMIT $pageSize OFFSET $offset
    ");
    $listStmt->execute($params);
    $customers = $listStmt->fetchAll();
}

$tierLabels = ['bronze' => 'Bronze', 'silver' => 'Silver', 'gold' => 'Gold'];
$settings = $ready ? $pdo->query('SELECT silver_min_points, gold_min_points FROM reward_settings WHERE id = 1')->fetch() : null;
function action03TierForCustomer(int $points, ?array $settings): string
{
    if (!$settings) {
        return '—';
    }
    if ($points >= (int) $settings['gold_min_points']) {
        return 'Gold';
    }
    return $points >= (int) $settings['silver_min_points'] ? 'Silver' : 'Bronze';
}

?>
<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Pelanggan - Admin WASIBU</title>
    <link href="../assets/vendor/bootstrap/css/bootstrap.min.css" rel="stylesheet">
    <link href="../assets/vendor/bootstrap-icons/bootstrap-icons.css" rel="stylesheet">
    <link rel="stylesheet" href="../assets/css/style.css">
    <link rel="stylesheet" href="../assets/css/action-03.css">
</head>
<body class="admin-app admin-shell">
<?php require __DIR__ . '/navbar.php'; ?>
<main class="container admin-main">
    <div class="container-fluid px-0 py-4">
        <h1 class="h3 mb-1">Pelanggan</h1>
        <p class="text-secondary mb-4">CRM untuk akun terdaftar. Pesanan tamu dihitung terpisah dan tidak digabung berdasarkan nama atau telepon.</p>
        <?php if (!$ready): ?>
            <div class="alert alert-warning">CRM menunggu instalasi <code>action-03-migration.sql</code>.</div>
        <?php else: ?>
            <div class="row g-3 mb-4">
                <div class="col-6 col-xl-3"><div class="card border-0 shadow-sm p-3"><small>Pelanggan terdaftar</small><strong class="fs-4"><?= (int) $summary['registered'] ?></strong></div></div>
                <div class="col-6 col-xl-3"><div class="card border-0 shadow-sm p-3"><small>Aktif · 90 hari</small><strong class="fs-4"><?= (int) $summary['active'] ?></strong></div></div>
                <div class="col-6 col-xl-3"><div class="card border-0 shadow-sm p-3"><small>Berisiko tidak aktif</small><strong class="fs-4"><?= (int) $summary['at_risk'] ?></strong></div></div>
                <div class="col-6 col-xl-3"><div class="card border-0 shadow-sm p-3"><small>Pesanan tamu selesai</small><strong class="fs-4"><?= (int) $summary['guest_orders'] ?></strong></div></div>
            </div>
            <form method="get" class="row g-2 mb-3">
                <div class="col-lg-5"><label class="visually-hidden" for="customer-search">Cari pelanggan</label><input class="form-control" id="customer-search" name="q" value="<?= action03Esc($search) ?>" placeholder="Cari nama, username, atau telepon"></div>
                <div class="col-sm-6 col-lg-3"><label class="visually-hidden" for="customer-segment">Segmen</label><select class="form-select" id="customer-segment" name="segment"><option value="">Semua segmen</option><option value="new" <?= $segment === 'new' ? 'selected' : '' ?>>Belum ada transaksi selesai</option><option value="active" <?= $segment === 'active' ? 'selected' : '' ?>>Aktif 90 hari</option><option value="at_risk" <?= $segment === 'at_risk' ? 'selected' : '' ?>>Tidak aktif 90+ hari</option></select></div>
                <div class="col-sm-6 col-lg-2"><label class="visually-hidden" for="customer-tier">Tier</label><select class="form-select" id="customer-tier" name="tier"><option value="">Semua tier</option><?php foreach ($tierLabels as $value => $label): ?><option value="<?= action03Esc($value) ?>" <?= $tier === $value ? 'selected' : '' ?>><?= action03Esc($label) ?></option><?php endforeach; ?></select></div>
                <div class="col-lg-2"><button class="btn btn-dark w-100" type="submit">Filter</button></div>
            </form>
            <div class="table-responsive card border-0 shadow-sm">
                <table class="table align-middle mb-0">
                    <thead><tr><th>Pelanggan</th><th>Kontak</th><th>Terdaftar</th><th class="text-end">Pesanan selesai</th><th class="text-end">Belanja bersih</th><th>Transaksi terakhir</th><th>Tier / poin</th><th></th></tr></thead>
                    <tbody>
                    <?php foreach ($customers as $customer): ?>
                        <tr>
                            <td><strong><?= action03Esc($customer['name']) ?></strong><br><small class="text-secondary">@<?= action03Esc($customer['username']) ?></small></td>
                            <td><?= !empty($customer['phone']) ? action03Esc($customer['phone']) : '<span class="text-secondary">—</span>' ?></td>
                            <td><?= action03Esc(action03Date($customer['created_at'])) ?></td>
                            <td class="text-end"><?= (int) $customer['completed_orders'] ?></td>
                            <td class="text-end"><?= action03Esc(action03Money($customer['completed_spend'])) ?></td>
                            <td><?= action03Esc(action03Date($customer['latest_transaction'])) ?></td>
                            <td><?= action03Esc(action03TierForCustomer((int) $customer['points_balance'], $settings)) ?><br><small><?= (int) $customer['points_balance'] ?> poin</small></td>
                            <td><a class="btn btn-sm btn-outline-dark rounded-pill" href="customer-detail.php?id=<?= (int) $customer['id'] ?>">Detail</a></td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (!$customers): ?><tr><td colspan="8" class="text-center text-secondary py-4">Tidak ada pelanggan yang cocok dengan filter.</td></tr><?php endif; ?>
                    </tbody>
                </table>
            </div>
            <nav class="mt-3" aria-label="Halaman pelanggan"><ul class="pagination justify-content-center">
                <?php for ($pageNumber = 1; $pageNumber <= $totalPages; $pageNumber++): ?>
                    <?php $params = array_filter(['q' => $search, 'segment' => $segment, 'tier' => $tier, 'page' => $pageNumber], static function ($value) { return $value !== ''; }); ?>
                    <li class="page-item <?= $pageNumber === $page ? 'active' : '' ?>"><a class="page-link" href="?<?= action03Esc(http_build_query($params)) ?>"><?= $pageNumber ?></a></li>
                <?php endfor; ?>
            </ul></nav>
        <?php endif; ?>
    </div>
</main>
</body>
</html>
