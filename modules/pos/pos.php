<?php
/**
 * modules/pos/pos.php
 * ----------------------
 * Point of Sale interface.
 * Cashier selects products from a grid, items get added to a cart
 * (managed client-side with JS), and on "Complete Sale" an AJAX
 * request is sent to pos_process.php which:
 *   - inserts into `sales` and `sale_items`
 *   - decreases product stock accordingly (transaction)
 */
require_once __DIR__ . '/../../includes/functions.php';
requireLogin();

$pdo = getDB();

// Seed common products so they are available for sale selection
$seedProducts = [
    'Miitzig', 'P.miitzig', 'Babuji', 'G.fanta', 'P.fanta', 'Fanta plastic',
    'Knowless', 'Primus', 'Turbo', 'Amstel', 'Legend', 'Heineken', 'G.skol',
    'P.skol', 'Skol moyenne', 'G.virunga', 'Panache', 'G konyage', 'Hlf konyagi',
    'P.konyagi', 'Bavalia0.0', 'G Panache', 'Pt boss', 'Acting', 'G.eau',
    'P.eau', 'Energy', 'G uruvange', 'Rack gin', 'Red waragi', 'BE one',
    'Napoleon', 'Kvant', "G gilbey's", 'Champagne', 'pt saba', 'Nelson',
    'Vir moyenne', 'Tonic', 'strowberry', 'kiwingu', 'Greybolt', 'g fanta pl',
    'Disperados', 'Black', 'G boss', 'pineaple', 'Relax', 'bavalia8.6', 'Ingwe',
    'American', 'pt bond7', 'Gabi', 'smirnof', 'GATANU', 'Leff', 'Rabiant',
    'Golden', 'EXO', 'Lager', 'Bazooka', 'Novida', 'Milinda', "Gilbey's", 
    'Smirnoff ice', 'Malt', 'Inyange', 'Tuiste', 'Red bull', 'Intore', 'Danhill',
    'Prudence', 'agasusuruko', 'GS', 'pt k vant', 'Half boss', 'Pt novida',
    'Nobilis', 'G Bond7', 'kiwingu nini', 'MoreUp', 'Ibirayi', 'brouchette',
    'amagi', 'akabenzi', 'zingalo', 'ifiriti', 'basembi', 'P Milinda', 'speciale',
    'inkoko', 'inkwavu', 'Amafi'
];

$seedStmt = $pdo->prepare(
    "INSERT INTO products (category_id, name, price, quantity, low_stock_threshold)
     SELECT NULL, :name1, 0, 100, 5 FROM DUAL
     WHERE NOT EXISTS (SELECT 1 FROM products WHERE name = :name2)"
);

foreach ($seedProducts as $seedName) {
    $seedStmt->execute(['name1' => $seedName, 'name2' => $seedName]);
}

// Fetch all products with category for the grid
$products = $pdo->query(
    "SELECT p.id, p.name, p.price, p.quantity, c.name AS category_name
     FROM products p
     LEFT JOIN categories c ON c.id = p.category_id
     ORDER BY c.name, p.name"
)->fetchAll();

$pageTitle  = 'Point of Sale';
$activePage = 'pos';
require_once __DIR__ . '/../../includes/header.php';
?>

<div class="row g-3">
    <!-- ================= PRODUCT GRID ================= -->
    <div class="col-md-8">
        <h4 class="mb-3"><i class="bi bi-grid-3x3-gap"></i> Products</h4>
        <input type="text" id="productSearch" class="form-control mb-3" placeholder="Search products...">

        <div class="row g-2" id="productGrid">
            <?php foreach ($products as $p): ?>
                <div class="col-4 col-md-3 product-item"
                     data-name="<?= e(strtolower($p['name'])) ?>">
                    <div class="pos-product <?= $p['quantity'] <= 0 ? 'out-of-stock' : '' ?>"
                         data-id="<?= (int)$p['id'] ?>"
                         data-name="<?= e($p['name']) ?>"
                         data-price="<?= e((string)$p['price']) ?>"
                         data-stock="<?= (int)$p['quantity'] ?>">
                        <div class="fw-bold"><?= e($p['name']) ?></div>
                        <div class="price"><?= formatMoney($p['price']) ?></div>
                        <small class="text-muted">Stock: <?= (int)$p['quantity'] ?></small>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>

    <!-- ================= CART ================= -->
    <div class="col-md-4">
        <div class="card">
            <div class="card-header"><i class="bi bi-cart3"></i> Current Sale</div>
            <div class="card-body">
                <div class="table-responsive">
                    <table class="table cart-table">
                        <thead>
                        <tr>
                            <th>Item</th>
                            <th>Qty</th>
                            <th>Subtotal</th>
                            <th></th>
                        </tr>
                        </thead>
                        <tbody id="cartBody">
                            <tr id="cartEmptyRow">
                                <td colspan="4" class="text-center text-muted">Cart is empty</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <hr>
                <div class="d-flex justify-content-between fs-5 fw-bold">
                    <span>Total:</span>
                    <span id="cartTotal">0 RWF</span>
                </div>
                <div class="d-grid gap-2 mt-3">
                    <button class="btn btn-accent" id="completeSaleBtn" disabled>
                        <i class="bi bi-check2-circle"></i> Complete Sale
                    </button>
                    <button class="btn btn-outline-danger" id="clearCartBtn">
                        <i class="bi bi-x-circle"></i> Clear Cart
                    </button>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- ================= RECEIPT MODAL (for printing) ================= -->
