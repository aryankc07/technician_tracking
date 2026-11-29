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
    $reviewValue = $_POST['review_id'] ?? null;
    $reviewId = is_string($reviewValue)
        ? filter_var($reviewValue, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
        : false;

    if (!verify_csrf_token($csrfToken)) {
        http_response_code(419);
        $errors[] = 'Your form session expired. Reload the page and try again.';
    } elseif ($reviewId === false) {
        $errors[] = 'Choose a valid review.';
    } else {
        try {
            $pdo->beginTransaction();
            $lockReview = $pdo->prepare(
                'SELECT r.id, r.technician_id
                 FROM reviews AS r
                 WHERE r.id = :review_id
                 FOR UPDATE'
            );
            $lockReview->execute(['review_id' => $reviewId]);
            $review = $lockReview->fetch();
            if (!$review) {
                $pdo->rollBack();
                http_response_code(404);
                $errors[] = 'Review not found.';
            } else {
                $deleteReview = $pdo->prepare('DELETE FROM reviews WHERE id = :review_id');
                $deleteReview->execute(['review_id' => $reviewId]);
                if ($deleteReview->rowCount() !== 1) {
                    $pdo->rollBack();
                    $errors[] = 'The review changed before it could be removed.';
                } else {
                    $recalculate = $pdo->prepare(
                        'UPDATE technicians
                         SET avg_rating = (
                             SELECT COALESCE(AVG(rating), 0)
                             FROM reviews
                             WHERE technician_id = :rating_technician_id
                         )
                         WHERE id = :technician_id'
                    );
                    $recalculate->execute([
                        'rating_technician_id' => $review['technician_id'],
                        'technician_id' => $review['technician_id'],
                    ]);
                    $pdo->commit();
                    header('Location: ' . APP_BASE_URL . '/admin/reviews.php?removed=1');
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

$pageSize = 50;
$pageValue = $_GET['page'] ?? '1';
$pageNumber = is_string($pageValue)
    ? filter_var($pageValue, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
    : false;
$pageNumber = $pageNumber === false ? 1 : min(100000, (int) $pageNumber);
$totalReviews = (int) $pdo->query('SELECT COUNT(*) FROM reviews')->fetchColumn();
$pageCount = max(1, (int) ceil($totalReviews / $pageSize));
$pageNumber = min($pageNumber, $pageCount);
$offset = ($pageNumber - 1) * $pageSize;
$reviewsStatement = $pdo->query(
    'SELECT r.id, r.booking_id, r.rating, r.comment, r.created_at,
            customer_user.full_name AS customer_name, technician_user.full_name AS technician_name,
            c.name AS category_name
     FROM reviews AS r
     INNER JOIN customers AS customer ON customer.id = r.customer_id
     INNER JOIN users AS customer_user ON customer_user.id = customer.user_id
     INNER JOIN technicians AS t ON t.id = r.technician_id
     INNER JOIN users AS technician_user ON technician_user.id = t.user_id
     INNER JOIN bookings AS b ON b.id = r.booking_id
     INNER JOIN service_categories AS c ON c.id = b.category_id
     ORDER BY r.created_at DESC, r.id DESC
     LIMIT ' . $pageSize . ' OFFSET ' . $offset
);
$reviews = $reviewsStatement->fetchAll();
$notice = ($_GET['removed'] ?? '') === '1' ? 'Review removed and technician rating recalculated.' : '';
$pageTitle = 'Manage Reviews';
require __DIR__ . '/../includes/header.php';
?>
<section class="container py-5">
    <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-end gap-3 mb-4">
        <div>
            <p class="small text-uppercase text-primary fw-bold mb-1">Administration</p>
            <h1 class="h2 mb-1">Reviews</h1>
            <p class="text-muted mb-0">Moderate customer feedback. Removing a review recalculates its technician's rating.</p>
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

    <div class="section-card p-3 p-lg-4">
        <p class="small text-muted"><?= $totalReviews ?> review<?= $totalReviews === 1 ? '' : 's' ?></p>
        <?php if ($reviews === []): ?>
            <p class="text-muted mb-0">There are no reviews to display.</p>
        <?php else: ?>
            <div class="row g-3">
                <?php foreach ($reviews as $review): ?>
                    <?php $createdAt = new DateTimeImmutable($review['created_at']); ?>
                    <div class="col-12">
                        <article class="border rounded-3 p-3">
                            <div class="d-flex flex-column flex-lg-row justify-content-between gap-3">
                                <div>
                                    <div class="d-flex flex-wrap gap-2 align-items-center">
                                        <h2 class="h6 mb-0"><?= e($review['category_name']) ?> · Booking #<?= (int) $review['booking_id'] ?></h2>
                                        <span class="review-stars" role="img" aria-label="<?= (int) $review['rating'] ?> out of 5 stars">
                                            <?= str_repeat('&#9733;', (int) $review['rating']) ?><?= str_repeat('&#9734;', 5 - (int) $review['rating']) ?>
                                        </span>
                                    </div>
                                    <p class="small text-muted mt-2 mb-1">
                                        <?= e($review['customer_name']) ?> reviewed <?= e($review['technician_name']) ?>
                                        · <?= e($createdAt->format('M j, Y g:i A')) ?>
                                    </p>
                                    <p class="mb-0"><?= $review['comment'] === null || $review['comment'] === ''
                                            ? 'No written comment.'
                                            : nl2br(e($review['comment'])) ?></p>
                                </div>
                                <form method="post" class="align-self-start"
                                      onsubmit="return confirm('Remove this review and update the technician rating?');">
                                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                    <input type="hidden" name="review_id" value="<?= (int) $review['id'] ?>">
                                    <button class="btn btn-sm btn-outline-danger" type="submit">Remove review</button>
                                </form>
                            </div>
                        </article>
                    </div>
                <?php endforeach; ?>
            </div>
            <?php if ($pageCount > 1): ?>
                <nav aria-label="Review pages" class="d-flex justify-content-between align-items-center mt-4">
                    <?php if ($pageNumber > 1): ?>
                        <a class="btn btn-outline-primary btn-sm" href="<?= e(APP_BASE_URL) ?>/admin/reviews.php?page=<?= $pageNumber - 1 ?>">Previous</a>
                    <?php else: ?>
                        <span></span>
                    <?php endif; ?>
                    <span class="small text-muted">Page <?= $pageNumber ?> of <?= $pageCount ?></span>
                    <?php if ($pageNumber < $pageCount): ?>
                        <a class="btn btn-outline-primary btn-sm" href="<?= e(APP_BASE_URL) ?>/admin/reviews.php?page=<?= $pageNumber + 1 ?>">Next</a>
                    <?php else: ?>
                        <span></span>
                    <?php endif; ?>
                </nav>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</section>
<?php require __DIR__ . '/../includes/footer.php'; ?>
