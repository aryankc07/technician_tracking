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
    $validActions = ['approve', 'reject', 'block', 'unblock'];

    if (!verify_csrf_token($csrfToken)) {
        http_response_code(419);
        $errors[] = 'Your form session expired. Reload the page and try again.';
    } elseif ($userId === false || !in_array($action, $validActions, true)) {
        $errors[] = 'Choose a valid technician action.';
    } else {
        try {
            $pdo->beginTransaction();
            $lockTechnician = $pdo->prepare(
                'SELECT t.id, t.user_id, t.approval_status, t.is_available, t.is_restricted,
                        u.status AS user_status
                 FROM technicians AS t
                 INNER JOIN users AS u ON u.id = t.user_id
                 WHERE t.user_id = :user_id AND u.role = :role
                 FOR UPDATE'
            );
            $lockTechnician->execute(['user_id' => $userId, 'role' => 'technician']);
            $technician = $lockTechnician->fetch();

            if (!$technician) {
                $pdo->rollBack();
                http_response_code(404);
                $errors[] = 'Technician account not found.';
            } else {
                $activeJobStatement = $pdo->prepare(
                    "SELECT id
                     FROM bookings
                     WHERE technician_id = :technician_id
                       AND status IN ('accepted', 'on_the_way', 'in_progress')
                     LIMIT 1
                     FOR UPDATE"
                );
                $activeJobStatement->execute(['technician_id' => $technician['id']]);
                $hasActiveJob = (bool) $activeJobStatement->fetch();
                $identityStatus = false;
                if ($action === 'approve') {
                    $identityQuery = $pdo->prepare(
                        'SELECT status FROM identity_documents WHERE user_id = :user_id LIMIT 1'
                    );
                    $identityQuery->execute(['user_id' => $userId]);
                    $identityStatus = $identityQuery->fetchColumn();
                }

                if (in_array($action, ['reject', 'block'], true) && $hasActiveJob) {
                    $pdo->rollBack();
                    $errors[] = 'This technician has an active job. Finish it before rejecting or blocking the account.';
                } elseif ($action === 'approve' && $identityStatus !== false && $identityStatus !== 'approved') {
                    $pdo->rollBack();
                    $errors[] = 'Approve the technician identity document before approving this application.';
                } else {
                    if ($action === 'approve') {
                        if ($technician['user_status'] === 'pending') {
                            $activateAccount = $pdo->prepare(
                                "UPDATE users
                                 SET status = 'active'
                                 WHERE id = :user_id AND role = 'technician' AND status = 'pending'"
                            );
                            $activateAccount->execute(['user_id' => $userId]);
                        }
                        $update = $pdo->prepare(
                            "UPDATE technicians
                             SET approval_status = 'approved',
                                 is_available = CASE
                                     WHEN :user_status = 'active' AND :has_active_job = 0 AND is_restricted = 0 THEN 1
                                     ELSE 0
                                 END
                             WHERE id = :technician_id"
                        );
                        $update->execute([
                            'user_status' => $technician['user_status'] === 'pending'
                                ? 'active'
                                : $technician['user_status'],
                            'has_active_job' => $hasActiveJob ? 1 : 0,
                            'technician_id' => $technician['id'],
                        ]);
                    } elseif ($action === 'reject') {
                        $update = $pdo->prepare(
                            "UPDATE technicians
                             SET approval_status = 'rejected', is_available = 0
                             WHERE id = :technician_id"
                        );
                        $update->execute(['technician_id' => $technician['id']]);
                    } elseif ($action === 'block') {
                        $update = $pdo->prepare(
                            "UPDATE users SET status = 'blocked' WHERE id = :user_id AND role = 'technician'"
                        );
                        $update->execute(['user_id' => $userId]);
                        $availability = $pdo->prepare(
                            'UPDATE technicians SET is_available = 0 WHERE id = :technician_id'
                        );
                        $availability->execute(['technician_id' => $technician['id']]);
                    } else {
                        $update = $pdo->prepare(
                            "UPDATE users SET status = 'active' WHERE id = :user_id AND role = 'technician'"
                        );
                        $update->execute(['user_id' => $userId]);
                        $availability = $pdo->prepare(
                            "UPDATE technicians
                             SET is_available = CASE
                                 WHEN approval_status = 'approved' AND :has_active_job = 0 AND is_restricted = 0 THEN 1
                                 ELSE 0
                             END
                             WHERE id = :technician_id"
                        );
                        $availability->execute([
                            'has_active_job' => $hasActiveJob ? 1 : 0,
                            'technician_id' => $technician['id'],
                        ]);
                    }

                    if (in_array($action, ['approve', 'reject'], true)) {
                        $approvalMessage = $action === 'approve'
                            ? 'Your technician account has been approved.'
                            : 'Your technician account was rejected. Contact the administrator if you need more information.';
                        add_notification(
                            $pdo,
                            (int) $technician['user_id'],
                            'Technician application updated',
                            $approvalMessage,
                            '/technician/dashboard.php'
                        );
                    }

                    $pdo->commit();
                    header('Location: ' . APP_BASE_URL . '/admin/technicians.php?updated=' . rawurlencode($action));
                    exit;
                }
            }
        } catch (PDOException $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }
}

