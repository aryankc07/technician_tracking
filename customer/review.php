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
    exit('A customer profile is required to review a service.');
}

$bookingValue = $_SERVER['REQUEST_METHOD'] === 'POST'
    ? ($_POST['booking_id'] ?? null)
    : ($_GET['booking_id'] ?? null);
$bookingId = is_string($bookingValue)
    ? filter_var($bookingValue, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
    : false;
if ($bookingId === false) {
    http_response_code(400);
    exit('A valid booking ID is required.');
}

$errors = [];
$ratingValue = '';
$comment = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfValue = $_POST['csrf_token'] ?? null;
    $csrfToken = is_string($csrfValue) ? $csrfValue : null;
    $ratingValue = is_string($_POST['rating'] ?? null) ? trim($_POST['rating']) : '';
    $comment = is_string($_POST['comment'] ?? null) ? trim($_POST['comment']) : '';
    $rating = filter_var($ratingValue, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 5]]);

    if (!verify_csrf_token($csrfToken)) {
        http_response_code(419);
        $errors[] = 'Your form session expired. Reload the page and try again.';
    }
    if ($rating === false) {
        $errors[] = 'Choose a rating from 1 to 5.';
    }
    if (strlen($comment) > 2000) {
        $errors[] = 'Keep your review comment within 2,000 characters.';
    }

    if ($errors === []) {
        try {
            $pdo->beginTransaction();
            $lockBooking = $pdo->prepare(
                'SELECT b.status, b.technician_id, technician_user.id AS technician_user_id
                 FROM bookings AS b
                 INNER JOIN technicians AS t ON t.id = b.technician_id
                 INNER JOIN users AS technician_user ON technician_user.id = t.user_id
                 WHERE b.id = :booking_id AND b.customer_id = :customer_id
                 FOR UPDATE'
            );
            $lockBooking->execute([
                'booking_id' => $bookingId,
                'customer_id' => $customer['id'],
            ]);
            $lockedBooking = $lockBooking->fetch();

            if (!$lockedBooking) {
                $pdo->rollBack();
                http_response_code(404);
                exit('This booking was not found in your account.');
            }
            if ($lockedBooking['status'] !== 'completed') {
                $pdo->rollBack();
                http_response_code(409);
                $errors[] = 'A review can be submitted after the service is completed.';
            } else {
                $existingReview = $pdo->prepare(
                    'SELECT id FROM reviews WHERE booking_id = :booking_id LIMIT 1'
                );
                $existingReview->execute(['booking_id' => $bookingId]);

                if ($existingReview->fetch()) {
                    $pdo->rollBack();
                    $errors[] = 'A review has already been submitted for this booking.';
                } else {
                    $insertReview = $pdo->prepare(
                        'INSERT INTO reviews (booking_id, customer_id, technician_id, rating, comment)
                         VALUES (:booking_id, :customer_id, :technician_id, :rating, :comment)'
                    );
                    $insertReview->execute([
                        'booking_id' => $bookingId,
                        'customer_id' => $customer['id'],
                        'technician_id' => $lockedBooking['technician_id'],
                        'rating' => $rating,
                        'comment' => $comment === '' ? null : $comment,
                    ]);

                    $updateRating = $pdo->prepare(
                        'UPDATE technicians
                         SET avg_rating = (
                             SELECT COALESCE(AVG(rating), 0)
                             FROM reviews
                             WHERE technician_id = :rating_technician_id
                         )
                         WHERE id = :technician_id'
                    );
                    $updateRating->execute([
                        'rating_technician_id' => $lockedBooking['technician_id'],
                        'technician_id' => $lockedBooking['technician_id'],
                    ]);

                    add_notification(
                        $pdo,
                        (int) $lockedBooking['technician_user_id'],
                        'New customer review',
                        'A customer left a ' . $rating . '-star review for booking #' . $bookingId . '.',
                        '/technician/history.php'
                    );
                    $pdo->commit();
                    header(
                        'Location: ' . APP_BASE_URL . '/customer/review.php?booking_id='
                        . $bookingId . '&submitted=1'
                    );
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

$bookingStatement = $pdo->prepare(
    'SELECT b.id, b.status, c.name AS category_name, u.full_name AS technician_name,
            r.rating, r.comment, r.created_at AS review_created_at
     FROM bookings AS b
     INNER JOIN technicians AS t ON t.id = b.technician_id
     INNER JOIN users AS u ON u.id = t.user_id
     INNER JOIN service_categories AS c ON c.id = b.category_id
     LEFT JOIN reviews AS r ON r.booking_id = b.id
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
if ($booking['status'] !== 'completed') {
    http_response_code(409);
    exit('A review can be submitted after the service is completed.');
}

$pageTitle = 'Review Service';
require __DIR__ . '/../includes/header.php';
?>
<section class="container py-5">
    <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-end gap-3 mb-4">
        <div>
            <p class="small text-uppercase text-primary fw-bold mb-1">Customer feedback · Booking #<?= (int) $booking['id'] ?></p>
            <h1 class="h2 mb-1">Review your service</h1>
            <p class="text-muted mb-0"><?= e($booking['category_name']) ?> with <?= e($booking['technician_name']) ?></p>
        </div>
        <a class="btn btn-outline-secondary" href="<?= e(APP_BASE_URL) ?>/customer/my_bookings.php">Back to bookings</a>
    </div>

    <?php if (($_GET['submitted'] ?? '') === '1'): ?>
        <div class="alert alert-success" role="status">Thank you. Your review was submitted and the technician's average rating was updated.</div>
    <?php endif; ?>
    <?php if ($errors !== []): ?>
        <div class="alert alert-danger" role="alert">
            <?php foreach ($errors as $message): ?>
                <p class="mb-0"><?= e($message) ?></p>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <div class="section-card p-4">
        <?php if ($booking['rating'] !== null): ?>
            <?php
            $savedRating = (int) $booking['rating'];
            $reviewDate = new DateTimeImmutable($booking['review_created_at']);
            ?>
            <h2 class="h5">Your submitted review</h2>
            <p class="review-stars mb-2" role="img" aria-label="<?= $savedRating ?> out of 5 stars">
                <?= str_repeat('&#9733;', $savedRating) ?><?= str_repeat('&#9734;', 5 - $savedRating) ?>
            </p>
            <p class="mb-2"><?= $booking['comment'] === null || $booking['comment'] === ''
                    ? 'No written comment was added.'
                    : nl2br(e($booking['comment'])) ?></p>
            <p class="small text-muted mb-0">Submitted <?= e($reviewDate->format('M j, Y g:i A')) ?></p>
        <?php else: ?>
            <h2 class="h5">How was the service?</h2>
            <p class="text-muted">Your rating helps other customers choose a technician.</p>
            <form method="post" action="<?= e(APP_BASE_URL) ?>/customer/review.php?booking_id=<?= (int) $booking['id'] ?>">
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="booking_id" value="<?= (int) $booking['id'] ?>">
                <fieldset class="mb-3">
                    <legend class="form-label">Rating</legend>
                    <p id="rating-help" class="form-text">Tap a star to choose your rating. Use the arrow keys to change it.</p>
                    <div class="star-rating" role="radiogroup" aria-describedby="rating-help">
                        <?php for ($value = 5; $value >= 1; $value--): ?>
                            <input class="star-rating-input" id="rating-<?= $value ?>" name="rating" type="radio"
                                   value="<?= $value ?>" aria-label="<?= $value ?> star<?= $value === 1 ? '' : 's' ?>"
                                   <?= $value === 5 ? 'required' : '' ?>
                                   <?= $ratingValue === (string) $value ? 'checked' : '' ?>>
                            <label for="rating-<?= $value ?>" title="<?= $value ?> star<?= $value === 1 ? '' : 's' ?>">
                                <span aria-hidden="true">&#9733;</span>
                            </label>
                        <?php endfor; ?>
                    </div>
                </fieldset>
                <div class="mb-3">
                    <label class="form-label" for="comment">Comment <span class="text-muted">(optional)</span></label>
                    <textarea class="form-control" id="comment" name="comment" rows="4" maxlength="2000"><?= e($comment) ?></textarea>
                </div>
                <button class="btn btn-primary" type="submit">Submit review</button>
            </form>
        <?php endif; ?>
    </div>
</section>
<?php require __DIR__ . '/../includes/footer.php'; ?>
