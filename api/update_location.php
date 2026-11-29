<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth_check.php';
require_once __DIR__ . '/../includes/functions.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    api_json_response(['error' => 'Use POST to update a location.'], 405);
}

require_api_role('technician');

try {
    require_once __DIR__ . '/../config/database.php';
} catch (PDOException $exception) {
    error_log('Technician location database connection failed: ' . $exception->getMessage());
    api_json_response(['error' => 'The location service is unavailable right now.'], 500);
}

$csrfHeader = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null;
$csrfToken = is_string($csrfHeader) ? $csrfHeader : null;
if (!verify_csrf_token($csrfToken)) {
    api_json_response(['error' => 'Your session token is invalid. Reload the page and try again.'], 419);
}

try {
    $rawPayload = file_get_contents('php://input');
    if (!is_string($rawPayload)) {
        api_json_response(['error' => 'The location payload could not be read.'], 400);
    }
    $payload = json_decode(
        $rawPayload,
        true,
        512,
        JSON_THROW_ON_ERROR
    );
} catch (JsonException) {
    api_json_response(['error' => 'Send a valid JSON location payload.'], 400);
}

if (!is_array($payload)) {
    api_json_response(['error' => 'Send a valid JSON location payload.'], 400);
}

$bookingValue = $payload['booking_id'] ?? null;
$bookingId = is_int($bookingValue) || is_string($bookingValue)
    ? filter_var($bookingValue, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
    : false;
$latitudeValue = $payload['latitude'] ?? null;
$longitudeValue = $payload['longitude'] ?? null;
$accuracyValue = $payload['accuracy'] ?? null;
$speedValue = $payload['speed'] ?? null;
$isCoordinate = static fn (mixed $value): bool => (is_int($value) || is_float($value))
    && is_finite((float) $value);
$isOptionalMeasurement = static fn (mixed $value): bool => $value === null
    || ((is_int($value) || is_float($value))
        && is_finite((float) $value)
        && (float) $value >= 0
        && (float) $value <= 999999.99);

if ($bookingId === false
    || !$isCoordinate($latitudeValue)
    || !$isCoordinate($longitudeValue)
    || (float) $latitudeValue < -90
    || (float) $latitudeValue > 90
    || (float) $longitudeValue < -180
    || (float) $longitudeValue > 180
    || !$isOptionalMeasurement($accuracyValue)
    || !$isOptionalMeasurement($speedValue)) {
    api_json_response(['error' => 'Provide valid coordinates, booking ID, accuracy, and speed values.'], 422);
}

try {
    $technicianStatement = $pdo->prepare(
        "SELECT t.id
         FROM technicians AS t
         INNER JOIN users AS u ON u.id = t.user_id
         WHERE t.user_id = :user_id
           AND t.approval_status = 'approved'
           AND u.role = 'technician'
           AND u.status = 'active'
           AND NOT EXISTS (
               SELECT 1 FROM identity_documents AS identity_document
               WHERE identity_document.user_id = u.id
                 AND identity_document.status <> 'approved'
           )
         LIMIT 1"
    );
    $technicianStatement->execute(['user_id' => $_SESSION['user_id']]);
    $technicianId = $technicianStatement->fetchColumn();

    if ($technicianId === false) {
        api_json_response(['error' => 'An approved technician account is required to share location.'], 403);
    }

    $pdo->beginTransaction();

    $lockTechnician = $pdo->prepare(
        "SELECT t.id
         FROM technicians AS t
         INNER JOIN users AS u ON u.id = t.user_id
         WHERE t.id = :technician_id
           AND t.approval_status = 'approved'
           AND u.role = 'technician'
           AND u.status = 'active'
           AND NOT EXISTS (
               SELECT 1 FROM identity_documents AS identity_document
               WHERE identity_document.user_id = u.id
                 AND identity_document.status <> 'approved'
           )
         FOR UPDATE"
    );
    $lockTechnician->execute(['technician_id' => $technicianId]);
    if (!$lockTechnician->fetch()) {
        $pdo->rollBack();
        api_json_response(['error' => 'Your technician account is not active and approved.'], 403);
    }

    $lockBooking = $pdo->prepare(
        "SELECT id
         FROM bookings
         WHERE id = :booking_id
           AND technician_id = :technician_id
           AND status = 'on_the_way'
         FOR UPDATE"
    );
    $lockBooking->execute([
        'booking_id' => $bookingId,
        'technician_id' => $technicianId,
    ]);
    if (!$lockBooking->fetch()) {
        $pdo->rollBack();
        api_json_response(['error' => 'Location sharing is available only for your On the way job.'], 409);
    }

    $lastWrite = $pdo->prepare(
        'SELECT TIMESTAMPDIFF(MICROSECOND, updated_at, CURRENT_TIMESTAMP(6)) AS elapsed_microseconds
         FROM technician_locations
         WHERE technician_id = :technician_id
         FOR UPDATE'
    );
    $lastWrite->execute(['technician_id' => $technicianId]);
    $elapsedMicroseconds = $lastWrite->fetchColumn();
    if ($elapsedMicroseconds !== false && (int) $elapsedMicroseconds < 2000000) {
        $retryAfter = max(1, (int) ceil((2000000 - (int) $elapsedMicroseconds) / 1000000));
        $pdo->rollBack();
        header('Retry-After: ' . $retryAfter);
        api_json_response([
            'error' => 'Location updates are limited to one every two seconds.',
            'retry_after' => $retryAfter,
        ], 429);
    }

    $upsert = $pdo->prepare(
        'INSERT INTO technician_locations
            (technician_id, latitude, longitude, accuracy, speed, updated_at)
         VALUES
            (:technician_id, :latitude, :longitude, :accuracy, :speed, CURRENT_TIMESTAMP(6))
         ON DUPLICATE KEY UPDATE
            latitude = VALUES(latitude),
            longitude = VALUES(longitude),
            accuracy = VALUES(accuracy),
            speed = VALUES(speed),
            updated_at = CURRENT_TIMESTAMP(6)'
    );
    $upsert->execute([
        'technician_id' => $technicianId,
        'latitude' => $latitudeValue,
        'longitude' => $longitudeValue,
        'accuracy' => $accuracyValue,
        'speed' => $speedValue,
    ]);

    $historyInsert = $pdo->prepare(
        "INSERT INTO location_history (booking_id, technician_id, latitude, longitude)
         SELECT b.id, :technician_id, :latitude, :longitude
         FROM bookings AS b
         WHERE b.id = :booking_id
           AND b.technician_id = :technician_id_check
           AND b.status IN ('accepted', 'on_the_way', 'in_progress')"
    );
    $historyInsert->execute([
        'technician_id' => $technicianId,
        'latitude' => $latitudeValue,
        'longitude' => $longitudeValue,
        'booking_id' => $bookingId,
        'technician_id_check' => $technicianId,
    ]);

    if ($historyInsert->rowCount() !== 1) {
        $pdo->rollBack();
        api_json_response(['error' => 'The active job changed before the location could be saved.'], 409);
    }

    $savedLocation = $pdo->prepare(
        'SELECT UNIX_TIMESTAMP(updated_at) AS updated_at_epoch
         FROM technician_locations
         WHERE technician_id = :technician_id'
    );
    $savedLocation->execute(['technician_id' => $technicianId]);
    $updatedAtEpoch = (float) $savedLocation->fetchColumn();
    $pdo->commit();

    api_json_response([
        'ok' => true,
        'updated_at_epoch' => $updatedAtEpoch,
    ]);
} catch (PDOException $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('Technician location update failed: ' . $exception->getMessage());
    api_json_response(['error' => 'The location could not be saved right now.'], 500);
}