$approvalFilterValue = $_GET['approval'] ?? 'pending';
$approvalFilter = is_string($approvalFilterValue)
    && in_array($approvalFilterValue, ['pending', 'approved', 'rejected', 'all'], true)
    ? $approvalFilterValue
    : 'pending';
$query = "SELECT t.id, t.user_id, t.experience_years, t.base_location, t.is_available, t.is_restricted,
                 t.approval_status, t.avg_rating, u.full_name, u.email, u.phone, u.status AS user_status,
                 (SELECT d.status FROM identity_documents AS d WHERE d.user_id = u.id LIMIT 1) AS document_status,
                 (SELECT COUNT(*) FROM bookings AS b WHERE b.technician_id = t.id) AS booking_count,
                 (SELECT GROUP_CONCAT(c.name ORDER BY c.name SEPARATOR ', ')
                  FROM technician_services AS ts
                  INNER JOIN service_categories AS c ON c.id = ts.category_id
                  WHERE ts.technician_id = t.id) AS service_names
          FROM technicians AS t
          INNER JOIN users AS u ON u.id = t.user_id
          WHERE u.role = 'technician'";
if ($approvalFilter !== 'all') {
    $query .= ' AND t.approval_status = :approval_status';
}
$query .= " ORDER BY FIELD(t.approval_status, 'pending', 'approved', 'rejected'), u.full_name";
$technicianStatement = $pdo->prepare($query);
if ($approvalFilter !== 'all') {
    $technicianStatement->execute(['approval_status' => $approvalFilter]);
} else {
    $technicianStatement->execute();
}
$technicians = $technicianStatement->fetchAll();

