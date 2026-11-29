<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth_check.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/functions.php';

$technician = current_technician($pdo);
$bookingValue = $_SERVER['REQUEST_METHOD'] === 'POST'
    ? ($_POST['booking_id'] ?? null)
    : ($_GET['id'] ?? null);
$bookingId = is_string($bookingValue)
    ? filter_var($bookingValue, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
    : false;

if ($bookingId === false) {
    http_response_code(400);
    exit('A valid booking ID is required.');
}

$errors = [];
$completionNote = '';
$actions = [
    'accept' => ['from' => 'pending', 'to' => 'accepted'],
    'reject' => ['from' => 'pending', 'to' => 'rejected'],
    'on_the_way' => ['from' => 'accepted', 'to' => 'on_the_way'],
    'in_progress' => ['from' => 'on_the_way', 'to' => 'in_progress'],
    'complete' => ['from' => 'in_progress', 'to' => 'completed'],
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfValue = $_POST['csrf_token'] ?? null;
    $csrfToken = is_string($csrfValue) ? $csrfValue : null;
    $actionValue = $_POST['action'] ?? null;
    $action = is_string($actionValue) ? $actionValue : '';
    $completionNoteValue = $_POST['completion_note'] ?? null;
    $completionNote = is_string($completionNoteValue) ? trim($completionNoteValue) : '';

    if (!verify_csrf_token($csrfToken)) {
        http_response_code(419);
        $errors[] = 'Your form session expired. Reload the page and try again.';
    } elseif (!isset($actions[$action])) {
        $errors[] = 'Choose a valid job action.';
    } elseif ($action === 'complete'
        && (strlen($completionNote) < 10 || strlen($completionNote) > 1000)) {
        $errors[] = 'Enter a completion note between 10 and 1000 characters before completing the job.';
    } else {
        try {
            $pdo->beginTransaction();
            $lockTechnician = $pdo->prepare(
                'SELECT t.is_available, t.is_restricted, t.approval_status, u.status AS user_status
                 FROM technicians AS t
                 INNER JOIN users AS u ON u.id = t.user_id
                 WHERE t.id = :technician_id
                 FOR UPDATE'
            );
            $lockTechnician->execute(['technician_id' => $technician['id']]);
            $lockedTechnician = $lockTechnician->fetch();

            if (!$lockedTechnician
                || $lockedTechnician['approval_status'] !== 'approved'
                || $lockedTechnician['user_status'] !== 'active') {
                $pdo->rollBack();
                $errors[] = 'Your technician account is no longer approved.';
            } else {
                $lockBooking = $pdo->prepare(
                    'SELECT b.id, b.status, customer_user.id AS customer_user_id
                     FROM bookings AS b
                     INNER JOIN customers AS customer ON customer.id = b.customer_id
                     INNER JOIN users AS customer_user ON customer_user.id = customer.user_id
                     WHERE b.id = :booking_id AND b.technician_id = :technician_id
                     FOR UPDATE'
                );
                $lockBooking->execute([
                    'booking_id' => $bookingId,
                    'technician_id' => $technician['id'],
                ]);
                $lockedBooking = $lockBooking->fetch();

                if (!$lockedBooking) {
                    $pdo->rollBack();
                    http_response_code(404);
                    $errors[] = 'This job was not found in your assigned bookings.';
                } elseif ($lockedBooking['status'] !== $actions[$action]['from']) {
                    $pdo->rollBack();
                    $errors[] = 'That action is not allowed from the current job status.';
                } else {
                    $canChangeStatus = true;
                    if ($action === 'accept') {
                        if ((bool) $lockedTechnician['is_restricted']) {
                            $canChangeStatus = false;
                            $errors[] = 'An administrator has restricted new assignments. You cannot accept new requests.';
                        } elseif (!(bool) $lockedTechnician['is_available']) {
                            $canChangeStatus = false;
                            $errors[] = 'Set your availability to available before accepting a new request.';
                        } else {
                            $otherActiveJob = $pdo->prepare(
                                "SELECT id
                                 FROM bookings
                                 WHERE technician_id = :technician_id
                                   AND id <> :booking_id
                                   AND status IN ('accepted', 'on_the_way', 'in_progress')
                                 LIMIT 1
                                 FOR UPDATE"
                            );
                            $otherActiveJob->execute([
                                'technician_id' => $technician['id'],
                                'booking_id' => $bookingId,
                            ]);
                            if ($otherActiveJob->fetch()) {
                                $canChangeStatus = false;
                                $errors[] = 'Complete your current active job before accepting another request.';
                            }
                        }
                    }

                    if ($canChangeStatus) {
                        $updateSql = $action === 'complete'
                            ? 'UPDATE bookings
                               SET status = :new_status, completion_note = :completion_note
                               WHERE id = :booking_id
                                 AND technician_id = :technician_id
                                 AND status = :previous_status'
                            : 'UPDATE bookings SET status = :new_status
                               WHERE id = :booking_id
                                 AND technician_id = :technician_id
                                 AND status = :previous_status';
                        $updateParameters = [
                            'new_status' => $actions[$action]['to'],
                            'booking_id' => $bookingId,
                            'technician_id' => $technician['id'],
                            'previous_status' => $actions[$action]['from'],
                        ];
                        if ($action === 'complete') {
                            $updateParameters['completion_note'] = $completionNote;
                        }
                        $updateBooking = $pdo->prepare($updateSql);
                        $updateBooking->execute($updateParameters);

                        if ($updateBooking->rowCount() !== 1) {
                            $pdo->rollBack();
                            $errors[] = 'The job status changed before your update could be saved.';
                        } else {
                            if ($action === 'accept') {
                                $availabilityUpdate = $pdo->prepare(
                                    'UPDATE technicians SET is_available = 0 WHERE id = :technician_id'
                                );
                                $availabilityUpdate->execute(['technician_id' => $technician['id']]);
                            } elseif ($action === 'complete') {
                                $availabilityUpdate = $pdo->prepare(
                                    'UPDATE technicians
                                     SET is_available = CASE WHEN is_restricted = 0 THEN 1 ELSE 0 END
                                     WHERE id = :technician_id'
                                );
                                $availabilityUpdate->execute(['technician_id' => $technician['id']]);
                            }

                            $newStatus = $actions[$action]['to'];
                            [$notificationTitle, $notificationMessage, $notificationLink] = match ($newStatus) {
                                'accepted' => [
                                    'Booking accepted',
                                    'Your booking #' . $bookingId . ' has been accepted by the technician.',
                                    '/customer/my_bookings.php',
                                ],
                                'rejected' => [
                                    'Booking declined',
                                    'Your booking #' . $bookingId . ' was declined by the technician.',
                                    '/customer/my_bookings.php',
                                ],
                                'on_the_way' => [
                                    'Technician on the way',
                                    'The technician is on the way for booking #' . $bookingId . '.',
                                    '/customer/track.php?booking_id=' . $bookingId,
                                ],
                                'in_progress' => [
                                    'Service started',
                                    'Work has started on booking #' . $bookingId . '.',
                                    '/customer/track.php?booking_id=' . $bookingId,
                                ],
                                'completed' => [
                                    'Service completed',
                                    'Booking #' . $bookingId . ' is complete. Review the technician completion note in My Bookings and leave a review.',
                                    '/customer/my_bookings.php',
                                ],
                            };
                            add_notification(
                                $pdo,
                                (int) $lockedBooking['customer_user_id'],
                                $notificationTitle,
                                $notificationMessage,
                                $notificationLink
                            );

                            $pdo->commit();
                            header(
                                'Location: ' . APP_BASE_URL . '/technician/job_details.php?id='
                                . $bookingId . '&updated=' . rawurlencode($actions[$action]['to'])
                            );
                            exit;
                        }
                    } else {
                        $pdo->rollBack();
                    }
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
    'SELECT b.id, b.problem_description, b.completion_note, b.service_address, b.customer_lat, b.customer_lng,
            b.preferred_datetime, b.status, b.created_at, b.updated_at,
            c.name AS category_name, customer_user.full_name AS customer_name,
            customer_user.phone AS customer_phone
     FROM bookings AS b
     INNER JOIN customers AS customer ON customer.id = b.customer_id
     INNER JOIN users AS customer_user ON customer_user.id = customer.user_id
     INNER JOIN service_categories AS c ON c.id = b.category_id
     WHERE b.id = :booking_id AND b.technician_id = :technician_id
     LIMIT 1'
);
$bookingStatement->execute([
    'booking_id' => $bookingId,
    'technician_id' => $technician['id'],
]);
$booking = $bookingStatement->fetch();
if (!$booking) {
    http_response_code(404);
    exit('This job was not found in your assigned bookings.');
}

$status = (string) $booking['status'];
$statusLabels = [
    'pending' => 'Pending',
    'accepted' => 'Accepted',
    'rejected' => 'Rejected',
    'on_the_way' => 'On the way',
    'in_progress' => 'In progress',
    'completed' => 'Completed',
    'cancelled' => 'Cancelled',
];
$statusClasses = [
    'pending' => 'text-bg-warning',
    'accepted' => 'text-bg-primary',
    'rejected' => 'text-bg-danger',
    'on_the_way' => 'text-bg-info',
    'in_progress' => 'text-bg-primary',
    'completed' => 'text-bg-success',
    'cancelled' => 'text-bg-secondary',
];
$notice = match ($_GET['updated'] ?? '') {
    'accepted' => 'You accepted this request. Your availability is now off while the job is active.',
    'rejected' => 'You rejected this service request.',
    'on_the_way' => 'Your status is now On the way.',
    'in_progress' => 'The job is now In progress.',
    'completed' => (bool) $technician['is_restricted']
        ? 'The job is complete. Your administrator restriction remains in place, so you cannot accept new requests.'
        : 'The job is complete. You are available for new requests.',
    default => '',
};
$statusClass = $statusClasses[$status] ?? 'text-bg-secondary';
$preferredDate = new DateTimeImmutable($booking['preferred_datetime']);
$timeline = ['pending', 'accepted', 'on_the_way', 'in_progress', 'completed'];
$timelineIndex = array_search($status, $timeline, true);
$latestLocation = null;
if ($status === 'on_the_way') {
    $locationStatement = $pdo->prepare(
        'SELECT latitude, longitude, accuracy, UNIX_TIMESTAMP(updated_at) AS updated_at_epoch
         FROM technician_locations
         WHERE technician_id = :technician_id
         LIMIT 1'
    );
    $locationStatement->execute(['technician_id' => $technician['id']]);
    $latestLocation = $locationStatement->fetch() ?: null;
}
$includeLeafletAssets = $status === 'on_the_way';
$pageScript = $includeLeafletAssets ? '/assets/js/tracking.js' : null;

$pageTitle = 'Job Details';
require __DIR__ . '/../includes/header.php';
?>
<section class="container py-5">
    <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-end gap-3 mb-4">
        <div>
            <p class="small text-uppercase text-primary fw-bold mb-1">Technician workspace · Booking #<?= (int) $booking['id'] ?></p>
            <h1 class="h2 mb-1"><?= e($booking['category_name']) ?></h1>
            <span class="badge <?= e($statusClass) ?>"><?= e($statusLabels[$status] ?? $status) ?></span>
        </div>
        <a class="btn btn-outline-secondary" href="<?= e(APP_BASE_URL) ?>/technician/jobs.php">Back to jobs</a>
    </div>

    <?php if ($notice !== ''): ?>
        <div class="alert alert-success" role="status"><?= e($notice) ?></div>
    <?php endif; ?>
    <?php if ((bool) $technician['is_restricted']): ?>
        <div class="alert alert-warning" role="status">Your account is restricted from accepting new service requests. This does not prevent you from completing jobs already in progress.</div>
    <?php endif; ?>
    <?php if ($errors !== []): ?>
        <div class="alert alert-danger" role="alert">
            <?php foreach ($errors as $message): ?>
                <p class="mb-0"><?= e($message) ?></p>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <div class="row g-4">
        <div class="col-lg-7">
            <section class="section-card p-4 mb-4">
                <h2 class="h5">Service request</h2>
                <p><?= e($booking['problem_description']) ?></p>
                <dl class="row mb-0">
                    <dt class="col-sm-4">Customer</dt>
                    <dd class="col-sm-8"><?= e($booking['customer_name']) ?></dd>
                    <dt class="col-sm-4">Phone</dt>
                    <dd class="col-sm-8"><?= e($booking['customer_phone']) ?></dd>
                    <dt class="col-sm-4">Service address</dt>
                    <dd class="col-sm-8"><?= e($booking['service_address']) ?></dd>
                    <dt class="col-sm-4">Preferred time</dt>
                    <dd class="col-sm-8"><?= e($preferredDate->format('M j, Y g:i A')) ?></dd>
                    <dt class="col-sm-4">Customer map coordinates</dt>
                    <dd class="col-sm-8">
                        <?= $booking['customer_lat'] === null || $booking['customer_lng'] === null
                            ? 'Not provided'
                            : e($booking['customer_lat'] . ', ' . $booking['customer_lng']) ?>
                    </dd>
                </dl>
            </section>

            <section class="section-card p-4">
                <h2 class="h5">Status timeline</h2>
                <?php if ($status === 'completed' && $booking['completion_note'] !== null): ?>
                    <div class="alert alert-light border mt-3 mb-0">
                        <strong class="d-block mb-1">Completion and charge note</strong>
                        <?= nl2br(e($booking['completion_note'])) ?>
                    </div>
                <?php endif; ?>
                <?php if (in_array($status, ['rejected', 'cancelled'], true)): ?>
                    <p class="mb-0">This request was <?= e($statusLabels[$status]) ?> and cannot be changed.</p>
                <?php else: ?>
                    <ol class="job-timeline mb-0">
                        <?php foreach ($timeline as $index => $step): ?>
                            <?php
                            $stepLabel = $statusLabels[$step];
                            $stepClass = $timelineIndex !== false && $index <= $timelineIndex ? 'is-complete' : '';
                            ?>
                            <li class="<?= e($stepClass) ?>"><?= e($stepLabel) ?></li>
                        <?php endforeach; ?>
                    </ol>
                <?php endif; ?>
            </section>
        </div>
        <div class="col-lg-5">
            <section class="section-card p-4">
                <h2 class="h5">Update job status</h2>
                <?php if ($status === 'pending'): ?>
                    <div class="d-grid gap-2">
                        <form method="post" action="<?= e(APP_BASE_URL) ?>/technician/job_details.php?id=<?= (int) $booking['id'] ?>">
                            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                            <input type="hidden" name="booking_id" value="<?= (int) $booking['id'] ?>">
                            <button class="btn btn-primary w-100" name="action" value="accept" type="submit"
                                    <?= (bool) $technician['is_available'] && !(bool) $technician['is_restricted'] ? '' : 'disabled' ?>>Accept request</button>
                        </form>
                        <?php if ((bool) $technician['is_restricted']): ?>
                            <p class="form-text mb-0">An administrator has restricted new assignments. You may still reject this pending request.</p>
                        <?php elseif (!(bool) $technician['is_available']): ?>
                            <p class="form-text mb-0">Mark yourself available before accepting a new request.</p>
                        <?php endif; ?>
                        <form method="post" action="<?= e(APP_BASE_URL) ?>/technician/job_details.php?id=<?= (int) $booking['id'] ?>">
                            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                            <input type="hidden" name="booking_id" value="<?= (int) $booking['id'] ?>">
                            <button class="btn btn-outline-danger w-100" name="action" value="reject" type="submit">Reject request</button>
                        </form>
                    </div>
                <?php elseif ($status === 'accepted'): ?>
                    <form method="post" action="<?= e(APP_BASE_URL) ?>/technician/job_details.php?id=<?= (int) $booking['id'] ?>">
                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                        <input type="hidden" name="booking_id" value="<?= (int) $booking['id'] ?>">
                        <button class="btn btn-primary w-100" name="action" value="on_the_way" type="submit">Mark On the way</button>
                    </form>
                <?php elseif ($status === 'on_the_way'): ?>
                    <form method="post" action="<?= e(APP_BASE_URL) ?>/technician/job_details.php?id=<?= (int) $booking['id'] ?>">
                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                        <input type="hidden" name="booking_id" value="<?= (int) $booking['id'] ?>">
                        <button class="btn btn-primary w-100" name="action" value="in_progress" type="submit">Start the job</button>
                    </form>
                <?php elseif ($status === 'in_progress'): ?>
                    <form method="post" action="<?= e(APP_BASE_URL) ?>/technician/job_details.php?id=<?= (int) $booking['id'] ?>">
                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                        <input type="hidden" name="booking_id" value="<?= (int) $booking['id'] ?>">
                        <div class="mb-3">
                            <label class="form-label" for="completion_note">Completion and charge note</label>
                            <textarea class="form-control" id="completion_note" name="completion_note" rows="4"
                                      minlength="10" maxlength="1000" required><?= e($completionNote) ?></textarea>
                            <div class="form-text">
                                Briefly confirm the Rs. 300 visit charge and record any additional work time or materials charged.
                                Enter your own note; it will be saved with the booking for the customer to review.
                            </div>
                        </div>
                        <button class="btn btn-success w-100" name="action" value="complete" type="submit">Mark completed</button>
                    </form>
                <?php else: ?>
                    <p class="text-muted mb-0">No further status actions are available for this job.</p>
                <?php endif; ?>
            </section>

            <?php if ($status === 'on_the_way'): ?>
                <section
                    id="technician-tracking"
                    class="section-card p-4 mt-4"
                    data-booking-id="<?= (int) $booking['id'] ?>"
                    data-csrf-token="<?= e(csrf_token()) ?>"
                    data-update-url="<?= e(APP_BASE_URL) ?>/api/update_location.php"
                    data-customer-lat="<?= $booking['customer_lat'] === null ? '' : e((string) $booking['customer_lat']) ?>"
                    data-customer-lng="<?= $booking['customer_lng'] === null ? '' : e((string) $booking['customer_lng']) ?>"
                    data-start-lat="<?= $latestLocation ? e((string) $latestLocation['latitude']) : '' ?>"
                    data-start-lng="<?= $latestLocation ? e((string) $latestLocation['longitude']) : '' ?>"
                >
                    <h2 class="h5">Share your location</h2>
                    <p class="small text-muted">
                        Sharing is active only while this job is On the way. Your position accuracy is reported by the device and is not guaranteed.
                    </p>
                    <div class="d-flex flex-column gap-2 mb-3">
                        <button id="location-sharing-toggle" class="btn btn-primary" type="button" aria-pressed="false">
                            Start sharing location
                        </button>
                        <button id="location-simulation-toggle" class="btn btn-outline-primary" type="button"
                                <?= $booking['customer_lat'] !== null && $booking['customer_lng'] !== null
                                    ? ''
                                    : 'disabled' ?>>
                            Start simulation mode
                        </button>
                    </div>
                    <p id="technician-map-message" class="small text-muted mb-2" role="status">
                        Choose a street or satellite map layer. Map tiles require an internet connection.
                    </p>
                    <p id="technician-tracking-message" class="small mb-3" role="status" aria-live="polite">
                        Choose device location sharing or simulation mode. Simulation coordinates are not GPS readings.
                    </p>
                    <p class="small text-muted">
                        Position accuracy: <span id="technician-location-accuracy">Not reported</span>
                    </p>
                    <div id="technician-tracking-map" class="tracking-map tracking-map-compact"
                         aria-label="Map showing the technician's current position and the customer location"></div>
                    <div class="mt-3">
                        <h3 class="h6">Road directions to customer</h3>
                        <p id="technician-route-status" class="small text-muted mb-2" role="status" aria-live="polite">
                            Waiting for a location to calculate a road route.
                        </p>
                        <p class="small mb-2">
                            Road distance: <strong id="technician-route-distance">Waiting for route</strong>
                            <span class="mx-1">·</span>
                            Approximate drive time: <strong id="technician-route-duration">Waiting for route</strong>
                        </p>
                        <ol id="technician-directions" class="route-directions small mb-0"></ol>
                        <p class="small text-muted mt-2 mb-0">
                            Route calculation shares the two route coordinates with a public OpenStreetMap routing service. Follow local road signs; live traffic is not included.
                        </p>
                    </div>
                    <?php if (!$latestLocation): ?>
                        <p class="form-text mt-2 mb-0">
                            No stored starting position is available. Simulation mode can create a clearly labeled simulated start near the customer; GPS is not required.
                        </p>
                    <?php endif; ?>
                </section>
            <?php elseif ($status === 'in_progress'): ?>
                <div class="alert alert-info mt-4 mb-0" role="status">
                    Location sharing stops when work begins. The customer can still see the last reported position and its age.
                </div>
            <?php endif; ?>
        </div>
    </div>
</section>
<?php require __DIR__ . '/../includes/footer.php'; ?>
