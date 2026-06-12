<?php
/**
 * modules/dashboard/dashboard.php
 * ----------------------------------
 * Admin/cashier dashboard:
 *  - Total Sales (today + all-time)
 *  - Total Expenses
 *  - Net Profit
 *  - Low Stock Alerts (qty < 5 or below threshold)
 *  - Sales Trend chart (last 7 days) via Chart.js
 *  - Live clock + pulse alert for low stock
 *  - Quick action buttons
 */
require_once __DIR__ . '/../../includes/functions.php';
requireLogin();

$pdo = getDB();
$currentUserId = $_SESSION['user_id'] ?? null;
$currentRole = $_SESSION['role'] ?? '';

// ---------- Total Sales (all-time) ----------
$totalSales = (float)$pdo->query("SELECT COALESCE(SUM(total_amount),0) FROM sales")->fetchColumn();

// ---------- Total Expenses (all-time) ----------
$totalExpenses = (float)$pdo->query("SELECT COALESCE(SUM(amount),0) FROM expenses")->fetchColumn();

// ---------- Net Profit ----------
$netProfit = $totalSales - $totalExpenses;

// ---------- HANDLE DEBT RECORDING (NEW SYSTEM) ----------
// Threshold for max unpaid debt a customer can have
$MAX_UNPAID_DEBT = 5000;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'record_new_debt') {
    $phone = trim($_POST['debt_phone'] ?? '');
    $name = trim($_POST['debt_name'] ?? '');
    $items_json = $_POST['debt_items'] ?? '[]';
    
    // Validation
    if ($phone === '' || $name === '') {
        redirect('dashboard.php', 'Please provide customer phone and name.', 'danger');
    }
    
    $items = json_decode($items_json, true) ?? [];
    if (empty($items)) {
        redirect('dashboard.php', 'Please add at least one item to the debt.', 'danger');
    }
    
    // Calculate total
    $total_amount = 0;
    foreach ($items as $item) {
        $total_amount += (float)$item['item_total'];
    }
    
    if ($total_amount <= 0) {
        redirect('dashboard.php', 'Debt amount must be greater than zero.', 'danger');
    }
    
    // CHECK FOR EXISTING UNPAID DEBT (by phone, then by name)
    $existingDebtStmt = $pdo->prepare(
        "SELECT COALESCE(SUM(total_amount), 0) as unpaid_total FROM debts 
         WHERE status='unpaid' AND (customer_phone = :phone OR customer_name = :name)"
    );
    $existingDebtStmt->execute([':phone' => $phone, ':name' => $name]);
    $unpaidTotal = (float)$existingDebtStmt->fetchColumn();
    
    // DEBT BLOCKING: Check if adding this debt would exceed limit
    if ($unpaidTotal + $total_amount > $MAX_UNPAID_DEBT) {
        $remaining = max(0, $MAX_UNPAID_DEBT - $unpaidTotal);
        redirect('dashboard.php', 
            "Customer already has " . formatMoney($unpaidTotal) . " unpaid debt. Max allowed: " . formatMoney($MAX_UNPAID_DEBT) . 
            ". Can only add up to " . formatMoney($remaining) . " more.", 'warning');
    }
    
    try {
        $pdo->beginTransaction();
        
        // 1. Insert debt record
        $debtStmt = $pdo->prepare(
            "INSERT INTO debts (customer_phone, customer_name, total_amount, status, created_by)
             VALUES (:phone, :name, :amount, 'unpaid', :user_id)"
        );
        $debtStmt->execute([
            ':phone' => $phone,
            ':name' => $name,
            ':amount' => $total_amount,
            ':user_id' => $currentUserId,
        ]);
        $debtId = $pdo->lastInsertId();
        
        // 2. Insert debt items
        $itemStmt = $pdo->prepare(
            "INSERT INTO debt_items (debt_id, product_id, product_name, unit_price, quantity, item_total)
             VALUES (:debt_id, :product_id, :product_name, :unit_price, :quantity, :item_total)"
        );
        foreach ($items as $item) {
            $itemStmt->execute([
                ':debt_id' => $debtId,
                ':product_id' => (int)$item['product_id'],
                ':product_name' => $item['product_name'],
                ':unit_price' => (float)$item['unit_price'],
                ':quantity' => (int)$item['quantity'],
                ':item_total' => (float)$item['item_total'],
            ]);
        }
        
        $pdo->commit();
        redirect('dashboard.php', "Debt recorded successfully for {$name}.", 'success');
    } catch (Exception $e) {
        $pdo->rollBack();
        redirect('dashboard.php', 'Error recording debt: ' . $e->getMessage(), 'danger');
    }
}

