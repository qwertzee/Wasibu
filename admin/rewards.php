<?php

session_start();

require_once __DIR__ . '/auth.php';
require_once '../config/database.php';
require_once '../config/action03.php';
require_once '../config/rewards.php';

$ready = action03TablesReady($pdo);
$catalogReady = $ready && action03RewardCatalogReady($pdo);
$customRewardReady = $catalogReady && action03CustomRewardSchemaReady($pdo);
$error = '';
$message = '';
$settings = null;
$products = [];
$variants = [];
$catalog = [];
$claims = [];

if ($ready && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!action03CsrfValid('admin', $_POST['csrf_token'] ?? null)) {
        $error = 'Sesi formulir tidak valid.';
    } else {
        $action = (string) ($_POST['action'] ?? '');
        try {
            if ($action === 'settings') {
                $rupiahPerPoint = filter_var($_POST['rupiah_per_point'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100000000]]);
                $silverMin = filter_var($_POST['silver_min_points'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000000]]);
                $goldMin = filter_var($_POST['gold_min_points'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 2, 'max_range' => 1000000]]);
                if ($rupiahPerPoint === false || $silverMin === false || $goldMin === false || $goldMin <= $silverMin) {
                    throw new RuntimeException('Aturan poin atau batas tier tidak valid.');
                }
                $pdo->beginTransaction();
                if (!$pdo->query('SELECT id FROM reward_settings WHERE id = 1 FOR UPDATE')->fetchColumn()) {
                    throw new RuntimeException('Pengaturan rewards tidak ditemukan.');
                }
                $stmt = $pdo->prepare("UPDATE reward_settings SET rupiah_per_point = ?, silver_min_points = ?, gold_min_points = ?, updated_by = ? WHERE id = 1");
                $stmt->execute([(int) $rupiahPerPoint, (int) $silverMin, (int) $goldMin, (int) $_SESSION['admin_id']]);
                $pdo->commit();
                $message = 'Aturan Wasibu Rewards diperbarui. Poin yang sudah tercatat tidak dihitung ulang.';
            } elseif (!$catalogReady) {
                throw new RuntimeException('Katalog rewards belum tersedia. Jalankan migration Action 04 terlebih dahulu.');
            } elseif ($action === 'save_reward') {
                $rewardId = filter_var($_POST['reward_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                $name = trim((string) ($_POST['name'] ?? ''));
                $rewardType = (string) ($_POST['reward_type'] ?? 'menu');
                $productId = filter_var($_POST['product_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                $variantId = filter_var($_POST['variant_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                $pointsRequired = filter_var($_POST['points_required'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000000]]);
                $stockQuantity = filter_var($_POST['stock_quantity'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 1000000]]);
                $minimumTier = (string) ($_POST['minimum_tier'] ?? '');
                $isActive = (int) ($_POST['is_active'] ?? 0) === 1 ? 1 : 0;
                if (
                    $name === ''
                    || mb_strlen($name) > 150
                    || !$pointsRequired
                    || !in_array($rewardType, ['menu', 'custom'], true)
                    || !in_array($minimumTier, ['Bronze', 'Silver', 'Gold'], true)
                    || ($rewardType === 'menu' && !$productId)
                    || ($rewardType === 'custom' && (!$customRewardReady || $stockQuantity === false || $stockQuantity < 1))
                ) {
                    throw new RuntimeException('Data reward tidak valid.');
                }
                $pdo->beginTransaction();
                $existingImage = null;
                if ($rewardId) {
                    $existingStmt = $pdo->prepare('SELECT reward_type, product_id, variant_id, image_path FROM reward_catalog WHERE id = ? FOR UPDATE');
                    $existingStmt->execute([(int) $rewardId]);
                    $existing = $existingStmt->fetch();
                    if (!$existing) {
                        throw new RuntimeException('Reward tidak ditemukan.');
                    }
                    $existingImage = (string) ($existing['image_path'] ?? '');
                    $pendingStmt = $pdo->prepare("SELECT id FROM reward_claims WHERE reward_id = ? AND status = 'pending' LIMIT 1");
                    $pendingStmt->execute([(int) $rewardId]);
                    if (
                        $pendingStmt->fetch()
                        && (
                            $rewardType !== (string) ($existing['reward_type'] ?? 'menu')
                            || (int) ($productId ?: 0) !== (int) ($existing['product_id'] ?: 0)
                            || (int) ($variantId ?: 0) !== (int) ($existing['variant_id'] ?: 0)
                        )
                    ) {
                        throw new RuntimeException('Sumber reward tidak dapat diubah saat ada klaim pending.');
                    }
                }
                if ($rewardType === 'menu') {
                    $productStmt = $pdo->prepare('SELECT id FROM products WHERE id = ? AND is_available = 1 FOR UPDATE');
                    $productStmt->execute([(int) $productId]);
                    if (!$productStmt->fetch()) {
                        throw new RuntimeException('Produk reward tidak tersedia.');
                    }
                    if ($variantId) {
                        $variantStmt = $pdo->prepare('SELECT id FROM product_variants WHERE id = ? AND product_id = ? AND is_available = 1 FOR UPDATE');
                        $variantStmt->execute([(int) $variantId, (int) $productId]);
                        if (!$variantStmt->fetch()) {
                            throw new RuntimeException('Varian reward tidak tersedia untuk produk tersebut.');
                        }
                    }
                }
                $imagePath = $existingImage;
                if (!empty($_FILES['reward_image']['name'])) {
                    $file = $_FILES['reward_image'];
                    $allowed = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
                    if (
                        (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
                        || !is_uploaded_file((string) ($file['tmp_name'] ?? ''))
                        || (int) ($file['size'] ?? 0) < 1
                        || (int) ($file['size'] ?? 0) > 2 * 1024 * 1024
                    ) {
                        throw new RuntimeException('Gambar reward harus valid dan maksimal 2 MB.');
                    }
                    $finfo = new finfo(FILEINFO_MIME_TYPE);
                    $mime = $finfo->file($file['tmp_name']);
                    $extension = strtolower(pathinfo((string) $file['name'], PATHINFO_EXTENSION));
                    $imageInfo = getimagesize($file['tmp_name']);
                    if (
                        !isset($allowed[$mime])
                        || $extension !== $allowed[$mime]
                        || !is_array($imageInfo)
                        || ($imageInfo['mime'] ?? '') !== $mime
                    ) {
                        throw new RuntimeException('Gambar reward harus berupa JPG, PNG, atau WebP yang valid.');
                    }
                    $directory = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'rewards';
                    if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
                        throw new RuntimeException('Direktori gambar reward tidak tersedia.');
                    }
                    $imagePath = 'assets/uploads/rewards/' . bin2hex(random_bytes(16)) . '.' . $allowed[$mime];
                    if (!move_uploaded_file($file['tmp_name'], dirname(__DIR__) . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $imagePath))) {
                        throw new RuntimeException('Gambar reward gagal disimpan.');
                    }
                }
                if ($rewardId && $customRewardReady) {
                    $stmt = $pdo->prepare("UPDATE reward_catalog SET name = ?, reward_type = ?, product_id = ?, variant_id = ?, image_path = ?, stock_quantity = ?, points_required = ?, minimum_tier = ?, is_active = ? WHERE id = ?");
                    $stmt->execute([
                        $name,
                        $rewardType,
                        $rewardType === 'menu' ? (int) $productId : null,
                        $rewardType === 'menu' && $variantId ? (int) $variantId : null,
                        $rewardType === 'custom' ? $imagePath : null,
                        $rewardType === 'custom' ? (int) $stockQuantity : null,
                        (int) $pointsRequired,
                        $minimumTier,
                        $isActive,
                        (int) $rewardId,
                    ]);
                } elseif ($rewardId) {
                    $stmt = $pdo->prepare("UPDATE reward_catalog SET name = ?, product_id = ?, variant_id = ?, points_required = ?, minimum_tier = ?, is_active = ? WHERE id = ?");
                    $stmt->execute([$name, (int) $productId, $variantId ?: null, (int) $pointsRequired, $minimumTier, $isActive, (int) $rewardId]);
                } elseif ($customRewardReady) {
                    $stmt = $pdo->prepare("INSERT INTO reward_catalog (name, reward_type, product_id, variant_id, image_path, stock_quantity, points_required, minimum_tier, is_active) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
                    $stmt->execute([
                        $name,
                        $rewardType,
                        $rewardType === 'menu' ? (int) $productId : null,
                        $rewardType === 'menu' && $variantId ? (int) $variantId : null,
                        $rewardType === 'custom' ? $imagePath : null,
                        $rewardType === 'custom' ? (int) $stockQuantity : null,
                        (int) $pointsRequired,
                        $minimumTier,
                        $isActive,
                    ]);
                } else {
                    $stmt = $pdo->prepare("INSERT INTO reward_catalog (name, product_id, variant_id, points_required, minimum_tier, is_active) VALUES (?, ?, ?, ?, ?, ?)");
                    $stmt->execute([$name, (int) $productId, $variantId ?: null, (int) $pointsRequired, $minimumTier, $isActive]);
                }
                $pdo->commit();
                $message = 'Katalog reward disimpan.';
            } elseif ($action === 'toggle_reward') {
                $rewardId = filter_var($_POST['reward_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if (!$rewardId) {
                    throw new RuntimeException('Reward tidak valid.');
                }
                $pdo->beginTransaction();
                $stmt = $pdo->prepare('UPDATE reward_catalog SET is_active = NOT is_active WHERE id = ?');
                $stmt->execute([(int) $rewardId]);
                $pdo->commit();
                $message = 'Status reward diperbarui.';
            } elseif ($action === 'complete_claim') {
                $claimId = filter_var($_POST['claim_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if (!$claimId) {
                    throw new RuntimeException('Klaim tidak valid.');
                }
                $pdo->beginTransaction();
                $claimStmt = $pdo->prepare("
                    SELECT rc.*, c.username AS customer_username
                    FROM reward_claims rc
                    JOIN customers c ON c.id = rc.customer_id
                    WHERE rc.id = ? FOR UPDATE
                ");
                $claimStmt->execute([(int) $claimId]);
                $claim = $claimStmt->fetch();
                if (!$claim || $claim['status'] !== 'pending') {
                    throw new RuntimeException('Klaim pending tidak ditemukan.');
                }
                $rewardStmt = $pdo->prepare('SELECT * FROM reward_catalog WHERE id = ? FOR UPDATE');
                $rewardStmt->execute([(int) $claim['reward_id']]);
                $reward = $rewardStmt->fetch();
                if (!$reward || (int) $reward['is_active'] !== 1) {
                    throw new RuntimeException('Reward tidak lagi aktif.');
                }
                if (
                    (int) $reward['points_required'] !== (int) $claim['points_required']
                    || (string) ($reward['reward_type'] ?? 'menu') !== (string) ($claim['reward_type'] ?? 'menu')
                    || (int) ($reward['product_id'] ?? 0) !== (int) ($claim['product_id'] ?? 0)
                    || (int) ($reward['variant_id'] ?? 0) !== (int) ($claim['variant_id'] ?? 0)
                ) {
                    throw new RuntimeException('Konfigurasi reward berubah. Klaim harus dibatalkan.');
                }
                $availability = action03RewardAvailability($pdo, $reward);
                if (!$availability['available']) {
                    throw new RuntimeException($availability['message']);
                }
                $settings = action03RewardSettings($pdo);
                $qualifying = action03QualifyingPoints($pdo, (int) $claim['customer_id']);
                $tier = action03MembershipTier($qualifying, $settings);
                if (action03RewardTierRank($tier['name']) < action03RewardTierRank((string) $reward['minimum_tier'])) {
                    throw new RuntimeException('Membership customer tidak lagi memenuhi syarat.');
                }
                $redeemable = action03PointsBalance($pdo, (int) $claim['customer_id']);
                if ($redeemable < (int) $claim['points_required']) {
                    throw new RuntimeException('Saldo poin dapat ditukar tidak mencukupi.');
                }
                $stockBefore = 0;
                $stockAfter = 0;
                if (($claim['reward_type'] ?? 'menu') === 'custom') {
                    $stockBefore = (int) $claim['stock_quantity'];
                    if ($stockBefore < 1) {
                        throw new RuntimeException('Stok reward tidak mencukupi.');
                    }
                    $stockUpdate = $pdo->prepare('UPDATE reward_catalog SET stock_quantity = stock_quantity - 1 WHERE id = ? AND stock_quantity >= 1');
                    $stockUpdate->execute([(int) $claim['reward_id']]);
                    if ($stockUpdate->rowCount() !== 1) {
                        throw new RuntimeException('Stok reward berubah saat klaim diproses.');
                    }
                    $stockAfter = $stockBefore - 1;
                } else {
                    $productStmt = $pdo->prepare('SELECT id, name, stock FROM products WHERE id = ? FOR UPDATE');
                    $productStmt->execute([(int) $claim['product_id']]);
                    $product = $productStmt->fetch();
                    if (!$product || (int) $product['stock'] < 1) {
                        throw new RuntimeException('Stok reward tidak mencukupi.');
                    }
                    $stockUpdate = $pdo->prepare('UPDATE products SET stock = stock - 1 WHERE id = ? AND stock >= 1');
                    $stockUpdate->execute([(int) $claim['product_id']]);
                    if ($stockUpdate->rowCount() !== 1) {
                        throw new RuntimeException('Stok reward berubah saat klaim diproses.');
                    }
                    $stockBefore = (int) $product['stock'];
                    $stockAfter = $stockBefore - 1;
                }
                $pdo->prepare("
                    INSERT INTO stock_mutations
                        (product_id, variant_id, reward_claim_id, mutation_type, quantity_change, stock_before, stock_after, reason_text, order_id, admin_id, created_at)
                    VALUES (?, ?, ?, 'Penukaran reward', -1, ?, ?, 'Penukaran reward pelanggan', NULL, ?, NOW())
                ")->execute([
                    ($claim['reward_type'] ?? 'menu') === 'menu' ? (int) $claim['product_id'] : null,
                    ($claim['reward_type'] ?? 'menu') === 'menu' && !empty($claim['variant_id']) ? (int) $claim['variant_id'] : null,
                    (int) $claim['id'],
                    $stockBefore,
                    $stockAfter,
                    (int) $_SESSION['admin_id'],
                ]);
                $pdo->prepare("
                    INSERT INTO reward_ledger
                        (customer_id, reward_claim_id, event_type, points_change, description, idempotency_key)
                    VALUES (?, ?, 'reward_redemption', ?, ?, ?)
                ")->execute([
                    (int) $claim['customer_id'],
                    (int) $claim['id'],
                    -(int) $claim['points_required'],
                    'Penukaran reward ' . $reward['name'],
                    'reward-redemption-' . (int) $claim['id'],
                ]);
                $pdo->prepare("UPDATE reward_claims SET status = 'completed', completed_by = ?, completed_at = NOW() WHERE id = ?")->execute([(int) $_SESSION['admin_id'], (int) $claim['id']]);
                action03CreateCustomerNotification(
                    $pdo,
                    (int) $claim['customer_id'],
                    null,
                    'reward_completed',
                    'Reward telah diterima',
                    'Klaim ' . $claim['claim_code'] . ' telah diselesaikan dan ' . (int) $claim['points_required'] . ' poin telah dikurangi.',
                    'rewards.php',
                    'reward-completed-' . (int) $claim['id']
                );
                $pdo->commit();
                $message = 'Klaim reward selesai dan poin serta stok telah dikurangi.';
            } elseif ($action === 'cancel_claim') {
                $claimId = filter_var($_POST['claim_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if (!$claimId) {
                    throw new RuntimeException('Klaim tidak valid.');
                }
                $pdo->beginTransaction();
                $stmt = $pdo->prepare("SELECT id FROM reward_claims WHERE id = ? AND status = 'pending' FOR UPDATE");
                $stmt->execute([(int) $claimId]);
                if (!$stmt->fetch()) {
                    throw new RuntimeException('Klaim pending tidak ditemukan.');
                }
                $pdo->prepare("UPDATE reward_claims SET status = 'cancelled', cancelled_at = NOW() WHERE id = ?")->execute([(int) $claimId]);
                $pdo->commit();
                $message = 'Klaim reward dibatalkan.';
            } else {
                throw new RuntimeException('Aksi rewards tidak valid.');
            }
        } catch (PDOException $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Admin rewards action failed: ' . $exception->getMessage());
            $error = 'Perubahan rewards tidak dapat disimpan.';
        } catch (RuntimeException $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $error = $exception->getMessage();
        }
    }
}

if ($ready) {
    $settings = action03RewardSettings($pdo);
    $products = $pdo->query('SELECT id, name FROM products WHERE is_available = 1 ORDER BY name')->fetchAll();
    $variants = $pdo->query('SELECT id, product_id, name FROM product_variants WHERE is_available = 1 ORDER BY product_id, sort_order, id')->fetchAll();
}
if ($catalogReady) {
    $catalog = $pdo->query("
        SELECT rc.*, p.name AS product_name, p.image, p.slug AS product_slug, pv.name AS variant_name
        FROM reward_catalog rc
        LEFT JOIN products p ON p.id = rc.product_id
        LEFT JOIN product_variants pv ON pv.id = rc.variant_id
        ORDER BY rc.is_active DESC, rc.points_required, rc.id
    ")->fetchAll();
    $claims = $pdo->query("
        SELECT rc.*, c.username AS customer_username, c.name AS customer_name,
               r.name AS reward_name, p.name AS product_name, pv.name AS variant_name
        FROM reward_claims rc
        JOIN customers c ON c.id = rc.customer_id
        JOIN reward_catalog r ON r.id = rc.reward_id
        LEFT JOIN products p ON p.id = rc.product_id
        LEFT JOIN product_variants pv ON pv.id = rc.variant_id
        ORDER BY rc.created_at DESC, rc.id DESC
        LIMIT 100
    ")->fetchAll();
}
?>
<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Wasibu Rewards - Admin</title>
    <link href="../assets/vendor/bootstrap/css/bootstrap.min.css" rel="stylesheet">
    <link href="../assets/vendor/bootstrap-icons/bootstrap-icons.css" rel="stylesheet">
    <link rel="stylesheet" href="../assets/css/style.css">
    <link rel="stylesheet" href="../assets/css/action-03.css">
    <link rel="stylesheet" href="../assets/css/action-04.css">
</head>
<body class="admin-app admin-shell">
<?php require __DIR__ . '/navbar.php'; ?>
<main class="container admin-main">
    <div class="container-fluid px-0 py-4">
        <h1 class="h3 mb-1">Wasibu Rewards</h1>
        <p class="text-secondary mb-4">Atur poin, katalog reward, dan verifikasi klaim serah terima di kasir.</p>
        <?php if ($error): ?><div class="alert alert-danger" role="alert"><?= action03Esc($error) ?></div><?php endif; ?>
        <?php if ($message): ?><div class="alert alert-success" role="status"><?= action03Esc($message) ?></div><?php endif; ?>
        <?php if (!$ready): ?>
            <div class="alert alert-warning">Program Rewards menunggu instalasi <code>action-03-migration.sql</code>.</div>
        <?php else: ?>
            <section class="card border-0 shadow-sm rounded-4 mb-4">
                <div class="card-body p-4">
                    <h2 class="h5 fw-bold">Aturan poin dan tier</h2>
                    <form method="post" class="row g-3">
                        <input type="hidden" name="csrf_token" value="<?= action03Esc(action03CsrfToken('admin')) ?>">
                        <input type="hidden" name="action" value="settings">
                        <div class="col-md-4"><label class="form-label" for="rupiah-per-point">Rupiah per poin</label><input class="form-control" id="rupiah-per-point" name="rupiah_per_point" type="number" min="1" max="100000000" required value="<?= (int) $settings['rupiah_per_point'] ?>"></div>
                        <div class="col-md-4"><label class="form-label" for="silver-points">Batas Silver</label><input class="form-control" id="silver-points" name="silver_min_points" type="number" min="1" max="1000000" required value="<?= (int) $settings['silver_min_points'] ?>"></div>
                        <div class="col-md-4"><label class="form-label" for="gold-points">Batas Gold</label><input class="form-control" id="gold-points" name="gold_min_points" type="number" min="2" max="1000000" required value="<?= (int) $settings['gold_min_points'] ?>"></div>
                        <div class="col-12"><button class="btn btn-dark rounded-pill" type="submit">Simpan aturan</button></div>
                    </form>
                </div>
            </section>
            <?php if (!$catalogReady): ?>
                <div class="alert alert-warning">Katalog dan klaim reward menunggu instalasi <code>action-04-reward-redemption-migration.sql</code>.</div>
            <?php else: ?>
                <section class="card border-0 shadow-sm rounded-4 mb-4">
                    <div class="card-body p-4">
                        <h2 class="h5 fw-bold">Tambah reward</h2>
                        <form method="post" enctype="multipart/form-data" class="row g-3" data-reward-form>
                            <input type="hidden" name="csrf_token" value="<?= action03Esc(action03CsrfToken('admin')) ?>">
                            <input type="hidden" name="action" value="save_reward">
                            <input type="hidden" name="reward_id" value="">
                            <div class="col-md-4"><label class="form-label" for="reward-type">Jenis reward</label><select class="form-select" id="reward-type" name="reward_type" data-reward-type required><option value="menu">Produk Menu</option><option value="custom" <?= $customRewardReady ? '' : 'disabled' ?>>Hadiah Custom / Merchandise</option></select></div>
                            <div class="col-md-8"><label class="form-label" for="reward-name">Nama reward</label><input class="form-control" id="reward-name" name="name" maxlength="150" required></div>
                            <div class="col-md-4" data-menu-reward-fields><label class="form-label" for="reward-product">Produk</label><select class="form-select" id="reward-product" name="product_id" data-reward-product><option value="">Pilih produk</option><?php foreach ($products as $product): ?><option value="<?= (int) $product['id'] ?>"><?= action03Esc($product['name']) ?></option><?php endforeach; ?></select></div>
                            <div class="col-md-3" data-menu-reward-fields><label class="form-label" for="reward-variant">Varian (opsional)</label><select class="form-select" id="reward-variant" name="variant_id" data-reward-variant><option value="">Tanpa varian</option><?php foreach ($variants as $variant): ?><option value="<?= (int) $variant['id'] ?>" data-product="<?= (int) $variant['product_id'] ?>"><?= action03Esc($variant['name']) ?></option><?php endforeach; ?></select></div>
                            <div class="col-md-5" data-custom-reward-fields hidden><label class="form-label" for="reward-image">Gambar reward (opsional)</label><input class="form-control" id="reward-image" name="reward_image" type="file" accept="image/jpeg,image/png,image/webp"><small class="text-secondary">JPG, PNG, atau WebP, maksimal 2 MB.</small></div>
                            <div class="col-md-4" data-custom-reward-fields hidden><label class="form-label" for="reward-stock">Stok reward</label><input class="form-control" id="reward-stock" name="stock_quantity" type="number" min="1" max="1000000"></div>
                            <div class="col-md-4"><label class="form-label" for="reward-points">Poin dibutuhkan</label><input class="form-control" id="reward-points" name="points_required" type="number" min="1" max="1000000" required></div>
                            <div class="col-md-4"><label class="form-label" for="reward-tier">Minimum tier</label><select class="form-select" id="reward-tier" name="minimum_tier" required><option value="Bronze">Bronze</option><option value="Silver">Silver</option><option value="Gold">Gold</option></select></div>
                            <div class="col-md-4"><label class="form-label" for="reward-active">Status</label><select class="form-select" id="reward-active" name="is_active"><option value="0">Nonaktif</option><option value="1">Aktif</option></select></div>
                            <div class="col-12"><button class="btn btn-dark rounded-pill" type="submit">Simpan reward</button></div>
                        </form>
                    </div>
                </section>
                <section class="card border-0 shadow-sm rounded-4 mb-4">
                    <div class="card-body p-4">
                        <h2 class="h5 fw-bold">Katalog reward</h2>
                        <div class="table-responsive"><table class="table align-middle"><thead><tr><th>Reward</th><th>Produk / hadiah</th><th>Poin</th><th>Tier</th><th>Status</th><th>Aksi</th></tr></thead><tbody>
                            <?php if (!$catalog): ?><tr><td colspan="6" class="text-secondary text-center">Belum ada reward.</td></tr><?php endif; ?>
                            <?php foreach ($catalog as $reward): ?>
                                <tr><td><?= action03Esc($reward['name']) ?></td><td><?= ($reward['reward_type'] ?? 'menu') === 'custom' ? action03Esc('Merchandise · stok ' . (int) $reward['stock_quantity']) : action03Esc($reward['product_name']) . (!empty($reward['variant_name']) ? ' — ' . action03Esc($reward['variant_name']) : '') ?></td><td><?= (int) $reward['points_required'] ?></td><td><?= action03Esc($reward['minimum_tier']) ?></td><td><?= (int) $reward['is_active'] === 1 ? 'Aktif' : 'Nonaktif' ?></td><td>
                                    <button class="btn btn-sm btn-outline-dark rounded-pill" type="button" data-edit-reward="<?= action03Esc(json_encode($reward, JSON_UNESCAPED_UNICODE)) ?>">Edit</button>
                                    <form method="post" class="d-inline"><input type="hidden" name="csrf_token" value="<?= action03Esc(action03CsrfToken('admin')) ?>"><input type="hidden" name="action" value="toggle_reward"><input type="hidden" name="reward_id" value="<?= (int) $reward['id'] ?>"><button class="btn btn-sm btn-outline-secondary rounded-pill"><?= (int) $reward['is_active'] === 1 ? 'Nonaktifkan' : 'Aktifkan' ?></button></form>
                                </td></tr>
                            <?php endforeach; ?>
                        </tbody></table></div>
                    </div>
                </section>
                <section class="card border-0 shadow-sm rounded-4">
                    <div class="card-body p-4">
                        <h2 class="h5 fw-bold">Verifikasi klaim</h2>
                        <div class="table-responsive"><table class="table align-middle"><thead><tr><th>Kode</th><th>Customer</th><th>Reward</th><th>Poin</th><th>Status</th><th>Aksi</th></tr></thead><tbody>
                            <?php if (!$claims): ?><tr><td colspan="6" class="text-secondary text-center">Belum ada klaim.</td></tr><?php endif; ?>
                            <?php foreach ($claims as $claim): ?>
                                <tr><td class="fw-bold"><?= action03Esc($claim['claim_code']) ?></td><td><?= action03Esc($claim['customer_name']) ?> (<?= action03Esc($claim['customer_username']) ?>)</td><td><?= action03Esc($claim['reward_name']) ?><?= !empty($claim['variant_name']) ? ' — ' . action03Esc($claim['variant_name']) : '' ?></td><td><?= (int) $claim['points_required'] ?></td><td><?= action03Esc($claim['status']) ?></td><td>
                                    <?php if ($claim['status'] === 'pending'): ?>
                                        <form method="post" class="d-inline"><input type="hidden" name="csrf_token" value="<?= action03Esc(action03CsrfToken('admin')) ?>"><input type="hidden" name="action" value="complete_claim"><input type="hidden" name="claim_id" value="<?= (int) $claim['id'] ?>"><button class="btn btn-sm btn-dark rounded-pill">Konfirmasi serah terima</button></form>
                                        <form method="post" class="d-inline"><input type="hidden" name="csrf_token" value="<?= action03Esc(action03CsrfToken('admin')) ?>"><input type="hidden" name="action" value="cancel_claim"><input type="hidden" name="claim_id" value="<?= (int) $claim['id'] ?>"><button class="btn btn-sm btn-outline-secondary rounded-pill">Batalkan</button></form>
                                    <?php endif; ?>
                                </td></tr>
                            <?php endforeach; ?>
                        </tbody></table></div>
                    </div>
                </section>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</main>
<script src="../assets/js/action-04.js"></script>
</body>
</html>
