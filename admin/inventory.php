<?php
session_start();
require_once __DIR__ . '/auth.php';
require '../config/database.php';

if (empty($_SESSION['inventory_csrf'])) $_SESSION['inventory_csrf'] = bin2hex(random_bytes(32));
$csrfToken = $_SESSION['inventory_csrf'];
$error = '';
$feedback = '';
$migrationReady = false;
try {
    $minColumn = $pdo->query("SHOW COLUMNS FROM products LIKE 'min_stock'")->fetch();
    $mutTable = $pdo->query("SHOW TABLES LIKE 'stock_mutations'")->fetchColumn();
    $migrationReady = (bool) $minColumn && (bool) $mutTable;
} catch (PDOException $exception) {
    $migrationReady = false;
}

$requestMethod = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($requestMethod === 'POST') {
    $posted = $_POST['csrf_token'] ?? '';
    if (!is_string($posted) || !hash_equals($csrfToken, $posted)) {
        $error = 'Sesi formulir tidak valid.';
    } elseif (!$migrationReady) {
        $error = 'Migration inventaris belum dijalankan. Jalankan action-02-migration.sql terlebih dahulu.';
    } else {
        $productId = (int) ($_POST['product_id'] ?? 0);
        $action = (string) ($_POST['action'] ?? '');
        $reason = trim((string) ($_POST['reason'] ?? ''));
        $minimum = filter_var($_POST['min_stock'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>0]]);
        $amount = filter_var($_POST['amount'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>0]]);
        if ($productId < 1 || $action === '') {
            $error = 'Produk atau aksi tidak valid.';
        } elseif ($action === 'set_minimum' && $minimum === false) {
            $error = 'Batas minimum harus berupa angka tidak negatif.';
        } elseif (in_array($action, ['restock','adjust'], true) && ($amount === false || $amount < 0)) {
            $error = 'Jumlah stok harus berupa angka tidak negatif.';
        } else {
            try {
                $pdo->beginTransaction();
                $stmt = $pdo->prepare('SELECT id, stock, min_stock FROM products WHERE id = ? FOR UPDATE');
                $stmt->execute([$productId]);
                $product = $stmt->fetch();
                if (!$product) throw new RuntimeException('Produk tidak ditemukan.');
                $before = (int) $product['stock'];
                $after = $before;
                $change = 0;
                $type = 'Penyesuaian stok';

                if ($action === 'set_minimum') {
                    $pdo->prepare('UPDATE products SET min_stock = ? WHERE id = ?')->execute([$minimum, $productId]);
                    $feedback = 'Batas minimum stok diperbarui.';
                } else {
                    if ($action === 'restock') {
                        $after = $before + $amount;
                        $change = $amount;
                        $type = 'Restock';
                    } elseif ($_POST['adjust_mode'] === 'set') {
                        $after = $amount;
                        $change = $after - $before;
                        $type = 'Penyesuaian stok';
                    } else {
                        $after = $before - $amount;
                        $change = -$amount;
                        $type = 'Penyesuaian stok';
                    }
                    if ($after < 0) throw new RuntimeException('Stok tidak boleh menjadi negatif.');
                    $pdo->prepare('UPDATE products SET stock = ? WHERE id = ?')->execute([$after, $productId]);
                    if ($change !== 0) {
                        $mutation = $pdo->prepare("
                            INSERT INTO stock_mutations
                            (product_id, mutation_type, quantity_change, stock_before, stock_after, reason_text, order_id, admin_id, created_at)
                            VALUES (?, ?, ?, ?, ?, ?, NULL, ?, NOW())
                        ");
                        $mutation->execute([$productId, $type, $change, $before, $after, $reason !== '' ? $reason : null, (int) $_SESSION['admin_id']]);
                    }
                    $feedback = 'Stok berhasil diperbarui.';
                }
                $pdo->commit();
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                $error = $exception instanceof RuntimeException ? $exception->getMessage() : 'Perubahan stok gagal disimpan.';
            }
        }
    }
}

$search = trim((string) ($_GET['search'] ?? ''));
$categoryFilter = (int) ($_GET['category'] ?? 0);
$statusFilter = (string) ($_GET['status'] ?? '');
$where = [];
$params = [];
if ($search !== '') { $where[] = 'p.name LIKE ?'; $params[] = '%' . $search . '%'; }
if ($categoryFilter > 0) { $where[] = 'p.category_id = ?'; $params[] = $categoryFilter; }
$sql = "SELECT p.*, c.name category_name FROM products p LEFT JOIN categories c ON c.id=p.category_id";
if ($where) $sql .= ' WHERE ' . implode(' AND ', $where);
$sql .= ' ORDER BY c.name, p.name';
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$products = $stmt->fetchAll();
$filteredProducts = array_values(array_filter($products, function ($product) use ($statusFilter) {
    $stock = (int) $product['stock'];
    $minimum = array_key_exists('min_stock', $product) ? (int) $product['min_stock'] : 5;
    $status = (int) $product['is_available'] !== 1 ? 'inactive' : ($stock === 0 ? 'out' : ($stock <= $minimum ? 'low' : 'safe'));
    return $statusFilter === '' || $statusFilter === $status;
}));
$categories = $pdo->query('SELECT id,name FROM categories ORDER BY sort_order,name')->fetchAll();