// ---------- HANDLE DEBT PAYMENT ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'pay_debt') {
    $debt_id = (int)($_POST['debt_id'] ?? 0);
    $payment_amount = (float)($_POST['payment_amount'] ?? 0);
    
    if ($debt_id <= 0 || $payment_amount <= 0) {
        redirect('dashboard.php', 'Invalid debt or payment amount.', 'danger');
    }
    
    try {
        $pdo->beginTransaction();
        
        // Get current debt
        $debtStmt = $pdo->prepare("SELECT total_amount, status FROM debts WHERE id = :id");
        $debtStmt->execute([':id' => $debt_id]);
        $debt = $debtStmt->fetch();
        
        if (!$debt) {
            redirect('dashboard.php', 'Debt not found.', 'danger');
        }
        
        // Check payment amount
        if ($payment_amount > $debt['total_amount']) {
            redirect('dashboard.php', 'Payment cannot exceed debt amount.', 'danger');
        }
        
        // Determine new status
        $new_status = ($payment_amount >= $debt['total_amount']) ? 'paid' : 'partial';
        
        // Update debt
        $updateStmt = $pdo->prepare(
            "UPDATE debts SET total_amount = total_amount - :payment, status = :status, 
             paid_at = IF(:status='paid', NOW(), paid_at)
             WHERE id = :id"
        );
        $updateStmt->execute([
            ':payment' => $payment_amount,
            ':status' => $new_status,
            ':id' => $debt_id,
        ]);
        
        // Record payment in history
        $paymentStmt = $pdo->prepare(
            "INSERT INTO debt_payments (debt_id, amount_paid, recorded_by) 
             VALUES (:debt_id, :amount, :user_id)"
        );
        $paymentStmt->execute([
            ':debt_id' => $debt_id,
            ':amount' => $payment_amount,
            ':user_id' => $currentUserId,
        ]);
        
        $pdo->commit();
        redirect('dashboard.php', 'Payment recorded successfully.', 'success');
    } catch (Exception $e) {
        $pdo->rollBack();
        redirect('dashboard.php', 'Error recording payment: ' . $e->getMessage(), 'danger');
    }
}

// ---------- CASHIER'S PERSONAL DEBT RECORDS ----------
$myDebts = [];
$myPendingTotal = 0;
if ($currentUserId) {
    $stmt = $pdo->prepare(
        "SELECT id, customer_phone, customer_name, total_amount, status, created_at 
         FROM debts
         WHERE created_by = :user_id 
         ORDER BY created_at DESC"
    );
    $stmt->execute([':user_id' => $currentUserId]);
    $myDebts = $stmt->fetchAll();
    
    // Calculate total pending debt
    foreach ($myDebts as $debt) {
        if ($debt['status'] === 'unpaid' || $debt['status'] === 'partial') {
            $myPendingTotal += (float)$debt['total_amount'];
        }
    }
}

// ---------- GET ALL PRODUCTS FOR DEBT FORM ----------
$products = $pdo->query("SELECT id, name, price FROM products WHERE quantity > 0 ORDER BY name")->fetchAll();

// ---------- Low Stock Products (qty < 5) ----------
$lowStockStmt = $pdo->query(
    "SELECT id, name, quantity, low_stock_threshold
     FROM products
     WHERE quantity < 5
     ORDER BY quantity ASC"
);
$lowStockItems = $lowStockStmt->fetchAll();
$lowStockCount = count($lowStockItems);

