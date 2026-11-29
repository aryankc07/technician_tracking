<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth_check.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/functions.php';

require_active_admin($pdo);

$errors = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfValue = $_POST['csrf_token'] ?? null;
    $csrfToken = is_string($csrfValue) ? $csrfValue : null;
    $userIdValue = $_POST['user_id'] ?? null;
    $userId = is_string($userIdValue)
        ? filter_var($userIdValue, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
        : false;
    $actionValue = $_POST['action'] ?? null;
    $action = is_string($actionValue) ? $actionValue : '';

    if (!verify_csrf_token($csrfToken)) {
        http_response_code(419);
        $errors[] = 'Your form session expired. Reload the page and try again.';
    } elseif ($userId === false || !in_array($action, ['block', 'unblock'], true)) {
        $errors[] = 'Choose a valid customer action.';
    } else {
        try {
            $pdo->beginTransaction();
            $lockCustomer = $pdo->prepare(
                "SELECT id, status
                 FROM users
                 WHERE id = :user_id AND role = 'customer'
                 FOR UPDATE"
            );
            $lockCustomer->execute(['user_id' => $userId]);
            $customerUser = $lockCustomer->fetch();
            if (!$customerUser) {
                $pdo->rollBack();
                http_response_code(404);
                $errors[] = 'Customer account not found.';
            } else {
                $newStatus = $action === 'block' ? 'blocked' : 'active';
                $updateCustomer = $pdo->prepare(
                    "UPDATE users
                     SET status = :status
                     WHERE id = :user_id AND role = 'customer'"
                );
                $updateCustomer->execute([
                    'status' => $newStatus,
                    'user_id' => $userId,
                ]);
                $pdo->commit();
                header('Location: ' . APP_BASE_URL . '/admin/customers.php?updated=' . rawurlencode($action));
                exit;
            }
        } catch (PDOException $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }
}

$statusValue = $_GET['status'] ?? 'all';
$statusFilter = is_string($statusValue)
    && in_array($statusValue, ['all', 'active', 'blocked'], true)
    ? $statusValue
    : 'all';
$query = "SELECT u.id, u.full_name, u.email, u.phone, u.status, u.created_at, c.address,
                 (SELECT d.status FROM identity_documents AS d WHERE d.user_id = u.id LIMIT 1) AS document_status,
                 (SELECT COUNT(*) FROM bookings AS b WHERE b.customer_id = c.id) AS booking_count
          FROM users AS u
          INNER JOIN customers AS c ON c.user_id = u.id
          WHERE u.role = 'customer'";
if ($statusFilter !== 'all') {
    $query .= ' AND u.status = :status';
}
$query .= ' ORDER BY u.created_at DESC, u.id DESC';
$customerStatement = $pdo->prepare($query);
if ($statusFilter !== 'all') {
    $customerStatement->execute(['status' => $statusFilter]);
} else {
    $customerStatement->execute();
}
$customers = $customerStatement->fetchAll();

$notice = match ($_GET['updated'] ?? '') {
    'block' => 'Customer account blocked.',
    'unblock' => 'Customer account unblocked.',
    default => '',
};
$pageTitle = 'Manage Customers';
require __DIR__ . '/../includes/header.php';
?>
<section class="container py-5">
    <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-end gap-3 mb-4">
        <div>
            <p class="small text-uppercase text-primary fw-bold mb-1">Administration</p>
            <h1 class="h2 mb-1">Customers</h1>
            <p class="text-muted mb-0">Review customer accounts and control access when necessary.</p>
        </div>
        <a class="btn btn-outline-secondary" href="<?= e(APP_BASE_URL) ?>/admin/dashboard.php">Back to dashboard</a>
    </div>

    <?php if ($notice !== ''): ?>
        <div class="alert alert-success" role="status"><?= e($notice) ?></div>
    <?php endif; ?>
    <?php if ($errors !== []): ?>
        <div class="alert alert-danger" role="alert">
            <?php foreach ($errors as $message): ?>
                <p class="mb-0"><?= e($message) ?></p>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <form method="get" class="section-card p-3 mb-3 d-flex flex-column flex-sm-row align-items-sm-end gap-2">
        <div>
            <label class="form-label mb-1" for="status-filter">Account status</label>
            <select class="form-select" name="status" id="status-filter">
                <?php foreach (['all' => 'All customers', 'active' => 'Active', 'blocked' => 'Blocked'] as $value => $label): ?>
                    <option value="<?= e($value) ?>" <?= $statusFilter === $value ? 'selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <button class="btn btn-primary" type="submit">Filter</button>
    </form>

    <div class="section-card p-3 p-lg-4">
        <?php if ($customers === []): ?>
            <p class="text-muted mb-0">No customer accounts match this filter.</p>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table align-middle">
                    <thead>
                    <tr>
                        <th scope="col">Customer</th>
                        <th scope="col">Address</th>
                        <th scope="col">Bookings</th>
                        <th scope="col">Account</th>
                        <th scope="col">Action</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($customers as $customer): ?>
                        <tr>
                            <td>
                                <strong class="d-block"><?= e($customer['full_name']) ?></strong>
                                <span class="small text-muted"><?= e($customer['email']) ?></span><br>
                                <span class="small text-muted"><?= e($customer['phone']) ?></span>
                            </td>
                            <td><?= e($customer['address'] ?? 'Not provided') ?></td>
                            <td><?= (int) $customer['booking_count'] ?></td>
                            <td>
                                <span class="badge <?= $customer['status'] === 'active' ? 'text-bg-success' : 'text-bg-dark' ?>">
                                    <?= e(ucfirst($customer['status'])) ?>
                                </span>
                                <?php if ($customer['document_status'] !== null): ?>
                                    <?php $documentClass = match ($customer['document_status']) {
                                        'approved' => 'text-bg-success',
                                        'rejected' => 'text-bg-danger',
                                        default => 'text-bg-warning',
                                    }; ?>
                                    <span class="badge <?= e($documentClass) ?>">
                                        Document <?= e($customer['document_status']) ?>
                                    </span>
                                <?php else: ?>
                                    <span class="badge text-bg-light">Existing account</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <form method="post">
                                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                    <input type="hidden" name="user_id" value="<?= (int) $customer['id'] ?>">
                                    <button class="btn btn-sm <?= $customer['status'] === 'blocked' ? 'btn-outline-success' : 'btn-outline-danger' ?>"
                                            name="action" value="<?= $customer['status'] === 'blocked' ? 'unblock' : 'block' ?>" type="submit">
                                        <?= $customer['status'] === 'blocked' ? 'Unblock' : 'Block account' ?>
                                    </button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</section>
<?php require __DIR__ . '/../includes/footer.php'; ?>
