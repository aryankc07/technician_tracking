<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth_check.php';
require_once __DIR__ . '/../includes/functions.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    header('Allow: GET');
    api_json_response(['error' => 'Use GET to load technician locations.'], 405);
}

require_api_role('admin');
$userId = filter_var($_SESSION['user_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if ($userId === false) {
    api_json_response(['error' => 'Sign in as an administrator to continue.'], 401);
}

try {
    require_once __DIR__ . '/../config/database.php';
    $account = $pdo->prepare(
        "SELECT id
         FROM users
         WHERE id = :user_id AND role = 'admin' AND status = 'active'
         LIMIT 1"
    );
    $account->execute(['user_id' => $userId]);
    if ($account->fetchColumn() === false) {
        api_json_response(['error' => 'An active administrator account is required.'], 403);
    }

    $locationsStatement = $pdo->query(
        "SELECT t.id, u.full_name, tl.latitude, tl.longitude, tl.accuracy,
                tl.updated_at,
                TIMESTAMPDIFF(MICROSECOND, tl.updated_at, CURRENT_TIMESTAMP(6)) / 1000000.0 AS age_seconds,
                t.is_available,
                EXISTS (
                    SELECT 1
                    FROM bookings AS b
                    WHERE b.technician_id = t.id
                      AND b.status IN ('accepted', 'on_the_way', 'in_progress')
                ) AS is_busy
         FROM technicians AS t
         INNER JOIN users AS u ON u.id = t.user_id
         INNER JOIN technician_locations AS tl ON tl.technician_id = t.id
         WHERE t.approval_status = 'approved'
           AND u.role = 'technician'
           AND u.status = 'active'
           AND NOT EXISTS (
               SELECT 1 FROM identity_documents AS identity_document
               WHERE identity_document.user_id = u.id
                 AND identity_document.status <> 'approved'
           )
         ORDER BY u.full_name"
    );
    $technicians = [];
    foreach ($locationsStatement->fetchAll() as $row) {
        $ageSeconds = max(0.0, (float) $row['age_seconds']);
        $technicians[] = [
            'id' => (int) $row['id'],
            'name' => (string) $row['full_name'],
            'latitude' => (float) $row['latitude'],
            'longitude' => (float) $row['longitude'],
            'accuracy' => $row['accuracy'] === null ? null : (float) $row['accuracy'],
            'updated_at' => (string) $row['updated_at'],
            'age_seconds' => $ageSeconds,
            'stale' => $ageSeconds > 60,
            'is_available' => (bool) $row['is_available'],
            'is_busy' => (bool) $row['is_busy'],
        ];
    }

    api_json_response(['technicians' => $technicians]);
} catch (PDOException $exception) {
    error_log('Admin technician map request failed: ' . $exception->getMessage());
    api_json_response(['error' => 'Technician locations are unavailable right now.'], 500);
}
