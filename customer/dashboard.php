<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth_check.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/functions.php';

require_role('customer');
$identityDocument = get_identity_document($pdo, (int) $_SESSION['user_id']);
$identityApproved = $identityDocument === null || $identityDocument['status'] === 'approved';

$customerStatement = $pdo->prepare('SELECT id FROM customers WHERE user_id = :user_id LIMIT 1');
$customerStatement->execute(['user_id' => $_SESSION['user_id']]);
$customer = $customerStatement->fetch();
if (!$customer) {
    http_response_code(403);
    exit('A customer profile is required to view this dashboard.');
}

$summaryStatement = $pdo->prepare(
    "SELECT
        COUNT(*) AS total,
        COALESCE(SUM(status = 'pending'), 0) AS pending,
        COALESCE(SUM(status IN ('accepted', 'on_the_way', 'in_progress')), 0) AS active,
        COALESCE(SUM(status = 'completed'), 0) AS completed
     FROM bookings
     WHERE customer_id = :customer_id"
);
$summaryStatement->execute(['customer_id' => $customer['id']]);
$summary = $summaryStatement->fetch();

$recentStatement = $pdo->prepare(
    'SELECT b.id, b.status, b.preferred_datetime, c.name AS category_name,
            u.full_name AS technician_name
     FROM bookings AS b
     INNER JOIN technicians AS t ON t.id = b.technician_id
     INNER JOIN users AS u ON u.id = t.user_id
     INNER JOIN service_categories AS c ON c.id = b.category_id
     WHERE b.customer_id = :customer_id
     ORDER BY b.created_at DESC, b.id DESC
     LIMIT 5'
);
$recentStatement->execute(['customer_id' => $customer['id']]);
$recentBookings = $recentStatement->fetchAll();

$pageTitle = 'Customer Dashboard';
require __DIR__ . '/../includes/header.php';
?>
<section class="container py-5">
    <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-end gap-3 mb-4">
        <div>
            <p class="small text-uppercase text-primary fw-bold mb-1">Customer overview</p>
            <h1 class="h2 mb-2">Welcome, <?= e($_SESSION['full_name'] ?? 'Customer') ?></h1>
            <p class="text-muted mb-0">Manage service requests and find local professionals.</p>
        </div>
        <div class="d-flex flex-wrap gap-2">
            <?php if ($identityApproved): ?>
                <a class="btn btn-primary" href="<?= e(APP_BASE_URL) ?>/customer/book_service.php">Book a service</a>
            <?php else: ?>
                <a class="btn btn-warning" href="<?= e(APP_BASE_URL) ?>/account/verification.php">Check verification</a>
            <?php endif; ?>
            <a class="btn btn-outline-primary" href="<?= e(APP_BASE_URL) ?>/#technician-search-form">
                Find nearby technicians
            </a>
        </div>
    </div>

    <?php if (!$identityApproved): ?>
        <div class="alert <?= $identityDocument['status'] === 'rejected' ? 'alert-warning' : 'alert-info' ?>" role="status">
            <?php if ($identityDocument['status'] === 'rejected'): ?>
                Your identity document was not approved. Review the reason and resubmit it before booking.
            <?php else: ?>
                Your identity document is awaiting administrator review. You can sign in, but booking is available after approval.
            <?php endif; ?>
            <a class="alert-link" href="<?= e(APP_BASE_URL) ?>/account/verification.php">View verification status</a>
        </div>
    <?php endif; ?>

    <div class="row g-3 mb-4">
        <div class="col-6 col-lg-3">
            <div class="dashboard-stat section-card p-3 h-100">
                <span class="text-muted small">Total bookings</span>
                <strong class="d-block fs-3"><?= (int) $summary['total'] ?></strong>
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
                <span class="text-muted small">In progress</span>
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

    <div class="section-card p-4">
        <div class="d-flex justify-content-between align-items-center gap-3 mb-3">
            <h2 class="h5 mb-0">Recent bookings</h2>
            <a class="small fw-semibold" href="<?= e(APP_BASE_URL) ?>/customer/my_bookings.php">View all</a>
        </div>
        <?php if ($recentBookings === []): ?>
            <p class="text-muted mb-0">You have no bookings yet. Start by choosing a service category.</p>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table align-middle mb-0">
                    <thead>
                    <tr>
                        <th scope="col">Service</th>
                        <th scope="col">Technician</th>
                        <th scope="col">Preferred time</th>
                        <th scope="col">Status</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($recentBookings as $booking): ?>
                        <?php
                        $status = (string) $booking['status'];
                        $statusClass = match ($status) {
                            'pending' => 'text-bg-warning',
                            'accepted', 'in_progress' => 'text-bg-primary',
                            'on_the_way' => 'text-bg-info',
                            'completed' => 'text-bg-success',
                            'rejected' => 'text-bg-danger',
                            default => 'text-bg-secondary',
                        };
                        ?>
                        <tr>
                            <td><?= e($booking['category_name']) ?></td>
                            <td><?= e($booking['technician_name']) ?></td>
                            <td><?= e((new DateTimeImmutable($booking['preferred_datetime']))->format('M j, Y g:i A')) ?></td>
                            <td><span class="badge <?= e($statusClass) ?>"><?= e(ucwords(str_replace('_', ' ', $status))) ?></span></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>

    <div class="d-flex flex-wrap gap-2 mt-4">
        <a class="btn btn-outline-primary" href="<?= e(APP_BASE_URL) ?>/customer/profile.php">Update profile</a>
        <a class="btn btn-outline-secondary" href="<?= e(APP_BASE_URL) ?>/">Browse technicians</a>
    </div>
</section>
<?php require __DIR__ . '/../includes/footer.php'; ?>
