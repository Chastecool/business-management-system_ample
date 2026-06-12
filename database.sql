-- ============================================================
-- BAR MANAGEMENT SYSTEM - DATABASE SCHEMA
-- Engine: MySQL / MariaDB (XAMPP compatible)
-- Note: IF NOT EXISTS used everywhere to prevent the system
-- from breaking on repeated imports.
-- ============================================================

CREATE DATABASE IF NOT EXISTS bar_management_system
    CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

USE bar_management_system;

-- ------------------------------------------------------------
-- TABLE: users (Employees / Admins)
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS users (
    id INT AUTO_INCREMENT PRIMARY KEY,
    full_name VARCHAR(100) NOT NULL,
    username VARCHAR(50) NOT NULL UNIQUE,
    password VARCHAR(255) NOT NULL,         -- stored using password_hash()
    role ENUM('admin','cashier') NOT NULL DEFAULT 'cashier',
    status ENUM('active','inactive') NOT NULL DEFAULT 'active',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- ------------------------------------------------------------
-- TABLE: categories (Product categories e.g. Beer, Soda, Food)
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS categories (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(50) NOT NULL UNIQUE
) ENGINE=InnoDB;

-- ------------------------------------------------------------
-- TABLE: products (Stock items sold at the bar)
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS products (
    id INT AUTO_INCREMENT PRIMARY KEY,
    category_id INT NULL,
    name VARCHAR(100) NOT NULL,
    price DECIMAL(10,2) NOT NULL DEFAULT 0,
    quantity INT NOT NULL DEFAULT 0,        -- current stock level
    low_stock_threshold INT NOT NULL DEFAULT 5,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (category_id) REFERENCES categories(id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- ------------------------------------------------------------
-- TABLE: expenses (Restocking / operational expenses)
-- When an expense links to a product, stock is auto-updated
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS expenses (
    id INT AUTO_INCREMENT PRIMARY KEY,
    description VARCHAR(255) NOT NULL,
    amount DECIMAL(10,2) NOT NULL,
    product_id INT NULL,
    quantity INT NULL DEFAULT 0,            -- quantity added to stock
    created_by INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE SET NULL,
    FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- ------------------------------------------------------------
-- TABLE: sales (POS transactions - one row per checkout)
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS sales (
    id INT AUTO_INCREMENT PRIMARY KEY,
    total_amount DECIMAL(10,2) NOT NULL DEFAULT 0,
    cashier_id INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (cashier_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- ------------------------------------------------------------
-- TABLE: sale_items (Line items inside each sale)
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS sale_items (
    id INT AUTO_INCREMENT PRIMARY KEY,
    sale_id INT NOT NULL,
    product_id INT NOT NULL,
    product_name VARCHAR(100) NOT NULL,     -- snapshot of name at sale time
    unit_price DECIMAL(10,2) NOT NULL,
    quantity INT NOT NULL,
    subtotal DECIMAL(10,2) NOT NULL,
    FOREIGN KEY (sale_id) REFERENCES sales(id) ON DELETE CASCADE,
    FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- ------------------------------------------------------------
-- TABLE: debts (Customer debts / credit transactions)
-- Tracks when cashier gives items on credit to a customer
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS debts (
    id INT AUTO_INCREMENT PRIMARY KEY,
    customer_phone VARCHAR(20) NOT NULL,    -- primary lookup key
    customer_name VARCHAR(100) NOT NULL,
    total_amount DECIMAL(10,2) NOT NULL,
    status ENUM('unpaid','paid','partial') NOT NULL DEFAULT 'unpaid',
    created_by INT NOT NULL,                -- cashier who recorded it
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    paid_at TIMESTAMP NULL,
    FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE RESTRICT,
    INDEX idx_phone (customer_phone),
    INDEX idx_name (customer_name),
    INDEX idx_status (status)
) ENGINE=InnoDB;

-- ------------------------------------------------------------
-- TABLE: debt_items (Individual items in a debt transaction)
-- Each row represents one product given on credit
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS debt_items (
    id INT AUTO_INCREMENT PRIMARY KEY,
    debt_id INT NOT NULL,
    product_id INT NOT NULL,
    product_name VARCHAR(100) NOT NULL,
    unit_price DECIMAL(10,2) NOT NULL,
    quantity INT NOT NULL,
    item_total DECIMAL(10,2) NOT NULL,     -- quantity * unit_price
    FOREIGN KEY (debt_id) REFERENCES debts(id) ON DELETE CASCADE,
    FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE RESTRICT
) ENGINE=InnoDB;

-- ---------- Payment Tracking (optionial - logs each payment) ----------
CREATE TABLE IF NOT EXISTS debt_payments (
    id INT AUTO_INCREMENT PRIMARY KEY,
    debt_id INT NOT NULL,
    amount_paid DECIMAL(10,2) NOT NULL,
    recorded_by INT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    notes VARCHAR(255),
    FOREIGN KEY (debt_id) REFERENCES debts(id) ON DELETE CASCADE,
    FOREIGN KEY (recorded_by) REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB;

-- ------------------------------------------------------------
-- DEFAULT DATA (only inserted if tables are empty)
-- ------------------------------------------------------------

-- NOTE: The default admin user (username: admin, password: admin123)
-- is created automatically by config/init_admin.php on first run,
-- using PHP's password_hash() so the hash is always valid.

-- Default categories
INSERT INTO categories (name)
SELECT * FROM (SELECT 'Beer' AS name) AS tmp
WHERE NOT EXISTS (SELECT 1 FROM categories WHERE name = 'Beer') LIMIT 1;

INSERT INTO categories (name)
SELECT * FROM (SELECT 'Soft Drinks' AS name) AS tmp
WHERE NOT EXISTS (SELECT 1 FROM categories WHERE name = 'Soft Drinks') LIMIT 1;

INSERT INTO categories (name)
SELECT * FROM (SELECT 'Spirits' AS name) AS tmp
WHERE NOT EXISTS (SELECT 1 FROM categories WHERE name = 'Spirits') LIMIT 1;

INSERT INTO categories (name)
SELECT * FROM (SELECT 'Food / Snacks' AS name) AS tmp
WHERE NOT EXISTS (SELECT 1 FROM categories WHERE name = 'Food / Snacks') LIMIT 1;

-- Sample products
INSERT INTO products (category_id, name, price, quantity, low_stock_threshold)
SELECT c.id, 'Primus Beer (50cl)', 1200, 50, 10 FROM categories c WHERE c.name='Beer'
AND NOT EXISTS (SELECT 1 FROM products WHERE name='Primus Beer (50cl)') LIMIT 1;

INSERT INTO products (category_id, name, price, quantity, low_stock_threshold)
SELECT c.id, 'Mutzig Beer (50cl)', 1300, 40, 10 FROM categories c WHERE c.name='Beer'
AND NOT EXISTS (SELECT 1 FROM products WHERE name='Mutzig Beer (50cl)') LIMIT 1;

INSERT INTO products (category_id, name, price, quantity, low_stock_threshold)
SELECT c.id, 'Fanta (35cl)', 700, 60, 10 FROM categories c WHERE c.name='Soft Drinks'
AND NOT EXISTS (SELECT 1 FROM products WHERE name='Fanta (35cl)') LIMIT 1;

INSERT INTO products (category_id, name, price, quantity, low_stock_threshold)
SELECT c.id, 'Coca-Cola (35cl)', 700, 3, 5 FROM categories c WHERE c.name='Soft Drinks'
AND NOT EXISTS (SELECT 1 FROM products WHERE name='Coca-Cola (35cl)') LIMIT 1;

INSERT INTO products (category_id, name, price, quantity, low_stock_threshold)
SELECT c.id, 'Waragi (1L)', 8000, 8, 3 FROM categories c WHERE c.name='Spirits'
AND NOT EXISTS (SELECT 1 FROM products WHERE name='Waragi (1L)') LIMIT 1;

INSERT INTO products (category_id, name, price, quantity, low_stock_threshold)
SELECT c.id, 'Brochettes (Skewer)', 1500, 2, 5 FROM categories c WHERE c.name='Food / Snacks'
AND NOT EXISTS (SELECT 1 FROM products WHERE name='Brochettes (Skewer)') LIMIT 1;
