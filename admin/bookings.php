<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth_check.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/functions.php';

require_active_admin($pdo);

$statuses = ['pending', 'accepted', 'rejected', 'on_the_way', 'in_progress', 'completed', 'cancelled'];
$statusValue = $_GET['status'] ?? 'all';
$statusFilter = is_string($statusValue) && (in_array($statusValue, $statuses, true) || $statusValue === 'all')
    ? $statusValue
    : 'all';
$bookingIdValue = $_GET['booking_id'] ?? '';
$bookingIdText = is_string($bookingIdValue) ? trim($bookingIdValue) : '';
$bookingId = $bookingIdText === ''
    ? null
    : filter_var($bookingIdText, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$errors = [];
if ($bookingId === false) {
    $errors[] = 'Enter a valid booking ID.';
    $bookingId = null;
}

$pageValue = $_GET['page'] ?? '1';
$pageNumber = is_string($pageValue)
    ? filter_var($pageValue, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
    : false;
$pageNumber = $pageNumber === false ? 1 : min(100000, (int) $pageNumber);
$pageSize = 50;
$conditions = [];
$parameters = [];
if ($statusFilter !== 'all') {
    $conditions[] = 'b.status = :status';
    $parameters['status'] = $statusFilter;
}
if ($bookingId !== null) {
    $conditions[] = 'b.id = :booking_id';
    $parameters['booking_id'] = $bookingId;
}
$whereSql = $conditions === [] ? '' : ' WHERE ' . implode(' AND ', $conditions);
$countStatement = $pdo->prepare('SELECT COUNT(*) FROM bookings AS b' . $whereSql);
$countStatement->execute($parameters);
$totalBookings = (int) $countStatement->fetchColumn();
$pageCount = max(1, (int) ceil($totalBookings / $pageSize));
$pageNumber = min($pageNumber, $pageCount);
$offset = ($pageNumber - 1) * $pageSize;
$bookingsStatement = $pdo->prepare(
    'SELECT b.id, b.problem_description, b.service_address, b.preferred_datetime, b.status, b.created_at,
            c.name AS category_name, customer_user.full_name AS customer_name,
            technician_user.full_name AS technician_name
     FROM bookings AS b
     INNER JOIN customers AS customer ON customer.id = b.customer_id
     INNER JOIN users AS customer_user ON customer_user.id = customer.user_id
     INNER JOIN technicians AS t ON t.id = b.technician_id
     INNER JOIN users AS technician_user ON technician_user.id = t.user_id
     INNER JOIN service_categories AS c ON c.id = b.category_id'
    . $whereSql
    . ' ORDER BY b.created_at DESC, b.id DESC LIMIT ' . $pageSize . ' OFFSET ' . $offset
);
$bookingsStatement->execute($parameters);
$bookings = $bookingsStatement->fetchAll();
$pageTitle = 'Manage Bookings';
require __DIR__ . '/../includes/header.php';
?>
<section class="container py-5">
    <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-end gap-3 mb-4">
        <div>
            <p class="small text-uppercase text-primary fw-bold mb-1">Administration</p>
            <h1 class="h2 mb-1">Bookings</h1>
            <p class="text-muted mb-0">Search service requests and review customer, technician, and status details.</p>
        </div>
        <a class="btn btn-outline-secondary" href="<?= e(APP_BASE_URL) ?>/admin/dashboard.php">Back to dashboard</a>
    </div>

    <?php if ($errors !== []): ?>
        <div class="alert alert-danger" role="alert">
            <?php foreach ($errors as $message): ?>
                <p class="mb-0"><?= e($message) ?></p>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <form method="get" class="section-card p-3 mb-3 row g-2 align-items-end">
        <div class="col-sm-5 col-lg-3">
            <label class="form-label mb-1" for="booking-id">Booking ID</label>
            <input class="form-control" id="booking-id" name="booking_id" type="number" min="1"
                   value="<?= e($bookingIdText) ?>">
        </div>
        <div class="col-sm-5 col-lg-3">
            <label class="form-label mb-1" for="booking-status">Status</label>
            <select class="form-select" id="booking-status" name="status">
                <option value="all" <?= $statusFilter === 'all' ? 'selected' : '' ?>>All statuses</option>
                <?php foreach ($statuses as $status): ?>
                    <option value="<?= e($status) ?>" <?= $statusFilter === $status ? 'selected' : '' ?>>
                        <?= e(ucwords(str_replace('_', ' ', $status))) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-sm-2">
            <button class="btn btn-primary" type="submit">Search</button>
        </div>
    </form>

    <div class="section-card p-3 p-lg-4">
        <p class="small text-muted"><?= $totalBookings ?> booking<?= $totalBookings === 1 ? '' : 's' ?> found</p>
        <?php if ($bookings === []): ?>
            <p class="text-muted mb-0">No bookings match these filters.</p>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table align-middle">
                    <thead>
                    <tr>
                        <th scope="col">Booking</th>
                        <th scope="col">Customer / technician</th>
                        <th scope="col">Service request</th>
                        <th scope="col">Preferred time</th>
                        <th scope="col">Status</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($bookings as $booking): ?>
                        <?php
                        $statusClass = match ($booking['status']) {
                            'pending' => 'text-bg-warning',
                            'accepted', 'in_progress' => 'text-bg-primary',
                            'on_the_way' => 'text-bg-info',
                            'completed' => 'text-bg-success',
                            'rejected' => 'text-bg-danger',
                            default => 'text-bg-secondary',
                        };
                        ?>
                        <tr>
                            <td>
                                <strong>#<?= (int) $booking['id'] ?></strong><br>
                                <span class="small text-muted"><?= e($booking['category_name']) ?></span>
                            </td>
                            <td>
                                <span class="d-block"><?= e($booking['customer_name']) ?></span>
                                <span class="small text-muted">Tech: <?= e($booking['technician_name']) ?></span>
                            </td>
                            <td>
                                <span class="d-block"><?= e($booking['problem_description']) ?></span>
                                <span class="small text-muted"><?= e($booking['service_address']) ?></span>
                            </td>
                            <td><?= e((new DateTimeImmutable($booking['preferred_datetime']))->format('M j, Y g:i A')) ?></td>
                            <td><span class="badge <?= e($statusClass) ?>"><?= e(ucwords(str_replace('_', ' ', $booking['status']))) ?></span></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php if ($pageCount > 1): ?>
                <nav aria-label="Booking pages" class="d-flex justify-content-between align-items-center">
                    <?php if ($pageNumber > 1): ?>
                        <a class="btn btn-outline-primary btn-sm"
                           href="<?= e(APP_BASE_URL) ?>/admin/bookings.php?<?= e(http_build_query([
                               'status' => $statusFilter,
                               'booking_id' => $bookingIdText,
                               'page' => $pageNumber - 1,
                           ])) ?>">Previous</a>
                    <?php else: ?>
                        <span></span>
                    <?php endif; ?>
                    <span class="small text-muted">Page <?= $pageNumber ?> of <?= $pageCount ?></span>
                    <?php if ($pageNumber < $pageCount): ?>
                        <a class="btn btn-outline-primary btn-sm"
                           href="<?= e(APP_BASE_URL) ?>/admin/bookings.php?<?= e(http_build_query([
                               'status' => $statusFilter,
                               'booking_id' => $bookingIdText,
                               'page' => $pageNumber + 1,
                           ])) ?>">Next</a>
                    <?php else: ?>
                        <span></span>
                    <?php endif; ?>
                </nav>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</section>
<?php require __DIR__ . '/../includes/footer.php'; ?>
