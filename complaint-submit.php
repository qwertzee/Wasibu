<?php

session_start();

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/customer.php';
require_once __DIR__ . '/config/action03.php';

function action03ComplaintRedirect(int $orderId, string $type, string $message): void
{
    $_SESSION['action03_flash'] = ['type' => $type, 'message' => $message];
    header('Location: complaint.php?order_id=' . $orderId);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Location: pesanan-saya.php');
    exit;
}

$orderId = filter_var($_POST['order_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$order = $orderId ? action03OwnedOrder($pdo, (int) $orderId) : null;
if (!$order) {
    http_response_code(404);
    exit('Pesanan tidak ditemukan.');
}
if (!action03CsrfValid('customer', $_POST['csrf_token'] ?? null)) {
    action03ComplaintRedirect((int) $order['id'], 'danger', 'Sesi formulir tidak valid. Muat ulang halaman dan coba kembali.');
}
if (!action03TablesReady($pdo)) {
    action03ComplaintRedirect((int) $order['id'], 'warning', 'Fitur Komplain & Refund menunggu instalasi action-03-migration.sql.');
}

$idempotencyKey = strtolower(trim((string) ($_POST['idempotency_key'] ?? '')));
if (!preg_match('/\A[a-f0-9]{64}\z/D', $idempotencyKey)) {
    action03ComplaintRedirect((int) $order['id'], 'danger', 'Kunci pengajuan tidak valid. Muat ulang halaman dan coba kembali.');
}
$existingStmt = $pdo->prepare('SELECT id, order_id FROM customer_complaints WHERE idempotency_key = ? LIMIT 1');
$existingStmt->execute([$idempotencyKey]);
$existingComplaint = $existingStmt->fetch();
if ($existingComplaint) {
    if ((int) $existingComplaint['order_id'] !== (int) $order['id']) {
        http_response_code(409);
        exit('Kunci pengajuan sudah digunakan.');
    }
    action03ComplaintRedirect((int) $order['id'], 'success', 'Pengajuan komplain ini sudah diterima.');
}

$category = (string) ($_POST['category'] ?? '');
$resolution = (string) ($_POST['requested_resolution'] ?? '');
$description = trim((string) ($_POST['description'] ?? ''));
$validCategories = ['incorrect_order', 'missing_item', 'food_quality', 'payment_issue', 'other'];
$validResolutions = ['replacement', 'refund', 'other'];
$foodEligible = $order['order_status'] === 'completed' && $order['payment_status'] === 'paid';
if (
    !in_array($category, $validCategories, true)
    || !in_array($resolution, $validResolutions, true)
    || mb_strlen($description) < 10
    || mb_strlen($description) > 2000
    || $order['order_status'] === 'cancelled'
    || (!$foodEligible && $category !== 'payment_issue')
) {
    action03ComplaintRedirect((int) $order['id'], 'danger', 'Data komplain tidak valid atau pesanan belum memenuhi syarat untuk kategori tersebut.');
}
if ($resolution === 'refund' && !in_array($order['payment_status'], ['paid', 'refunded'], true)) {
    action03ComplaintRedirect((int) $order['id'], 'danger', 'Permintaan refund hanya dapat diajukan untuk pembayaran yang telah dikonfirmasi.');
}

$itemId = filter_var($_POST['order_item_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$affectedQuantity = filter_var($_POST['affected_quantity'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if ($itemId) {
    $itemStmt = $pdo->prepare('SELECT quantity FROM order_items WHERE id = ? AND order_id = ? LIMIT 1');
    $itemStmt->execute([(int) $itemId, (int) $order['id']]);
    $itemQuantity = $itemStmt->fetchColumn();
    if ($itemQuantity === false || ($affectedQuantity !== false && $affectedQuantity > (int) $itemQuantity)) {
        action03ComplaintRedirect((int) $order['id'], 'danger', 'Item atau jumlah terdampak tidak sesuai dengan pesanan.');
    }
} elseif (($_POST['affected_quantity'] ?? '') !== '') {
    action03ComplaintRedirect((int) $order['id'], 'danger', 'Pilih item terdampak sebelum mengisi jumlahnya.');
}

$upload = $_FILES['evidence'] ?? null;
$storageKey = null;
$uploadPath = null;
$uploadMime = null;
$uploadSize = 0;
if (is_array($upload) && (int) ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
    if (
        (int) ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
        || !is_uploaded_file((string) ($upload['tmp_name'] ?? ''))
        || (int) ($upload['size'] ?? 0) < 1
        || (int) $upload['size'] > 5 * 1024 * 1024
    ) {
        action03ComplaintRedirect((int) $order['id'], 'danger', 'Bukti gambar harus berukuran maksimal 5 MB dan berhasil diunggah.');
    }
    $allowedMimeExtensions = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $uploadMime = $finfo->file($upload['tmp_name']);
    $extension = strtolower(pathinfo((string) $upload['name'], PATHINFO_EXTENSION));
    $imageInfo = getimagesize($upload['tmp_name']);
    if (
        !isset($allowedMimeExtensions[$uploadMime])
        || $extension !== $allowedMimeExtensions[$uploadMime]
        || !is_array($imageInfo)
        || ($imageInfo['mime'] ?? '') !== $uploadMime
    ) {
        action03ComplaintRedirect((int) $order['id'], 'danger', 'Bukti harus berupa gambar JPG, PNG, atau WebP yang valid.');
    }
    $directory = action03PrivateUploadDirectory();
    if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
        action03ComplaintRedirect((int) $order['id'], 'danger', 'Penyimpanan bukti komplain tidak tersedia.');
    }
    $storageKey = bin2hex(random_bytes(24)) . '.' . $allowedMimeExtensions[$uploadMime];
    $uploadPath = $directory . DIRECTORY_SEPARATOR . $storageKey;
    if (!move_uploaded_file($upload['tmp_name'], $uploadPath)) {
        action03ComplaintRedirect((int) $order['id'], 'danger', 'Bukti gambar gagal disimpan.');
    }
    $uploadSize = (int) $upload['size'];
}

$customerId = !empty($_SESSION['customer_id']) ? (int) $_SESSION['customer_id'] : null;
$guestHash = $customerId === null ? (string) ($order['guest_token_hash'] ?? '') : null;
if ($customerId === null && !preg_match('/\A[a-f0-9]{64}\z/D', $guestHash)) {
    if ($uploadPath !== null && is_file($uploadPath)) {
        unlink($uploadPath);
    }
    action03ComplaintRedirect((int) $order['id'], 'danger', 'Kepemilikan pesanan tamu tidak dapat diverifikasi.');
}

$committed = false;
$flashType = 'success';
$flashMessage = 'Komplain berhasil diajukan. Kamu dapat melihat statusnya di halaman ini.';
try {
    $pdo->beginTransaction();
    $complaintStmt = $pdo->prepare("
        INSERT INTO customer_complaints
            (order_id, order_item_id, customer_id, guest_token_hash, affected_quantity, category, description, idempotency_key)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?)
    ");
    $complaintStmt->execute([
        (int) $order['id'],
        $itemId ? (int) $itemId : null,
        $customerId,
        $guestHash !== '' ? $guestHash : null,
        $itemId && $affectedQuantity !== false ? (int) $affectedQuantity : null,
        $category,
        $description,
        $idempotencyKey,
    ]);
    $complaintId = (int) $pdo->lastInsertId();

    $rmaStmt = $pdo->prepare('INSERT INTO complaint_rma (complaint_id, requested_resolution) VALUES (?, ?)');
    $rmaStmt->execute([$complaintId, $resolution]);
    $rmaId = (int) $pdo->lastInsertId();
    $historyStmt = $pdo->prepare("
        INSERT INTO complaint_status_history (rma_id, previous_status, new_status, actor_type, actor_id, note, idempotency_key)
        VALUES (?, NULL, 'submitted', 'customer', ?, 'Komplain diajukan', ?)
    ");
    $historyStmt->execute([$rmaId, $customerId, $idempotencyKey]);

    if ($storageKey !== null) {
        $attachmentStmt = $pdo->prepare("
            INSERT INTO complaint_attachments (complaint_id, storage_key, mime_type, file_size)
            VALUES (?, ?, ?, ?)
        ");
        $attachmentStmt->execute([$complaintId, $storageKey, $uploadMime, $uploadSize]);
    }
    $pdo->commit();
    $committed = true;
} catch (PDOException $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    if ((int) ($exception->errorInfo[1] ?? 0) === 1062) {
        $existingStmt->execute([$idempotencyKey]);
        $existingComplaint = $existingStmt->fetch();
        if ($existingComplaint && (int) $existingComplaint['order_id'] === (int) $order['id']) {
            $flashMessage = 'Pengajuan komplain ini sudah diterima.';
        } else {
            error_log('Action 03 complaint submission failed: ' . $exception->getMessage());
            $flashType = 'danger';
            $flashMessage = 'Komplain tidak dapat disimpan. Silakan coba kembali.';
        }
    } else {
        error_log('Action 03 complaint submission failed: ' . $exception->getMessage());
        $flashType = 'danger';
        $flashMessage = 'Komplain tidak dapat disimpan. Silakan coba kembali.';
    }
} catch (RuntimeException $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $flashType = 'danger';
    $flashMessage = $exception->getMessage();
} finally {
    if (!$committed && $uploadPath !== null && is_file($uploadPath)) {
        unlink($uploadPath);
    }
}

action03ComplaintRedirect((int) $order['id'], $flashType, $flashMessage);

