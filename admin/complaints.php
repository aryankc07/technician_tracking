<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth_check.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/functions.php';

$adminUserId = require_active_admin($pdo);
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfValue = $_POST['csrf_token'] ?? null;
    $csrfToken = is_string($csrfValue) ? $csrfValue : null;
    $complaintValue = $_POST['complaint_id'] ?? null;
    $complaintId = is_string($complaintValue)
        ? filter_var($complaintValue, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
        : false;
    $actionValue = $_POST['action'] ?? null;
    $action = is_string($actionValue) ? $actionValue : '';
    $validActions = ['update_status', 'restrict', 'lift_restriction'];
    $notesValue = $_POST['admin_notes'] ?? null;
    $adminNotes = is_string($notesValue) ? trim($notesValue) : '';
    $reasonValue = $_POST['restriction_reason'] ?? null;
    $restrictionReason = is_string($reasonValue) ? trim($reasonValue) : '';

    if (!verify_csrf_token($csrfToken)) {
        http_response_code(419);
        $errors[] = 'Your form session expired. Reload the page and try again.';
    } elseif ($complaintId === false || !in_array($action, $validActions, true)) {
        $errors[] = 'Choose a valid complaint action.';
    } elseif ($action === 'update_status'
        && !in_array($_POST['status'] ?? null, ['open', 'under_review', 'resolved', 'dismissed'], true)) {
        $errors[] = 'Choose a valid complaint status.';
    } elseif ($action === 'update_status' && strlen($adminNotes) > 5000) {
        $errors[] = 'Administrator notes must not exceed 5000 characters.';
    } elseif ($action === 'restrict'
        && (strlen($restrictionReason) < 10 || strlen($restrictionReason) > 500)) {
        $errors[] = 'Provide a restriction reason between 10 and 500 characters.';
    } else {
        try {
            $pdo->beginTransaction();
            $complaintLock = $pdo->prepare(
                'SELECT id, technician_id
                 FROM complaints
                 WHERE id = :complaint_id
                 FOR UPDATE'
            );
            $complaintLock->execute(['complaint_id' => $complaintId]);
            $complaint = $complaintLock->fetch();
            if (!$complaint) {
                $pdo->rollBack();
                http_response_code(404);
                $errors[] = 'This complaint could not be found.';
            } elseif ($action === 'update_status') {
                $updateComplaint = $pdo->prepare(
                    'UPDATE complaints
                     SET status = :status,
                         admin_notes = :admin_notes,
                         reviewed_by_user_id = :admin_user_id,
                         reviewed_at = CURRENT_TIMESTAMP
                     WHERE id = :complaint_id'
                );
                $updateComplaint->execute([
                    'status' => $_POST['status'],
                    'admin_notes' => $adminNotes === '' ? null : $adminNotes,
                    'admin_user_id' => $adminUserId,
                    'complaint_id' => $complaintId,
                ]);
                $pdo->commit();
                header('Location: ' . APP_BASE_URL . '/admin/complaints.php?updated=status');
                exit;
            } else {
                $technicianLock = $pdo->prepare(
                    'SELECT t.id, t.user_id, t.is_restricted, u.full_name
                     FROM technicians AS t
                     INNER JOIN users AS u ON u.id = t.user_id
                     WHERE t.id = :technician_id
                     FOR UPDATE'
                );
                $technicianLock->execute(['technician_id' => $complaint['technician_id']]);
                $technician = $technicianLock->fetch();
                if (!$technician) {
                    throw new RuntimeException('The technician linked to this complaint could not be found.');
                }

                if ($action === 'restrict') {
                    if ((bool) $technician['is_restricted']) {
                        $pdo->rollBack();
                        $errors[] = 'This technician is already restricted from new assignments.';
                    } else {
                        $insertRestriction = $pdo->prepare(
                            'INSERT INTO technician_restrictions
                                (technician_id, complaint_id, restricted_by_user_id, reason)
                             VALUES (:technician_id, :complaint_id, :admin_user_id, :reason)'
                        );
                        $insertRestriction->execute([
                            'technician_id' => $technician['id'],
                            'complaint_id' => $complaintId,
                            'admin_user_id' => $adminUserId,
                            'reason' => $restrictionReason,
                        ]);
                        $restrictTechnician = $pdo->prepare(
                            'UPDATE technicians SET is_restricted = 1, is_available = 0 WHERE id = :technician_id'
                        );
                        $restrictTechnician->execute(['technician_id' => $technician['id']]);
                        $markReviewed = $pdo->prepare(
                            "UPDATE complaints
                             SET status = 'under_review',
                                 reviewed_by_user_id = :admin_user_id,
                                 reviewed_at = CURRENT_TIMESTAMP
                             WHERE id = :complaint_id"
                        );
                        $markReviewed->execute([
                            'admin_user_id' => $adminUserId,
                            'complaint_id' => $complaintId,
                        ]);
                        add_notification(
                            $pdo,
                            (int) $technician['user_id'],
                            'New assignments restricted',
                            'An administrator has temporarily restricted new service assignments. You can finish active jobs, but cannot accept new requests.',
                            '/technician/availability.php'
                        );
                        $pdo->commit();
                        header('Location: ' . APP_BASE_URL . '/admin/complaints.php?updated=restricted');
                        exit;
                    }
                } else {
                    $restrictionLock = $pdo->prepare(
                        'SELECT id
                         FROM technician_restrictions
                         WHERE technician_id = :technician_id AND lifted_at IS NULL
                         ORDER BY id DESC
                         LIMIT 1
                         FOR UPDATE'
                    );
                    $restrictionLock->execute(['technician_id' => $technician['id']]);
                    $restrictionId = $restrictionLock->fetchColumn();
                    if (!(bool) $technician['is_restricted'] || $restrictionId === false) {
                        $pdo->rollBack();
                        $errors[] = 'There is no active assignment restriction to lift.';
                    } else {
                        $liftRestriction = $pdo->prepare(
                            'UPDATE technician_restrictions
                             SET lifted_by_user_id = :admin_user_id, lifted_at = CURRENT_TIMESTAMP
                             WHERE id = :restriction_id'
                        );
                        $liftRestriction->execute([
                            'admin_user_id' => $adminUserId,
                            'restriction_id' => $restrictionId,
                        ]);
                        $unrestrictTechnician = $pdo->prepare(
                            'UPDATE technicians SET is_restricted = 0, is_available = 0 WHERE id = :technician_id'
                        );
                        $unrestrictTechnician->execute(['technician_id' => $technician['id']]);
                        add_notification(
                            $pdo,
                            (int) $technician['user_id'],
                            'Assignment restriction lifted',
                            'An administrator lifted the restriction on new assignments. Set your availability when you are ready to accept requests.',
                            '/technician/availability.php'
                        );
                        $pdo->commit();
                        header('Location: ' . APP_BASE_URL . '/admin/complaints.php?updated=lifted');
                        exit;
                    }
                }
            }
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }
}

$complaints = $pdo->query(
    "SELECT complaint.id, complaint.booking_id, complaint.subject, complaint.description,
            complaint.status, complaint.admin_notes, complaint.created_at, complaint.updated_at,
            customer_user.full_name AS customer_name, customer_user.email AS customer_email,
            technician.id AS technician_id, technician.is_restricted, technician_user.full_name AS technician_name,
            category.name AS category_name, booking.status AS booking_status,
            restriction.reason AS restriction_reason, restriction.restricted_at,
            restriction_admin.full_name AS restriction_admin_name
     FROM complaints AS complaint
     INNER JOIN customers AS customer ON customer.id = complaint.customer_id
     INNER JOIN users AS customer_user ON customer_user.id = customer.user_id
     INNER JOIN technicians AS technician ON technician.id = complaint.technician_id
     INNER JOIN users AS technician_user ON technician_user.id = technician.user_id
     INNER JOIN bookings AS booking ON booking.id = complaint.booking_id
     INNER JOIN service_categories AS category ON category.id = booking.category_id
     LEFT JOIN technician_restrictions AS restriction
       ON restriction.technician_id = technician.id AND restriction.lifted_at IS NULL
     LEFT JOIN users AS restriction_admin ON restriction_admin.id = restriction.restricted_by_user_id
     ORDER BY FIELD(complaint.status, 'open', 'under_review', 'resolved', 'dismissed'),
              complaint.created_at DESC, complaint.id DESC"
)->fetchAll();

$statusLabels = [
    'open' => 'Open',
    'under_review' => 'Under review',
    'resolved' => 'Resolved',
    'dismissed' => 'Dismissed',
];
$notice = match ($_GET['updated'] ?? '') {
    'status' => 'Complaint review was updated.',
    'restricted' => 'New assignments are restricted for this technician. Existing active jobs can continue.',
    'lifted' => 'The restriction was lifted. The technician must opt in to availability again.',
    default => '',
};
$focusComplaintValue = $_GET['complaint_id'] ?? null;
$focusComplaintId = is_string($focusComplaintValue)
    ? filter_var($focusComplaintValue, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
    : false;

$pageTitle = 'Customer Complaints';
require __DIR__ . '/../includes/header.php';
?>
<section class="container py-5">
    <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-end gap-3 mb-4">
        <div>
            <p class="small text-uppercase text-primary fw-bold mb-1">Administration</p>
            <h1 class="h2 mb-1">Customer complaints</h1>
            <p class="text-muted mb-0">Review reported service issues and decide whether to restrict future assignments.</p>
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

    <?php if ($complaints === []): ?>
        <div class="section-card p-5 text-center">
            <h2 class="h5">No complaints have been submitted</h2>
            <p class="text-muted mb-0">New customer complaints will appear here and notify active administrator accounts.</p>
        </div>
    <?php else: ?>
        <div class="d-grid gap-3">
            <?php foreach ($complaints as $complaint): ?>
                <?php
                $isFocusedComplaint = $focusComplaintId !== false
                    && (int) $focusComplaintId === (int) $complaint['id'];
                $complaintDate = new DateTimeImmutable($complaint['created_at']);
                ?>
                <article class="section-card p-4" id="complaint-<?= (int) $complaint['id'] ?>">
                    <div class="d-flex flex-column flex-md-row justify-content-between gap-2 mb-3">
                        <div>
                            <p class="small text-uppercase text-muted mb-1">
                                Booking #<?= (int) $complaint['booking_id'] ?> · <?= e($complaint['category_name']) ?>
                            </p>
                            <h2 class="h5 mb-1"><?= e($complaint['subject']) ?></h2>
                            <p class="small text-muted mb-0">
                                Submitted <?= e($complaintDate->format('M j, Y g:i A')) ?>
                                · Booking status: <?= e(ucwords(str_replace('_', ' ', $complaint['booking_status']))) ?>
                            </p>
                        </div>
                        <span class="badge align-self-start text-bg-primary"><?= e($statusLabels[$complaint['status']] ?? $complaint['status']) ?></span>
                    </div>

                    <?php if ($isFocusedComplaint): ?>
                        <div class="alert alert-info py-2">Opened from a new complaint notification.</div>
                    <?php endif; ?>

                    <p class="mb-3"><?= nl2br(e($complaint['description'])) ?></p>
                    <div class="row g-3 mb-4">
                        <div class="col-md-6">
                            <strong class="d-block">Customer</strong>
                            <span><?= e($complaint['customer_name']) ?> · <?= e($complaint['customer_email']) ?></span>
                        </div>
                        <div class="col-md-6">
                            <strong class="d-block">Technician</strong>
                            <span><?= e($complaint['technician_name']) ?></span>
                        </div>
                    </div>

                    <?php if ((bool) $complaint['is_restricted']): ?>
                        <div class="alert alert-warning">
                            <strong>New assignments are restricted.</strong>
                            <?php if ($complaint['restriction_reason'] !== null): ?>
                                <span><?= e($complaint['restriction_reason']) ?></span>
                                <span class="small d-block">By <?= e($complaint['restriction_admin_name'] ?? 'administrator') ?>
                                    on <?= e((new DateTimeImmutable($complaint['restricted_at']))->format('M j, Y g:i A')) ?></span>
                            <?php endif; ?>
                            <div class="small mt-1">Login and already active jobs remain available to the technician.</div>
                        </div>
                    <?php endif; ?>

                    <div class="row g-4 border-top pt-4">
                        <div class="col-lg-7">
                            <form method="post" class="d-grid gap-2">
                                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                <input type="hidden" name="complaint_id" value="<?= (int) $complaint['id'] ?>">
                                <input type="hidden" name="action" value="update_status">
                                <label class="form-label mb-0" for="status-<?= (int) $complaint['id'] ?>">Review status</label>
                                <select class="form-select" id="status-<?= (int) $complaint['id'] ?>" name="status">
                                    <?php foreach ($statusLabels as $statusValue => $statusLabel): ?>
                                        <option value="<?= e($statusValue) ?>" <?= $complaint['status'] === $statusValue ? 'selected' : '' ?>>
                                            <?= e($statusLabel) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <label class="form-label mb-0" for="notes-<?= (int) $complaint['id'] ?>">Response / internal notes</label>
                                <textarea class="form-control" id="notes-<?= (int) $complaint['id'] ?>" name="admin_notes"
                                          rows="3" maxlength="5000"><?= e($complaint['admin_notes'] ?? '') ?></textarea>
                                <div class="form-text">The response is visible to the customer in their complaint page.</div>
                                <button class="btn btn-outline-primary justify-self-start" type="submit">Save review</button>
                            </form>
                        </div>
                        <div class="col-lg-5">
                            <?php if ((bool) $complaint['is_restricted']): ?>
                                <form method="post" class="d-grid gap-2">
                                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                    <input type="hidden" name="complaint_id" value="<?= (int) $complaint['id'] ?>">
                                    <input type="hidden" name="action" value="lift_restriction">
                                    <p class="small text-muted mb-0">Lifting a restriction does not automatically make the technician available.</p>
                                    <button class="btn btn-warning" type="submit">Lift assignment restriction</button>
                                </form>
                            <?php else: ?>
                                <form method="post" class="d-grid gap-2">
                                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                    <input type="hidden" name="complaint_id" value="<?= (int) $complaint['id'] ?>">
                                    <input type="hidden" name="action" value="restrict">
                                    <label class="form-label mb-0" for="reason-<?= (int) $complaint['id'] ?>">Reason for restricting new assignments</label>
                                    <textarea class="form-control" id="reason-<?= (int) $complaint['id'] ?>"
                                              name="restriction_reason" rows="3" minlength="10" maxlength="500" required></textarea>
                                    <div class="form-text">This pauses new assignments, but preserves technician login and existing active jobs.</div>
                                    <button class="btn btn-danger" type="submit">Restrict new assignments</button>
                                </form>
                            <?php endif; ?>
                        </div>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</section>
<?php require __DIR__ . '/../includes/footer.php'; ?>
