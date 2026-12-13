<?php

require_once __DIR__ . '/action03.php';

function action03RewardSettings(PDO $pdo, bool $lock = false): array
{
    $suffix = $lock ? ' FOR UPDATE' : '';
    $settings = $pdo->query('SELECT * FROM reward_settings WHERE id = 1' . $suffix)->fetch();
    if (!$settings || (int) $settings['rupiah_per_point'] < 1) {
        throw new RuntimeException('Pengaturan Wasibu Rewards belum tersedia.');
    }
    return $settings;
}

function action03PointsBalance(PDO $pdo, int $customerId): int
{
    $stmt = $pdo->prepare('SELECT COALESCE(SUM(points_change), 0) FROM reward_ledger WHERE customer_id = ?');
    $stmt->execute([$customerId]);
    return (int) $stmt->fetchColumn();
}

function action03QualifyingPoints(PDO $pdo, int $customerId): int
{
    $stmt = $pdo->prepare("
        SELECT COALESCE(SUM(points_change), 0)
        FROM reward_ledger
        WHERE customer_id = ?
          AND event_type IN ('earned', 'refund_reversal')
    ");
    $stmt->execute([$customerId]);
    return max(0, (int) $stmt->fetchColumn());
}

function action03RewardCatalogReady(PDO $pdo): bool
{
    return action03MissingTables($pdo, ['reward_catalog', 'reward_claims']) === [];
}

function action03CustomRewardSchemaReady(PDO $pdo): bool
{
    $catalogColumns = $pdo->query('SHOW COLUMNS FROM reward_catalog')->fetchAll(PDO::FETCH_COLUMN);
    $claimColumns = $pdo->query('SHOW COLUMNS FROM reward_claims')->fetchAll(PDO::FETCH_COLUMN);
    return in_array('reward_type', $catalogColumns, true)
        && in_array('image_path', $catalogColumns, true)
        && in_array('stock_quantity', $catalogColumns, true)
        && in_array('reward_type', $claimColumns, true)
        && in_array('stock_quantity', $claimColumns, true);
}

function action03RewardTierRank(string $tier): int
{
    return ['Bronze' => 1, 'Silver' => 2, 'Gold' => 3][$tier] ?? 0;
}

function action03RewardImageUrl(array $reward): ?string
{
    $customPath = (string) ($reward['image_path'] ?? '');
    if (
        preg_match('/\Aassets\/uploads\/rewards\/[a-f0-9]{32}\.(jpg|png|webp)\z/D', $customPath)
        && is_file(dirname(__DIR__) . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $customPath))
    ) {
        return $customPath;
    }

    $productImage = (string) ($reward['image'] ?? '');
    if ($productImage !== '') {
        $productPath = 'assets/images/products/' . $productImage;
        if (is_file(dirname(__DIR__) . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $productPath))) {
            return $productPath;
        }
    }

    $slug = (string) ($reward['product_slug'] ?? '');
    if ($slug !== '') {
        $slugPath = 'assets/images/products/' . $slug . '.jpg';
        if (is_file(dirname(__DIR__) . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $slugPath))) {
            return $slugPath;
        }
    }

    return null;
}

function action03RewardAvailability(PDO $pdo, array $reward): array
{
    if (($reward['reward_type'] ?? 'menu') === 'custom') {
        $stock = (int) ($reward['stock_quantity'] ?? 0);
        return $stock > 0
            ? ['available' => true, 'message' => '']
            : ['available' => false, 'message' => 'Stok reward belum tersedia.'];
    }

    $productStmt = $pdo->prepare('SELECT id, name, stock, is_available FROM products WHERE id = ?');
    $productStmt->execute([(int) $reward['product_id']]);
    $product = $productStmt->fetch();
    if (!$product || (int) $product['is_available'] !== 1 || $product['stock'] === null || (int) $product['stock'] < 1) {
        return ['available' => false, 'message' => 'Stok reward belum tersedia.'];
    }

    if (!empty($reward['variant_id'])) {
        $variantStmt = $pdo->prepare('SELECT id, name, is_available FROM product_variants WHERE id = ? AND product_id = ?');
        $variantStmt->execute([(int) $reward['variant_id'], (int) $reward['product_id']]);
        $variant = $variantStmt->fetch();
        if (!$variant || (int) $variant['is_available'] !== 1) {
            return ['available' => false, 'message' => 'Varian reward belum tersedia.'];
        }
    }

    return ['available' => true, 'message' => ''];
}

function action03RewardClaimCode(PDO $pdo): string
{
    do {
        $code = 'WSB-' . strtoupper(bin2hex(random_bytes(4)));
        $stmt = $pdo->prepare('SELECT id FROM reward_claims WHERE claim_code = ? LIMIT 1');
        $stmt->execute([$code]);
    } while ($stmt->fetchColumn());
    return $code;
}

function action03MembershipTier(int $points, array $settings): array
{
    $silver = (int) $settings['silver_min_points'];
    $gold = (int) $settings['gold_min_points'];
    if ($gold <= $silver || $silver < 1) {
        throw new RuntimeException('Batas tier Wasibu Rewards tidak valid.');
    }

    if ($points >= $gold) {
        return ['name' => 'Gold', 'next_name' => null, 'next_points' => null, 'progress' => 100];
    }
    if ($points >= $silver) {
        return [
            'name' => 'Silver',
            'next_name' => 'Gold',
            'next_points' => $gold,
            'progress' => min(100, (int) floor(($points - $silver) * 100 / ($gold - $silver))),
        ];
    }
    return [
        'name' => 'Bronze',
        'next_name' => 'Silver',
        'next_points' => $silver,
        'progress' => min(100, (int) floor($points * 100 / $silver)),
    ];
}

