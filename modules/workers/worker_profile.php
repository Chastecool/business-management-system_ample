<?php
/**
 * modules/workers/worker_profile.php
 * --------------------------------
 * Shows worker (cashier) profile with their total sales, expenses, and net profit.
 * Mobile-friendly interface for workers to track their performance.
 */
require_once __DIR__ . '/../../includes/functions.php';
requireLogin();

$pdo = getDB();
$userId = $_SESSION['user_id'];
$userName = $_SESSION['full_name'];

// Get current user's sales summary
$stmt = $pdo->prepare(
    "SELECT 
        COUNT(*) AS total_sales,
        COALESCE(SUM(total_amount), 0) AS total_sales_amount
     FROM sales 
     WHERE cashier_id = :user_id"
);
$stmt->execute([':user_id' => $userId]);
$salesSummary = $stmt->fetch();

// Get current user's expenses (if they created any)
$stmt = $pdo->prepare(
    "SELECT 
        COUNT(*) AS total_expenses,
        COALESCE(SUM(amount), 0) AS total_expenses_amount
     FROM expenses 
     WHERE created_by = :user_id"
);
$stmt->execute([':user_id' => $userId]);
$expensesSummary = $stmt->fetch();

$totalSales = $salesSummary['total_sales_amount'] ?? 0;
$totalExpenses = $expensesSummary['total_expenses_amount'] ?? 0;
$netProfit = $totalSales - $totalExpenses;

// Get recent sales with items
$recentSales = $pdo->prepare(
    "SELECT s.id, s.total_amount, s.created_at,
            (SELECT COUNT(*) FROM sale_items si WHERE si.sale_id = s.id) AS item_count
     FROM sales s
     WHERE s.cashier_id = :user_id
     ORDER BY s.created_at DESC
     LIMIT 50"
)->execute([':user_id' => $userId])->fetchAll();

// Get recent expenses
$recentExpenses = $pdo->prepare(
    "SELECT e.id, e.description, e.amount, e.created_at,
            p.name AS product_name, e.quantity
     FROM expenses e
     LEFT JOIN products p ON p.id = e.product_id
     WHERE e.created_by = :user_id
     ORDER BY e.created_at DESC
     LIMIT 50"
)->execute([':user_id' => $userId])->fetchAll();

// Get sale items for modal
$allSaleItems = $pdo->prepare(
    "SELECT si.*, p.name AS product_name, s.total_amount AS sale_total, s.created_at AS sale_date
     FROM sale_items si
     LEFT JOIN products p ON p.id = si.product_id
     LEFT JOIN sales s ON s.id = si.sale_id
     WHERE s.cashier_id = :user_id
     ORDER BY s.created_at DESC"
)->execute([':user_id' => $userId])->fetchAll();

$itemsBySale = [];
foreach ($allSaleItems as $item) {
    $itemsBySale[$item['sale_id']][] = $item;
}

$pageTitle  = 'My Profile';
$activePage = 'worker_profile';
require_once __DIR__ . '/../../includes/header.php';
?>