$notice = match ($_GET['updated'] ?? '') {
    'approve' => 'Technician approved.',
    'reject' => 'Technician rejected.',
    'block' => 'Technician account blocked.',
    'unblock' => 'Technician account unblocked.',
    default => '',
};
$pageTitle = 'Manage Technicians';
require __DIR__ . '/../includes/header.php';
?>
<section class="container py-5">
    <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-end gap-3 mb-4">
        <div>
            <p class="small text-uppercase text-primary fw-bold mb-1">Administration</p>
            <h1 class="h2 mb-1">Technicians</h1>
            <p class="text-muted mb-0">Review applications, service areas, ratings, and account access.</p>
        </div>
        <div class="d-flex gap-2">
            <a class="btn btn-outline-primary" href="<?= e(APP_BASE_URL) ?>/admin/verifications.php">Review identity documents</a>
            <a class="btn btn-outline-secondary" href="<?= e(APP_BASE_URL) ?>/admin/dashboard.php">Back to dashboard</a>
        </div>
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
            <label class="form-label mb-1" for="approval-filter">Application status</label>
            <select class="form-select" name="approval" id="approval-filter">
                <?php foreach (['pending' => 'Pending', 'approved' => 'Approved', 'rejected' => 'Rejected', 'all' => 'All'] as $value => $label): ?>
                    <option value="<?= e($value) ?>" <?= $approvalFilter === $value ? 'selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <button class="btn btn-primary" type="submit">Filter</button>
    </form>

    <div class="section-card p-3 p-lg-4">
        <?php if ($technicians === []): ?>
            <p class="text-muted mb-0">No technicians match this filter.</p>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table align-middle">
                    <thead>
                    <tr>
                        <th scope="col">Technician</th>
                        <th scope="col">Services and experience</th>
                        <th scope="col">Status</th>
                        <th scope="col">Bookings / rating</th>
                        <th scope="col">Actions</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($technicians as $technician): ?>
                        <?php
                        $approvalClass = match ($technician['approval_status']) {
                            'approved' => 'text-bg-success',
                            'rejected' => 'text-bg-danger',
                            default => 'text-bg-warning',
                        };
                        ?>
                        <tr>
                            <td>
                                <strong class="d-block"><?= e($technician['full_name']) ?></strong>
                                <span class="small text-muted"><?= e($technician['email']) ?></span><br>
                                <span class="small text-muted"><?= e($technician['phone']) ?> · <?= e($technician['base_location']) ?></span>
                            </td>
                            <td>
                                <span class="d-block"><?= e($technician['service_names'] ?? 'No services selected') ?></span>
                                <span class="small text-muted"><?= (int) $technician['experience_years'] ?> years of experience</span>
                            </td>
                            <td>
                                <span class="badge <?= e($approvalClass) ?>"><?= e(ucfirst($technician['approval_status'])) ?></span>
                                <?php if ((bool) $technician['is_restricted']): ?>
                                    <span class="badge text-bg-danger">New assignments restricted</span>
                                <?php endif; ?>
                                <span class="badge <?= $technician['user_status'] === 'active' ? 'text-bg-light' : 'text-bg-dark' ?>">
                                    <?= e(ucfirst($technician['user_status'])) ?>
                                </span>
                                <?php if ($technician['document_status'] !== null): ?>
                                    <?php $documentClass = match ($technician['document_status']) {
                                        'approved' => 'text-bg-success',
                                        'rejected' => 'text-bg-danger',
                                        default => 'text-bg-warning',
                                    }; ?>
                                    <span class="badge <?= e($documentClass) ?>">
                                        Document <?= e($technician['document_status']) ?>
                                    </span>
                                <?php else: ?>
                                    <span class="badge text-bg-light">Existing account</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?= (int) $technician['booking_count'] ?> bookings<br>
                                <span class="small text-muted"><?= number_format((float) $technician['avg_rating'], 2) ?> / 5</span>
                            </td>
                            <td>
                                <div class="d-flex flex-wrap gap-1">
                                    <form method="post">
                                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                        <input type="hidden" name="user_id" value="<?= (int) $technician['user_id'] ?>">
                                        <button class="btn btn-sm btn-success" name="action" value="approve" type="submit"
                                            <?= $technician['approval_status'] === 'approved'
                                                || ($technician['document_status'] !== null && $technician['document_status'] !== 'approved')
                                                ? 'disabled'
                                                : '' ?>>Approve</button>
                                    </form>
                                    <form method="post">
                                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                        <input type="hidden" name="user_id" value="<?= (int) $technician['user_id'] ?>">
                                        <button class="btn btn-sm btn-outline-danger" name="action" value="reject" type="submit"
                                            <?= $technician['approval_status'] === 'rejected' ? 'disabled' : '' ?>>Reject</button>
                                    </form>
                                    <form method="post">
                                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                        <input type="hidden" name="user_id" value="<?= (int) $technician['user_id'] ?>">
                                        <button class="btn btn-sm btn-outline-secondary" name="action"
                                                value="<?= $technician['user_status'] === 'blocked' ? 'unblock' : 'block' ?>" type="submit">
                                            <?= $technician['user_status'] === 'blocked' ? 'Unblock' : 'Block account' ?>
                                        </button>
                                    </form>
                                </div>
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
