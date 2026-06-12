<?php
/**
 * modules/users/users.php
 * --------------------------
 * Admin-only CRUD for staff accounts.
 * Passwords are hashed with password_hash(); never stored in plain text.
 */
require_once __DIR__ . '/../../includes/functions.php';
requireAdmin();

$pdo = getDB();

// ---------- ADD USER ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'add') {
    $fullName = trim($_POST['full_name'] ?? '');
    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';
    $role     = $_POST['role'] ?? 'cashier';

    if ($fullName === '' || $username === '' || $password === '') {
        redirect('users.php', 'All fields are required.', 'danger');
    }

    if (strlen($password) < 6) {
        redirect('users.php', 'Password must be at least 6 characters long.', 'danger');
    }

    // Check for duplicate username
    $check = $pdo->prepare("SELECT id FROM users WHERE username = :u");
    $check->execute([':u' => $username]);
    if ($check->fetch()) {
        redirect('users.php', 'Username already exists.', 'danger');
    }

    $hash = password_hash($password, PASSWORD_DEFAULT);

    $stmt = $pdo->prepare(
        "INSERT INTO users (full_name, username, password, role, status)
         VALUES (:full_name, :username, :password, :role, 'active')"
    );
    $stmt->execute([
        ':full_name' => $fullName,
        ':username'  => $username,
        ':password'  => $hash,
        ':role'      => $role,
    ]);

    redirect('users.php', 'User added successfully.');
}

// ---------- EDIT USER (status / role / optional password reset) ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'edit') {
    $id       = (int)($_POST['id'] ?? 0);
    $fullName = trim($_POST['full_name'] ?? '');
    $role     = $_POST['role'] ?? 'cashier';
    $status   = $_POST['status'] ?? 'active';
    $password = $_POST['password'] ?? '';

    if ($password !== '') {
        $hash = password_hash($password, PASSWORD_DEFAULT);
        $stmt = $pdo->prepare(
            "UPDATE users SET full_name = :full_name, role = :role, status = :status, password = :password
             WHERE id = :id"
        );
        $stmt->execute([
            ':full_name' => $fullName,
            ':role' => $role,
            ':status' => $status,
            ':password' => $hash,
            ':id' => $id,
        ]);
    } else {
        $stmt = $pdo->prepare(
            "UPDATE users SET full_name = :full_name, role = :role, status = :status
             WHERE id = :id"
        );
        $stmt->execute([
            ':full_name' => $fullName,
            ':role' => $role,
            ':status' => $status,
            ':id' => $id,
        ]);
    }

    redirect('users.php', 'User updated successfully.');
}

// ---------- DELETE USER ----------
if (isset($_GET['delete'])) {
    $id = (int)$_GET['delete'];

    // Prevent admin from deleting their own account
    if ($id === (int)$_SESSION['user_id']) {
        redirect('users.php', 'You cannot delete your own account.', 'danger');
    }

    $stmt = $pdo->prepare("DELETE FROM users WHERE id = :id");
    $stmt->execute([':id' => $id]);
    redirect('users.php', 'User deleted.');
}

// ---------- LIST USERS ----------
$users = $pdo->query("SELECT * FROM users ORDER BY full_name")->fetchAll();

$pageTitle  = 'User Management';
$activePage = 'users';
require_once __DIR__ . '/../../includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <h3 class="mb-0">User Management</h3>
    <button class="btn btn-accent" data-bs-toggle="modal" data-bs-target="#addUserModal">
        <i class="bi bi-person-plus"></i> Add Staff
    </button>
</div>

