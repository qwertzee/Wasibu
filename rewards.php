<?php

session_start();

require_once __DIR__ . '/config/navigation.php';
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/action03.php';
require_once __DIR__ . '/config/rewards.php';

if (empty($_SESSION['customer_id'])) {
    header('Location: login.php');
    exit;
}

$customerId = (int) $_SESSION['customer_id'];
$ready = action03TablesReady($pdo);
$catalogReady = $ready && action03RewardCatalogReady($pdo);
$customRewardReady = $catalogReady && action03CustomRewardSchemaReady($pdo);
$settings = null;
$balance = 0;
$qualifyingPoints = 0;
$tier = null;
$ledger = [];
$rewards = [];
$claims = [];
$error = '';
$message = '';
if ($ready) {
    $settings = action03RewardSettings($pdo);
    $balance = action03PointsBalance($pdo, $customerId);
    $qualifyingPoints = action03QualifyingPoints($pdo, $customerId);
    $tier = action03MembershipTier($qualifyingPoints, $settings);
    $ledgerStmt = $pdo->prepare('SELECT points_change, description, created_at FROM reward_ledger WHERE customer_id = ? ORDER BY created_at DESC, id DESC LIMIT 100');
    $ledgerStmt->execute([$customerId]);
    $ledger = $ledgerStmt->fetchAll();
}
if ($catalogReady && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!action03CsrfValid('customer', $_POST['csrf_token'] ?? null)) {
        $error = 'Sesi formulir tidak valid.';
    } else {
        $action = (string) ($_POST['action'] ?? '');
        try {
            $pdo->beginTransaction();
            $customerLock = $pdo->prepare('SELECT id FROM customers WHERE id = ? FOR UPDATE');
            $customerLock->execute([$customerId]);
            if (!$customerLock->fetch()) {
                throw new RuntimeException('Akun customer tidak ditemukan.');
            }
            $pendingStmt = $pdo->prepare("SELECT id FROM reward_claims WHERE customer_id = ? AND status = 'pending' FOR UPDATE");
            $pendingStmt->execute([$customerId]);
            $pendingClaim = $pendingStmt->fetch();

            if ($action === 'request') {
                if ($pendingClaim) {
                    throw new RuntimeException('Selesaikan atau batalkan klaim pending sebelum membuat klaim baru.');
                }
                $rewardId = filter_var($_POST['reward_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if (!$rewardId) {
                    throw new RuntimeException('Reward tidak valid.');
                }
                $rewardColumns = $customRewardReady
                    ? 'rc.*, p.name AS product_name, p.stock, p.is_available, p.image, p.slug AS product_slug,
                       pv.name AS variant_name, pv.is_available AS variant_available'
                    : 'rc.*, p.name AS product_name, p.stock, p.is_available, p.image, p.slug AS product_slug,
                       pv.name AS variant_name, pv.is_available AS variant_available';
                $rewardStmt = $pdo->prepare("
                    SELECT $rewardColumns
                    FROM reward_catalog rc
                    LEFT JOIN products p ON p.id = rc.product_id
                    LEFT JOIN product_variants pv ON pv.id = rc.variant_id AND pv.product_id = rc.product_id
                    WHERE rc.id = ? FOR UPDATE
                ");
                $rewardStmt->execute([(int) $rewardId]);
                $reward = $rewardStmt->fetch();
                if (!$reward || (int) $reward['is_active'] !== 1) {
                    throw new RuntimeException('Reward tidak aktif.');
                }
                $availability = action03RewardAvailability($pdo, $reward);
                if (!$availability['available']) {
                    throw new RuntimeException($availability['message']);
                }
                $currentTier = action03MembershipTier(action03QualifyingPoints($pdo, $customerId), $settings);
                if (action03RewardTierRank($currentTier['name']) < action03RewardTierRank((string) $reward['minimum_tier'])) {
                    throw new RuntimeException('Tier membership belum memenuhi syarat reward ini.');
                }
                $redeemable = action03PointsBalance($pdo, $customerId);
                if ($redeemable < (int) $reward['points_required']) {
                    throw new RuntimeException('Saldo poin yang dapat ditukar tidak mencukupi.');
                }
                $claimCode = action03RewardClaimCode($pdo);
                $idempotencyKey = 'reward-request-' . bin2hex(random_bytes(16));
                $claimColumns = $customRewardReady
                    ? '(customer_id, reward_id, reward_type, product_id, variant_id, points_required, stock_quantity, claim_code, status, idempotency_key)'
                    : '(customer_id, reward_id, product_id, variant_id, points_required, claim_code, status, idempotency_key)';
                $claimValues = $customRewardReady
                    ? 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, \'pending\', ?)'
                    : 'VALUES (?, ?, ?, ?, ?, ?, \'pending\', ?)';
                $claimStmt = $pdo->prepare("INSERT INTO reward_claims $claimColumns $claimValues");
                $claimParams = $customRewardReady
                    ? [
                        $customerId,
                        (int) $reward['id'],
                        (string) ($reward['reward_type'] ?? 'menu'),
                        !empty($reward['product_id']) ? (int) $reward['product_id'] : null,
                        !empty($reward['variant_id']) ? (int) $reward['variant_id'] : null,
                        (int) $reward['points_required'],
                        ($reward['reward_type'] ?? 'menu') === 'custom' ? (int) $reward['stock_quantity'] : null,
                        $claimCode,
                        $idempotencyKey,
                    ]
                    : [
                        $customerId,
                        (int) $reward['id'],
                        !empty($reward['product_id']) ? (int) $reward['product_id'] : null,
                        !empty($reward['variant_id']) ? (int) $reward['variant_id'] : null,
                        (int) $reward['points_required'],
                        $claimCode,
                        $idempotencyKey,
                    ];
                $claimStmt->execute($claimParams);
                $pdo->commit();
                $message = 'Klaim reward dibuat. Tunjukkan kode ' . $claimCode . ' kepada kasir.';
            } elseif ($action === 'cancel') {
                $claimId = filter_var($_POST['claim_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                $claimStmt = $pdo->prepare("SELECT id FROM reward_claims WHERE id = ? AND customer_id = ? AND status = 'pending' FOR UPDATE");
                $claimStmt->execute([(int) $claimId, $customerId]);
                if (!$claimStmt->fetch()) {
                    throw new RuntimeException('Klaim pending tidak ditemukan.');
                }
                $pdo->prepare("UPDATE reward_claims SET status = 'cancelled', cancelled_at = NOW() WHERE id = ?")->execute([(int) $claimId]);
                $pdo->commit();
                $message = 'Klaim reward dibatalkan. Poin dan stok tidak berubah.';
            } else {
                throw new RuntimeException('Aksi reward tidak valid.');
            }
        } catch (PDOException $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Reward claim request failed: ' . $exception->getMessage());
            $error = 'Klaim reward tidak dapat diproses.';
        } catch (RuntimeException $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $error = $exception->getMessage();
        }
    }
}
if ($catalogReady) {
    $rewardStmt = $pdo->query("
        SELECT rc.*, p.name AS product_name, p.image, p.slug AS product_slug, p.stock, p.is_available,
               pv.name AS variant_name, pv.is_available AS variant_available
        FROM reward_catalog rc
        LEFT JOIN products p ON p.id = rc.product_id
        LEFT JOIN product_variants pv ON pv.id = rc.variant_id AND pv.product_id = rc.product_id
        WHERE rc.is_active = 1
        ORDER BY rc.points_required, rc.id
    ");
    $rewards = $rewardStmt->fetchAll();
    $claimStmt = $pdo->prepare("
        SELECT rc.*, r.name AS reward_name
        FROM reward_claims rc
        JOIN reward_catalog r ON r.id = rc.reward_id
        WHERE rc.customer_id = ?
        ORDER BY rc.created_at DESC, rc.id DESC
        LIMIT 50
    ");
    $claimStmt->execute([$customerId]);
    $claims = $claimStmt->fetchAll();
}

?>
<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Wasibu Rewards - WASIBU</title>
    <link href="assets/vendor/bootstrap/css/bootstrap.min.css" rel="stylesheet">
    <link href="assets/vendor/bootstrap-icons/bootstrap-icons.css" rel="stylesheet">
    <link rel="stylesheet" href="assets/css/style.css">
    <link rel="stylesheet" href="assets/css/action-03.css">
    <link rel="stylesheet" href="assets/css/action-04.css">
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
        <h1 class="h2 fw-bold">Wasibu Rewards</h1>
        <p class="text-secondary">Program poin untuk pelanggan terdaftar WASIBU.</p>
        <?php if (!$ready): ?>
            <div class="alert alert-warning">Wasibu Rewards menunggu instalasi <code>action-03-migration.sql</code>. Pesanan lama tidak akan memperoleh poin otomatis.</div>
        <?php else: ?>
            <section class="a04-membership-card a04-membership-<?= strtolower($tier['name']) ?> mb-4" aria-label="Kartu keanggotaan">
                <div class="d-flex justify-content-between align-items-start gap-3">
                    <div>
                        <span class="a04-membership-brand">WASIBU REWARDS</span>
                        <h2 class="h3 fw-bold mb-1"><?= action03Esc($tier['name']) ?></h2>
                        <p class="mb-1">Poin dapat ditukar <strong><?= $balance ?> poin</strong></p>
                        <p class="small mb-0">Poin kualifikasi tier: <strong><?= $qualifyingPoints ?></strong></p>
                    </div>
                    <i class="bi <?= $tier['name'] === 'Gold' ? 'bi-trophy-fill' : ($tier['name'] === 'Silver' ? 'bi-award-fill' : 'bi-award') ?> a04-membership-icon" aria-hidden="true"></i>
                </div>
                <?php if ($tier['next_name'] !== null): ?>
                    <div class="mt-3">
                        <div class="d-flex justify-content-between small mb-1"><span>Menuju <?= action03Esc($tier['next_name']) ?></span><span><?= max(0, $tier['next_points'] - $qualifyingPoints) ?> poin lagi</span></div>
                        <div class="progress" role="progressbar" aria-label="Progress tier" aria-valuenow="<?= (int) $tier['progress'] ?>" aria-valuemin="0" aria-valuemax="100">
                            <div class="progress-bar" style="width: <?= (int) $tier['progress'] ?>%"></div>
                        </div>
                    </div>
                <?php else: ?>
                    <p class="mt-3 mb-0"><strong>Tier tertinggi tercapai.</strong> Akses seluruh reward, termasuk reward eksklusif Gold.</p>
                <?php endif; ?>
            </section>
            <div class="card border-0 shadow-sm rounded-4 mb-4">
                <div class="card-body p-4">
                    <h2 class="h5 fw-bold">Cara memperoleh poin</h2>
                    <p class="mb-2">Setiap Rp<?= number_format((int) $settings['rupiah_per_point'], 0, ',', '.') ?> dari total pesanan yang telah dibayar dan selesai memperoleh 1 poin. Perhitungan dibulatkan ke bawah berdasarkan total tercatat setelah diskon.</p>
                    <p class="small text-secondary mb-0">Tier: Bronze 0–<?= (int) $settings['silver_min_points'] - 1 ?> poin, Silver <?= (int) $settings['silver_min_points'] ?>–<?= (int) $settings['gold_min_points'] - 1 ?> poin, Gold mulai <?= (int) $settings['gold_min_points'] ?> poin. Penukaran mengurangi saldo dapat ditukar tetapi tidak menurunkan tier.</p>
                </div>
            </div>
            <?php if ($error): ?><div class="alert alert-danger" role="alert"><?= action03Esc($error) ?></div><?php endif; ?>
            <?php if ($message): ?><div class="alert alert-success" role="status"><?= action03Esc($message) ?></div><?php endif; ?>
            <?php if (!$catalogReady): ?>
                <div class="alert alert-warning">Katalog penukaran menunggu instalasi <code>action-04-reward-redemption-migration.sql</code>. Poin dan riwayat tetap tersedia.</div>
            <?php else: ?>
                <section class="mb-4" aria-labelledby="redeem-rewards-title">
                    <h2 class="h4 fw-bold mb-2" id="redeem-rewards-title">Tukar Poin</h2>
                    <p class="text-secondary">Poin dipotong saat kasir mengonfirmasi serah terima reward. Tunjukkan kode klaim kepada kasir.</p>
                    <?php if (!$rewards): ?>
                        <div class="card border-0 shadow-sm rounded-4"><div class="card-body p-4 text-secondary">Belum ada reward aktif.</div></div>
                    <?php else: ?>
                        <div class="row g-3">
                            <?php foreach ($rewards as $reward): ?>
                                <?php
                                $availability = action03RewardAvailability($pdo, $reward);
                                $tierEligible = action03RewardTierRank($tier['name']) >= action03RewardTierRank((string) $reward['minimum_tier']);
                                $pointsEligible = $balance >= (int) $reward['points_required'];
                                $canRedeem = $availability['available'] && $tierEligible && $pointsEligible;
                                $reason = !$availability['available'] ? $availability['message'] : (!$tierEligible ? 'Memerlukan tier ' . $reward['minimum_tier'] . '.' : (!$pointsEligible ? 'Poin dapat ditukar belum mencukupi.' : ''));
                                ?>
                                <div class="col-md-6">
                                    <article class="card border-0 shadow-sm rounded-4 h-100 a04-reward-card">
                                        <div class="card-body p-3 d-flex flex-column">
                                            <?php $rewardImage = action03RewardImageUrl($reward); ?>
                                            <?php if ($rewardImage): ?>
                                                <img class="a04-reward-image mb-3" src="<?= action03Esc($rewardImage) ?>" alt="<?= action03Esc($reward['name']) ?>">
                                            <?php else: ?>
                                                <div class="a04-reward-image a04-reward-placeholder mb-3" aria-hidden="true"><i class="bi bi-gift"></i></div>
                                            <?php endif; ?>
                                            <h3 class="h6 fw-bold"><?= action03Esc($reward['name']) ?></h3>
                                            <p class="small mb-1"><?= (int) $reward['points_required'] ?> poin · Minimum <?= action03Esc($reward['minimum_tier']) ?></p>
                                            <p class="small text-secondary"><?= action03Esc(!empty($reward['variant_name']) ? $reward['variant_name'] : ($reward['product_name'] ?? 'Hadiah custom')) ?></p>
                                            <?php if ($canRedeem): ?>
                                                <form method="post" class="mt-auto">
                                                    <input type="hidden" name="csrf_token" value="<?= action03Esc(action03CsrfToken('customer')) ?>">
                                                    <input type="hidden" name="action" value="request">
                                                    <input type="hidden" name="reward_id" value="<?= (int) $reward['id'] ?>">
                                                    <button class="btn btn-dark rounded-pill" type="submit">Tukar Poin</button>
                                                </form>
                                            <?php else: ?>
                                                <button class="btn btn-outline-secondary rounded-pill mt-auto" type="button" disabled><?= action03Esc($reason) ?></button>
                                            <?php endif; ?>
                                        </div>
                                    </article>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </section>
                <section aria-labelledby="reward-claims-title">
                    <h2 class="h4 fw-bold mb-3" id="reward-claims-title">Klaim Reward</h2>
                    <?php if (!$claims): ?>
                        <div class="card border-0 shadow-sm rounded-4"><div class="card-body p-4 text-secondary">Belum ada klaim reward.</div></div>
                    <?php else: ?>
                        <div class="table-responsive card border-0 shadow-sm rounded-4">
                            <table class="table align-middle mb-0"><thead><tr><th>Kode</th><th>Reward</th><th>Status</th><th>Tanggal</th><th></th></tr></thead><tbody>
                                <?php foreach ($claims as $claim): ?>
                                    <tr><td class="fw-bold"><?= action03Esc($claim['claim_code']) ?></td><td><?= action03Esc($claim['reward_name']) ?></td><td><?= action03Esc($claim['status']) ?></td><td><?= action03Esc(action03Date($claim['created_at'])) ?></td><td>
                                        <?php if ($claim['status'] === 'pending'): ?>
                                            <form method="post"><input type="hidden" name="csrf_token" value="<?= action03Esc(action03CsrfToken('customer')) ?>"><input type="hidden" name="action" value="cancel"><input type="hidden" name="claim_id" value="<?= (int) $claim['id'] ?>"><button class="btn btn-sm btn-outline-secondary rounded-pill">Batalkan</button></form>
                                        <?php endif; ?>
                                    </td></tr>
                                <?php endforeach; ?>
                            </tbody></table>
                        </div>
                    <?php endif; ?>
                </section>
            <?php endif; ?>
            <section aria-labelledby="rewards-history">
                <h2 class="h4 fw-bold mb-3" id="rewards-history">Riwayat poin</h2>
                <?php if (!$ledger): ?>
                    <div class="card border-0 shadow-sm rounded-4"><div class="card-body p-4 text-secondary">Belum ada transaksi poin.</div></div>
                <?php else: ?>
                    <div class="table-responsive card border-0 shadow-sm rounded-4">
                        <table class="table align-middle mb-0">
                            <thead><tr><th>Tanggal</th><th>Aktivitas</th><th class="text-end">Poin</th></tr></thead>
                            <tbody>
                                <?php foreach ($ledger as $entry): ?>
                                    <tr>
                                        <td><?= action03Esc(action03Date($entry['created_at'])) ?></td>
                                        <td><?= action03Esc($entry['description']) ?></td>
                                        <td class="text-end fw-semibold"><?= (int) $entry['points_change'] > 0 ? '+' : '' ?><?= (int) $entry['points_change'] ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </section>
        <?php endif; ?>
    </div>
</main>
<?php require __DIR__ . '/config/customer-footer.php'; ?>
</body>
</html>
