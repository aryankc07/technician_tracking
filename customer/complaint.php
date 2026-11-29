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
    exit('A customer profile is required to submit a complaint.');
}

$bookingValue = $_GET['booking_id'] ?? $_POST['booking_id'] ?? null;
$bookingId = is_string($bookingValue)
    ? filter_var($bookingValue, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
    : false;
if ($bookingId === false) {
    http_response_code(400);
    exit('A valid booking is required.');
}

$errors = [];
$values = ['subject' => '', 'description' => ''];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    foreach (array_keys($values) as $field) {
        $input = $_POST[$field] ?? null;
        $values[$field] = is_string($input) ? trim($input) : '';
    }

    $csrfValue = $_POST['csrf_token'] ?? null;
    $csrfToken = is_string($csrfValue) ? $csrfValue : null;
    if (!verify_csrf_token($csrfToken)) {
        http_response_code(419);
        $errors[] = 'Your form session expired. Reload the page and try again.';
    }
    if (strlen($values['subject']) < 5 || strlen($values['subject']) > 150) {
        $errors[] = 'The subject must be between 5 and 150 characters.';
    }
    if (strlen($values['description']) < 20 || strlen($values['description']) > 5000) {
        $errors[] = 'Describe the issue in 20 to 5000 characters.';
    }

    if ($errors === []) {
        try {
            $pdo->beginTransaction();
            $bookingStatement = $pdo->prepare(
                'SELECT b.id, b.technician_id, b.status
                 FROM bookings AS b
                 WHERE b.id = :booking_id AND b.customer_id = :customer_id
                 FOR UPDATE'
            );
            $bookingStatement->execute([
                'booking_id' => $bookingId,
                'customer_id' => $customer['id'],
            ]);
            $booking = $bookingStatement->fetch();
            if (!$booking) {
                $pdo->rollBack();
                http_response_code(404);
                $errors[] = 'This booking was not found in your account.';
            } elseif (!in_array($booking['status'], ['accepted', 'on_the_way', 'in_progress', 'completed'], true)) {
                $pdo->rollBack();
                $errors[] = 'A complaint can be submitted after the technician accepts the booking.';
            } else {
                $existingComplaint = $pdo->prepare('SELECT id FROM complaints WHERE booking_id = :booking_id LIMIT 1');
                $existingComplaint->execute(['booking_id' => $bookingId]);
                if ($existingComplaint->fetchColumn() !== false) {
                    $pdo->rollBack();
                    $errors[] = 'A complaint has already been submitted for this booking.';
                } else {
                    $insertComplaint = $pdo->prepare(
                        'INSERT INTO complaints (booking_id, customer_id, technician_id, subject, description)
                         VALUES (:booking_id, :customer_id, :technician_id, :subject, :description)'
                    );
                    $insertComplaint->execute([
                        'booking_id' => $bookingId,
                        'customer_id' => $customer['id'],
                        'technician_id' => $booking['technician_id'],
                        'subject' => $values['subject'],
                        'description' => $values['description'],
                    ]);
                    $complaintId = (int) $pdo->lastInsertId();

                    $admins = $pdo->query(
                        "SELECT id FROM users WHERE role = 'admin' AND status = 'active' ORDER BY id"
                    )->fetchAll(PDO::FETCH_COLUMN);
                    if ($admins === []) {
                        throw new RuntimeException('No active administrator account is available to receive the complaint.');
                    }
                    foreach ($admins as $adminId) {
                        add_notification(
                            $pdo,
                            (int) $adminId,
                            'New customer complaint',
                            'A customer filed a complaint for booking #' . $bookingId . '. Review it in the admin panel.',
                            '/admin/complaints.php?complaint_id=' . $complaintId
                        );
                    }

                    $pdo->commit();
                    header('Location: ' . APP_BASE_URL . '/customer/complaint.php?booking_id=' . $bookingId . '&submitted=1');
                    exit;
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

$bookingStatement = $pdo->prepare(
    'SELECT b.id, b.status, b.technician_id, c.name AS category_name,
            technician_user.full_name AS technician_name
     FROM bookings AS b
     INNER JOIN technicians AS technician ON technician.id = b.technician_id
     INNER JOIN users AS technician_user ON technician_user.id = technician.user_id
     INNER JOIN service_categories AS c ON c.id = b.category_id
     WHERE b.id = :booking_id AND b.customer_id = :customer_id
     LIMIT 1'
);
$bookingStatement->execute([
    'booking_id' => $bookingId,
    'customer_id' => $customer['id'],
]);
$booking = $bookingStatement->fetch();
if (!$booking) {
    http_response_code(404);
    exit('This booking was not found in your account.');
}

$complaintStatement = $pdo->prepare(
    'SELECT id, subject, description, status, admin_notes, created_at, updated_at
     FROM complaints
     WHERE booking_id = :booking_id AND customer_id = :customer_id
     LIMIT 1'
);
$complaintStatement->execute([
    'booking_id' => $bookingId,
    'customer_id' => $customer['id'],
]);
$complaint = $complaintStatement->fetch() ?: null;
$eligibleStatus = in_array($booking['status'], ['accepted', 'on_the_way', 'in_progress', 'completed'], true);
$statusLabels = [
    'open' => 'Open',
    'under_review' => 'Under review',
    'resolved' => 'Resolved',
    'dismissed' => 'Dismissed',
];
$notice = ($_GET['submitted'] ?? '') === '1' ? 'Your complaint was submitted. An administrator has been notified.' : '';

$pageTitle = 'Report a Service Issue';
require __DIR__ . '/../includes/header.php';
?>
<section class="container py-5">
    <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-end gap-3 mb-4">
        <div>
            <p class="small text-uppercase text-primary fw-bold mb-1">Customer support · Booking #<?= (int) $booking['id'] ?></p>
            <h1 class="h2 mb-1">Report a service issue</h1>
            <p class="text-muted mb-0"><?= e($booking['category_name']) ?> with <?= e($booking['technician_name']) ?></p>
        </div>
        <a class="btn btn-outline-secondary" href="<?= e(APP_BASE_URL) ?>/customer/my_bookings.php">Back to my bookings</a>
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

    <?php if ($complaint !== null): ?>
        <article class="section-card p-4">
            <div class="d-flex flex-wrap justify-content-between gap-2">
                <h2 class="h5 mb-0"><?= e($complaint['subject']) ?></h2>
                <span class="badge text-bg-primary"><?= e($statusLabels[$complaint['status']] ?? $complaint['status']) ?></span>
            </div>
            <p class="small text-muted mt-2">Submitted <?= e((new DateTimeImmutable($complaint['created_at']))->format('M j, Y g:i A')) ?></p>
            <p class="mb-3"><?= nl2br(e($complaint['description'])) ?></p>
            <?php if ($complaint['admin_notes'] !== null && $complaint['admin_notes'] !== ''): ?>
                <div class="border-top pt-3">
                    <h3 class="h6">Administrator response</h3>
                    <p class="mb-0"><?= nl2br(e($complaint['admin_notes'])) ?></p>
                </div>
            <?php endif; ?>
        </article>
    <?php elseif (!$eligibleStatus): ?>
        <div class="alert alert-info">You can report an issue after the technician accepts your booking.</div>
    <?php else: ?>
        <form method="post" class="section-card p-4">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="booking_id" value="<?= (int) $booking['id'] ?>">
            <div class="mb-3">
                <label class="form-label" for="subject">Subject</label>
                <input class="form-control" id="subject" name="subject" minlength="5" maxlength="150" required
                       value="<?= e($values['subject']) ?>" placeholder="Briefly summarize the issue">
            </div>
            <div class="mb-3">
                <label class="form-label" for="description">What happened?</label>
                <textarea class="form-control" id="description" name="description" rows="6" minlength="20"
                          maxlength="5000" required><?= e($values['description']) ?></textarea>
                <div class="form-text">Include enough detail for an administrator to review the service fairly.</div>
            </div>
            <button class="btn btn-danger" type="submit">Submit complaint</button>
        </form>
    <?php endif; ?>
</section>
<?php require __DIR__ . '/../includes/footer.php'; ?>
