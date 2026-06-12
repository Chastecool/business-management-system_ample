<?php
/**
 * config/init_admin.php
 * -----------------------
 * Run this file ONCE (via browser) after importing database.sql.
 * It creates the default admin account using PHP's password_hash(),
 * guaranteeing a valid bcrypt hash regardless of MySQL version.
 *
 * Default login created:
 *   username: admin
 *   password: admin123
 *
 * Safe to re-run: it checks if the admin already exists first.
 */

require_once __DIR__ . '/database.php';

$pdo = getDB();

// Check if the admin user already exists
$stmt = $pdo->prepare("SELECT id FROM users WHERE username = :u");
$stmt->execute([':u' => 'admin']);

if ($stmt->fetch()) {
    echo "Admin user already exists. No changes made.";
} else {
    $hash = password_hash('admin123', PASSWORD_DEFAULT);

    $insert = $pdo->prepare(
        "INSERT INTO users (full_name, username, password, role, status)
         VALUES (:full_name, :username, :password, 'admin', 'active')"
    );
    $insert->execute([
        ':full_name' => 'System Administrator',
        ':username'  => 'admin',
        ':password'  => $hash,
    ]);

    echo "Default admin user created successfully!<br>";
    echo "Username: <b>admin</b><br>";
    echo "Password: <b>admin123</b><br><br>";
    echo "<a href='../index.php'>Go to Login</a>";
}