<div class="col-md-10">
    <div class="content p-4">
        <!-- ========== PAGE HEADER ========== -->
        <div class="mb-4">
            <h2 class="mb-1">
                <i class="bi bi-person-circle me-2"></i> My Dashboard
            </h2>
            <p class="text-muted">Welcome, <strong><?= e($userName) ?></strong></p>
        </div>

        <!-- ========== STATS CARDS (MOBILE RESPONSIVE) ========== -->
        <div class="row mb-4 g-3">
            <div class="col-md-4 col-sm-6 col-12">
                <div class="card stat-card">
                    <div class="card-body">
                        <div class="d-flex justify-content-between align-items-center">
                            <div>
                                <p class="text-muted mb-1 small">Total Sales</p>
                                <h3 class="mb-0" id="total-sales">
                                    <?= number_format($totalSales, 2) ?> RWF
                                </h3>
                            </div>
                            <div class="stat-icon bg-sales">
                                <i class="bi bi-cash-coin"></i>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="col-md-4 col-sm-6 col-12">
                <div class="card stat-card">
                    <div class="card-body">
                        <div class="d-flex justify-content-between align-items-center">
                            <div>
                                <p class="text-muted mb-1 small">Total Expenses</p>
                                <h3 class="mb-0" id="total-expenses" style="color: var(--danger);">
                                    <?= number_format($totalExpenses, 2) ?> RWF
                                </h3>
                            </div>
                            <div class="stat-icon bg-expense">
                                <i class="bi bi-graph-down"></i>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="col-md-4 col-sm-6 col-12">
                <div class="card stat-card">
                    <div class="card-body">
                        <div class="d-flex justify-content-between align-items-center">
                            <div>
                                <p class="text-muted mb-1 small">Net Profit</p>
                                <h3 class="mb-0" id="net-profit" style="color: <?= $netProfit >= 0 ? 'var(--success)' : 'var(--danger)' ?>;">
                                    <?= ($netProfit >= 0 ? '+' : '') . number_format($netProfit, 2) ?> RWF
                                </h3>
                            </div>
                            <div class="stat-icon bg-profit">
                                <i class="bi bi-graph-up"></i>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- ========== SALES SECTION ========== -->
        <div class="card mb-4">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h5 class="mb-0">
                    <i class="bi bi-receipt me-2"></i> My Sales (<?= count($recentSales) ?>)
                </h5>
                <a href="/bar-system/modules/pos/pos.php" class="btn btn-sm btn-primary">
                    <i class="bi bi-plus-circle me-1"></i> New Sale
                </a>
            </div>
            <div class="card-body">
                <?php if (empty($recentSales)): ?>
                    <div class="alert alert-info">No sales recorded yet.</div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead>
                            <tr>
                                <th>#</th>
                                <th>Date</th>
                                <th>Items</th>
                                <th class="text-end">Amount</th>
                                <th>Action</th>
                            </tr>
                            </thead>
                            <tbody>
                            <?php foreach ($recentSales as $sale): ?>
                                <tr>
                                    <td><strong>#<?= e($sale['id']) ?></strong></td>
                                    <td>
                                        <small><?= date('M d, Y H:i', strtotime($sale['created_at'])) ?></small>
                                    </td>
                                    <td>
                                        <span class="badge bg-secondary"><?= e($sale['item_count']) ?></span>
                                    </td>
                                    <td class="text-end">
                                        <strong><?= number_format($sale['total_amount'], 2) ?> RWF</strong>
                                    </td>
                                    <td>
                                        <button class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" 
                                                data-bs-target="#saleModal" 
                                                onclick="loadSaleDetails(<?= e($sale['id']) ?>)">
                                            <i class="bi bi-eye"></i>
                                        </button>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- ========== EXPENSES SECTION ========== -->
        <div class="card mb-4">
            <div class="card-header">
                <h5 class="mb-0">
                    <i class="bi bi-graph-down me-2"></i> My Expenses (<?= count($recentExpenses) ?>)
                </h5>
            </div>
            <div class="card-body">
                <?php if (empty($recentExpenses)): ?>
                    <div class="alert alert-info">No expenses recorded yet.</div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead>
                            <tr>
                                <th>Date</th>
                                <th>Description</th>
                                <th>Product</th>
                                <th>Qty</th>
                                <th class="text-end">Amount</th>
                            </tr>
                            </thead>
                            <tbody>
                            <?php foreach ($recentExpenses as $expense): ?>
                                <tr>
                                    <td><small><?= date('M d, Y', strtotime($expense['created_at'])) ?></small></td>
                                    <td><?= e($expense['description']) ?></td>
                                    <td><?= $expense['product_name'] ? e($expense['product_name']) : '<em>—</em>' ?></td>
                                    <td><?= $expense['quantity'] ?? '—' ?></td>
                                    <td class="text-end">
                                        <strong style="color: var(--danger);">-<?= number_format($expense['amount'], 2) ?> RWF</strong>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<!-- ========== MODAL: View Sale Details ========== -->
<div class="modal fade" id="saleModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">Sale Details</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body" id="saleDetailsBody">
                <p class="text-center text-muted">Loading...</p>
            </div>
        </div>
    </div>
</div>

<script>
// Store items by sale ID for quick lookup
const itemsBySale = <?= json_encode($itemsBySale) ?>;

function loadSaleDetails(saleId) {
    const items = itemsBySale[saleId] || [];
    let html = `<h6>Items in Sale #${saleId}:</h6><ul class="list-group">`;
    
    if (items.length === 0) {
        html += '<li class="list-group-item"><em>No items found.</em></li>';
    } else {
        let total = 0;
        items.forEach(item => {
            const subtotal = parseFloat(item.quantity) * parseFloat(item.unit_price);
            total += subtotal;
            html += `<li class="list-group-item d-flex justify-content-between">
                <div>
                    <strong>${escapeHtml(item.product_name || 'N/A')}</strong>
                    <br><small>${item.quantity} × ${parseFloat(item.unit_price).toFixed(2)} RWF</small>
                </div>
                <span><strong>${subtotal.toFixed(2)} RWF</strong></span>
            </li>`;
        });
        html += `<li class="list-group-item d-flex justify-content-between fw-bold">
            <span>Total:</span>
            <span>${total.toFixed(2)} RWF</span>
        </li>`;
    }
    html += '</ul>';
    document.getElementById('saleDetailsBody').innerHTML = html;
}

function escapeHtml(text) {
    const map = {
        '&': '&amp;',
        '<': '&lt;',
        '>': '&gt;',
        '"': '&quot;',
        "'": '&#039;'
    };
    return text.replace(/[&<>"']/g, m => map[m]);
}
</script>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