$mutationWhere = [];
$mutationParams = [];
$mutationProduct = (int) ($_GET['mutation_product'] ?? 0);
$mutationType = (string) ($_GET['mutation_type'] ?? '');
$mutationDate = (string) ($_GET['mutation_date'] ?? '');
if ($migrationReady) {
    if ($mutationProduct > 0) { $mutationWhere[] = 'sm.product_id = ?'; $mutationParams[] = $mutationProduct; }
    if ($mutationType !== '') { $mutationWhere[] = 'sm.mutation_type = ?'; $mutationParams[] = $mutationType; }
    if (preg_match('/\A\d{4}-\d{2}-\d{2}\z/D', $mutationDate)) { $mutationWhere[] = 'DATE(sm.created_at) = ?'; $mutationParams[] = $mutationDate; }
    $mutationSql = 'SELECT sm.*,p.name product_name FROM stock_mutations sm JOIN products p ON p.id=sm.product_id';
    if ($mutationWhere) $mutationSql .= ' WHERE ' . implode(' AND ', $mutationWhere);
    $mutationSql .= ' ORDER BY sm.created_at DESC, sm.id DESC LIMIT 200';
    $mutationStmt = $pdo->prepare($mutationSql);
    $mutationStmt->execute($mutationParams);
    $mutations = $mutationStmt->fetchAll();
} else {
    $mutations = [];
}
$summary = ['total'=>count($products),'safe'=>0,'low'=>0,'out'=>0,'inactive'=>0];
foreach ($products as $product) {
    $stock=(int)$product['stock']; $minimum=(int)($product['min_stock'] ?? 5);
    if ((int)$product['is_available']!==1) $summary['inactive']++;
    elseif ($stock===0) $summary['out']++;
    elseif ($stock <= $minimum) $summary['low']++;
    else $summary['safe']++;
}
?>
<!doctype html>
<html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Inventaris - Admin WASIBU</title>
<link href="../assets/vendor/bootstrap/css/bootstrap.min.css" rel="stylesheet"><link href="../assets/vendor/bootstrap-icons/bootstrap-icons.css" rel="stylesheet"><link rel="stylesheet" href="../assets/css/style.css"></head>
<body class="admin-app admin-shell"><?php require __DIR__ . '/navbar.php'; ?>
<main class="container admin-main"><div class="container-fluid px-0 py-4">
<h1 class="h3 mb-1">Inventaris Stok</h1>
<p class="text-secondary mb-4">Kelola stok per porsi, batas minimum, dan riwayat perubahan.</p>
<?php if ($error): ?><div class="alert alert-danger"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>
<?php if ($feedback): ?><div class="alert alert-success"><?= htmlspecialchars($feedback, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>
<?php if (!$migrationReady): ?><div class="alert alert-warning">Batas minimum dan riwayat mutasi belum tersedia. Jalankan <code>action-02-migration.sql</code> secara manual.</div><?php endif; ?>
<div class="row g-3 mb-4">
<div class="col-6 col-lg-3"><div class="card p-3"><small>Total menu</small><strong class="d-block fs-4"><?= $summary['total'] ?></strong></div></div>
<div class="col-6 col-lg-3"><div class="card p-3"><small>Stok aman</small><strong class="d-block fs-4"><?= $summary['safe'] ?></strong></div></div>
<div class="col-6 col-lg-3"><div class="card p-3"><small>Stok menipis</small><strong class="d-block fs-4"><?= $summary['low'] ?></strong></div></div>
<div class="col-6 col-lg-3"><div class="card p-3"><small>Stok habis / nonaktif</small><strong class="d-block fs-4"><?= $summary['out'] ?> / <?= $summary['inactive'] ?></strong></div></div>
</div>
<form class="row g-2 mb-3" method="get">
<div class="col-md-4"><input class="form-control" name="search" value="<?= htmlspecialchars($search, ENT_QUOTES, 'UTF-8') ?>" placeholder="Cari menu"></div>
<div class="col-md-3"><select class="form-select" name="category"><option value="0">Semua kategori</option><?php foreach($categories as $category): ?><option value="<?= (int)$category['id'] ?>" <?= $categoryFilter==(int)$category['id']?'selected':'' ?>><?= htmlspecialchars($category['name'], ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?></select></div>
<div class="col-md-3"><select class="form-select" name="status"><option value="">Semua status</option><option value="safe" <?= $statusFilter==='safe'?'selected':'' ?>>Aman</option><option value="low" <?= $statusFilter==='low'?'selected':'' ?>>Menipis</option><option value="out" <?= $statusFilter==='out'?'selected':'' ?>>Habis</option><option value="inactive" <?= $statusFilter==='inactive'?'selected':'' ?>>Nonaktif</option></select></div>
<div class="col-md-2"><button class="btn btn-dark">Filter</button></div>
</form>
<div class="table-responsive"><table class="table align-middle"><thead><tr><th>Menu</th><th>Kategori</th><th>Stok</th><th>Batas minimum</th><th>Status</th><th>Diperbarui</th><th>Aksi</th></tr></thead><tbody>
<?php foreach($filteredProducts as $product): ?>
<?php
$stock = (int) ($product['stock'] ?? 0);
$minimum = array_key_exists('min_stock', $product) ? (int) $product['min_stock'] : 5;
$status = (int) ($product['is_available'] ?? 0) !== 1
    ? 'Nonaktif'
    : ($stock === 0 ? 'Habis' : ($stock <= $minimum ? 'Menipis' : 'Aman'));
?>
<tr><td><strong><?= htmlspecialchars($product['name'], ENT_QUOTES, 'UTF-8') ?></strong></td><td><?= htmlspecialchars($product['category_name']??'-', ENT_QUOTES, 'UTF-8') ?></td><td><?= $stock ?></td><td><?= $minimum ?></td><td><?= htmlspecialchars($status, ENT_QUOTES, 'UTF-8') ?></td><td><?= htmlspecialchars($product['updated_at'], ENT_QUOTES, 'UTF-8') ?></td><td>
<details><summary>Kelola</summary>
<form method="post" class="mt-2"><input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>"><input type="hidden" name="product_id" value="<?= (int)$product['id'] ?>"><input type="hidden" name="action" value="restock"><input class="form-control form-control-sm mb-1" type="number" name="amount" min="1" required placeholder="Jumlah restock"><input class="form-control form-control-sm mb-1" name="reason" placeholder="Alasan"><button class="btn btn-sm btn-success">Restock</button></form>
<form method="post" class="mt-2"><input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>"><input type="hidden" name="product_id" value="<?= (int)$product['id'] ?>"><input type="hidden" name="action" value="adjust"><select class="form-select form-select-sm mb-1" name="adjust_mode"><option value="set">Tetapkan stok aktual</option><option value="reduce">Kurangi rusak/koreksi</option></select><input class="form-control form-control-sm mb-1" type="number" name="amount" min="0" required placeholder="Jumlah"><input class="form-control form-control-sm mb-1" name="reason" placeholder="Alasan"><button class="btn btn-sm btn-warning">Penyesuaian</button></form>
<form method="post" class="mt-2"><input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>"><input type="hidden" name="product_id" value="<?= (int)$product['id'] ?>"><input type="hidden" name="action" value="set_minimum"><input class="form-control form-control-sm mb-1" type="number" name="min_stock" min="0" value="<?= $minimum ?>" required><button class="btn btn-sm btn-secondary">Simpan batas</button></form>
</details></td></tr><?php endforeach; ?>
</tbody></table></div>
<h2 class="h5 mt-4">Riwayat Mutasi</h2>
<?php if (!$migrationReady): ?><p class="text-muted">Riwayat tersedia setelah migration dijalankan.</p><?php else: ?>
<form class="row g-2 mb-3" method="get"><input type="hidden" name="search" value="<?= htmlspecialchars($search, ENT_QUOTES, 'UTF-8') ?>"><div class="col-md-3"><select class="form-select" name="mutation_product"><option value="0">Semua produk</option><?php foreach($products as $product): ?><option value="<?= (int)$product['id'] ?>" <?= $mutationProduct==(int)$product['id']?'selected':'' ?>><?= htmlspecialchars($product['name'], ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?></select></div><div class="col-md-3"><select class="form-select" name="mutation_type"><option value="">Semua jenis</option><?php foreach(['Restock','Penjualan reguler','Penjualan paket/promo','Penyesuaian stok','Pengembalian stok'] as $type): ?><option <?= $mutationType==$type?'selected':'' ?>><?= $type ?></option><?php endforeach; ?></select></div><div class="col-md-2"><input class="form-control" type="date" name="mutation_date" value="<?= htmlspecialchars($mutationDate, ENT_QUOTES, 'UTF-8') ?>"></div><div class="col-md-2"><button class="btn btn-dark">Filter</button></div></form>
<div class="table-responsive"><table class="table table-sm"><thead><tr><th>Waktu WIB</th><th>Produk</th><th>Jenis</th><th>Perubahan</th><th>Sebelum</th><th>Sesudah</th><th>Keterangan</th></tr></thead><tbody><?php foreach($mutations as $mutation): ?><tr><td><?= htmlspecialchars($mutation['created_at'], ENT_QUOTES, 'UTF-8') ?></td><td><?= htmlspecialchars($mutation['product_name'], ENT_QUOTES, 'UTF-8') ?></td><td><?= htmlspecialchars($mutation['mutation_type'], ENT_QUOTES, 'UTF-8') ?></td><td><?= (int)$mutation['quantity_change']>0?'+'.(int)$mutation['quantity_change']:(int)$mutation['quantity_change'] ?></td><td><?= (int)$mutation['stock_before'] ?></td><td><?= (int)$mutation['stock_after'] ?></td><td><?= htmlspecialchars((string)($mutation['reason_text']??''), ENT_QUOTES, 'UTF-8') ?></td></tr><?php endforeach; ?></tbody></table></div>
<?php endif; ?>
</div></main></body></html>