<div class="card">
    <div class="card-body">
        <div class="table-responsive">
            <table class="table table-hover align-middle">
                <thead>
                <tr>
                    <th>#</th>
                    <th>Full Name</th>
                    <th>Username</th>
                    <th>Role</th>
                    <th>Status</th>
                    <th>Created</th>
                    <th>Actions</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($users as $u): ?>
                    <tr>
                        <td><?= (int)$u['id'] ?></td>
                        <td><?= e($u['full_name']) ?></td>
                        <td><?= e($u['username']) ?></td>
                        <td>
                            <span class="badge <?= $u['role'] === 'admin' ? 'bg-primary' : 'bg-secondary' ?>">
                                <?= e($u['role']) ?>
                            </span>
                        </td>
                        <td>
                            <span class="badge <?= $u['status'] === 'active' ? 'bg-success' : 'bg-danger' ?>">
                                <?= e($u['status']) ?>
                            </span>
                        </td>
                        <td><?= e(date('M j, Y', strtotime($u['created_at']))) ?></td>
                        <td>
                            <button class="btn btn-sm btn-primary"
                                    data-bs-toggle="modal"
                                    data-bs-target="#editUserModal"
                                    data-id="<?= (int)$u['id'] ?>"
                                    data-fullname="<?= e($u['full_name']) ?>"
                                    data-role="<?= e($u['role']) ?>"
                                    data-status="<?= e($u['status']) ?>">
                                <i class="bi bi-pencil"></i>
                            </button>
                            <?php if ((int)$u['id'] !== (int)$_SESSION['user_id']): ?>
                                <a href="?delete=<?= (int)$u['id'] ?>"
                                   class="btn btn-sm btn-danger"
                                   onclick="return confirm('Delete this staff account?');">
                                    <i class="bi bi-trash"></i>
                                </a>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- ================= ADD USER MODAL ================= -->
<div class="modal fade" id="addUserModal" tabindex="-1">
    <div class="modal-dialog">
        <form method="POST" action="users.php" class="modal-content">
            <input type="hidden" name="action" value="add">
            <div class="modal-header">
                <h5 class="modal-title">Add Staff Member</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label">Full Name</label>
                    <input type="text" name="full_name" class="form-control" placeholder="e.g. John Doe" required>
                </div>
                <div class="mb-3">
                    <label class="form-label">Username</label>
                    <input type="text" name="username" class="form-control" placeholder="e.g. john_doe" required>
                </div>
                <div class="mb-3">
                    <label class="form-label">Password</label>
                    <input type="password" name="password" class="form-control" placeholder="Minimum 6 characters" minlength="6" required>
                </div>
                <div class="mb-3">
                    <label class="form-label">Role</label>
                    <select name="role" class="form-select">
                        <option value="cashier">Cashier</option>
                        <option value="admin">Admin</option>
                    </select>
                </div>
            </div>
            <div class="modal-footer">
                <button type="submit" class="btn btn-accent">Add User</button>
            </div>
        </form>
    </div>
</div>

<!-- ================= EDIT USER MODAL ================= -->
<div class="modal fade" id="editUserModal" tabindex="-1">
    <div class="modal-dialog">
        <form method="POST" action="users.php" class="modal-content">
            <input type="hidden" name="action" value="edit">
            <input type="hidden" name="id" id="edit_user_id">
            <div class="modal-header">
                <h5 class="modal-title">Edit Staff Member</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label">Full Name</label>
                    <input type="text" name="full_name" id="edit_user_fullname" class="form-control" placeholder="Full name" required>
                </div>
                <div class="mb-3">
                    <label class="form-label">New Password <small class="text-muted">(leave blank to keep current)</small></label>
                    <input type="password" name="password" class="form-control" placeholder="Leave empty to keep current password">
                </div>
                <div class="mb-3">
                    <label class="form-label">Role</label>
                    <select name="role" id="edit_user_role" class="form-select">
                        <option value="cashier">Cashier</option>
                        <option value="admin">Admin</option>
                    </select>
                </div>
                <div class="mb-3">
                    <label class="form-label">Status</label>
                    <select name="status" id="edit_user_status" class="form-select">
                        <option value="active">Active</option>
                        <option value="inactive">Inactive</option>
                    </select>
                </div>
            </div>
            <div class="modal-footer">
                <button type="submit" class="btn btn-accent">Update User</button>
            </div>
        </form>
    </div>
</div>

<script>
    const editUserModal = document.getElementById('editUserModal');
    editUserModal.addEventListener('show.bs.modal', function (event) {
        const btn = event.relatedTarget;
        document.getElementById('edit_user_id').value = btn.getAttribute('data-id');
        document.getElementById('edit_user_fullname').value = btn.getAttribute('data-fullname');
        document.getElementById('edit_user_role').value = btn.getAttribute('data-role');
        document.getElementById('edit_user_status').value = btn.getAttribute('data-status');
    });
</script>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
