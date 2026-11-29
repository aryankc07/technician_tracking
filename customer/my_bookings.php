<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth_check.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/functions.php';

require_role('customer');

$customerStatement = $pdo->prepare('SELECT id FROM customers WHERE user_id = :user_id LIMIT 1');
$customerStatement->execute(['user_id' => $_SESSION['user_id']]);
$customer = $customerStatement->fetch();
if (!$customer) {
    http_response_code(403);
    exit('A customer profile is required to view bookings.');
}

$errors = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfValue = $_POST['csrf_token'] ?? null;
    $csrfToken = is_string($csrfValue) ? $csrfValue : null;
    $bookingValue = $_POST['booking_id'] ?? null;
    $bookingId = is_string($bookingValue)
        ? filter_var($bookingValue, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
        : false;

    if (!verify_csrf_token($csrfToken)) {
        http_response_code(419);
        $errors[] = 'Your form session expired. Reload the page and try again.';
    } elseif ($bookingId === false) {
        $errors[] = 'Choose a valid booking to cancel.';
    } else {
        try {
            $pdo->beginTransaction();
            $cancel = $pdo->prepare(
                "UPDATE bookings
                 SET status = 'cancelled'
                 WHERE id = :booking_id
                   AND customer_id = :customer_id
                   AND status = 'pending'"
            );
            $cancel->execute([
                'booking_id' => $bookingId,
                'customer_id' => $customer['id'],
            ]);

            if ($cancel->rowCount() === 1) {
                $technicianUser = $pdo->prepare(
                    'SELECT u.id
                     FROM bookings AS b
                     INNER JOIN technicians AS t ON t.id = b.technician_id
                     INNER JOIN users AS u ON u.id = t.user_id
                     WHERE b.id = :booking_id'
                );
                $technicianUser->execute(['booking_id' => $bookingId]);
                $technicianUserId = $technicianUser->fetchColumn();
                if ($technicianUserId === false) {
                    throw new RuntimeException('The assigned technician account could not be found.');
                }

                add_notification(
                    $pdo,
                    (int) $technicianUserId,
                    'Booking cancelled',
                    'The customer cancelled booking #' . $bookingId . '.',
                    '/technician/job_details.php?id=' . $bookingId
                );
                $pdo->commit();
                header('Location: ' . APP_BASE_URL . '/customer/my_bookings.php?cancelled=1');
                exit;
            }

            $pdo->rollBack();
            $errors[] = 'Only your pending bookings can be cancelled. The booking may have changed status.';
        } catch (PDOException $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }
}

$bookingsStatement = $pdo->prepare(
    'SELECT b.id, b.problem_description, b.completion_note, b.service_address, b.preferred_datetime, b.status, b.created_at,
            r.rating AS review_rating, complaint.id AS complaint_id,
            complaint.status AS complaint_status,
            c.name AS category_name, u.full_name AS technician_name
     FROM bookings AS b
     INNER JOIN technicians AS t ON t.id = b.technician_id
     INNER JOIN users AS u ON u.id = t.user_id
     INNER JOIN service_categories AS c ON c.id = b.category_id
     LEFT JOIN reviews AS r ON r.booking_id = b.id
     LEFT JOIN complaints AS complaint ON complaint.booking_id = b.id
     WHERE b.customer_id = :customer_id
     ORDER BY b.created_at DESC, b.id DESC'
);
$bookingsStatement->execute(['customer_id' => $customer['id']]);
$bookings = $bookingsStatement->fetchAll();

$statusClasses = [
    'pending' => 'text-bg-warning',
    'accepted' => 'text-bg-primary',
    'rejected' => 'text-bg-danger',
    'on_the_way' => 'text-bg-info',
    'in_progress' => 'text-bg-primary',
    'completed' => 'text-bg-success',
    'cancelled' => 'text-bg-secondary',
];
$notice = match ($_GET['booked'] ?? '') {
    '1' => 'Your booking request was submitted and is pending technician review.',
    default => (($_GET['cancelled'] ?? '') === '1' ? 'The pending booking was cancelled.' : ''),
};

$pageTitle = 'My Bookings';
require __DIR__ . '/../includes/header.php';
?>
<section class="container py-5">
    <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-end gap-3 mb-4">
        <div>
            <p class="small text-uppercase text-primary fw-bold mb-1">Customer account</p>
            <h1 class="h2 mb-1">My bookings</h1>
            <p class="text-muted mb-0">Review service requests and their latest status.</p>
        </div>
        <a class="btn btn-primary" href="<?= e(APP_BASE_URL) ?>/customer/book_service.php">Book a service</a>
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

    <?php if ($bookings === []): ?>
        <div class="section-card p-5 text-center">
            <h2 class="h5">No bookings yet</h2>
            <p class="text-muted">Browse technicians and send your first service request.</p>
            <a class="btn btn-primary" href="<?= e(APP_BASE_URL) ?>/">Find a technician</a>
        </div>
    <?php else: ?>
        <div class="row g-3">
            <?php foreach ($bookings as $booking): ?>
                <?php
                $status = (string) $booking['status'];
                $statusLabel = ucwords(str_replace('_', ' ', $status));
                $statusClass = $statusClasses[$status] ?? 'text-bg-secondary';
                $preferredDate = new DateTimeImmutable($booking['preferred_datetime']);
                ?>
                <div class="col-12">
                    <article class="section-card p-4">
                        <div class="d-flex flex-column flex-lg-row justify-content-between gap-3">
                            <div>
                                <div class="d-flex flex-wrap gap-2 align-items-center mb-2">
                                    <h2 class="h5 mb-0"><?= e($booking['category_name']) ?></h2>
                                    <span class="badge <?= e($statusClass) ?>"><?= e($statusLabel) ?></span>
                                    <span class="small text-muted">Booking #<?= (int) $booking['id'] ?></span>
                                </div>
                                <p class="mb-2"><?= e($booking['problem_description']) ?></p>
                                <?php if ($status === 'completed' && $booking['completion_note'] !== null): ?>
                                    <div class="alert alert-light border mt-3 mb-3">
                                        <strong class="d-block mb-1">Technician completion and charge note</strong>
                                        <?= nl2br(e($booking['completion_note'])) ?>
                                    </div>
                                <?php endif; ?>
                                <dl class="row small mb-0">
                                    <dt class="col-sm-3">Technician</dt>
                                    <dd class="col-sm-9"><?= e($booking['technician_name']) ?></dd>
                                    <dt class="col-sm-3">Service address</dt>
                                    <dd class="col-sm-9"><?= e($booking['service_address']) ?></dd>
                                    <dt class="col-sm-3">Preferred time</dt>
                                    <dd class="col-sm-9">
                                        <time datetime="<?= e($preferredDate->format(DateTimeInterface::ATOM)) ?>">
                                            <?= e($preferredDate->format('M j, Y g:i A')) ?>
                                        </time>
                                    </dd>
                                </dl>
                            </div>
                            <div class="d-flex flex-lg-column gap-2 align-self-lg-start">
                                <?php if ($status === 'pending'): ?>
                                    <form method="post" action="<?= e(APP_BASE_URL) ?>/customer/my_bookings.php"
                                          onsubmit="return confirm('Cancel this pending booking?');">
                                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                        <input type="hidden" name="booking_id" value="<?= (int) $booking['id'] ?>">
                                        <button class="btn btn-outline-danger" type="submit">Cancel request</button>
                                    </form>
                                <?php elseif (in_array($status, ['on_the_way', 'in_progress'], true)): ?>
                                    <a class="btn btn-outline-primary" href="<?= e(APP_BASE_URL) ?>/customer/track.php?booking_id=<?= (int) $booking['id'] ?>">
                                        Track technician
                                    </a>
                                <?php elseif ($status === 'completed'): ?>
                                    <a class="btn btn-outline-primary" href="<?= e(APP_BASE_URL) ?>/customer/review.php?booking_id=<?= (int) $booking['id'] ?>">
                                        <?= $booking['review_rating'] === null ? 'Leave a review' : 'View review' ?>
                                    </a>
                                <?php endif; ?>
                                <?php if (in_array($status, ['accepted', 'on_the_way', 'in_progress', 'completed'], true)): ?>
                                    <a class="btn btn-outline-danger" href="<?= e(APP_BASE_URL) ?>/customer/complaint.php?booking_id=<?= (int) $booking['id'] ?>">
                                        <?= $booking['complaint_id'] === null ? 'Report an issue' : 'View complaint' ?>
                                    </a>
                                <?php endif; ?>
                            </div>
                        </div>
                    </article>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</section>
<?php require __DIR__ . '/../includes/footer.php'; ?>