// ---------- Sales Trend (last 7 days) ----------
$trendStmt = $pdo->prepare(
    "SELECT DATE(created_at) AS sale_date, COALESCE(SUM(total_amount),0) AS total
     FROM sales
     WHERE created_at >= DATE_SUB(CURDATE(), INTERVAL 6 DAY)
     GROUP BY DATE(created_at)
     ORDER BY sale_date ASC"
);
$trendStmt->execute();
$trendRows = $trendStmt->fetchAll();

// Build a complete 7-day array (fill missing days with 0)
$trendLabels = [];
$trendData   = [];
for ($i = 6; $i >= 0; $i--) {
    $date = date('Y-m-d', strtotime("-$i day"));
    $trendLabels[] = date('D, M j', strtotime($date));
    $value = 0;
    foreach ($trendRows as $row) {
        if ($row['sale_date'] === $date) {
            $value = (float)$row['total'];
            break;
        }
    }
    $trendData[] = $value;
}

$pageTitle  = 'Dashboard';
$activePage = 'dashboard';
require_once __DIR__ . '/../../includes/header.php';
?>

<!-- ================= DEBT & EXPENSE RECORDING (Cashier) ================= -->
<?php if ($currentRole === 'cashier'): ?>

<!-- DEBT FORM -->
<div class="card mb-4">
    <div class="card-header"><i class="bi bi-credit-card"></i> Record Debt / Credit Sale</div>
    <div class="card-body">
        <form method="POST" action="dashboard.php" id="debtForm">
            <input type="hidden" name="action" value="record_new_debt">
            <input type="hidden" name="debt_items" id="debtItems" value="[]">
            
            <!-- Customer Info -->
            <div class="row g-3 mb-4">
                <div class="col-md-6">
                    <label class="form-label">Customer Phone <span class="text-danger">*</span></label>
                    <input type="text" name="debt_phone" id="debtPhone" class="form-control" placeholder="+250788..." required>
                    <small class="text-muted">Used to check existing debts</small>
                </div>
                <div class="col-md-6">
                    <label class="form-label">Customer Name <span class="text-danger">*</span></label>
                    <input type="text" name="debt_name" id="debtName" class="form-control" placeholder="e.g. John Doe" required>
                </div>
            </div>
            
            <!-- Check Existing Debt -->
            <div id="existingDebtWarning" class="alert alert-warning d-none" role="alert">
                <i class="bi bi-exclamation-triangle"></i> <strong>Existing Unpaid Debt:</strong> <span id="existingAmount"></span>
            </div>
            
            <!-- Items Section -->
            <div class="mb-4">
                <label class="form-label fw-bold">Items Given on Credit</label>
                <div class="table-responsive">
                    <table class="table table-sm" id="debtItemsTable">
                        <thead class="table-light">
                            <tr>
                                <th style="width: 35%;">Product</th>
                                <th style="width: 15%;">Unit Price</th>
                                <th style="width: 15%;">Qty</th>
                                <th style="width: 20%;">Total</th>
                                <th style="width: 15%;">Action</th>
                            </tr>
                        </thead>
                        <tbody id="itemsList">
                            <tr class="empty-state">
                                <td colspan="5" class="text-center text-muted py-3">No items added yet</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <button type="button" class="btn btn-sm btn-outline-primary" id="addItemBtn">
                    <i class="bi bi-plus-circle"></i> Add Item
                </button>
            </div>
            
            <!-- Totals -->
            <div class="row g-3 mb-4">
                <div class="col-md-4 offset-md-8">
                    <div class="card bg-light">
                        <div class="card-body">
                            <div class="d-flex justify-content-between mb-2">
                                <span>Total Debt:</span>
                                <strong id="totalDebt">0 RWF</strong>
                            </div>
                            <div class="d-flex justify-content-between mb-2" id="maxLine" style="display:none;">
                                <span>Allowed:</span>
                                <span id="allowedAmount">5,000 RWF</span>
                            </div>
                            <div class="d-flex justify-content-between text-danger" id="exceedLine" style="display:none;">
                                <span>Exceeds Limit By:</span>
                                <strong id="exceedAmount">0 RWF</strong>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            
            <div class="d-flex gap-2">
                <button type="submit" class="btn btn-accent" id="submitBtn">
                    <i class="bi bi-check-circle"></i> Save Debt
                </button>
                <button type="button" class="btn btn-secondary" onclick="resetDebtForm()">
                    <i class="bi bi-arrow-counterclockwise"></i> Clear
                </button>
            </div>
        </form>
    </div>
