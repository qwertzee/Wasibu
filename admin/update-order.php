<?php

session_start();

require_once __DIR__ . '/auth.php';
require '../config/database.php';
require_once '../config/order-stock.php';
require_once '../config/action03.php';
require_once '../config/rewards.php';


/*
|--------------------------------------------------------------------------
| Harus POST
|--------------------------------------------------------------------------
*/

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {

    header('Location: dashboard.php');
    exit;

}


$orderId = isset($_POST['order_id'])
    ? (int) $_POST['order_id']
    : 0;

$action = $_POST['action'] ?? '';


if ($orderId <= 0) {

    header('Location: dashboard.php');
    exit;

}

if (!action03CsrfValid('admin', $_POST['csrf_token'] ?? null)) {
    $_SESSION['admin_feedback'] = [
        'type' => 'danger',
        'message' => 'Sesi formulir tidak valid. Tidak ada perubahan yang disimpan.'
    ];
    header('Location: order-detail.php?id=' . $orderId);
    exit;
}


/*
|--------------------------------------------------------------------------
| Konfirmasi pembayaran
|--------------------------------------------------------------------------
*/

if ($action === 'confirm_payment') {

    try {
        $pdo->beginTransaction();

        $orderStmt = $pdo->prepare("SELECT id, total, payment_status, order_status, customer_id FROM orders WHERE id = ? FOR UPDATE");
        $orderStmt->execute([$orderId]);
        $order = $orderStmt->fetch();

        if (!$order) {
            throw new RuntimeException('Pesanan tidak ditemukan.');
        }

        if ($order['payment_status'] === 'paid') {
            $pdo->commit();
            $_SESSION['admin_feedback'] = [
                'type' => 'info',
                'message' => 'Pesanan sudah lunas. Stok tidak dikurangi kembali.'
            ];
        } else {
            $stockMutationReady =
                (bool) $pdo->query("SHOW TABLES LIKE 'stock_mutations'")->fetchColumn()
                && (bool) $pdo->query("SHOW TABLES LIKE 'order_stock_deductions'")->fetchColumn();
            if (!$stockMutationReady) {
                throw new RuntimeException('Konfirmasi ditahan: jalankan action-02-migration.sql untuk mengaktifkan pencatatan stok ACID.');
            }

            $paymentStmt = $pdo->prepare("
                SELECT id, method, status
                FROM payments
                WHERE order_id = ?
                ORDER BY id
                LIMIT 1
                FOR UPDATE
            ");
            $paymentStmt->execute([$orderId]);
            $payment = $paymentStmt->fetch();
            $paymentMethod = $payment['method'] ?? 'QRIS';
            $isCashPayment = $paymentMethod === 'Tunai di Kasir';

            if ($isCashPayment && $order['payment_status'] !== 'unpaid') {
                throw new RuntimeException('Status pesanan tunai tidak menunggu pembayaran.');
            }
            if (!$isCashPayment && $order['payment_status'] !== 'waiting_confirmation') {
                throw new RuntimeException('Pesanan QRIS tidak menunggu verifikasi pembayaran.');
            }

            $promoIdColumn = $pdo->query("SHOW COLUMNS FROM order_items LIKE 'promo_id'")->fetch()
                ? 'promo_id'
                : 'NULL AS promo_id';
            $itemsStmt = $pdo->prepare("
                SELECT product_id, variant_id, $promoIdColumn, quantity, unit_price, subtotal
                FROM order_items
                WHERE order_id = ?
                ORDER BY id
                FOR UPDATE
            ");
            $itemsStmt->execute([$orderId]);
            $items = $itemsStmt->fetchAll();
            $stockRequirements = orderStockRequirementsFromItems($items);
            $quantities = $stockRequirements['quantities'];

            $productIds = array_keys($quantities);
            $placeholders = implode(',', array_fill(0, count($productIds), '?'));
            $productsStmt = $pdo->prepare("
                SELECT id, name, stock
                FROM products
                WHERE id IN ($placeholders)
                ORDER BY id
                FOR UPDATE
            ");
            $productsStmt->execute($productIds);
            $products = $productsStmt->fetchAll();

            if (count($products) !== count($quantities)) {
                throw new RuntimeException('Salah satu produk pesanan tidak ditemukan.');
            }

            if ($stockRequirements['variant_product_ids']) {
                $variantIds = array_keys($stockRequirements['variant_product_ids']);
                $variantPlaceholders = implode(',', array_fill(0, count($variantIds), '?'));
                $variantsStmt = $pdo->prepare("
                    SELECT id, product_id
                    FROM product_variants
                    WHERE id IN ($variantPlaceholders)
                    ORDER BY id
                    FOR UPDATE
                ");
                $variantsStmt->execute($variantIds);
                $variants = $variantsStmt->fetchAll();
                if (count($variants) !== count($variantIds)) {
                    throw new RuntimeException('Salah satu varian produk pesanan tidak ditemukan.');
                }
                foreach ($variants as $variant) {
                    $variantId = (int) $variant['id'];
                    if ((int) $variant['product_id'] !== $stockRequirements['variant_product_ids'][$variantId]) {
                        throw new RuntimeException('Varian produk tidak sesuai dengan produk pesanan.');
                    }
                }
            }

            foreach ($products as $product) {
                $required = $quantities[(int) $product['id']];
                if ($product['stock'] === null || (int) $product['stock'] < $required) {
                    throw new RuntimeException('Stok ' . $product['name'] . ' tidak mencukupi. Pembayaran belum dikonfirmasi.');
                }
            }

            $deductionStmt = $pdo->prepare("
                INSERT INTO order_stock_deductions (order_id, event_type, created_at)
                VALUES (?, 'payment_confirmation', NOW())
            ");
            try {
                $deductionStmt->execute([$orderId]);
            } catch (PDOException $deductionException) {
                if ($deductionException->getCode() === '23000') {
                    throw new RuntimeException('Pengurangan stok pesanan ini sudah dicatat.');
                }
                throw $deductionException;
            }

            $decrementStmt = $pdo->prepare("
                UPDATE products
                SET stock = stock - ?
                WHERE id = ? AND stock >= ?
            ");
            foreach ($quantities as $productId => $quantity) {
                $beforeStock = null;
                foreach ($products as $product) {
                    if ((int) $product['id'] === $productId) {
                        $beforeStock = (int) $product['stock'];
                        break;
                    }
                }
                $decrementStmt->execute([$quantity, $productId, $quantity]);
                if ($decrementStmt->rowCount() !== 1) {
                    throw new RuntimeException('Stok berubah saat konfirmasi. Silakan coba kembali.');
                }
                $hasPromo = false;
                foreach ($items as $item) {
                    if ($item['promo_id'] !== null) {
                        $hasPromo = true;
                        break;
                    }
                }
                $mutationStmt = $pdo->prepare("
                    INSERT INTO stock_mutations
                    (product_id, variant_id, mutation_type, quantity_change, stock_before, stock_after, reason_text, order_id, admin_id, created_at)
                    VALUES (?, NULL, ?, ?, ?, ?, 'Pengurangan saat konfirmasi pembayaran', ?, ?, NOW())
                ");
                $mutationStmt->execute([
                    $productId,
                    $hasPromo ? 'Penjualan paket/promo' : 'Penjualan reguler',
                    -$quantity,
                    $beforeStock,
                    $beforeStock - $quantity,
                    $orderId,
                    isset($_SESSION['admin_id']) ? (int) $_SESSION['admin_id'] : null
                ]);
            }

            if ($payment) {
                $savePayment = $pdo->prepare("
                    UPDATE payments
                    SET amount = ?, status = 'paid', paid_at = NOW()
                    WHERE id = ?
                ");
                $savePayment->execute([$order['total'], $payment['id']]);
            } else {
                $savePayment = $pdo->prepare("
                    INSERT INTO payments (order_id, method, amount, status, paid_at)
                    VALUES (?, ?, ?, 'paid', NOW())
                ");
                $savePayment->execute([$orderId, $paymentMethod, $order['total']]);
            }

            $updateOrder = $pdo->prepare("UPDATE orders SET payment_status = 'paid' WHERE id = ?");
            $updateOrder->execute([$orderId]);

            if (action03TablesReady($pdo)) {
                if (!empty($order['customer_id'])) {
                    action03CreateCustomerNotification(
                        $pdo,
                        (int) $order['customer_id'],
                        $orderId,
                        'payment_confirmed',
                        'Pembayaran dikonfirmasi',
                        'Pembayaran untuk pesanan ' . $orderId . ' telah dikonfirmasi.',
                        'pesanan-saya.php',
                        'payment-confirmed-order-' . $orderId
                    );
                }
                if ($order['order_status'] === 'completed') {
                    action03AwardCompletedOrder($pdo, $orderId);
                }
            }

            $pdo->commit();
            $_SESSION['admin_feedback'] = [
                'type' => 'success',
                'message' => ($isCashPayment ? 'Pembayaran tunai' : 'Pembayaran QRIS')
                    . ' dikonfirmasi, stok diperbarui, dan pembayaran dicatat.'
            ];
        }
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        $_SESSION['admin_feedback'] = [
            'type' => 'danger',
            'message' => $exception instanceof RuntimeException
                ? $exception->getMessage()
                : 'Konfirmasi gagal. Tidak ada perubahan yang disimpan.'
        ];
    }

}


/*
|--------------------------------------------------------------------------
| Update status pesanan
|--------------------------------------------------------------------------
*/

elseif ($action === 'update_status') {


    $newStatus =
        $_POST['order_status'] ?? '';


    /*
    |--------------------------------------------------------------------------
    | Ambil pilihan ENUM langsung dari database
    |--------------------------------------------------------------------------
    */

    $statusQuery = $pdo->query("
        SHOW COLUMNS
        FROM orders
        LIKE 'order_status'
    ");

    $statusColumn =
        $statusQuery->fetch();


    $allowedStatuses = [];


    if ($statusColumn) {

        preg_match_all(
            "/'([^']+)'/",
            $statusColumn['Type'],
            $matches
        );

        $allowedStatuses =
            $matches[1] ?? [];

    }


    /*
    |--------------------------------------------------------------------------
    | Pastikan status memang valid
    |--------------------------------------------------------------------------
    */

    if (
        in_array(
            $newStatus,
            $allowedStatuses,
            true
        )
    ) {
        try {
            $pdo->beginTransaction();
            $orderStmt = $pdo->prepare('SELECT id, order_code, customer_id, payment_status, order_status FROM orders WHERE id = ? FOR UPDATE');
            $orderStmt->execute([$orderId]);
            $orderRow = $orderStmt->fetch();
            if (!$orderRow) throw new RuntimeException('Pesanan tidak ditemukan.');
            if ($newStatus === 'cancelled' && $orderRow['order_status'] !== 'cancelled' && $orderRow['payment_status'] === 'paid') {
                $deductionTableReady = (bool) $pdo->query("SHOW TABLES LIKE 'order_stock_deductions'")->fetchColumn();
                $mutationTableReady = (bool) $pdo->query("SHOW TABLES LIKE 'stock_mutations'")->fetchColumn();
                if ($deductionTableReady && $mutationTableReady) {
                    $deductionCheck = $pdo->prepare("SELECT id FROM order_stock_deductions WHERE order_id=? AND event_type='payment_confirmation'");
                    $deductionCheck->execute([$orderId]);
                    if ($deductionCheck->fetch()) {
                        $itemStmt = $pdo->prepare("SELECT product_id, variant_id, promo_id, quantity, unit_price, subtotal FROM order_items WHERE order_id=? ORDER BY id FOR UPDATE");
                        $itemStmt->execute([$orderId]);
                        $requirements = orderStockRequirementsFromItems($itemStmt->fetchAll());
                        $productIds = array_keys($requirements['quantities']);
                        sort($productIds, SORT_NUMERIC);
                        $placeholders = implode(',', array_fill(0,count($productIds),'?'));
                        $productStmt = $pdo->prepare("SELECT id,name,stock FROM products WHERE id IN ($placeholders) ORDER BY id FOR UPDATE");
                        $productStmt->execute($productIds);
                        $productsById = [];
                        foreach ($productStmt->fetchAll() as $product) $productsById[(int)$product['id']]=$product;
                        $returnRecord = $pdo->prepare("INSERT INTO order_stock_deductions (order_id,event_type,created_at) VALUES (?, 'stock_return', NOW())");
                        try {
                            $returnRecord->execute([$orderId]);
                        } catch (PDOException $duplicate) {
                            if ($duplicate->getCode() === '23000') throw new RuntimeException('Pengembalian stok pesanan ini sudah dicatat.');
                            throw $duplicate;
                        }
                        foreach ($requirements['quantities'] as $productId => $quantity) {
                            $before = (int) $productsById[$productId]['stock'];
                            $pdo->prepare('UPDATE products SET stock=stock+? WHERE id=?')->execute([$quantity,$productId]);
                            $pdo->prepare("
                                INSERT INTO stock_mutations
                                (product_id,variant_id,mutation_type,quantity_change,stock_before,stock_after,reason_text,order_id,admin_id,created_at)
                                VALUES (?,NULL,'Pengembalian stok',?,?,?, 'Pengembalian stok karena pembatalan pesanan', ?, ?, NOW())
                            ")->execute([$productId,$quantity,$before,$before+$quantity,$orderId,(int)($_SESSION['admin_id']??0)]);
                        }
                    }
                }
            }
            $stmt = $pdo->prepare("UPDATE orders SET order_status = ? WHERE id = ?");
            $stmt->execute([$newStatus,$orderId]);
            if (action03TablesReady($pdo)) {
                if ($newStatus === 'completed') {
                    action03AwardCompletedOrder($pdo, $orderId);
                }
                if ($newStatus !== $orderRow['order_status'] && !empty($orderRow['customer_id'])) {
                    action03CreateCustomerNotification(
                        $pdo,
                        (int) $orderRow['customer_id'],
                        $orderId,
                        'order_status',
                        $newStatus === 'completed' ? 'Pesanan selesai' : 'Status pesanan diperbarui',
                        'Pesanan ' . $orderRow['order_code'] . ' sekarang berstatus ' . str_replace('_', ' ', $newStatus) . '.',
                        'pesanan-saya.php',
                        'order-status-' . $orderId . '-' . $newStatus
                    );
                }
            }
            $pdo->commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $_SESSION['admin_feedback'] = [
                'type'=>'danger',
                'message'=>$exception instanceof RuntimeException ? $exception->getMessage() : 'Pembatalan gagal. Tidak ada perubahan disimpan.'
            ];
        }

    }

}


/*
|--------------------------------------------------------------------------
| Kembali ke detail
|--------------------------------------------------------------------------
*/

$redirectParams = ['id' => $orderId];
foreach (['search', 'order_status', 'payment_status'] as $paramName) {
    if (isset($_POST[$paramName]) && is_string($_POST[$paramName]) && $_POST[$paramName] !== '') {
        $redirectParams[$paramName] = substr($_POST[$paramName], 0, 100);
    }
}
header('Location: order-detail.php?' . http_build_query($redirectParams));

exit;