<?php

session_start();

require_once __DIR__ . '/auth.php';
require_once '../config/database.php';
require_once '../config/action03.php';
require_once '../config/rewards.php';

function action03ComplaintRedirectAdmin(int $complaintId, string $type, string $message): void
{
    $_SESSION['action03_flash'] = ['type' => $type, 'message' => $message];
    header('Location: complaint-detail.php?id=' . $complaintId);
    exit;
}

$complaintId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$ready = action03TablesReady($pdo);
$complaint = null;
if ($complaintId && $ready) {
    $complaintStmt = $pdo->prepare("
        SELECT c.*, r.id AS rma_id, r.requested_resolution, r.approved_resolution,
               r.approved_refund_amount, r.status, r.customer_response, r.resolution_note,
               r.decided_by, r.decided_at, o.order_code, o.customer_name, o.phone, o.created_at AS order_created_at,
               o.order_status, o.payment_status, o.subtotal, o.total, o.customer_id AS order_customer_id,
               oi.product_name_snapshot, oi.variant_name_snapshot, oi.quantity AS ordered_quantity
        FROM customer_complaints c
        JOIN complaint_rma r ON r.complaint_id = c.id
        JOIN orders o ON o.id = c.order_id
        LEFT JOIN order_items oi ON oi.id = c.order_item_id
        WHERE c.id = ?
        LIMIT 1
    ");
    $complaintStmt->execute([(int) $complaintId]);
    $complaint = $complaintStmt->fetch() ?: null;
}

$flash = $_SESSION['action03_flash'] ?? null;
unset($_SESSION['action03_flash']);
$error = '';
$message = '';

if ($complaint && $ready && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!action03CsrfValid('admin', $_POST['csrf_token'] ?? null)) {
        $error = 'Sesi formulir tidak valid.';
    } else {
        $action = (string) ($_POST['action'] ?? '');
        $adminId = (int) $_SESSION['admin_id'];
        try {
            $pdo->beginTransaction();
            $orderLock = $pdo->prepare('SELECT id, total, payment_status FROM orders WHERE id = ? FOR UPDATE');
            $orderLock->execute([(int) $complaint['order_id']]);
            $lockedOrder = $orderLock->fetch();
            $rmaLock = $pdo->prepare("
                SELECT r.*, c.customer_id, c.category
                FROM complaint_rma r
                JOIN customer_complaints c ON c.id = r.complaint_id
                WHERE r.id = ? AND c.id = ?
                FOR UPDATE
            ");
            $rmaLock->execute([(int) $complaint['rma_id'], (int) $complaintId]);
            $lockedRma = $rmaLock->fetch();
            if (!$lockedOrder || !$lockedRma) {
                throw new RuntimeException('Komplain tidak ditemukan.');
            }

            if ($action === 'update_status') {
                $idempotencyKey = strtolower(trim((string) ($_POST['idempotency_key'] ?? '')));
                if (!preg_match('/\A[a-f0-9]{64}\z/D', $idempotencyKey)) {
                    throw new RuntimeException('Kunci perubahan status tidak valid.');
                }
                $duplicateStmt = $pdo->prepare('SELECT id FROM complaint_status_history WHERE idempotency_key = ? LIMIT 1');
                $duplicateStmt->execute([$idempotencyKey]);
                if ($duplicateStmt->fetchColumn()) {
                    $pdo->commit();
                    action03ComplaintRedirectAdmin((int) $complaintId, 'info', 'Perubahan ini sudah diproses.');
                }

                $newStatus = (string) ($_POST['status'] ?? '');
                $allowedTransitions = [
                    'submitted' => ['submitted', 'reviewing', 'approved', 'rejected'],
                    'reviewing' => ['reviewing', 'approved', 'rejected'],
                    'approved' => ['approved', 'completed'],
                    'rejected' => ['rejected'],
                    'completed' => ['completed'],
                ];
                $currentStatus = (string) $lockedRma['status'];
                if (!in_array($newStatus, $allowedTransitions[$currentStatus] ?? [], true)) {
                    throw new RuntimeException('Perubahan status komplain tidak diizinkan.');
                }
                $customerResponse = trim((string) ($_POST['customer_response'] ?? ''));
                $resolutionNote = trim((string) ($_POST['resolution_note'] ?? ''));
                if (mb_strlen($customerResponse) > 2000 || mb_strlen($resolutionNote) > 2000) {
                    throw new RuntimeException('Respons dan catatan solusi maksimal 2.000 karakter.');
                }
                if ($customerResponse === '') {
                    $customerResponse = (string) ($lockedRma['customer_response'] ?? '');
                }
                if ($resolutionNote === '') {
                    $resolutionNote = (string) ($lockedRma['resolution_note'] ?? '');
                }
                $approvedResolution = $lockedRma['approved_resolution'];
                $approvedAmount = $lockedRma['approved_refund_amount'];
                if ($newStatus === 'approved' && $currentStatus !== 'approved') {
                    $approvedResolution = (string) ($_POST['approved_resolution'] ?? '');
                    if (!in_array($approvedResolution, ['replacement', 'refund', 'other'], true)) {
                        throw new RuntimeException('Pilih solusi yang disetujui.');
                    }
                    if ($approvedResolution === 'refund') {
                        if (!in_array($lockedOrder['payment_status'], ['paid', 'refunded'], true)) {
                            throw new RuntimeException('Refund hanya dapat disetujui untuk pesanan yang telah dibayar.');
                        }
                        $refundSum = $pdo->prepare('SELECT COALESCE(SUM(amount),0) FROM refund_records WHERE order_id = ?');
                        $refundSum->execute([(int) $complaint['order_id']]);
                        $remaining = max(0, (float) $lockedOrder['total'] - (float) $refundSum->fetchColumn());
                        $approvedAmountText = trim((string) ($_POST['approved_refund_amount'] ?? ''));
                        if (
                            !preg_match('/\A\d{1,10}(?:\.\d{1,2})?\z/D', $approvedAmountText)
                            || (float) $approvedAmountText <= 0
                            || (float) $approvedAmountText > $remaining
                        ) {
                            throw new RuntimeException('Nilai refund yang disetujui harus positif dan tidak melebihi sisa pembayaran.');
                        }
                        $approvedAmount = number_format((float) $approvedAmountText, 2, '.', '');
                    } else {
                        $approvedAmount = null;
                    }
                }
                if ($newStatus === 'completed') {
                    if ($approvedResolution === 'refund') {
                        $rmaRefundSum = $pdo->prepare('SELECT COALESCE(SUM(amount),0) FROM refund_records WHERE rma_id = ?');
                        $rmaRefundSum->execute([(int) $lockedRma['id']]);
                        if ((float) $rmaRefundSum->fetchColumn() + 0.001 < (float) $approvedAmount) {
                            throw new RuntimeException('Refund belum dapat ditandai selesai sebelum seluruh jumlah yang disetujui benar-benar dicatat.');
                        }
                    } elseif ($resolutionNote === '') {
                        throw new RuntimeException('Catatan penyelesaian wajib diisi untuk solusi selain refund.');
                    }
                }

                $updateStmt = $pdo->prepare("
                    UPDATE complaint_rma
                    SET status = ?, approved_resolution = ?, approved_refund_amount = ?,
                        customer_response = ?, resolution_note = ?,
                        decided_by = ?, decided_at = CASE WHEN ? IN ('approved','rejected') THEN NOW() ELSE decided_at END
                    WHERE id = ?
                ");
                $updateStmt->execute([
                    $newStatus,
                    $approvedResolution,
                    $approvedAmount,
                    $customerResponse !== '' ? $customerResponse : null,
                    $resolutionNote !== '' ? $resolutionNote : null,
                    $adminId,
                    $newStatus,
                    (int) $lockedRma['id'],
                ]);
                $historyNote = trim($customerResponse . ($resolutionNote !== '' ? "\n" . $resolutionNote : ''));
                $historyStmt = $pdo->prepare("
                    INSERT INTO complaint_status_history
                        (rma_id, previous_status, new_status, actor_type, actor_id, note, idempotency_key)
                    VALUES (?, ?, ?, 'admin', ?, ?, ?)
                ");
                $historyStmt->execute([
                    (int) $lockedRma['id'],
                    $currentStatus,
                    $newStatus,
                    $adminId,
                    $historyNote !== '' ? $historyNote : null,
                    $idempotencyKey,
                ]);
                if (
                    (int) $lockedRma['customer_id'] > 0
                    && ($newStatus !== $currentStatus || $customerResponse !== (string) ($lockedRma['customer_response'] ?? ''))
                ) {
                    $body = $newStatus === 'approved' && $approvedResolution === 'refund'
                        ? 'Permintaan refund disetujui. Persetujuan belum berarti uang sudah dikirim; refund dicatat setelah pembayaran manual selesai.'
                        : 'Status komplain pesanan ' . $complaint['order_code'] . ' diperbarui menjadi ' . $newStatus . '.';
                    action03CreateCustomerNotification(
                        $pdo,
                        (int) $lockedRma['customer_id'],
                        (int) $complaint['order_id'],
                        'complaint_update',
                        'Pembaruan komplain WASIBU',
                        $body,
                        'pesanan-saya.php',
                        'complaint-update-' . (int) $lockedRma['id'] . '-' . $idempotencyKey
                    );
                }
                $pdo->commit();
                $message = 'Status dan catatan komplain diperbarui.';
            } elseif ($action === 'record_refund') {
                $idempotencyKey = strtolower(trim((string) ($_POST['idempotency_key'] ?? '')));
                if (!preg_match('/\A[a-f0-9]{64}\z/D', $idempotencyKey)) {
                    throw new RuntimeException('Kunci refund tidak valid.');
                }
                $existingRefundStmt = $pdo->prepare('SELECT id, rma_id FROM refund_records WHERE idempotency_key = ? LIMIT 1');
                $existingRefundStmt->execute([$idempotencyKey]);
                $existingRefund = $existingRefundStmt->fetch();
                if ($existingRefund) {
                    if ((int) $existingRefund['rma_id'] !== (int) $lockedRma['id']) {
                        throw new RuntimeException('Kunci refund sudah digunakan.');
                    }
                    $pdo->commit();
                    action03ComplaintRedirectAdmin((int) $complaintId, 'info', 'Refund ini sudah tercatat.');
                }
                if ($lockedRma['status'] !== 'approved' || $lockedRma['approved_resolution'] !== 'refund') {
                    throw new RuntimeException('Hanya refund yang telah disetujui yang dapat dicatat.');
                }
                if (!in_array($lockedOrder['payment_status'], ['paid', 'refunded'], true)) {
                    throw new RuntimeException('Pembayaran pesanan belum dikonfirmasi.');
                }
                if (empty($_POST['confirm_manual_refund'])) {
                    throw new RuntimeException('Konfirmasi bahwa transfer refund manual telah benar-benar dilakukan.');
                }
                $amountText = trim((string) ($_POST['amount'] ?? ''));
                if (!preg_match('/\A\d{1,10}(?:\.\d{1,2})?\z/D', $amountText)) {
                    throw new RuntimeException('Jumlah refund harus berupa nilai rupiah positif.');
                }
                $amount = round((float) $amountText, 2);
                $reference = trim((string) ($_POST['reference_no'] ?? ''));
                $notes = trim((string) ($_POST['notes'] ?? ''));
                if ($amount <= 0 || mb_strlen($reference) > 100 || mb_strlen($notes) > 500) {
                    throw new RuntimeException('Jumlah refund atau catatan tidak valid.');
                }
                $orderRefundStmt = $pdo->prepare('SELECT COALESCE(SUM(amount),0) FROM refund_records WHERE order_id = ?');
                $orderRefundStmt->execute([(int) $complaint['order_id']]);
                $orderRefunded = (float) $orderRefundStmt->fetchColumn();
                $rmaRefundStmt = $pdo->prepare('SELECT COALESCE(SUM(amount),0) FROM refund_records WHERE rma_id = ?');
                $rmaRefundStmt->execute([(int) $lockedRma['id']]);
                $rmaRefunded = (float) $rmaRefundStmt->fetchColumn();
                $remainingOrder = max(0, (float) $lockedOrder['total'] - $orderRefunded);
                $remainingApproved = max(0, (float) $lockedRma['approved_refund_amount'] - $rmaRefunded);
                if ($amount > $remainingOrder + 0.001 || $amount > $remainingApproved + 0.001) {
                    throw new RuntimeException('Jumlah refund melebihi sisa pembayaran atau jumlah yang disetujui.');
                }

                $refundStmt = $pdo->prepare("
                    INSERT INTO refund_records
                        (rma_id, order_id, amount, reference_no, notes, idempotency_key, processed_by)
                    VALUES (?, ?, ?, ?, ?, ?, ?)
                ");
                $refundStmt->execute([
                    (int) $lockedRma['id'],
                    (int) $complaint['order_id'],
                    number_format($amount, 2, '.', ''),
                    $reference !== '' ? $reference : null,
                    $notes !== '' ? $notes : null,
                    $idempotencyKey,
                    $adminId,
                ]);
                $refundId = (int) $pdo->lastInsertId();
                $orderRefundStmt->execute([(int) $complaint['order_id']]);
                $newOrderRefunded = (float) $orderRefundStmt->fetchColumn();
                $rmaRefundStmt->execute([(int) $lockedRma['id']]);
                $newRmaRefunded = (float) $rmaRefundStmt->fetchColumn();
                if ($newOrderRefunded + 0.001 >= (float) $lockedOrder['total']) {
                    $pdo->prepare("UPDATE orders SET payment_status = 'refunded' WHERE id = ?")->execute([(int) $complaint['order_id']]);
                    $pdo->prepare("UPDATE payments SET status = 'refunded' WHERE order_id = ? AND status = 'paid'")->execute([(int) $complaint['order_id']]);
                }
                $becameCompleted = $newRmaRefunded + 0.001 >= (float) $lockedRma['approved_refund_amount'];
                if ($becameCompleted) {
                    $pdo->prepare("UPDATE complaint_rma SET status = 'completed' WHERE id = ? AND status = 'approved'")->execute([(int) $lockedRma['id']]);
                    $historyKey = hash('sha256', 'refund-completed-' . $idempotencyKey);
                    $historyStmt = $pdo->prepare("
                        INSERT INTO complaint_status_history
                            (rma_id, previous_status, new_status, actor_type, actor_id, note, idempotency_key)
                        VALUES (?, 'approved', 'completed', 'admin', ?, ?, ?)
                    ");
                    $historyStmt->execute([
                        (int) $lockedRma['id'],
                        $adminId,
                        'Refund manual telah dicatat sebesar ' . action03Money($newRmaRefunded) . '.',
                        $historyKey,
                    ]);
                }
                action03ReverseRefundPoints($pdo, (int) $complaint['order_id'], $refundId);
                if ((int) $lockedRma['customer_id'] > 0) {
                    action03CreateCustomerNotification(
                        $pdo,
                        (int) $lockedRma['customer_id'],
                        (int) $complaint['order_id'],
                        $becameCompleted ? 'refund_completed' : 'refund_recorded',
                        $becameCompleted ? 'Refund telah dicatat selesai' : 'Refund sebagian telah dicatat',
                        'Refund manual ' . action03Money($amount) . ' untuk pesanan ' . $complaint['order_code']
                            . ($reference !== '' ? ' (referensi ' . $reference . ')' : '') . ' telah dicatat oleh WASIBU.',
                        'pesanan-saya.php',
                        'refund-notification-' . $refundId
                    );
                }
                $pdo->commit();
                $message = $becameCompleted
                    ? 'Refund manual tercatat dan permintaan ditandai selesai.'
                    : 'Refund manual tercatat. Sisa persetujuan refund masih dapat diproses.';
            } else {
                throw new RuntimeException('Aksi komplain tidak valid.');
            }
        } catch (PDOException $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Action 03 complaint administration failed: ' . $exception->getMessage());
            $error = 'Perubahan tidak dapat disimpan. Periksa data dan coba kembali.';
        } catch (RuntimeException $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $error = $exception->getMessage();
        }
    }

    $complaintStmt->execute([(int) $complaintId]);
    $complaint = $complaintStmt->fetch() ?: $complaint;
}

$history = [];
$refunds = [];
$attachments = [];
$totalRefunded = 0.0;
if ($complaint && $ready) {
    $historyStmt = $pdo->prepare('SELECT previous_status, new_status, actor_type, note, created_at FROM complaint_status_history WHERE rma_id = ? ORDER BY created_at, id');
    $historyStmt->execute([(int) $complaint['rma_id']]);
    $history = $historyStmt->fetchAll();
    $refundStmt = $pdo->prepare('SELECT amount, reference_no, notes, processed_by, created_at FROM refund_records WHERE rma_id = ? ORDER BY created_at, id');
    $refundStmt->execute([(int) $complaint['rma_id']]);
    $refunds = $refundStmt->fetchAll();
    $orderRefundStmt = $pdo->prepare('SELECT COALESCE(SUM(amount),0) FROM refund_records WHERE order_id = ?');
    $orderRefundStmt->execute([(int) $complaint['order_id']]);
    $totalRefunded = (float) $orderRefundStmt->fetchColumn();
    $attachmentStmt = $pdo->prepare('SELECT id, mime_type, file_size, created_at FROM complaint_attachments WHERE complaint_id = ? ORDER BY id');
    $attachmentStmt->execute([(int) $complaintId]);
    $attachments = $attachmentStmt->fetchAll();
}

$categoryLabels = ['incorrect_order' => 'Pesanan tidak sesuai', 'missing_item' => 'Item kurang', 'food_quality' => 'Makanan rusak / tidak layak', 'payment_issue' => 'Masalah pembayaran', 'other' => 'Lainnya'];
$statusLabels = ['submitted' => 'Diajukan', 'reviewing' => 'Ditinjau', 'approved' => 'Disetujui', 'rejected' => 'Ditolak', 'completed' => 'Selesai'];
$resolutionLabels = ['replacement' => 'Penggantian', 'refund' => 'Refund', 'other' => 'Solusi lain'];
$remainingOrderRefund = $complaint ? max(0, (float) $complaint['total'] - $totalRefunded) : 0;
$waPhone = preg_replace('/\D+/', '', (string) ($complaint['phone'] ?? ''));
if (strpos($waPhone, '0') === 0) {
    $waPhone = '62' . substr($waPhone, 1);
}
$waUrl = $waPhone !== ''
    ? 'https://wa.me/' . rawurlencode($waPhone) . '?text=' . rawurlencode('Halo ' . (string) ($complaint['customer_name'] ?? '') . ', kami dari WASIBU menindaklanjuti komplain pesanan ' . (string) ($complaint['order_code'] ?? '') . '.')
    : '';

?>
<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Detail Komplain - Admin WASIBU</title>
    <link href="../assets/vendor/bootstrap/css/bootstrap.min.css" rel="stylesheet">
    <link href="../assets/vendor/bootstrap-icons/bootstrap-icons.css" rel="stylesheet">
    <link rel="stylesheet" href="../assets/css/style.css">
    <link rel="stylesheet" href="../assets/css/action-03.css">
</head>
<body class="admin-app admin-shell">
<?php require __DIR__ . '/navbar.php'; ?>
<main class="container admin-main">
    <div class="container-fluid px-0 py-4">
        <a class="btn btn-outline-dark rounded-pill mb-3" href="complaints.php">Kembali ke Komplain</a>
        <?php if (!$ready): ?>
            <div class="alert alert-warning">Detail Komplain &amp; Refund menunggu instalasi <code>action-03-migration.sql</code>.</div>
        <?php elseif (!$complaint): ?>
            <div class="alert alert-secondary">Komplain tidak ditemukan.</div>
        <?php else: ?>
            <?php if ($flash): ?><div class="alert alert-<?= action03Esc($flash['type'] ?? 'info') ?>" role="status"><?= action03Esc($flash['message'] ?? '') ?></div><?php endif; ?>
            <?php if ($error): ?><div class="alert alert-danger" role="alert"><?= action03Esc($error) ?></div><?php endif; ?>
            <?php if ($message): ?><div class="alert alert-success" role="status"><?= action03Esc($message) ?></div><?php endif; ?>
            <div class="d-flex justify-content-between align-items-start flex-wrap gap-3 mb-4">
                <div>
                    <h1 class="h3 mb-1">Komplain <?= (int) $complaint['id'] ?> · <?= action03Esc($complaint['order_code']) ?></h1>
                    <p class="text-secondary mb-0"><?= action03Esc($complaint['customer_name']) ?> · <?= !empty($complaint['customer_id']) ? 'Akun terdaftar' : 'Pesanan tamu' ?> · <?= action03Esc($complaint['phone']) ?></p>
                </div>
                <?php if ($waUrl !== ''): ?><a class="btn btn-outline-success rounded-pill" href="<?= action03Esc($waUrl) ?>" target="_blank" rel="noopener noreferrer">Hubungi via WhatsApp (manual)</a><?php endif; ?>
            </div>
            <div class="row g-4">
                <div class="col-lg-7">
                    <section class="card border-0 shadow-sm rounded-4 mb-4">
                        <div class="card-body p-4">
                            <h2 class="h5 fw-bold">Detail pengajuan</h2>
                            <dl class="row mb-0">
                                <dt class="col-sm-4">Status</dt><dd class="col-sm-8"><?= action03Esc($statusLabels[$complaint['status']] ?? $complaint['status']) ?></dd>
                                <dt class="col-sm-4">Kategori</dt><dd class="col-sm-8"><?= action03Esc($categoryLabels[$complaint['category']] ?? $complaint['category']) ?></dd>
                                <dt class="col-sm-4">Solusi diminta</dt><dd class="col-sm-8"><?= action03Esc($resolutionLabels[$complaint['requested_resolution']] ?? $complaint['requested_resolution']) ?></dd>
                                <dt class="col-sm-4">Item terdampak</dt><dd class="col-sm-8"><?= $complaint['product_name_snapshot'] ? action03Esc($complaint['product_name_snapshot']) . (!empty($complaint['variant_name_snapshot']) ? ' — ' . action03Esc($complaint['variant_name_snapshot']) : '') . ' · ' . (int) $complaint['affected_quantity'] . ' dari ' . (int) $complaint['ordered_quantity'] : 'Tidak ditentukan' ?></dd>
                                <dt class="col-sm-4">Diajukan</dt><dd class="col-sm-8"><?= action03Esc(action03Date($complaint['created_at'])) ?></dd>
                                <dt class="col-sm-4">Pesanan</dt><dd class="col-sm-8"><?= action03Esc($complaint['order_status']) ?> · <?= action03Esc($complaint['payment_status']) ?> · Total <?= action03Esc(action03Money($complaint['total'])) ?></dd>
                            </dl>
                            <hr>
                            <h3 class="h6 fw-bold">Uraian customer</h3>
                            <p class="mb-0"><?= nl2br(action03Esc($complaint['description'])) ?></p>
                            <?php if ($attachments): ?>
                                <hr><h3 class="h6 fw-bold">Bukti gambar</h3>
                                <?php foreach ($attachments as $attachment): ?><a href="../complaint-attachment.php?id=<?= (int) $attachment['id'] ?>" target="_blank" rel="noopener noreferrer">Lihat bukti <?= action03Esc($attachment['mime_type']) ?> (<?= number_format((int) $attachment['file_size'] / 1024, 0) ?> KB)</a><br><?php endforeach; ?>
                            <?php endif; ?>
                        </div>
                    </section>
                    <section class="card border-0 shadow-sm rounded-4 mb-4">
                        <div class="card-body p-4">
                            <h2 class="h5 fw-bold">Riwayat status</h2>
                            <?php if (!$history): ?><p class="text-secondary mb-0">Belum ada riwayat.</p><?php else: ?>
                                <ol class="a03-history-list mb-0">
                                    <?php foreach ($history as $event): ?>
                                        <li><strong><?= action03Esc($statusLabels[$event['new_status']] ?? $event['new_status']) ?></strong> · <?= action03Esc($event['actor_type'] === 'admin' ? 'Admin' : 'Customer') ?> · <?= action03Esc(action03Date($event['created_at'])) ?><?php if (!empty($event['note'])): ?><div><?= nl2br(action03Esc($event['note'])) ?></div><?php endif; ?></li>
                                    <?php endforeach; ?>
                                </ol>
                            <?php endif; ?>
                        </div>
                    </section>
                    <section class="card border-0 shadow-sm rounded-4 mb-4">
                        <div class="card-body p-4">
                            <h2 class="h5 fw-bold">Refund manual tercatat</h2>
                            <p>Total refund pesanan: <strong><?= action03Esc(action03Money($totalRefunded)) ?></strong> · Sisa maksimal: <?= action03Esc(action03Money($remainingOrderRefund)) ?></p>
                            <?php if (!$refunds): ?><p class="text-secondary mb-0">Belum ada transfer refund untuk komplain ini.</p><?php else: ?>
                                <div class="table-responsive"><table class="table table-sm align-middle"><thead><tr><th>Tanggal</th><th>Jumlah (komplain ini)</th><th>Referensi</th><th>Catatan</th></tr></thead><tbody>
                                    <?php foreach ($refunds as $refund): ?><tr><td><?= action03Esc(action03Date($refund['created_at'])) ?></td><td><?= action03Esc(action03Money($refund['amount'])) ?></td><td><?= action03Esc($refund['reference_no'] ?: '—') ?></td><td><?= action03Esc($refund['notes'] ?: '—') ?></td></tr><?php endforeach; ?>
                                </tbody></table></div>
                            <?php endif; ?>
                        </div>
                    </section>
                </div>
                <div class="col-lg-5">
                    <section class="card border-0 shadow-sm rounded-4 mb-4">
                        <div class="card-body p-4">
                            <h2 class="h5 fw-bold">Respons dan keputusan</h2>
                            <?php if (in_array($complaint['status'], ['submitted','reviewing','approved'], true)): ?>
                                <form method="post" class="row g-3">
                                    <input type="hidden" name="csrf_token" value="<?= action03Esc(action03CsrfToken('admin')) ?>">
                                    <input type="hidden" name="action" value="update_status">
                                    <input type="hidden" name="idempotency_key" value="<?= bin2hex(random_bytes(32)) ?>">
                                    <div class="col-12">
                                        <label class="form-label" for="complaint-status">Status</label>
                                        <select class="form-select" id="complaint-status" name="status" required>
                                            <?php $transitions = ['submitted' => ['submitted','reviewing','approved','rejected'], 'reviewing' => ['reviewing','approved','rejected'], 'approved' => ['approved','completed']]; ?>
                                            <?php foreach ($transitions[$complaint['status']] ?? [] as $status): ?><option value="<?= action03Esc($status) ?>" <?= $status === $complaint['status'] ? 'selected' : '' ?>><?= action03Esc($statusLabels[$status]) ?></option><?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="col-12">
                                        <label class="form-label" for="approved-resolution">Solusi saat disetujui</label>
                                        <select class="form-select" id="approved-resolution" name="approved_resolution">
                                            <option value="">Pilih solusi jika menyetujui</option>
                                            <?php foreach ($resolutionLabels as $value => $label): ?><option value="<?= action03Esc($value) ?>" <?= $complaint['approved_resolution'] === $value ? 'selected' : '' ?>><?= action03Esc($label) ?></option><?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="col-12">
                                        <label class="form-label" for="approved-refund">Jumlah refund yang disetujui (Rp)</label>
                                        <input class="form-control" id="approved-refund" name="approved_refund_amount" type="number" min="1" step="0.01" max="<?= action03Esc(number_format($remainingOrderRefund, 2, '.', '')) ?>" value="<?= action03Esc($complaint['approved_refund_amount'] ?? '') ?>">
                                    </div>
                                    <div class="col-12">
                                        <label class="form-label" for="customer-response">Respons untuk customer</label>
                                        <textarea class="form-control" id="customer-response" name="customer_response" rows="3" maxlength="2000"><?= action03Esc($complaint['customer_response'] ?? '') ?></textarea>
                                    </div>
                                    <div class="col-12">
                                        <label class="form-label" for="resolution-note">Catatan keputusan / solusi</label>
                                        <textarea class="form-control" id="resolution-note" name="resolution_note" rows="3" maxlength="2000"><?= action03Esc($complaint['resolution_note'] ?? '') ?></textarea>
                                    </div>
                                    <div class="col-12"><button class="btn btn-dark rounded-pill" type="submit">Simpan keputusan</button></div>
                                </form>
                            <?php else: ?>
                                <p class="mb-1"><strong>Respons:</strong> <?= nl2br(action03Esc($complaint['customer_response'] ?: 'Belum ada.')) ?></p>
                                <p class="mb-0"><strong>Solusi:</strong> <?= nl2br(action03Esc($complaint['resolution_note'] ?: 'Belum ada.')) ?></p>
                            <?php endif; ?>
                        </div>
                    </section>
                    <?php if ($complaint['status'] === 'approved' && $complaint['approved_resolution'] === 'refund'): ?>
                        <section class="card border-0 shadow-sm rounded-4">
                            <div class="card-body p-4">
                                <h2 class="h5 fw-bold">Catat refund yang telah dibayar</h2>
                                <p class="small text-secondary">WASIBU tidak mengirim uang secara otomatis. Gunakan hanya setelah refund manual benar-benar ditransfer di luar sistem.</p>
                                <p>Disetujui: <?= action03Esc(action03Money($complaint['approved_refund_amount'])) ?> · Tercatat untuk RMA: <?= action03Esc(action03Money(array_sum(array_map(static function ($refund) { return (float) $refund['amount']; }, $refunds)))) ?></p>
                                <form method="post" class="row g-3">
                                    <input type="hidden" name="csrf_token" value="<?= action03Esc(action03CsrfToken('admin')) ?>">
                                    <input type="hidden" name="action" value="record_refund">
                                    <input type="hidden" name="idempotency_key" value="<?= bin2hex(random_bytes(32)) ?>">
                                    <div class="col-12"><label class="form-label" for="refund-amount">Jumlah transfer refund (Rp)</label><input class="form-control" id="refund-amount" name="amount" type="number" min="0.01" step="0.01" max="<?= action03Esc(number_format(min((float) $complaint['approved_refund_amount'], $remainingOrderRefund), 2, '.', '')) ?>" required></div>
                                    <div class="col-12"><label class="form-label" for="refund-reference">Referensi transfer (opsional)</label><input class="form-control" id="refund-reference" name="reference_no" maxlength="100"></div>
                                    <div class="col-12"><label class="form-label" for="refund-notes">Catatan (opsional)</label><textarea class="form-control" id="refund-notes" name="notes" rows="2" maxlength="500"></textarea></div>
                                    <div class="col-12 form-check ms-2"><input class="form-check-input" id="confirm-manual-refund" name="confirm_manual_refund" type="checkbox" value="1" required><label class="form-check-label" for="confirm-manual-refund">Saya mengonfirmasi transfer manual sebesar jumlah ini sudah benar-benar dilakukan.</label></div>
                                    <div class="col-12"><button class="btn btn-dark rounded-pill" type="submit">Catat refund</button></div>
                                </form>
                            </div>
                        </section>
                    <?php endif; ?>
                </div>
            </div>
        <?php endif; ?>
    </div>
</main>
</body>
</html>