</div>

<!-- DEBT HISTORY & PAYMENTS -->
<div class="card mb-4">
    <div class="card-header"><i class="bi bi-clock-history"></i> My Debt Records (<?= count($myDebts) ?>)</div>
    <div class="card-body">
        <?php if (empty($myDebts)): ?>
            <p class="text-muted">No debt records yet.</p>
        <?php else: ?>
            <div class="alert alert-info d-flex justify-content-between align-items-center">
                <span><strong>Total Pending Debt:</strong> <?= formatMoney($myPendingTotal) ?></span>
            </div>
            
            <div class="table-responsive">
                <table class="table table-hover">
                    <thead class="table-light">
                        <tr>
                            <th>Date</th>
                            <th>Customer (Phone)</th>
                            <th>Amount</th>
                            <th>Status</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($myDebts as $debt): 
                        $statusBadge = [
                            'unpaid' => 'badge bg-danger',
                            'partial' => 'badge bg-warning',
                            'paid' => 'badge bg-success'
                        ][$debt['status']] ?? 'badge bg-secondary';
                    ?>
                        <tr>
                            <td><?= date('M d, Y H:i', strtotime($debt['created_at'])) ?></td>
                            <td>
                                <strong><?= e($debt['customer_name']) ?></strong><br>
                                <small class="text-muted"><?= e($debt['customer_phone']) ?></small>
                            </td>
                            <td><strong><?= formatMoney($debt['total_amount']) ?></strong></td>
                            <td><span class="<?= $statusBadge ?>"><?= ucfirst($debt['status']) ?></span></td>
                            <td>
                                <?php if ($debt['status'] !== 'paid'): ?>
                                <button type="button" class="btn btn-sm btn-success" data-bs-toggle="modal" 
                                        data-bs-target="#paymentModal" onclick="setPaymentDebt(<?= $debt['id'] ?>, <?= formatMoney($debt['total_amount']) ?>, '<?= e($debt['customer_name']) ?>')">
                                    <i class="bi bi-cash"></i> Record Payment
                                </button>
                                <?php else: ?>
                                <span class="text-success"><i class="bi bi-check-circle"></i> Paid</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>

<!-- COORDINATION MESSAGE -->
<div class="alert alert-info" role="alert">
    <i class="bi bi-info-circle"></i> <strong>Important:</strong> Always verify customer identity by phone before recording debt. 
    Coordinate regularly with your manager and reconcile payments.
    <strong>Maximum unpaid debt per customer: 5,000 RWF</strong>
</div>

<?php endif; ?>

