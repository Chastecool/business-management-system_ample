<?php
/**
 * includes/functions.php
 * -------------------------
 * Shared helper functions used across the system.
 */

require_once __DIR__ . '/../config/database.php';

/**
 * Start session safely (only once).
 */
function startSession(): void
{
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
}

/**
 * Check if a user is currently logged in.
 */
function isLoggedIn(): bool
{
    startSession();
    return isset($_SESSION['user_id']);
}

/**
 * Restrict access to logged-in users only.
 * Redirects to login page if not authenticated.
 */
function requireLogin(): void
{
    startSession();
    if (!isLoggedIn()) {
        header("Location: ../index.php");
        exit;
    }
}

/**
 * Restrict access to admin users only.
 */
function requireAdmin(): void
{
    requireLogin();
    if ($_SESSION['role'] !== 'admin') {
        header("Location: ../modules/pos/pos.php");
        exit;
    }
}

/**
 * Escape output to prevent XSS when printing user data in HTML.
 */
function e(?string $value): string
{
    return htmlspecialchars($value ?? '', ENT_QUOTES, 'UTF-8');
}

/**
 * Format a number as Rwandan Francs currency string.
 */
function formatMoney(float $amount): string
{
    return number_format($amount, 0, '.', ',') . ' RWF';
}

/**
 * Redirect helper with optional flash message.
 */
function redirect(string $url, string $message = '', string $type = 'success'): void
{
    startSession();
    if ($message !== '') {
        $_SESSION['flash_message'] = $message;
        $_SESSION['flash_type'] = $type; // success | danger | warning
    }
    header("Location: $url");
    exit;
}

/**
 * Display and clear flash message (Bootstrap alert).
 */
function showFlashMessage(): void
{
    startSession();
    if (isset($_SESSION['flash_message'])) {
        $type = $_SESSION['flash_type'] ?? 'success';
        echo '<div class="alert alert-' . e($type) . ' alert-dismissible fade show" role="alert">'
            . e($_SESSION['flash_message'])
            . '<button type="button" class="btn-close" data-bs-dismiss="alert"></button>'
            . '</div>';
        unset($_SESSION['flash_message'], $_SESSION['flash_type']);
    }
}
