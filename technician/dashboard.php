<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth_check.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/functions.php';

$technician = current_technician($pdo, false);

$summaryStatement = $pdo->prepare(
    "SELECT
        COUNT(*) AS assigned,
        COALESCE(SUM(status = 'pending'), 0) AS pending,
        COALESCE(SUM(status IN ('accepted', 'on_the_way', 'in_progress')), 0) AS active,
        COALESCE(SUM(status = 'completed'), 0) AS completed
     FROM bookings
     WHERE technician_id = :technician_id"
);
$summaryStatement->execute(['technician_id' => $technician['id']]);
$summary = $summaryStatement->fetch();

$identityApproved = $technician['identity_status'] === null || $technician['identity_status'] === 'approved';
$approved = $technician['approval_status'] === 'approved'
    && $technician['user_status'] === 'active'
    && $identityApproved;
$pageTitle = 'Technician Dashboard';
require __DIR__ . '/../includes/header.php';
?>
<section class="container py-5">
    <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-end gap-3 mb-4">
        <div>
            <p class="small text-uppercase text-primary fw-bold mb-1">Technician workspace</p>
            <h1 class="h2 mb-2">Welcome, <?= e($_SESSION['full_name'] ?? 'Technician') ?></h1>
            <p class="text-muted mb-0">Manage service requests and your availability.</p>
        </div>
        <?php if ($approved): ?>
            <a class="btn btn-primary" href="<?= e(APP_BASE_URL) ?>/technician/jobs.php">View my jobs</a>
        <?php endif; ?>
    </div>

    <?php if (!$identityApproved): ?>
        <div class="alert <?= $technician['identity_status'] === 'rejected' ? 'alert-warning' : 'alert-info' ?>" role="status">
            <?php if ($technician['identity_status'] === 'rejected'): ?>
                Your identity document was not approved. Review the reason and resubmit it before using job features.
            <?php else: ?>
                Your identity document is awaiting administrator review. Job features unlock after document approval and technician application approval.
            <?php endif; ?>
            <a class="alert-link" href="<?= e(APP_BASE_URL) ?>/account/verification.php">View verification status</a>
        </div>
    <?php endif; ?>

    <?php if ($technician['approval_status'] === 'pending'): ?>
        <div class="alert alert-info" role="status">
            Your technician application is awaiting administrator approval. You can update your profile in the meantime.
        </div>
    <?php elseif (!$approved): ?>
        <div class="alert alert-warning" role="status">
            Your technician application was not approved. Contact the administrator if you need more information.
        </div>
    <?php endif; ?>

    <div class="row g-3 mb-4">
        <div class="col-6 col-lg-3">
            <div class="dashboard-stat section-card p-3 h-100">
                <span class="text-muted small">Assigned requests</span>
                <strong class="d-block fs-3"><?= (int) $summary['assigned'] ?></strong>
            </div>
        </div>
        <div class="col-6 col-lg-3">
            <div class="dashboard-stat section-card p-3 h-100">
                <span class="text-muted small">Pending</span>
                <strong class="d-block fs-3"><?= (int) $summary['pending'] ?></strong>
            </div>
        </div>
        <div class="col-6 col-lg-3">
            <div class="dashboard-stat section-card p-3 h-100">
                <span class="text-muted small">Active jobs</span>
                <strong class="d-block fs-3"><?= (int) $summary['active'] ?></strong>
            </div>
        </div>
        <div class="col-6 col-lg-3">
            <div class="dashboard-stat section-card p-3 h-100">
                <span class="text-muted small">Completed</span>
                <strong class="d-block fs-3"><?= (int) $summary['completed'] ?></strong>
            </div>
        </div>
    </div>

    <div class="row g-3">
        <?php if ($approved): ?>
            <div class="col-md-6">
                <div class="section-card h-100 p-4">
                    <h2 class="h5">Availability</h2>
                    <?php if ((bool) $technician['is_restricted']): ?>
                        <div class="alert alert-warning">An administrator has restricted new assignments. Existing active jobs remain available to update.</div>
                    <?php endif; ?>
                    <p class="text-muted">Current status:
                        <strong class="<?= (bool) $technician['is_available'] ? 'text-success' : 'text-secondary' ?>">
                            <?= (bool) $technician['is_restricted']
                                ? 'Restricted from new assignments'
                                : ((bool) $technician['is_available'] ? 'Available' : 'Unavailable') ?>
                        </strong>
                    </p>
                    <a class="btn btn-outline-primary" href="<?= e(APP_BASE_URL) ?>/technician/availability.php">Manage availability</a>
                </div>
            </div>
        <?php endif; ?>
        <div class="col-md-6">
            <div class="section-card h-100 p-4">
                <h2 class="h5">Your profile</h2>
                <p class="text-muted">Keep your service categories, experience, and service area current.</p>
                <a class="btn btn-outline-primary" href="<?= e(APP_BASE_URL) ?>/technician/profile.php">Edit profile</a>
            </div>
        </div>
    </div>
</section>
<?php require __DIR__ . '/../includes/footer.php'; ?>
