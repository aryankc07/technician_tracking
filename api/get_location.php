<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth_check.php';
require_once __DIR__ . '/../includes/functions.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Allow: GET');
    api_json_response(['error' => 'Use GET to read a booking location.'], 405);
}

require_api_role('customer');

try {
    require_once __DIR__ . '/../config/database.php';
} catch (PDOException $exception) {
    error_log('Booking location database connection failed: ' . $exception->getMessage());
    api_json_response(['error' => 'The location service is unavailable right now.'], 500);
}

$bookingValue = $_GET['booking_id'] ?? null;
$bookingId = is_string($bookingValue)
    ? filter_var($bookingValue, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
    : false;
if ($bookingId === false) {
    api_json_response(['error' => 'A valid booking ID is required.'], 400);
}

try {
    $bookingStatement = $pdo->prepare(
        "SELECT b.id, b.technician_id, b.status, b.customer_lat, b.customer_lng,
                technician_user.full_name AS technician_name
         FROM bookings AS b
         INNER JOIN customers AS customer ON customer.id = b.customer_id
         INNER JOIN users AS customer_account
             ON customer_account.id = customer.user_id
             AND customer_account.role = 'customer'
             AND customer_account.status = 'active'
         INNER JOIN technicians AS technician ON technician.id = b.technician_id
         INNER JOIN users AS technician_user ON technician_user.id = technician.user_id
         WHERE b.id = :booking_id AND customer.user_id = :user_id
         LIMIT 1"
    );
    $bookingStatement->execute([
        'booking_id' => $bookingId,
        'user_id' => $_SESSION['user_id'],
    ]);
    $booking = $bookingStatement->fetch();
    if (!$booking) {
        api_json_response(['error' => 'This booking was not found in your account.'], 404);
    }

    $customer = [
        'latitude' => $booking['customer_lat'] === null ? null : (float) $booking['customer_lat'],
        'longitude' => $booking['customer_lng'] === null ? null : (float) $booking['customer_lng'],
    ];
    $location = null;
    $distanceKm = null;
    $etaMinutes = null;
    if (in_array($booking['status'], ['on_the_way', 'in_progress'], true)) {
        $locationStatement = $pdo->prepare(
            'SELECT tl.latitude, tl.longitude, tl.accuracy, tl.speed,
                    EXISTS(
                        SELECT 1
                        FROM location_history AS current_job_point
                        WHERE current_job_point.booking_id = :booking_id
                          AND current_job_point.technician_id = :history_technician_id
                          AND current_job_point.latitude = tl.latitude
                          AND current_job_point.longitude = tl.longitude
                          AND ABS(TIMESTAMPDIFF(MICROSECOND, tl.updated_at, current_job_point.recorded_at)) <= 2000000
                    ) AS is_current_booking_update,
                    UNIX_TIMESTAMP(tl.updated_at) AS updated_at_epoch,
                    GREATEST(
                        0,
                        TIMESTAMPDIFF(MICROSECOND, tl.updated_at, CURRENT_TIMESTAMP(6)) / 1000000.0
                    ) AS seconds_ago,
                    TIMESTAMPDIFF(MICROSECOND, tl.updated_at, CURRENT_TIMESTAMP(6)) > 60000000 AS is_stale
             FROM technician_locations AS tl
             WHERE tl.technician_id = :technician_id
             LIMIT 1'
        );
        $locationStatement->execute([
            'booking_id' => $bookingId,
            'history_technician_id' => $booking['technician_id'],
            'technician_id' => $booking['technician_id'],
        ]);
        $row = $locationStatement->fetch();

        if ($row && (bool) $row['is_current_booking_update']) {
            $secondsAgo = (float) $row['seconds_ago'];
            $location = [
                'latitude' => (float) $row['latitude'],
                'longitude' => (float) $row['longitude'],
                'accuracy' => $row['accuracy'] === null ? null : (float) $row['accuracy'],
                'speed' => $row['speed'] === null ? null : (float) $row['speed'],
                'updated_at_epoch' => (float) $row['updated_at_epoch'],
                'seconds_ago' => $secondsAgo,
                'stale' => (bool) $row['is_stale'],
            ];
            if ($booking['status'] === 'on_the_way'
                && $customer['latitude'] !== null
                && $customer['longitude'] !== null) {
                $distanceKm = haversine_distance_km(
                    $location['latitude'],
                    $location['longitude'],
                    $customer['latitude'],
                    $customer['longitude']
                );
                $etaMinutes = (int) ceil(($distanceKm / 25.0) * 60);
            }
        }
    }

    $trailStatement = $pdo->prepare(
        'SELECT latitude, longitude, UNIX_TIMESTAMP(recorded_at) AS recorded_at_epoch,
                GREATEST(
                    0,
                    TIMESTAMPDIFF(MICROSECOND, recorded_at, CURRENT_TIMESTAMP(6)) / 1000000.0
                ) AS seconds_ago
         FROM location_history
         WHERE booking_id = :booking_id AND technician_id = :technician_id
         ORDER BY recorded_at DESC, id DESC
         LIMIT 500'
    );
    $trailStatement->execute([
        'booking_id' => $bookingId,
        'technician_id' => $booking['technician_id'],
    ]);
    $trail = array_reverse(array_map(
        static fn (array $point): array => [
            'latitude' => (float) $point['latitude'],
            'longitude' => (float) $point['longitude'],
            'recorded_at_epoch' => (float) $point['recorded_at_epoch'],
            'seconds_ago' => (float) $point['seconds_ago'],
        ],
        $trailStatement->fetchAll()
    ));

    api_json_response([
        'ok' => true,
        'booking' => [
            'id' => (int) $booking['id'],
            'status' => $booking['status'],
            'technician_name' => $booking['technician_name'],
        ],
        'customer' => $customer,
        'location' => $location,
        'distance_km' => $distanceKm,
        'eta_minutes' => $etaMinutes,
        'trail' => $trail,
    ]);
} catch (PDOException $exception) {
    error_log('Booking location lookup failed: ' . $exception->getMessage());
    api_json_response(['error' => 'Location details could not be loaded right now.'], 500);
}