function action03AwardCompletedOrder(PDO $pdo, int $orderId): int
{
    $orderStmt = $pdo->prepare('SELECT id, customer_id, total, payment_status, order_status, created_at FROM orders WHERE id = ? FOR UPDATE');
    $orderStmt->execute([$orderId]);
    $order = $orderStmt->fetch();
    if (
        !$order
        || $order['payment_status'] !== 'paid'
        || $order['order_status'] !== 'completed'
        || empty($order['customer_id'])
    ) {
        return 0;
    }

    $settings = action03RewardSettings($pdo);
    if (strtotime($order['created_at']) < strtotime($settings['program_started_at'])) {
        return 0;
    }

    $idempotencyKey = 'earn-order-' . $orderId;
    $existing = $pdo->prepare('SELECT id FROM reward_ledger WHERE idempotency_key = ? LIMIT 1');
    $existing->execute([$idempotencyKey]);
    if ($existing->fetchColumn()) {
        return 0;
    }

    $points = (int) floor((float) $order['total'] / (int) $settings['rupiah_per_point']);
    if ($points < 1) {
        return 0;
    }

    $ledgerStmt = $pdo->prepare("
        INSERT INTO reward_ledger
            (customer_id, order_id, event_type, points_change, description, idempotency_key)
        VALUES (?, ?, 'earned', ?, ?, ?)
    ");
    $ledgerStmt->execute([
        (int) $order['customer_id'],
        $orderId,
        $points,
        'Poin dari pesanan selesai ' . $orderId,
        $idempotencyKey,
    ]);

    action03CreateCustomerNotification(
        $pdo,
        (int) $order['customer_id'],
        $orderId,
        'points_earned',
        'Poin Wasibu Rewards bertambah',
        'Kamu memperoleh ' . $points . ' poin dari pesanan yang telah lunas dan selesai.',
        'rewards.php',
        'points-earned-order-' . $orderId
    );

    $latestRefundStmt = $pdo->prepare('SELECT id FROM refund_records WHERE order_id = ? ORDER BY id DESC LIMIT 1');
    $latestRefundStmt->execute([$orderId]);
    $latestRefundId = $latestRefundStmt->fetchColumn();
    if ($latestRefundId !== false) {
        action03ReverseRefundPoints($pdo, $orderId, (int) $latestRefundId);
    }

    return $points;
}

function action03ReverseRefundPoints(PDO $pdo, int $orderId, int $refundRecordId): int
{
    $orderStmt = $pdo->prepare('SELECT id, customer_id, total, order_code FROM orders WHERE id = ? FOR UPDATE');
    $orderStmt->execute([$orderId]);
    $order = $orderStmt->fetch();
    if (!$order || empty($order['customer_id']) || (float) $order['total'] <= 0) {
        return 0;
    }

    $refundStmt = $pdo->prepare('SELECT id FROM refund_records WHERE id = ? AND order_id = ? FOR UPDATE');
    $refundStmt->execute([$refundRecordId, $orderId]);
    if (!$refundStmt->fetch()) {
        return 0;
    }

    $earnedStmt = $pdo->prepare("
        SELECT points_change
        FROM reward_ledger
        WHERE order_id = ? AND event_type = 'earned'
        FOR UPDATE
    ");
    $earnedStmt->execute([$orderId]);
    $earned = max(0, array_sum(array_map('intval', $earnedStmt->fetchAll(PDO::FETCH_COLUMN))));
    if ($earned === 0) {
        return 0;
    }

    $refundTotalStmt = $pdo->prepare('SELECT COALESCE(SUM(amount), 0) FROM refund_records WHERE order_id = ?');
    $refundTotalStmt->execute([$orderId]);
    $refunded = min((float) $order['total'], (float) $refundTotalStmt->fetchColumn());
    $remainingValue = max(0, (float) $order['total'] - $refunded);
    $targetReversed = $earned - (int) floor($earned * $remainingValue / (float) $order['total']);

    $reversedStmt = $pdo->prepare("
        SELECT points_change
        FROM reward_ledger
        WHERE order_id = ? AND event_type = 'refund_reversal'
        FOR UPDATE
    ");
    $reversedStmt->execute([$orderId]);
    $alreadyReversed = max(0, -array_sum(array_map('intval', $reversedStmt->fetchAll(PDO::FETCH_COLUMN))));
    $pointsToReverse = max(0, $targetReversed - $alreadyReversed);
    if ($pointsToReverse === 0) {
        return 0;
    }

    $idempotencyKey = 'refund-reversal-' . $refundRecordId;
    $existingRefundReversal = $pdo->prepare('SELECT id FROM reward_ledger WHERE idempotency_key = ? LIMIT 1');
    $existingRefundReversal->execute([$idempotencyKey]);
    if ($existingRefundReversal->fetchColumn()) {
        return 0;
    }

    $ledgerStmt = $pdo->prepare("
        INSERT INTO reward_ledger
            (customer_id, order_id, refund_record_id, event_type, points_change, description, idempotency_key)
        VALUES (?, ?, ?, 'refund_reversal', ?, ?, ?)
    ");
    $ledgerStmt->execute([
        (int) $order['customer_id'],
        $orderId,
        $refundRecordId,
        -$pointsToReverse,
        'Penyesuaian poin setelah refund pesanan ' . (string) $order['order_code'],
        $idempotencyKey,
    ]);

    action03CreateCustomerNotification(
        $pdo,
        (int) $order['customer_id'],
        $orderId,
        'points_reversed',
        'Poin Wasibu Rewards disesuaikan',
        $pointsToReverse . ' poin dikurangi secara proporsional setelah refund pesanan.',
        'rewards.php',
        'points-reversed-refund-' . $refundRecordId
    );
    return $pointsToReverse;
}

