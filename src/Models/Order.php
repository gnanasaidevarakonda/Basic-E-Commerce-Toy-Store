<?php

namespace App\Models;

use App\Core\Database;
use PDO;
use RuntimeException;
use Throwable;

class Order
{
    private const FREE_SHIPPING_THRESHOLD = 50;
    private const STANDARD_SHIPPING_FEE = 5.99;

    /**
     * 1. Atomic Checkout: Converts the user's cart into a confirmed order inside
     * a single ACID transaction with pessimistic row locks (SELECT .... FOR UPDATE).
     */
    public static function checkoutFromCart(int $userId, array $shippingData): array
    {
        $db = Database::getConnection();

        try {
            $db->beginTransaction();

            // Step A: Lock the user's cart row to prevent duplicate double-click checkouts.
            $cartStmt = $db->prepare(
                "SELECT product_id, quantity FROM cart_items WHERE user_id = :user_id ORDER BY product_id ASC
                FOR UPDATE"
            );

            $cartStmt->execute([':user_id' => $userId]);
            $cartRows = $cartStmt->fetchAll(PDO::FETCH_ASSOC);

            if (empty($cartRows)) {
                $db->rollBack();
                return [
                    'success' => false,
                    'error' => 'Your Shipping Cart is empty.',
                    'code' => 422
                ];
            }

            // Step B: Lock all references product rowa in ascending ID order (deadlock prevention)
            $productsIds = array_values(array_unique(array_map(
                static fn(array $row): int => (int) $row['product_id'],
                $cartRows
            )));

            sort($productsIds, SORT_NUMERIC);

            $placeholders = implode(',', array_fill(0, count($productsIds), '?'));
            $prodStmt = $db->prepare(
                "SELECT id, name, price, stock_quantity, is_active FROM products
                WHERE id IN ({$placeholders}) ORDER BY id ASC
                FOR UPDATE"
            );
            $prodStmt->execute($productsIds);

            $productsById = [];
            foreach ($prodStmt->fetchAll(PDO::FETCH_ASSOC) as $product) {
                $productsById[(int)$product['id']] = $product;
            }

            // Step C: Validate stock & availability, and calculate server-autoritative totals
            $subtotal = 0.00;
            $orderLines = [];

            foreach ($cartRows as $cartRow) {
                $productId = (int)$cartRow['product_id'];
                $qty = (int)$cartRow['quantity'];
                $product = $productsById[$productId] ?? null;

                if (!$product || (int)$product['is_active'] !== 1) {
                    $db->rollBack();
                    $label = $product['name'] ?? "Product #{$productId}";
                    return [
                        'success' => false,
                        'error' => "'{$label}' is no longer available for purchase.",
                        'code' => 422
                    ];
                }

                $available = (int) $product['stock_quantity'];
                if ($qty <= 0 || $available < $qty) {
                    $db->rollBack();
                    return [
                        'success' => false,
                        'error' => "Insufficient stock for '{$product['name']}'. Requested {$qty}, only {$available} left.",
                        'code' => 409
                    ];
                }

                $unitPrice = round((float) $product['price'], 2);
                $lineTotal = round($unitPrice * $qty, 2);
                $subtotal = round($subtotal + $lineTotal, 2);

                $orderLines[] = [
                    'product_id' => $productId,
                    'product_name' => $product['name'],
                    'unit_price' => $unitPrice,
                    'quantity' => $qty,
                    'total_price' => $lineTotal
                ];
            }

            $shippingFee = ($subtotal >= self::FREE_SHIPPING_THRESHOLD) ? 0.00 : self::STANDARD_SHIPPING_FEE;
            $totalAmount = round($subtotal + $shippingFee, 2);
            $orderNumber = 'OD-' . date('ymd') . '-' . strtoupper(bin2hex(random_bytes(4)));

            // Step D: Insert the invoice header into orders
            $orderStmt = $db->prepare(
                "INSERT INTO orders(
                user_id, order_number, customer_name, customer_email, customer_phone, shipping_address, city,postal_code, subtotal, shipping_fee, total_amount, status, payment_status, notes) 
                VALUES(:user_id, :order_number, :customer_name, :customer_email, :customer_phone, :shipping_address,
                :city, :postal_code, :subtotal, :shipping_fee, :total_amount, 'pending', 'unpaid', :notes)"

            );
            $orderStmt->execute([
                ':user_id' => $userId,
                ':order_number' => $orderNumber,
                ':customer_name' => $shippingData['customer_name'],
                ':customer_email' => $shippingData['customer_email'],
                ':customer_phone' => $shippingData['customer_phone'],
                ':shipping_address' => $shippingData['shipping_address'],
                ':city' => $shippingData['city'],
                ':postal_code' => $shippingData['postal_code'],
                ':subtotal' => $subtotal,
                ':shipping_fee' => $shippingFee,
                ':total_amount' => $totalAmount,
                ':notes' => $shippingData['notes'] ?? null

            ]);

            $orderId = (int) $db->lastInsertId();

            // Step E: Insert immutable line-item snapshotrs & deduct inventory safely
            $itemStmt = $db->prepare(
                "INSERT INTO order_items(order_id, product_id, product_name, unit_price, quantity, total_price) VALUES (:order_id, :product_id, :product_name, :unit_price, :quantity, :total_price)"
            );
            $stockStmt = $db->prepare("UPDATE products SET stock_quantity = stock_quantity - :qty WHERE id = :id AND 
            stock_quantity >= :qty_check");

            foreach ($orderLines as $line){
                $itemStmt -> execute([
                    ':order_id' => $orderId,
                    ':product_id' => $line['product_id'],
                    ':product_name' => $line['product_name'],
                    ':unit_price' => $line['unit_price'],
                    ':quantity' => $line['quantity'],
                    ':total_price' => $line['total_price']
                ]);

                $stockStmt-> execute([
                    ':qty' => $line['quantity'],
                    ':id' => $line['product_id'],
                    ':qty_check' => $line['quantity']
                ]);

                if($stockStmt->rowCount() !== 1){
                    throw new RuntimeException("Stock deduction failed for product ID {$line['product_id']}.");
                }
            }

            // Step F: Clear the customer's cart atomically inside the same transaction
            $clearStmt = $db->prepare("DELETE FROM cart_items WHERE user_id = :user_id");
            $clearStmt->execute([':user_id' => $userId]);


            $db -> commit();

            return[
                'success' => true,
                'order' => self::findByOrderNumberForUser($orderNumber, $userId)
            ];
        } catch (Throwable $e) {
            if ($db->inTransaction()){
                $db->rollBack();
            }

            throw $e;
        }
    }

