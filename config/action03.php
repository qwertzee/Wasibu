<?php

require_once __DIR__ . '/customer.php';

function action03MissingTables(PDO $pdo, array $required): array
{
    $available = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
    return array_values(array_diff($required, $available));
}

function action03TablesReady(PDO $pdo): bool
{
    return action03MissingTables($pdo, [
        'reward_settings',
        'customer_complaints',
        'complaint_rma',
        'complaint_attachments',
        'complaint_status_history',
        'refund_records',
        'reward_ledger',
        'customer_notifications',
    ]) === [];
}

function action03CsrfToken(string $scope): string
{
    if (!preg_match('/\A[a-z0-9_-]{1,32}\z/D', $scope)) {
        throw new InvalidArgumentException('Invalid CSRF token scope.');
    }

    $key = 'action03_csrf_' . $scope;
    if (empty($_SESSION[$key])) {
        $_SESSION[$key] = bin2hex(random_bytes(32));
    }
    return $_SESSION[$key];
}

function action03CsrfValid(string $scope, $token): bool
{
    if (!preg_match('/\A[a-z0-9_-]{1,32}\z/D', $scope) || !is_string($token)) {
        return false;
    }
    $key = 'action03_csrf_' . $scope;
    return isset($_SESSION[$key]) && hash_equals($_SESSION[$key], $token);
}

function action03OwnedOrder(PDO $pdo, int $orderId): ?array
{
    if ($orderId < 1) {
        return null;
    }

    if (customerOrdersColumnsExist($pdo)) {
        if (!empty($_SESSION['customer_id'])) {
            $stmt = $pdo->prepare('SELECT * FROM orders WHERE id = ? AND customer_id = ? LIMIT 1');
            $stmt->execute([$orderId, (int) $_SESSION['customer_id']]);
            return $stmt->fetch() ?: null;
        }

        $stmt = $pdo->prepare('SELECT * FROM orders WHERE id = ? AND guest_token_hash = ? LIMIT 1');
        $stmt->execute([$orderId, customerGuestHash()]);
        return $stmt->fetch() ?: null;
    }

    $legacyOrderIds = array_map('intval', $_SESSION['customer_orders'] ?? []);
    if (!in_array($orderId, $legacyOrderIds, true)) {
        return null;
    }
    $stmt = $pdo->prepare('SELECT * FROM orders WHERE id = ? LIMIT 1');
    $stmt->execute([$orderId]);
    return $stmt->fetch() ?: null;
}

function action03CreateCustomerNotification(
    PDO $pdo,
    int $customerId,
    ?int $orderId,
    string $type,
    string $title,
    string $body,
    string $targetUrl,
    string $idempotencyKey
): bool {
    if ($customerId < 1 || $type === '' || $title === '' || $body === '' || $targetUrl === '') {
        throw new InvalidArgumentException('Notification fields are required.');
    }

    $stmt = $pdo->prepare("
        INSERT INTO customer_notifications
            (customer_id, order_id, notification_type, title, body, target_url, idempotency_key)
        VALUES (?, ?, ?, ?, ?, ?, ?)
    ");
    try {
        $stmt->execute([$customerId, $orderId, $type, $title, $body, $targetUrl, $idempotencyKey]);
        return true;
    } catch (PDOException $exception) {
        if ((int) ($exception->errorInfo[1] ?? 0) === 1062) {
            return false;
        }
        throw $exception;
    }
}

function action03PrivateUploadDirectory(): string
{
    $configured = getenv('WASIBU_PRIVATE_UPLOAD_DIR');
    if (is_string($configured) && trim($configured) !== '') {
        return rtrim($configured, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'complaints';
    }

    return dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'wasibu-private' . DIRECTORY_SEPARATOR . 'complaints';
}

function action03ComplaintAttachmentPath(array $attachment): ?string
{
    $storageKey = (string) ($attachment['storage_key'] ?? '');
    if (!preg_match('/\A[a-f0-9]{48}\.(jpg|png|webp)\z/D', $storageKey)) {
        return null;
    }

    $base = realpath(action03PrivateUploadDirectory());
    if ($base === false) {
        return null;
    }

    $path = realpath($base . DIRECTORY_SEPARATOR . $storageKey);
    if (
        $path === false
        || strpos($path, $base . DIRECTORY_SEPARATOR) !== 0
        || !is_file($path)
    ) {
        return null;
    }

    $allowedMimeTypes = [
        'image/jpeg',
        'image/png',
        'image/webp',
    ];
    if (!in_array((string) ($attachment['mime_type'] ?? ''), $allowedMimeTypes, true)) {
        return null;
    }

    return $path;
}

function action03Esc($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function action03Money($amount): string
{
    return 'Rp' . number_format((float) $amount, 0, ',', '.');
}

function action03Date($value): string
{
    if (!is_string($value) || $value === '') {
        return '—';
    }
    $date = new DateTimeImmutable($value, new DateTimeZone('Asia/Jakarta'));
    return $date->format('d/m/Y H:i') . ' WIB';
}

