<?php

session_start();

require_once __DIR__ . '/auth.php';
require_once '../config/database.php';
require_once '../config/action03.php';

$ready = action03TablesReady($pdo);
$page = max(1, (int) ($_GET['page'] ?? 1));
$pageSize = 25;
$search = trim((string) ($_GET['q'] ?? ''));
$statusFilter = (string) ($_GET['status'] ?? '');
$allowedStatuses = ['submitted','reviewing','approved','rejected','completed'];
$complaints = [];
$totalPages = 1;
$summary = ['submitted' => 0, 'reviewing' => 0, 'approved' => 0];
if ($ready) {
    $summaryRows = $pdo->query("SELECT status, COUNT(*) AS amount FROM complaint_rma GROUP BY status")->fetchAll();
    foreach ($summaryRows as $row) {
        if (array_key_exists($row['status'], $summary)) {
            $summary[$row['status']] = (int) $row['amount'];
        }
    }

    $where = [];
    $params = [];
    if ($search !== '') {
        $where[] = '(o.order_code LIKE ? OR o.customer_name LIKE ? OR o.phone LIKE ? OR c.description LIKE ?)';
        $needle = '%' . $search . '%';
        array_push($params, $needle, $needle, $needle, $needle);
    }
    if (in_array($statusFilter, $allowedStatuses, true)) {
        $where[] = 'r.status = ?';
        $params[] = $statusFilter;
    }
    $filterSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';
    $fromSql = ' FROM customer_complaints c JOIN complaint_rma r ON r.complaint_id=c.id JOIN orders o ON o.id=c.order_id';
    $countStmt = $pdo->prepare('SELECT COUNT(*)' . $fromSql . $filterSql);
    $countStmt->execute($params);
    $totalRows = (int) $countStmt->fetchColumn();
    $totalPages = max(1, (int) ceil($totalRows / $pageSize));
    $page = min($page, $totalPages);
    $offset = ($page - 1) * $pageSize;
    $listStmt = $pdo->prepare("
        SELECT c.id, c.order_id, c.customer_id, c.category, c.description, c.created_at,
               r.id AS rma_id, r.requested_resolution, r.status,
               o.order_code, o.customer_name, o.phone, o.payment_status
        $fromSql
        $filterSql
        ORDER BY FIELD(r.status,'submitted','reviewing','approved','rejected','completed'), c.created_at DESC
        LIMIT $pageSize OFFSET $offset
    ");
    $listStmt->execute($params);
    $complaints = $listStmt->fetchAll();
}
$statusLabels = ['submitted' => 'Diajukan', 'reviewing' => 'Ditinjau', 'approved' => 'Disetujui', 'rejected' => 'Ditolak', 'completed' => 'Selesai'];
$categoryLabels = ['incorrect_order' => 'Pesanan tidak sesuai', 'missing_item' => 'Item kurang', 'food_quality' => 'Makanan rusak / tidak layak', 'payment_issue' => 'Masalah pembayaran', 'other' => 'Lainnya'];

?>
<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Komplain & Refund - Admin WASIBU</title>
    <link href="../assets/vendor/bootstrap/css/bootstrap.min.css" rel="stylesheet">
    <link href="../assets/vendor/bootstrap-icons/bootstrap-icons.css" rel="stylesheet">
    <link rel="stylesheet" href="../assets/css/style.css">
    <link rel="stylesheet" href="../assets/css/action-03.css">
</head>
<body class="admin-app admin-shell">
<?php require __DIR__ . '/navbar.php'; ?>
<main class="container admin-main">
    <div class="container-fluid px-0 py-4">
        <h1 class="h3 mb-1">Komplain &amp; Refund</h1>
        <p class="text-secondary mb-4">Tinjau masalah pesanan makanan, respons customer, dan catatan refund manual. Persetujuan tidak mengirim uang atau mengubah stok.</p>
        <?php if (!$ready): ?>
            <div class="alert alert-warning">Modul Komplain &amp; Refund menunggu instalasi <code>action-03-migration.sql</code>.</div>
        <?php else: ?>
            <div class="row g-3 mb-4">
                <div class="col-4"><div class="card border-0 shadow-sm p-3"><small>Diajukan</small><strong class="fs-4"><?= $summary['submitted'] ?></strong></div></div>
                <div class="col-4"><div class="card border-0 shadow-sm p-3"><small>Ditinjau</small><strong class="fs-4"><?= $summary['reviewing'] ?></strong></div></div>
                <div class="col-4"><div class="card border-0 shadow-sm p-3"><small>Disetujui</small><strong class="fs-4"><?= $summary['approved'] ?></strong></div></div>
            </div>
            <form method="get" class="row g-2 mb-3">
                <div class="col-md-7"><label class="visually-hidden" for="complaint-search">Cari komplain</label><input id="complaint-search" class="form-control" name="q" value="<?= action03Esc($search) ?>" placeholder="Cari kode pesanan, nama, telepon, atau isi komplain"></div>
                <div class="col-md-3"><label class="visually-hidden" for="complaint-status">Status</label><select class="form-select" id="complaint-status" name="status"><option value="">Semua status</option><?php foreach ($statusLabels as $value => $label): ?><option value="<?= action03Esc($value) ?>" <?= $statusFilter === $value ? 'selected' : '' ?>><?= action03Esc($label) ?></option><?php endforeach; ?></select></div>
                <div class="col-md-2"><button class="btn btn-dark w-100" type="submit">Filter</button></div>
            </form>
            <div class="table-responsive card border-0 shadow-sm">
                <table class="table align-middle mb-0">
                    <thead><tr><th>Pesanan</th><th>Pelanggan</th><th>Kategori</th><th>Solusi diminta</th><th>Status</th><th>Diajukan</th><th></th></tr></thead>
                    <tbody>
                    <?php foreach ($complaints as $complaint): ?>
                        <tr>
                            <td><strong><?= action03Esc($complaint['order_code']) ?></strong><br><small><?= action03Esc($complaint['payment_status']) ?></small></td>
                            <td><?= action03Esc($complaint['customer_name']) ?><br><small class="text-secondary"><?= !empty($complaint['customer_id']) ? 'Terdaftar' : 'Tamu' ?> · <?= action03Esc($complaint['phone']) ?></small></td>
                            <td><?= action03Esc($categoryLabels[$complaint['category']] ?? $complaint['category']) ?></td>
                            <td><?= action03Esc($complaint['requested_resolution']) ?></td>
                            <td><span class="badge text-bg-secondary"><?= action03Esc($statusLabels[$complaint['status']] ?? $complaint['status']) ?></span></td>
                            <td><?= action03Esc(action03Date($complaint['created_at'])) ?></td>
                            <td><a class="btn btn-sm btn-outline-dark rounded-pill" href="complaint-detail.php?id=<?= (int) $complaint['id'] ?>">Tinjau</a></td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (!$complaints): ?><tr><td colspan="7" class="text-center text-secondary py-4">Tidak ada komplain untuk filter ini.</td></tr><?php endif; ?>
                    </tbody>
                </table>
            </div>
            <nav class="mt-3" aria-label="Halaman komplain"><ul class="pagination justify-content-center">
                <?php for ($pageNumber = 1; $pageNumber <= $totalPages; $pageNumber++): ?>
                    <?php $params = array_filter(['q' => $search, 'status' => $statusFilter, 'page' => $pageNumber], static function ($value) { return $value !== ''; }); ?>
                    <li class="page-item <?= $pageNumber === $page ? 'active' : '' ?>"><a class="page-link" href="?<?= action03Esc(http_build_query($params)) ?>"><?= $pageNumber ?></a></li>
                <?php endfor; ?>
            </ul></nav>
        <?php endif; ?>
    </div>
</main>
</body>
</html>
