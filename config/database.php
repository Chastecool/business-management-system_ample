<?php
/**
 * config/database.php
 * --------------------
 * Establishes a PDO connection to MySQL.
 * Uses prepared statements throughout the app to prevent SQL Injection.
 */

// --- Database credentials (edit these for your environment) ---
define('DB_HOST', 'localhost');
define('DB_NAME', 'bar_management_system');
define('DB_USER', 'root');
define('DB_PASS', '');       // default XAMPP password is empty
define('DB_CHARSET', 'utf8mb4');

/**
 * getDB()
 * Returns a singleton PDO instance.
 */
function getDB(): PDO
{
    static $pdo = null;

    if ($pdo === null) {
        $dsn = "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=" . DB_CHARSET;

        $options = [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION, // throw on errors
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,       // return assoc arrays
            PDO::ATTR_EMULATE_PREPARES   => false,                  // use real prepared statements
        ];

        try {
            $pdo = new PDO($dsn, DB_USER, DB_PASS, $options);
        } catch (PDOException $e) {
            // Do not leak sensitive details in production
            die("Database connection failed: " . $e->getMessage());
        }
    }

    return $pdo;
}
