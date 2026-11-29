<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth_check.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/functions.php';

require_role('customer');

$bookingValue = $_GET['booking_id'] ?? null;
$bookingId = is_string($bookingValue)
    ? filter_var($bookingValue, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
    : false;
if ($bookingId === false) {
    http_response_code(400);
    exit('A valid booking ID is required.');
}

$bookingStatement = $pdo->prepare(
    "SELECT b.id, b.status, b.customer_lat, b.customer_lng, b.service_address,
            c.name AS category_name, technician_user.full_name AS technician_name
     FROM bookings AS b
     INNER JOIN customers AS customer ON customer.id = b.customer_id
     INNER JOIN users AS customer_account
         ON customer_account.id = customer.user_id
         AND customer_account.role = 'customer'
         AND customer_account.status = 'active'
     INNER JOIN technicians AS technician ON technician.id = b.technician_id
     INNER JOIN users AS technician_user ON technician_user.id = technician.user_id
     INNER JOIN service_categories AS c ON c.id = b.category_id
     WHERE b.id = :booking_id AND customer.user_id = :user_id
     LIMIT 1"
);
$bookingStatement->execute([
    'booking_id' => $bookingId,
    'user_id' => $_SESSION['user_id'],
]);
$booking = $bookingStatement->fetch();
if (!$booking) {
    http_response_code(404);
    exit('This booking was not found in your account.');
}

$statusLabels = [
    'pending' => 'Pending',
    'accepted' => 'Accepted',
    'rejected' => 'Rejected',
    'on_the_way' => 'On the way',
    'in_progress' => 'In progress',
    'completed' => 'Completed',
    'cancelled' => 'Cancelled',
];
$timeline = ['pending', 'accepted', 'on_the_way', 'in_progress', 'completed'];
$timelineIndex = array_search($booking['status'], $timeline, true);
$canViewTracking = in_array($booking['status'], ['accepted', 'on_the_way', 'in_progress', 'completed'], true);
$customerLatitude = $booking['customer_lat'] === null ? '' : (string) $booking['customer_lat'];
$customerLongitude = $booking['customer_lng'] === null ? '' : (string) $booking['customer_lng'];

$pageTitle = 'Track Technician';
$includeLeafletAssets = $canViewTracking;
$pageScript = $canViewTracking ? '/assets/js/tracking.js' : null;
require __DIR__ . '/../includes/header.php';
?>
<section class="container py-5">
    <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-end gap-3 mb-4">
        <div>
            <p class="small text-uppercase text-primary fw-bold mb-1">Customer tracking · Booking #<?= (int) $booking['id'] ?></p>
            <h1 class="h2 mb-1"><?= e($booking['category_name']) ?></h1>
            <p class="text-muted mb-0">Technician: <?= e($booking['technician_name']) ?></p>
        </div>
        <a class="btn btn-outline-secondary" href="<?= e(APP_BASE_URL) ?>/customer/my_bookings.php">Back to bookings</a>
    </div>

    <?php if (!$canViewTracking): ?>
        <div class="alert alert-info" role="status">
            Tracking is not available while this booking is <?= e($statusLabels[$booking['status']] ?? $booking['status']) ?>.
        </div>
    <?php endif; ?>

    <div class="row g-4">
        <div class="col-lg-8">
            <?php if ($canViewTracking): ?>
            <section class="section-card p-3 p-md-4">
                <div class="d-flex flex-column flex-md-row justify-content-between gap-2 mb-3">
                    <div>
                        <h2 class="h5 mb-1">Technician location</h2>
                        <p id="tracking-map-message" class="small text-muted mb-0" role="status">
                            Choose a street or satellite map layer. Map tiles require an internet connection.
                        </p>
                    </div>
                    <span id="tracking-stale-status" class="badge text-bg-secondary align-self-start">Waiting for location</span>
                </div>
                <div
                    id="customer-tracking"
                    data-booking-id="<?= (int) $booking['id'] ?>"
                    data-location-url="<?= e(APP_BASE_URL) ?>/api/get_location.php"
                    data-customer-lat="<?= e($customerLatitude) ?>"
                    data-customer-lng="<?= e($customerLongitude) ?>"
                    data-enabled="<?= $canViewTracking ? '1' : '0' ?>"
                >
                    <div id="customer-tracking-map" class="tracking-map" aria-label="Map showing the technician and service location"></div>
                    <div class="map-route-legend small mt-2" aria-label="Map line legend">
                        <span><i class="map-line-key is-route" aria-hidden="true"></i>Road route</span>
                        <span><i class="map-line-key is-trail" aria-hidden="true"></i>Reported location trail</span>
                    </div>
                    <div class="mt-4">
                        <h3 class="h6">Road directions from technician to customer</h3>
                        <p id="tracking-route-status" class="small text-muted mb-2" role="status" aria-live="polite">
                            Waiting for the technician's location to calculate a road route.
                        </p>
                        <ol id="tracking-directions" class="route-directions small mb-0"></ol>
                        <p class="small text-muted mt-2 mb-0">
                            Directions use public OpenStreetMap routing and share the two route coordinates with that service. Check road signs; live traffic is not included.
                        </p>
                    </div>
                </div>
                <p id="tracking-data-status" class="small text-muted mt-3 mb-0" role="status" aria-live="polite">
                    <?= $canViewTracking ? 'Waiting for the latest location update.' : 'The map is unavailable for this booking status.' ?>
                </p>
                <p class="small text-muted mt-3 mb-0">
                    The map may be unavailable if the map tile service or your internet connection fails. Booking status remains available below.
                </p>
            </section>
            <?php else: ?>
                <section class="section-card p-4">
                    <h2 class="h5">Live tracking is unavailable</h2>
                    <p class="text-muted mb-0">
                        This booking must be accepted and on the way, in progress, or completed before location tracking can be viewed.
                    </p>
                </section>
            <?php endif; ?>
        </div>

        <div class="col-lg-4">
            <?php if ($canViewTracking): ?>
            <section class="section-card p-4 mb-4">
                <h2 class="h5">Journey estimate</h2>
                <dl class="tracking-estimates mb-0">
                    <div>
                        <dt>Straight-line distance</dt>
                        <dd id="tracking-distance">Waiting for location</dd>
                    </div>
                    <div>
                        <dt>Estimated arrival</dt>
                        <dd id="tracking-eta">Approximate · waiting for location</dd>
                    </div>
                    <div>
                        <dt>Road distance</dt>
                        <dd id="tracking-route-distance">Waiting for route</dd>
                    </div>
                    <div>
                        <dt>Approximate road time</dt>
                        <dd id="tracking-route-duration">Waiting for route</dd>
                    </div>
                    <div>
                        <dt>Position accuracy</dt>
                        <dd id="tracking-accuracy">Not reported</dd>
                    </div>
                    <div>
                        <dt>Last updated</dt>
                        <dd id="tracking-last-updated">No location received yet</dd>
                    </div>
                </dl>
                <p class="small text-muted mt-3 mb-0">
                    Straight-line arrival estimate assumes 25 km/h. Road time uses a driving route and has no live traffic.
                </p>
            </section>
            <?php endif; ?>

            <section class="section-card p-4">
                <h2 class="h5">Booking status</h2>
                <p class="mb-3">Current status: <span id="tracking-booking-status" class="badge text-bg-primary"><?= e($statusLabels[$booking['status']] ?? $booking['status']) ?></span></p>
                <?php if (in_array($booking['status'], ['rejected', 'cancelled'], true)): ?>
                    <p class="mb-0">This booking has ended.</p>
                <?php else: ?>
                    <ol id="tracking-timeline" class="job-timeline mb-0">
                        <?php foreach ($timeline as $index => $step): ?>
                            <?php $stepClass = $timelineIndex !== false && $index <= $timelineIndex ? 'is-complete' : ''; ?>
                            <li data-status="<?= e($step) ?>" class="<?= e($stepClass) ?>">
                                <?= e($statusLabels[$step]) ?>
                            </li>
                        <?php endforeach; ?>
                    </ol>
                <?php endif; ?>
            </section>
        </div>
    </div>
</section>
<?php require __DIR__ . '/../includes/footer.php'; ?>