<div class="modal fade" id="receiptModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">Sale Completed</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="receipt" id="receiptContent"></div>
            </div>
            <div class="modal-footer no-print">
                <button class="btn btn-primary" onclick="window.print()">
                    <i class="bi bi-printer"></i> Print
                </button>
                <button class="btn btn-secondary" data-bs-dismiss="modal" onclick="location.reload()">Close</button>
            </div>
        </div>
    </div>
</div>

<script>
/**
 * POS Cart Logic (client-side)
 * cart = { productId: { name, price, qty, stock } }
 */
let cart = {};

// ---- Product search filter ----
document.getElementById('productSearch').addEventListener('input', function () {
    const term = this.value.toLowerCase();
    document.querySelectorAll('.product-item').forEach(item => {
        item.style.display = item.dataset.name.includes(term) ? '' : 'none';
    });
});

// ---- Click a product to add to cart ----
document.querySelectorAll('.pos-product').forEach(el => {
    el.addEventListener('click', function () {
        const id = this.dataset.id;
        const name = this.dataset.name;
        const price = parseFloat(this.dataset.price);
        const stock = parseInt(this.dataset.stock);

        if (stock <= 0) {
            alert('This product is out of stock.');
            return;
        }

        if (cart[id]) {
            if (cart[id].qty < stock) {
                cart[id].qty += 1;
            } else {
                alert('Not enough stock for ' + name);
                return;
            }
        } else {
            cart[id] = { name, price, qty: 1, stock };
        }
        renderCart();
    });
});

// ---- Render cart table ----
function renderCart() {
    const body = document.getElementById('cartBody');
    const ids = Object.keys(cart);

    if (ids.length === 0) {
        body.innerHTML = '<tr id="cartEmptyRow"><td colspan="4" class="text-center text-muted">Cart is empty</td></tr>';
        document.getElementById('completeSaleBtn').disabled = true;
        document.getElementById('cartTotal').textContent = '0 RWF';
        return;
    }

    let html = '';
    let total = 0;

    ids.forEach(id => {
        const item = cart[id];
        const subtotal = item.price * item.qty;
        total += subtotal;

        html += `<tr>
            <td>${item.name}</td>
            <td>
                <div class="input-group input-group-sm" style="width:100px;">
                    <button class="btn btn-outline-secondary" onclick="changeQty('${id}', -1)">-</button>
                    <input type="text" class="form-control text-center" value="${item.qty}" readonly>
                    <button class="btn btn-outline-secondary" onclick="changeQty('${id}', 1)">+</button>
                </div>
            </td>
            <td>${subtotal.toLocaleString()} RWF</td>
            <td><button class="btn btn-sm btn-outline-danger" onclick="removeItem('${id}')"><i class="bi bi-x"></i></button></td>
        </tr>`;
    });

    body.innerHTML = html;
    document.getElementById('cartTotal').textContent = total.toLocaleString() + ' RWF';
    document.getElementById('completeSaleBtn').disabled = false;
}

// ---- Change quantity ----
function changeQty(id, delta) {
    if (!cart[id]) return;
    const newQty = cart[id].qty + delta;

    if (newQty <= 0) {
        delete cart[id];
    } else if (newQty <= cart[id].stock) {
        cart[id].qty = newQty;
    } else {
        alert('Not enough stock available.');
        return;
    }
    renderCart();
}

// ---- Remove item ----
function removeItem(id) {
    delete cart[id];
    renderCart();
}

// ---- Clear cart ----
document.getElementById('clearCartBtn').addEventListener('click', function () {
    cart = {};
    renderCart();
});

// ---- Complete Sale (AJAX) ----
document.getElementById('completeSaleBtn').addEventListener('click', function () {
    const items = Object.keys(cart).map(id => ({
        product_id: id,
        name: cart[id].name,
        price: cart[id].price,
        qty: cart[id].qty
    }));

    if (items.length === 0) return;

    const btn = this;
    btn.disabled = true;
    btn.textContent = 'Processing...';

    fetch('pos_process.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ items })
    })
    .then(res => res.json())
    .then(data => {
        if (data.success) {
            showReceipt(data);
            cart = {};
            renderCart();
        } else {
            alert('Error: ' + data.message);
            btn.disabled = false;
            btn.innerHTML = '<i class="bi bi-check2-circle"></i> Complete Sale';
        }
    })
    .catch(err => {
        alert('Network error: ' + err);
        btn.disabled = false;
        btn.innerHTML = '<i class="bi bi-check2-circle"></i> Complete Sale';
    });
});

// ---- Show printable receipt ----
function showReceipt(data) {
    let html = `<div class="text-center mb-2">
        <strong>BAR MANAGEMENT SYSTEM</strong><br>
        Sale #${data.sale_id}<br>
        ${new Date().toLocaleString()}
    </div><hr>`;

    data.items.forEach(item => {
        html += `<div>${item.name} x${item.qty} ............ ${(item.price * item.qty).toLocaleString()} RWF</div>`;
    });

    html += `<hr><div class="fw-bold">TOTAL: ${data.total.toLocaleString()} RWF</div>
    <hr><div class="text-center">Thank you!</div>`;

    document.getElementById('receiptContent').innerHTML = html;
    new bootstrap.Modal(document.getElementById('receiptModal')).show();
}
</script>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
