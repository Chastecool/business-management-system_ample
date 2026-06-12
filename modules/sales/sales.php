<?php
/**
 * modules/sales/sales.php
 * --------------------------
 * Lists all completed sales with the ability to view line items.
 */
require_once __DIR__ . '/../../includes/functions.php';
requireLogin();

$pdo = getDB();

$sales = $pdo->query(
    "SELECT s.*, u.full_name AS cashier_name,
            (SELECT COUNT(*) FROM sale_items si WHERE si.sale_id = s.id) AS item_count
     FROM sales s
     LEFT JOIN users u ON u.id = s.cashier_id
     ORDER BY s.created_at DESC
     LIMIT 200"
)->fetchAll();

// Fetch items for view modal (grouped by sale_id) - small dataset, safe to load all
$allItems = $pdo->query(
    "SELECT * FROM sale_items ORDER BY sale_id DESC"
)->fetchAll();

$itemsBySale = [];
foreach ($allItems as $item) {
    $itemsBySale[$item['sale_id']][] = $item;
}

$pageTitle  = 'Sales History';
$activePage = 'sales';
require_once __DIR__ . '/../../includes/header.php';
?>

<h3 class="mb-4">Sales History</h3>

<div class="card">
    <div class="card-body">
        <div class="table-responsive">
            <table class="table table-hover align-middle">
                <thead>
                <tr>
                    <th>Sale #</th>
                    <th>Date</th>
                    <th>Cashier</th>
                    <th>Items</th>
                    <th>Total</th>
                    <th>Action</th>
                </tr>
                </thead>
                <tbody>
                <?php if (empty($sales)): ?>
                    <tr><td colspan="6" class="text-center text-muted">No sales recorded yet.</td></tr>
                <?php endif; ?>
                <?php foreach ($sales as $s): ?>
                    <tr>
                        <td>#<?= (int)$s['id'] ?></td>
                        <td><?= e(date('M j, Y H:i', strtotime($s['created_at']))) ?></td>
                        <td><?= e($s['cashier_name'] ?? '-') ?></td>
                        <td><?= (int)$s['item_count'] ?></td>
                        <td><?= formatMoney($s['total_amount']) ?></td>
                        <td>
                            <button class="btn btn-sm btn-primary" data-bs-toggle="modal"
                                    data-bs-target="#saleModal<?= (int)$s['id'] ?>">
                                <i class="bi bi-eye"></i> View
                            </button>
                        </td>
                    </tr>

                    <!-- View Items Modal -->
                    <div class="modal fade" id="saleModal<?= (int)$s['id'] ?>" tabindex="-1">
                        <div class="modal-dialog">
                            <div class="modal-content">
                                <div class="modal-header">
                                    <h5 class="modal-title">Sale #<?= (int)$s['id'] ?> Details</h5>
                                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                                </div>
                                <div class="modal-body">
                                    <table class="table table-sm">
                                        <thead>
                                        <tr><th>Product</th><th>Qty</th><th>Unit Price</th><th>Subtotal</th></tr>
                                        </thead>
                                        <tbody>
                                        <?php foreach (($itemsBySale[$s['id']] ?? []) as $item): ?>
                                            <tr>
                                                <td><?= e($item['product_name']) ?></td>
                                                <td><?= (int)$item['quantity'] ?></td>
                                                <td><?= formatMoney($item['unit_price']) ?></td>
                                                <td><?= formatMoney($item['subtotal']) ?></td>
                                            </tr>
                                        <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                    <div class="text-end fw-bold">
                                        Total: <?= formatMoney($s['total_amount']) ?>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
