<?php
/**
 * modules/pos/pos_process.php
 * --------------------------------
 * AJAX endpoint: receives cart items as JSON, validates stock,
 * inserts into `sales` and `sale_items`, and decreases product stock.
 * All operations run inside a single transaction.
 */
require_once __DIR__ . '/../../includes/functions.php';
header('Content-Type: application/json');

if (!isLoggedIn()) {
    echo json_encode(['success' => false, 'message' => 'Not authenticated']);
    exit;
}

$input = json_decode(file_get_contents('php://input'), true);
$items = $input['items'] ?? [];

if (empty($items)) {
    echo json_encode(['success' => false, 'message' => 'Cart is empty']);
    exit;
}

$pdo = getDB();

try {
    $pdo->beginTransaction();

    $total = 0;
    $validatedItems = [];

    // ---- Validate each item against current stock & price ----
    foreach ($items as $item) {
        $productId = (int)$item['product_id'];
        $qty       = (int)$item['qty'];

        if ($qty <= 0) continue;

        $stmt = $pdo->prepare("SELECT id, name, price, quantity FROM products WHERE id = :id FOR UPDATE");
        $stmt->execute([':id' => $productId]);
        $product = $stmt->fetch();

        if (!$product) {
            throw new Exception("Product not found (ID: $productId)");
        }
        if ($product['quantity'] < $qty) {
            throw new Exception("Insufficient stock for {$product['name']}");
        }

        $subtotal = $product['price'] * $qty;
        $total += $subtotal;

        $validatedItems[] = [
            'product_id' => $product['id'],
            'name'       => $product['name'],
            'price'      => (float)$product['price'],
            'qty'        => $qty,
            'subtotal'   => $subtotal,
        ];
    }

    if (empty($validatedItems)) {
        throw new Exception('No valid items to process');
    }

    // ---- Insert sale header ----
    $saleStmt = $pdo->prepare(
        "INSERT INTO sales (total_amount, cashier_id) VALUES (:total, :cashier)"
    );
    $saleStmt->execute([
        ':total'   => $total,
        ':cashier' => $_SESSION['user_id'],
    ]);
    $saleId = $pdo->lastInsertId();

    // ---- Insert sale items + decrease stock ----
    $itemStmt = $pdo->prepare(
        "INSERT INTO sale_items (sale_id, product_id, product_name, unit_price, quantity, subtotal)
         VALUES (:sale_id, :product_id, :name, :price, :qty, :subtotal)"
    );
    $stockStmt = $pdo->prepare(
        "UPDATE products SET quantity = quantity - :qty WHERE id = :id"
    );

    foreach ($validatedItems as $vi) {
        $itemStmt->execute([
            ':sale_id'    => $saleId,
            ':product_id' => $vi['product_id'],
            ':name'       => $vi['name'],
            ':price'      => $vi['price'],
            ':qty'        => $vi['qty'],
            ':subtotal'   => $vi['subtotal'],
        ]);

        $stockStmt->execute([
            ':qty' => $vi['qty'],
            ':id'  => $vi['product_id'],
        ]);
    }

    $pdo->commit();

    echo json_encode([
        'success' => true,
        'sale_id' => $saleId,
        'total'   => $total,
        'items'   => $validatedItems,
    ]);

} catch (Exception $e) {
    $pdo->rollBack();
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}
