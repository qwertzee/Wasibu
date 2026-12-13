<?php

session_start();

require_once __DIR__ . '/auth.php';
require_once '../config/database.php';
require_once '../config/action03.php';

$attachmentId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if (!$attachmentId || !in_array('complaint_attachments', action03MissingTables($pdo, ['complaint_attachments']), true)) {
    http_response_code(404);
    exit('Bukti tidak ditemukan.');
}

$stmt = $pdo->prepare('SELECT id, storage_key, mime_type FROM complaint_attachments WHERE id = ? LIMIT 1');
$stmt->execute([(int) $attachmentId]);
$attachment = $stmt->fetch();
if (!$attachment) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=UTF-8');
    exit('Bukti tidak ditemukan.');
}

$path = action03ComplaintAttachmentPath($attachment);
if ($path === null) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=UTF-8');
    exit('Bukti tidak ditemukan.');
}

header('Content-Type: ' . $attachment['mime_type']);
header('Content-Disposition: inline; filename="complaint-evidence-' . (int) $attachment['id'] . '.' . pathinfo($attachment['storage_key'], PATHINFO_EXTENSION) . '"');
header('Content-Length: ' . filesize($path));
header('Cache-Control: private, no-store, max-age=0');
header('X-Content-Type-Options: nosniff');
readfile($path);