    /**
     * 2. LIST USER ORDERS: Paginated order history strictly scoped toi the owner (IDOR_safe).
     */
    public static function getByUser(int $userId, int $page = 1, int $limit = 10):array
    {
        $db = Database::getConnection();

        $page = max(1, $page);
        $limit = max(1, min(50, $limit));
        $offset = ($page - 1) * $limit;

        $countStmt = $db->prepare("SELECT COUNT(*) FROM orders WHERE user_id = :user_id");
        $countStmt->execute([':user_id' => $userId]);
        $totalItems = (int) $countStmt->fetchColumn();

        $stmt = $db->prepare("SELECT o.id, o.order_number, o.subtotal, o.shipping_fee, o.total_amount, 
        o.status, o.payment_status, o.city, o.created_at, (SELECT COALESCE(SUM(oi.quantity), 0) FROM order_items oi WHERE oi.order_id = o.id) AS total_items
        FROM orders o WHERE o.user_id = :user_id ORDER BY o.created_at DESC, o.id DESC LIMIT {$limit} OFFSET {$offset}");

        $stmt->execute([':user_id' => $userId]);

        return [
            'orders' => $stmt->fetchAll(PDO::FETCH_ASSOC),
            'pagination' => [
                'current_page' => $page,
                'per_page' => $limit,
                'total_items' => $totalItems,
                'total_pages' => (int) ceil($totalItems / $limit)
            ]
            ];
    }

    /**
     * 3. SINGLE ORDER RECEIPT: Fetches full order header + line items with strict IDOR guard.
     */
    public static function findByOrderNumberForUser(string $orderNumber, int $userId): ?array
    {
        $db = Database::getConnection();
        $orderStmt =  $db->prepare(
            "SELECT id, user_id, order_number, customer_name, customer_email, customer_phone, shipping_address, city, postal_code, subtotal, shipping_fee, total_amount,
            status, payment_status, notes, created_at, updated_at FROM orders WHERE order_number = :order_number AND user_id = :user_id LIMIT 1"
        );

        $orderStmt->execute([
            ':order_number' => $orderNumber,
            ':user_id' => $userId
        ]);
        $order = $orderStmt->fetch(PDO::FETCH_ASSOC);

        if (!$order){
            return null;
        }

        $itemsStmt = $db->prepare(
            "SELECT id, product_id, product_name, unit_price, quantity, total_price FROM order_items WHERE order_id = :order_id
            ORDER BY id ASC"
        );
        $itemsStmt->execute([':order_id' => (int) $order['id']]);
        $order['items'] = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);

        return $order;
    }

