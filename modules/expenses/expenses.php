<?php
/**
 * modules/expenses/expenses.php
 * ----------------------------------
 * Record expenses (e.g. restocking purchases).
 * AUTOMATION: If an expense is linked to a product + quantity,
 * the product's stock quantity is automatically increased
 * inside a database transaction (expense insert + stock update
 * either both succeed or both fail).
 */
require_once __DIR__ . '/../../includes/functions.php';
requireLogin();

$pdo = getDB();

// ---------- Fetch products for dropdown ----------
$products = $pdo->query("SELECT id, name, quantity FROM products ORDER BY name")->fetchAll();

// ---------- ADD EXPENSE ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'add') {
    $description = trim($_POST['description'] ?? '');
    $amount      = (float)($_POST['amount'] ?? 0);
    $productId   = $_POST['product_id'] !== '' ? (int)$_POST['product_id'] : null;
    $quantity    = (int)($_POST['quantity'] ?? 0);

    if ($description === '' || $amount <= 0 || $quantity < 0) {
        redirect('expenses.php', 'Please provide a valid description, positive amount, and non-negative quantity.', 'danger');
    }

    try {
        // Start transaction: ensures expense + stock update are atomic
        $pdo->beginTransaction();

        // 1. Insert the expense record
        $stmt = $pdo->prepare(
            "INSERT INTO expenses (description, amount, product_id, quantity, created_by)
             VALUES (:description, :amount, :product_id, :quantity, :created_by)"
        );
        $stmt->execute([
            ':description' => $description,
            ':amount'      => $amount,
            ':product_id'  => $productId,
            ':quantity'    => $productId ? $quantity : 0,
            ':created_by'  => $_SESSION['user_id'],
        ]);

        // 2. AUTOMATION: increase stock if a product + quantity was provided
        if ($productId && $quantity > 0) {
            $updateStock = $pdo->prepare(
                "UPDATE products SET quantity = quantity + :qty WHERE id = :id"
            );
            $updateStock->execute([
                ':qty' => $quantity,
                ':id'  => $productId,
            ]);
        }

        $pdo->commit();
        redirect('expenses.php', 'Expense recorded and stock updated successfully.');
    } catch (Exception $e) {
        $pdo->rollBack();
        redirect('expenses.php', 'Error recording expense: ' . $e->getMessage(), 'danger');
    }
}

// ---------- DELETE EXPENSE ----------
if (isset($_GET['delete'])) {
    $id = (int)$_GET['delete'];
    $stmt = $pdo->prepare("DELETE FROM expenses WHERE id = :id");
    $stmt->execute([':id' => $id]);
    redirect('expenses.php', 'Expense deleted.');
}

// ---------- LIST EXPENSES ----------
$expenses = $pdo->query(
    "SELECT e.*, p.name AS product_name, u.full_name AS recorded_by
     FROM expenses e
     LEFT JOIN products p ON p.id = e.product_id
     LEFT JOIN users u ON u.id = e.created_by
     ORDER BY e.created_at DESC"
)->fetchAll();

$totalExpenses = (float)$pdo->query("SELECT COALESCE(SUM(amount),0) FROM expenses")->fetchColumn();

$pageTitle  = 'Expenses';
$activePage = 'expenses';
require_once __DIR__ . '/../../includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <div>
        <h3 class="mb-0">Expenses Management</h3>
        <small class="text-muted">Total Expenses: <strong><?= formatMoney($totalExpenses) ?></strong></small>
    </div>
    <button class="btn btn-accent" data-bs-toggle="modal" data-bs-target="#addExpenseModal">
        <i class="bi bi-plus-circle"></i> New Expense
    </button>
</div>

<div class="card">
    <div class="card-body">
        <div class="table-responsive">
            <table class="table table-hover align-middle">
                <thead>
                <tr>
                    <th>#</th>
                    <th>Description</th>
                    <th>Amount</th>
                    <th>Product Restocked</th>
                    <th>Qty Added</th>
                    <th>Recorded By</th>
                    <th>Date</th>
                    <th>Action</th>
                </tr>
                </thead>
                <tbody>
                <?php if (empty($expenses)): ?>
                    <tr><td colspan="8" class="text-center text-muted">No expenses recorded yet.</td></tr>
                <?php endif; ?>
                <?php foreach ($expenses as $ex): ?>
                    <tr>
                        <td><?= (int)$ex['id'] ?></td>
                        <td><?= e($ex['description']) ?></td>
                        <td><?= formatMoney($ex['amount']) ?></td>
                        <td><?= e($ex['product_name'] ?? '-') ?></td>
                        <td><?= $ex['quantity'] ? (int)$ex['quantity'] : '-' ?></td>
                        <td><?= e($ex['recorded_by'] ?? '-') ?></td>
                        <td><?= e(date('M j, Y H:i', strtotime($ex['created_at']))) ?></td>
                        <td>
                            <a href="?delete=<?= (int)$ex['id'] ?>"
                               class="btn btn-sm btn-danger"
                               onclick="return confirm('Delete this expense record? Note: stock will NOT be reverted automatically.');">
                                <i class="bi bi-trash"></i>
                            </a>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- ================= ADD EXPENSE MODAL ================= -->
<div class="modal fade" id="addExpenseModal" tabindex="-1">
    <div class="modal-dialog">
        <form method="POST" action="expenses.php" class="modal-content">
            <input type="hidden" name="action" value="add">
            <div class="modal-header">
                <h5 class="modal-title">Record New Expense</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label">Description</label>
                    <input type="text" name="description" class="form-control"
                           placeholder="e.g. Restocked Primus Beer crates" required>
                </div>
                <div class="mb-3">
                    <label class="form-label">Amount (RWF)</label>
                    <input type="number" step="0.01" min="0.01" name="amount" class="form-control" placeholder="0.00" required>
                </div>
                <hr>
                <p class="text-muted small">
                    <i class="bi bi-info-circle"></i>
                    Optional: link this expense to a product to automatically update its stock.
                </p>
                <div class="mb-3">
                    <label class="form-label">Product (optional)</label>
                    <select name="product_id" class="form-select">
                        <option value="">-- None --</option>
                        <?php foreach ($products as $p): ?>
                            <option value="<?= (int)$p['id'] ?>">
                                <?= e($p['name']) ?> (current stock: <?= (int)$p['quantity'] ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="mb-3">
                    <label class="form-label">Quantity to Add to Stock</label>
                    <input type="number" min="0" name="quantity" class="form-control" value="0">
                </div>
            </div>
            <div class="modal-footer">
                <button type="submit" class="btn btn-accent">Save Expense</button>
            </div>
        </form>
    </div>
</div>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
