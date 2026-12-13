<?php

session_start();

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/customer.php';
require_once __DIR__ . '/config/action03.php';

$attachmentId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if (!$attachmentId) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=UTF-8');
    exit('Bukti tidak ditemukan.');
}

$stmt = $pdo->prepare("
    SELECT ca.id, ca.storage_key, ca.mime_type,
           c.customer_id, c.guest_token_hash,
           o.customer_id AS order_customer_id, o.guest_token_hash AS order_guest_hash
    FROM complaint_attachments ca
    JOIN customer_complaints c ON c.id = ca.complaint_id
    JOIN orders o ON o.id = c.order_id
    WHERE ca.id = ?
    LIMIT 1
");
$stmt->execute([(int) $attachmentId]);
$attachment = $stmt->fetch();
if (!$attachment) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=UTF-8');
    exit('Bukti tidak ditemukan.');
}

$authorized = false;
if (!empty($_SESSION['admin_id'])) {
    $authorized = true;
} elseif (!empty($_SESSION['customer_id'])) {
    $authorized = (int) $attachment['customer_id'] === (int) $_SESSION['customer_id']
        || (int) $attachment['order_customer_id'] === (int) $_SESSION['customer_id'];
} else {
    $authorized = !empty($attachment['guest_token_hash'])
        && hash_equals((string) $attachment['guest_token_hash'], customerGuestHash());
}

if (!$authorized) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    exit('Anda tidak memiliki akses ke bukti ini.');
}

$path = action03ComplaintAttachmentPath($attachment);
if ($path === null) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=UTF-8');
    exit('Bukti tidak ditemukan atau berkas tidak tersedia.');
}

header('Content-Type: ' . $attachment['mime_type']);
header('Content-Disposition: inline; filename="complaint-evidence-' . (int) $attachment['id'] . '.' . pathinfo($attachment['storage_key'], PATHINFO_EXTENSION) . '"');
header('Content-Length: ' . filesize($path));
header('Cache-Control: private, no-store, max-age=0');
header('X-Content-Type-Options: nosniff');
readfile($path);