    /**
     * 4. ATOMIC CANCELLATION: Cancels an eligible order and restores inventory safely.
     */
    public static function cancelForUser(string $orderNumber, int $userId): array
    {
        $db = Database::getConnection();

        try {
            $db->beginTransaction();

            //  Lock the order row first to prevent double -cancel inventory duplication
            $orderStmt = $db->prepare(
                "SELECT id, status, payment_status FROM orders WHERE order_number = :order_number AND user_id = :user_id LIMIT 1
                FOR UPDATE"
            );

            $orderStmt -> execute([
                ':order_number' => $orderNumber,
                ':user_id' => $userId
            ]);
            $order = $orderStmt->fetch(PDO::FETCH_ASSOC);

            if (!$order){
                $db->rollBack();
                return ['success' => false, 'error' => 'order not found.', 'code' => 404];
            }

            if (!in_array($order['status'], ['pending', 'paid'], true)){
                $db->rollBack();
                return[
                    'success' => false,
                    'error' => "order in '{$order['status']}' status can no longer be cancelled.",
                    'code' => 422
                ];
            }

            // Fetch order items in sorted by product_id ASC and lock those products before restocking

            $itemsStmt = $db->prepare(
                "SELECT product_id, quantity FROM order_items WHERE order_id = :order_id 
                ORDER BY product_id ASC"
            );
            $itemsStmt->execute([':order_id' => (int) $order['id']]);
            $items = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);

            if (!empty($items)){
                $productIds = array_values(array_unique(array_map(
                    static fn(array $r): int => (int) $r['product_id'], $items
                )));

                sort($productIds, SORT_NUMERIC);
                $placeholders = implode(',', array_fill(0, count($productIds), '?'));

                $lockProdStmt = $db->prepare(
                    "SELECT id FROM products WHERE id IN ({$placeholders}) ORDER BY id ASC FOR UPDATE"
                );
                $lockProdStmt->execute($productIds);
                $restockStmt = $db->prepare(
                    "UPDATE products SET stock_quantity = stock_quantity + :qty WHERE id = :id"
                );
                foreach ($items as $item){
                    $restockStmt->execute([
                        ':qty' => (int) $item['quantity'],
                        ':id' => (int) $item['product_id']
                    ]);
                }
            }

            $newPaymentStatus = ($order['payment_status'] === 'paid') ? 'refunded' :
            $order['payment_status'];
            $updateStmt = $db->prepare(
                "UPDATE orders SET status = 'cancelled', payment_status = :payment_status WHERE id = :id"
            );
            $updateStmt->execute([
                ':payment_status' => $newPaymentStatus,
                ':id' => (int) $order['id']
            ]);

            $db->commit();

            return [
                'success' => true,
                'order' => self::findByOrderNumberForUser($orderNumber, $userId)
            ];
        } catch (Throwable $e) {
            if ($db->inTransaction()){
                $db->rollBack();
            }

            throw $e;
        }
    }
}