<!-- ================= PAYMENT MODAL ================= -->
<div class="modal fade" id="paymentModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">Record Debt Payment</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <form method="POST" action="dashboard.php">
                <input type="hidden" name="action" value="pay_debt">
                <input type="hidden" name="debt_id" id="paymentDebtId">
                
                <div class="modal-body">
                    <p><strong>Customer:</strong> <span id="paymentCustomer"></span></p>
                    <p><strong>Remaining Debt:</strong> <span id="paymentRemaining"></span></p>
                    
                    <div class="mb-3">
                        <label class="form-label">Payment Amount (RWF) <span class="text-danger">*</span></label>
                        <input type="number" step="0.01" min="0" name="payment_amount" class="form-control" placeholder="0" required>
                    </div>
                </div>
                
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-success">
                        <i class="bi bi-check"></i> Confirm Payment
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- MODAL FOR ADDING ITEMS -->
<div class="modal fade" id="itemModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">Add Item to Debt</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label">Product <span class="text-danger">*</span></label>
                    <select class="form-select" id="productSelect" required>
                        <option value="">-- Select Product --</option>
                        <?php foreach ($products as $p): ?>
                            <option value="<?= $p['id'] ?>" data-price="<?= $p['price'] ?>" data-name="<?= e($p['name']) ?>">
                                <?= e($p['name']) ?> - <?= formatMoney($p['price']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                
                <div class="mb-3">
                    <label class="form-label">Quantity <span class="text-danger">*</span></label>
                    <input type="number" id="itemQuantity" class="form-control" min="1" value="1" required>
                </div>
                
                <div class="mb-3">
                    <label class="form-label">Unit Price (RWF)</label>
                    <input type="number" step="0.01" id="itemPrice" class="form-control" readonly>
                </div>
            </div>
            
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-primary" onclick="addItem()">
                    <i class="bi bi-plus"></i> Add Item
                </button>
            </div>
        </div>
    </div>
</div>

<!-- ================= STAT CARDS ================= -->
<div class="d-flex justify-content-between align-items-center mb-4 flex-wrap">
    <div>
        <h3 class="mb-0">Dashboard</h3>
        <small class="text-muted">Overview of your bar's performance</small>
    </div>
    <div class="text-end">
        <div class="live-clock" id="liveClock">--:--:--</div>
        <small class="text-muted" id="liveDate">Loading date...</small>
        <?php if ($lowStockCount > 0): ?>
            <span class="pulse-alert ms-2" title="<?= $lowStockCount ?> products low on stock!"></span>
            <span class="text-danger fw-bold"><?= $lowStockCount ?> Low Stock</span>
        <?php endif; ?>
    </div>
</div>

<div class="row g-3 mb-4">
    <div class="col-md-3">
        <div class="card stat-card p-3">
            <div class="d-flex align-items-center">
                <div class="stat-icon bg-sales me-3"><i class="bi bi-graph-up-arrow"></i></div>
                <div>
                    <div class="text-muted small">Total Sales</div>
                    <div class="fs-5 fw-bold"><?= formatMoney($totalSales) ?></div>
                </div>
            </div>
        </div>
    </div>
    <div class="col-md-3">
        <div class="card stat-card p-3">
            <div class="d-flex align-items-center">
                <div class="stat-icon bg-expense me-3"><i class="bi bi-wallet2"></i></div>
                <div>
                    <div class="text-muted small">Total Expenses</div>
                    <div class="fs-5 fw-bold"><?= formatMoney($totalExpenses) ?></div>
                </div>
            </div>
        </div>
    </div>
    <div class="col-md-3">
        <div class="card stat-card p-3">
            <div class="d-flex align-items-center">
                <div class="stat-icon bg-profit me-3"><i class="bi bi-cash-stack"></i></div>
                <div>
                    <div class="text-muted small">Net Profit</div>
                    <div class="fs-5 fw-bold <?= $netProfit < 0 ? 'text-danger' : '' ?>">
                        <?= formatMoney($netProfit) ?>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <div class="col-md-3">
        <div class="card stat-card p-3">
            <div class="d-flex align-items-center">
                <div class="stat-icon bg-stock me-3"><i class="bi bi-exclamation-triangle"></i></div>
                <div>
                    <div class="text-muted small">Low Stock Alerts</div>
                    <div class="fs-5 fw-bold"><?= $lowStockCount ?> item(s)</div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- ================= QUICK ACTIONS ================= -->
<div class="mb-4">
    <a href="../pos/pos.php" class="btn btn-accent me-2 mb-2">
        <i class="bi bi-cash-coin"></i> Go to POS
    </a>
    <a href="../products/products.php" class="btn btn-primary me-2 mb-2">
        <i class="bi bi-box-seam"></i> Manage Products
    </a>
    <a href="../expenses/expenses.php" class="btn btn-primary mb-2">
        <i class="bi bi-wallet2"></i> Record Expense
    </a>
</div>

<div class="row g-3">
    <!-- ================= SALES TREND CHART ================= -->
    <div class="col-md-8">
        <div class="card">
            <div class="card-header"><i class="bi bi-bar-chart-line"></i> Sales Trend (Last 7 Days)</div>
            <div class="card-body">
                <canvas id="salesTrendChart" height="120"></canvas>
            </div>
        </div>
    </div>

    <!-- ================= LOW STOCK LIST ================= -->
    <div class="col-md-4">
        <div class="card">
            <div class="card-header"><i class="bi bi-exclamation-triangle"></i> Low Stock Products</div>
            <div class="card-body">
                <?php if ($lowStockCount === 0): ?>
                    <p class="text-muted mb-0">All products are sufficiently stocked.</p>
                <?php else: ?>
                    <ul class="list-group list-group-flush">
                        <?php foreach ($lowStockItems as $item): ?>
                            <li class="list-group-item d-flex justify-content-between align-items-center">
                                <?= e($item['name']) ?>
                                <span class="badge badge-low-stock">
                                    <?= (int)$item['quantity'] ?> left
                                </span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<!-- ================= CHART.JS + LIVE CLOCK SCRIPTS ================= -->
<script src="https://cdnjs.cloudflare.com/ajax/libs/Chart.js/4.4.1/chart.umd.min.js"></script>
<script>
    // ---- Sales Trend Chart ----
    const ctx = document.getElementById('salesTrendChart');
    new Chart(ctx, {
        type: 'line',
        data: {
            labels: <?= json_encode($trendLabels) ?>,
            datasets: [{
                label: 'Sales (RWF)',
                data: <?= json_encode($trendData) ?>,
                borderColor: '#d4a017',
                backgroundColor: 'rgba(212, 160, 23, 0.15)',
                tension: 0.35,
                fill: true,
                pointBackgroundColor: '#1f2a44'
            }]
        },
        options: {
            responsive: true,
            plugins: { legend: { display: false } },
            scales: {
                y: { beginAtZero: true, ticks: { callback: v => v.toLocaleString() } }
            }
        }
    });

    // ---- Live Clock ----
    function updateClock() {
        const now = new Date();
        document.getElementById('liveClock').textContent = now.toLocaleTimeString();
        document.getElementById('liveDate').textContent = now.toLocaleDateString(undefined, {
            weekday: 'long', year: 'numeric', month: 'long', day: 'numeric'
        });
    }
    updateClock();
    setInterval(updateClock, 1000);

// ================= DEBT MANAGEMENT JAVASCRIPT ================= 
let debtItems = [];
const MAX_UNPAID_DEBT = 5000;
const itemModal = new bootstrap.Modal(document.getElementById('itemModal'), {});

// Add item button
document.getElementById('addItemBtn')?.addEventListener('click', () => {
    document.getElementById('productSelect').value = '';
    document.getElementById('itemQuantity').value = '1';
    document.getElementById('itemPrice').value = '';
    itemModal.show();
});

// Product select - update price
document.getElementById('productSelect')?.addEventListener('change', function() {
    const price = this.options[this.selectedIndex].dataset.price || '0';
    document.getElementById('itemPrice').value = price;
});

// Add item to debt
function addItem() {
    const select = document.getElementById('productSelect');
    const productId = select.value;
    const productName = select.options[select.selectedIndex].dataset.name;
    const qty = parseInt(document.getElementById('itemQuantity').value) || 1;
    const price = parseFloat(document.getElementById('itemPrice').value) || 0;
    
    if (!productId || qty <= 0 || price <= 0) {
        alert('Please select a product and enter valid quantity and price.');
        return;
    }
    
    const itemTotal = qty * price;
    debtItems.push({
        product_id: productId,
        product_name: productName,
        unit_price: price,
        quantity: qty,
        item_total: itemTotal
    });
    
    renderDebtItems();
    itemModal.hide();
    updateDebtTotal();
}

// Render items in table
function renderDebtItems() {
    const tbody = document.getElementById('itemsList');
    
    if (debtItems.length === 0) {
        tbody.innerHTML = '<tr class="empty-state"><td colspan="5" class="text-center text-muted py-3">No items added yet</td></tr>';
        return;
    }
    
    tbody.innerHTML = debtItems.map((item, idx) => `
        <tr>
            <td>${item.product_name}</td>
            <td>${item.unit_price.toFixed(0)} RWF</td>
            <td><input type="number" class="form-control form-control-sm" value="${item.quantity}" 
                       onchange="updateItemQuantity(${idx}, this.value)"></td>
            <td><strong>${(item.item_total).toLocaleString('en-US', {maximumFractionDigits: 0})} RWF</strong></td>
            <td><button type="button" class="btn btn-sm btn-danger" onclick="removeItem(${idx})">
                <i class="bi bi-trash"></i> Remove
            </button></td>
        </tr>
    `).join('');
}

// Update item quantity
function updateItemQuantity(idx, newQty) {
    const qty = parseInt(newQty) || 1;
    if (qty > 0) {
        debtItems[idx].quantity = qty;
        debtItems[idx].item_total = debtItems[idx].unit_price * qty;
        renderDebtItems();
        updateDebtTotal();
    }
}

// Remove item
function removeItem(idx) {
    debtItems.splice(idx, 1);
    renderDebtItems();
    updateDebtTotal();
}

// Update total and check limits
function updateDebtTotal() {
    const total = debtItems.reduce((sum, item) => sum + item.item_total, 0);
    document.getElementById('debtItems').value = JSON.stringify(debtItems);
    document.getElementById('totalDebt').textContent = total.toLocaleString('en-US', {maximumFractionDigits: 0}) + ' RWF';
    
    // Check limit
    if (total > MAX_UNPAID_DEBT) {
        document.getElementById('submitBtn').disabled = true;
        document.getElementById('maxLine').style.display = 'flex';
        document.getElementById('exceedLine').style.display = 'flex';
        document.getElementById('exceedAmount').textContent = (total - MAX_UNPAID_DEBT).toLocaleString('en-US', {maximumFractionDigits: 0}) + ' RWF';
    } else {
        document.getElementById('submitBtn').disabled = false;
        document.getElementById('maxLine').style.display = 'none';
        document.getElementById('exceedLine').style.display = 'none';
    }
}

// Check existing debt when phone/name changes
function checkExistingDebt() {
    const phone = document.getElementById('debtPhone').value.trim();
    const name = document.getElementById('debtName').value.trim();
    
    if (!phone && !name) {
        document.getElementById('existingDebtWarning').classList.add('d-none');
        return;
    }
    
    // For now, show warning only if form is being filled
    // In production, would do AJAX check
}

// Event listeners for existing debt check
document.getElementById('debtPhone')?.addEventListener('change', checkExistingDebt);
document.getElementById('debtName')?.addEventListener('change', checkExistingDebt);

// Reset form
function resetDebtForm() {
    document.getElementById('debtForm').reset();
    debtItems = [];
    renderDebtItems();
    document.getElementById('debtItems').value = '[]';
    document.getElementById('totalDebt').textContent = '0 RWF';
    document.getElementById('existingDebtWarning').classList.add('d-none');
    document.getElementById('submitBtn').disabled = false;
    document.getElementById('maxLine').style.display = 'none';
    document.getElementById('exceedLine').style.display = 'none';
}

// Set payment debt modal
function setPaymentDebt(debtId, amount, name) {
    document.getElementById('paymentDebtId').value = debtId;
    document.getElementById('paymentCustomer').textContent = name;
    document.getElementById('paymentRemaining').textContent = amount + ' RWF';
    document.getElementById('payment_amount').value = '';
    document.getElementById('payment_amount').max = amount;
}
</script>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
