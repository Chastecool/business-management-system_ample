<?php
/**
 * includes/header.php
 * ----------------------
 * Common HTML head + sidebar navigation for all internal pages.
 * Expects $pageTitle and $activePage to be set by the calling page.
 */
require_once __DIR__ . '/functions.php';
requireLogin();

$pageTitle  = $pageTitle  ?? 'Bar Management System';
$activePage = $activePage ?? '';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e($pageTitle) ?> - Bar Management System</title>
    <link href="https://cdnjs.cloudflare.com/ajax/libs/bootstrap/5.3.2/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/bootstrap-icons/1.11.1/font/bootstrap-icons.min.css" rel="stylesheet">
    <link href="../assets/css/style.css" rel="stylesheet">
</head>
<body>
<div class="container-fluid">
    <div class="row">

        <!-- ================= SIDEBAR ================= -->
        <nav class="col-md-2 d-md-block sidebar p-3">
            <div class="brand fs-4 mb-4 text-center">
                <i class="bi bi-cup-straw"></i> BAR<span class="text-white">SYS</span>
            </div>

            <ul class="nav nav-pills flex-column">
                <li class="nav-item mb-1">
                    <a class="nav-link <?= $activePage === 'dashboard' ? 'active' : '' ?>"
                       href="/bar-system/modules/dashboard/dashboard.php">
                        <i class="bi bi-speedometer2 me-2"></i> Dashboard
                    </a>
                </li>
                <li class="nav-item mb-1">
                    <a class="nav-link <?= $activePage === 'pos' ? 'active' : '' ?>"
                       href="/bar-system/modules/pos/pos.php">
                        <i class="bi bi-cash-coin me-2"></i> Point of Sale
                    </a>
                </li>
                <li class="nav-item mb-1">
                    <a class="nav-link <?= $activePage === 'sales' ? 'active' : '' ?>"
                       href="/bar-system/modules/sales/sales.php">
                        <i class="bi bi-receipt me-2"></i> Sales History
                    </a>
                </li>
                <li class="nav-item mb-1">
                    <a class="nav-link <?= $activePage === 'worker_profile' ? 'active' : '' ?>"
                       href="/bar-system/modules/workers/worker_profile.php">
                        <i class="bi bi-person-circle me-2"></i> My Profile
                    </a>
                </li>

                <?php if (($_SESSION['role'] ?? '') === 'admin'): ?>
                <li class="nav-item mb-1">
                    <a class="nav-link <?= $activePage === 'users' ? 'active' : '' ?>"
                       href="/bar-system/modules/users/users.php">
                        <i class="bi bi-people me-2"></i> User Management
                    </a>
                </li>
                <?php endif; ?>

                <li class="nav-item mt-4">
                    <a class="nav-link text-danger" href="/bar-system/modules/auth/logout.php" style="background-color: rgba(192, 57, 43, 0.1);">
                        <i class="bi bi-box-arrow-right me-2"></i> Logout
                    </a>
                </li>
            </ul>

            <div class="text-center mt-5 small text-white-50">
                Logged in as<br>
                <strong class="text-white"><?= e($_SESSION['full_name'] ?? '') ?></strong><br>
                (<?= e($_SESSION['role'] ?? '') ?>)
            </div>
        </nav>

        <!-- ================= MAIN CONTENT ================= -->
        <main class="col-md-10 ms-sm-auto px-4 py-4">
            <?php showFlashMessage(); ?>
