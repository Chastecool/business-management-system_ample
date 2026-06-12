# Bar Management System - Test Plan (Run on XAMPP)

Run these tests after setup, in order. Each test states the action, the
expected result, and the SQL you can run in phpMyAdmin to verify.

## 1. Setup Verification
1. Import `database.sql` in phpMyAdmin -> database `bar_management_system`
   should be created with 6 tables and sample data.
2. Visit `/bar-system/config/init_admin.php` -> should say
   "Default admin user created successfully!"
3. Visit `/bar-system/index.php`, login with admin / admin123
   -> should redirect to Dashboard.

## 2. Dashboard Test
- Dashboard shows Total Sales = 0 RWF, Total Expenses = 0 RWF,
  Net Profit = 0 RWF (fresh install).
- Low Stock Alerts shows 2 (Coca-Cola: 3 left, Brochettes: 2 left)
  with a pulsing red dot.
- Sales Trend chart renders (flat line at 0 for 7 days).

## 3. Stock Update via Expenses (AUTOMATION TEST)
1. Go to Expenses -> New Expense.
2. Description: "Restock Coca-Cola crates", Amount: 50000,
   Product: Coca-Cola (35cl), Quantity: 24.
3. Submit.
   EXPECTED: Expense appears in list. Total Expenses on dashboard
   becomes 50,000 RWF.
4. Go to Products -> Coca-Cola (35cl) quantity should now be
   3 + 24 = 27 (was 3).
   VERIFY SQL: `SELECT name, quantity FROM products WHERE name LIKE 'Coca%';`
   -> quantity = 27

## 4. Sales Calculation Test (POS)
1. Go to POS.
2. Click "Primus Beer (50cl)" twice (price 1200 each) and
   "Fanta (35cl)" once (price 700).
3. Cart total should show 3,100 RWF (1200*2 + 700).
4. Click "Complete Sale".
   EXPECTED: Receipt modal shows Sale #1, items list, total 3,100 RWF.
5. VERIFY SQL:
   `SELECT * FROM sales ORDER BY id DESC LIMIT 1;` -> total_amount = 3100
   `SELECT * FROM sale_items WHERE sale_id = (SELECT MAX(id) FROM sales);`
   -> 2 rows, Primus qty=2 subtotal=2400, Fanta qty=1 subtotal=700
6. Go to Products -> Primus Beer quantity = 50 - 2 = 48,
   Fanta quantity = 60 - 1 = 59.
7. Dashboard -> Total Sales = 3,100 RWF, Net Profit = 3,100 - 50,000 = -46,900 RWF.

## 5. Low Stock / Out of Stock Test
1. In POS, try to add a product whose stock is 0 (set one product's
   quantity to 0 via Products page first).
   EXPECTED: The product tile appears greyed out and is not clickable
   (class `out-of-stock`).
2. Try adding more units than available stock via the +/- cart buttons.
   EXPECTED: Alert "Not enough stock available." appears, quantity does
   not increase beyond stock.

## 6. User Management (CRUD) Test
1. Go to User Management -> Add Staff: Full name "Jean Cashier",
   username "jean", password "pass123", role Cashier.
   EXPECTED: New row appears, status = active.
2. Logout, login as jean/pass123.
   EXPECTED: Login succeeds, but "User Management" link is hidden
   (cashier role has no access). Visiting users.php directly redirects
   to POS.
3. Login back as admin. Edit "Jean Cashier" -> set Status = Inactive.
4. Logout, try login as jean/pass123.
   EXPECTED: "Your account has been deactivated." error.
5. Login as admin again, delete "Jean Cashier".
   VERIFY SQL: `SELECT * FROM users WHERE username='jean';` -> 0 rows.

## 7. Security Checks
- All forms use POST + prepared statements (PDO with bound params) —
  confirm no raw `$_POST` values are concatenated into SQL strings
  anywhere in `/modules`.
- Try logging in with username `admin' OR '1'='1` and any password
  -> EXPECTED: "Invalid username or password." (SQL injection blocked
  by PDO prepared statements).
- View page source on any page showing user-entered data (product
  names, expense descriptions) -> special characters like `<script>`
  should render as text, not execute (XSS protection via `e()` /
  htmlspecialchars).

## 8. Net Profit Formula Check
Net Profit = Total Sales - Total Expenses (shown on Dashboard).
After tests above: Total Sales should equal SUM(sales.total_amount),
Total Expenses should equal SUM(expenses.amount), and Net Profit
should equal their difference exactly.
