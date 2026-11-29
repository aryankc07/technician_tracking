<?php
declare(strict_types=1);

require_once __DIR__ . '/identity_verification.php';

const APP_BASE_URL = '/technician_tracking';
const TECHNICIAN_MATCH_WEIGHTS = [
    'service_match' => 0.30,
    'distance' => 0.30,
    'rating' => 0.20,
    'experience' => 0.15,
    'availability' => 0.05,
];

function e(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function is_valid_person_name(string $name): bool
{
    return preg_match("/^[\\p{L}\\p{M} .'-]{2,120}$/u", $name) === 1;
}

function is_valid_phone_number(string $phone): bool
{
    if (preg_match('/^\\+?[0-9\\s().-]{7,20}$/', $phone) !== 1) {
        return false;
    }

    $digits = preg_replace('/\\D+/', '', $phone);

    return is_string($digits) && strlen($digits) >= 7 && strlen($digits) <= 15;
}

function csrf_token(): string
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        throw new RuntimeException('Start the session before requesting a CSRF token.');
    }

    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf_token'];
}

function verify_csrf_token(?string $token): bool
{
    return session_status() === PHP_SESSION_ACTIVE
        && isset($_SESSION['csrf_token'])
        && is_string($token)
        && hash_equals($_SESSION['csrf_token'], $token);
}

function api_json_response(array $payload, int $statusCode = 200): void
{
    http_response_code($statusCode);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, private');
    echo json_encode($payload, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function add_notification(PDO $pdo, int $userId, string $title, string $message, string $link): void
{
    $parts = parse_url($link);
    if ($userId < 1
        || strlen($title) > 160
        || $title === ''
        || strlen($message) > 500
        || $message === ''
        || strlen($link) > 255
        || !is_array($parts)
        || !isset($parts['path'])
        || !str_starts_with($parts['path'], '/')
        || str_starts_with($parts['path'], '//')
        || isset($parts['scheme'])
        || isset($parts['host'])
        || isset($parts['user'])
        || isset($parts['pass'])
        || isset($parts['fragment'])
        || str_contains($link, '\\')) {
        throw new InvalidArgumentException('Notification details must use a valid local link.');
    }

    $statement = $pdo->prepare(
        'INSERT INTO notifications (user_id, title, message, link)
         VALUES (:user_id, :title, :message, :link)'
    );
    $statement->execute([
        'user_id' => $userId,
        'title' => $title,
        'message' => $message,
        'link' => $link,
    ]);
}

function notification_url(?string $link): ?string
{
    if ($link === null || strlen($link) > 255 || str_contains($link, '\\')) {
        return null;
    }

    $parts = parse_url($link);
    if (!is_array($parts)
        || !isset($parts['path'])
        || !str_starts_with($parts['path'], '/')
        || str_starts_with($parts['path'], '//')
        || isset($parts['scheme'])
        || isset($parts['host'])
        || isset($parts['user'])
        || isset($parts['pass'])
        || isset($parts['fragment'])) {
        return null;
    }

    return APP_BASE_URL . $link;
}

function require_api_role(string $role): void
{
    if (empty($_SESSION['user_id']) || !isset($_SESSION['role'])) {
        api_json_response(['error' => 'Sign in to continue.'], 401);
    }

    if ($_SESSION['role'] !== $role) {
        api_json_response(['error' => 'You do not have permission to access this endpoint.'], 403);
    }
}

function require_role(string|array $roles): void
{
    $allowedRoles = is_array($roles) ? $roles : [$roles];

    if (empty($_SESSION['user_id']) || !isset($_SESSION['role'])) {
        header('Location: ' . APP_BASE_URL . '/auth/login.php');
        exit;
    }

    if (!in_array($_SESSION['role'], $allowedRoles, true)) {
        http_response_code(403);
        exit('You do not have permission to access this page.');
    }
}

function require_active_admin(PDO $pdo): int
{
    require_role('admin');

    $statement = $pdo->prepare(
        "SELECT id
         FROM users
         WHERE id = :user_id AND role = 'admin' AND status = 'active'
         LIMIT 1"
    );
    $statement->execute(['user_id' => $_SESSION['user_id']]);
    $userId = $statement->fetchColumn();
    if ($userId === false) {
        http_response_code(403);
        exit('An active administrator account is required to access this page.');
    }

    return (int) $userId;
}

function current_technician(PDO $pdo, bool $approvedOnly = true): array
{
    require_role('technician');

    $statement = $pdo->prepare(
        'SELECT t.id, t.user_id, t.bio, t.experience_years, t.base_location,
                t.is_available, t.is_restricted, t.approval_status, t.avg_rating,
                u.full_name, u.email, u.phone, u.profile_image, u.status AS user_status,
                identity_document.status AS identity_status
         FROM technicians AS t
         INNER JOIN users AS u ON u.id = t.user_id
         LEFT JOIN identity_documents AS identity_document ON identity_document.user_id = u.id
         WHERE t.user_id = :user_id
         LIMIT 1'
    );
    $statement->execute(['user_id' => $_SESSION['user_id']]);
    $technician = $statement->fetch();

    if (!$technician) {
        http_response_code(403);
        exit('A technician profile is required to access this page.');
    }
    $_SESSION['approval_status'] = (string) $technician['approval_status'];
    if ($technician['user_status'] === 'blocked') {
        http_response_code(403);
        exit('This account has been blocked. Please contact the administrator.');
    }
    if ($approvedOnly
        && ($technician['approval_status'] !== 'approved'
            || $technician['user_status'] !== 'active'
            || ($technician['identity_status'] !== null && $technician['identity_status'] !== 'approved'))) {
        http_response_code(403);
        exit('This feature is available after your technician application and identity document are approved.');
    }

    return $technician;
}

function role_home_url(string $role): string
{
    return match ($role) {
        'admin' => APP_BASE_URL . '/admin/dashboard.php',
        'technician' => APP_BASE_URL . '/technician/dashboard.php',
        'customer' => APP_BASE_URL . '/customer/dashboard.php',
        default => APP_BASE_URL . '/',
    };
}

function redirect_to_role_home(string $role): void
{
    header('Location: ' . role_home_url($role));
    exit;
}

function customer_booking_return_url(mixed $candidate): ?string
{
    if (!is_string($candidate) || strlen($candidate) > 256 || str_contains($candidate, '\\')) {
        return null;
    }

    $parts = parse_url($candidate);
    if (!is_array($parts)
        || ($parts['path'] ?? '') !== APP_BASE_URL . '/customer/book_service.php'
        || isset($parts['scheme'])
        || isset($parts['host'])
        || isset($parts['user'])
        || isset($parts['pass'])
        || isset($parts['fragment'])) {
        return null;
    }

    $parameters = [];
    if (isset($parts['query'])) {
        parse_str($parts['query'], $parameters);
    }
    if (array_diff(array_keys($parameters), ['category_id', 'technician_id']) !== []) {
        return null;
    }

    $safeParameters = [];
    foreach (['category_id', 'technician_id'] as $key) {
        if (!array_key_exists($key, $parameters)) {
            continue;
        }
        if (!is_string($parameters[$key])) {
            return null;
        }
        $id = filter_var($parameters[$key], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            return null;
        }
        $safeParameters[$key] = $id;
    }
    if (isset($safeParameters['technician_id']) && !isset($safeParameters['category_id'])) {
        return null;
    }

    $url = APP_BASE_URL . '/customer/book_service.php';
    return $safeParameters === [] ? $url : $url . '?' . http_build_query($safeParameters);
}

function initialize_demo_account_passwords(PDO $pdo): void
{
    $demoAccounts = [
        'admin@demo.com' => 'Admin@123',
        'customer@demo.com' => 'Customer@123',
        'tech@demo.com' => 'Tech@123',
    ];
    $seedMarker = '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.';

    $findAccount = $pdo->prepare('SELECT id, password_hash FROM users WHERE email = :email');
    $updatePassword = $pdo->prepare(
        'UPDATE users SET password_hash = :password_hash WHERE id = :id AND password_hash = :seed_marker'
    );

    foreach ($demoAccounts as $email => $password) {
        $findAccount->execute(['email' => $email]);
        $account = $findAccount->fetch();
        if ($account && hash_equals($seedMarker, $account['password_hash'])) {
            $updatePassword->execute([
                'password_hash' => password_hash($password, PASSWORD_DEFAULT),
                'id' => $account['id'],
                'seed_marker' => $seedMarker,
            ]);
        }
    }
}

function haversine_distance_km(float $latitudeA, float $longitudeA, float $latitudeB, float $longitudeB): float
{
    $earthRadiusKm = 6371.0;
    $latitudeDelta = deg2rad($latitudeB - $latitudeA);
    $longitudeDelta = deg2rad($longitudeB - $longitudeA);
    $a = sin($latitudeDelta / 2) ** 2
        + cos(deg2rad($latitudeA)) * cos(deg2rad($latitudeB)) * sin($longitudeDelta / 2) ** 2;
    $a = min(1.0, max(0.0, $a));
    $centralAngle = 2 * atan2(sqrt($a), sqrt(max(0.0, 1 - $a)));

    return $earthRadiusKm * $centralAngle;
}

function recommend_technicians(PDO $pdo, int $categoryId, float $originLatitude, float $originLongitude): array
{
    $statement = $pdo->prepare(
        'SELECT
            t.id AS technician_id,
            u.full_name,
            u.profile_image,
            t.bio,
            t.experience_years,
            t.base_location,
            t.is_available,
            t.avg_rating,
            c.name AS category_name,
            tl.latitude,
            tl.longitude
         FROM technicians AS t
         INNER JOIN users AS u ON u.id = t.user_id
         INNER JOIN technician_services AS ts ON ts.technician_id = t.id
         INNER JOIN service_categories AS c ON c.id = ts.category_id
         LEFT JOIN technician_locations AS tl ON tl.technician_id = t.id
         WHERE t.approval_status = :approval_status
           AND t.is_available = :is_available
           AND t.is_restricted = 0
           AND u.status = :user_status
           AND NOT EXISTS (
               SELECT 1 FROM identity_documents AS identity_document
               WHERE identity_document.user_id = u.id
                 AND identity_document.status <> \'approved\'
           )
           AND c.is_active = :category_active
           AND ts.category_id = :category_id'
    );
    $statement->execute([
        'approval_status' => 'approved',
        'is_available' => 1,
        'user_status' => 'active',
        'category_active' => 1,
        'category_id' => $categoryId,
    ]);

    $recommendations = [];
    foreach ($statement->fetchAll() as $row) {
        $latitude = $row['latitude'] === null ? null : (float) $row['latitude'];
        $longitude = $row['longitude'] === null ? null : (float) $row['longitude'];
        $distanceKm = $latitude === null || $longitude === null
            ? null
            : haversine_distance_km($originLatitude, $originLongitude, $latitude, $longitude);

        $components = [
            'service_match' => 1.0,
            'distance' => $distanceKm === null ? 0.0 : max(0.0, 1.0 - ($distanceKm / 25.0)),
            'rating' => min(5.0, max(0.0, (float) $row['avg_rating'])) / 5.0,
            'experience' => min(10, max(0, (int) $row['experience_years'])) / 10.0,
            'availability' => 1.0,
        ];

        // Each normalized factor is multiplied by its weight, then converted to a 0-100 match score.
        $matchPercentage = 100.0 * (
            $components['service_match'] * TECHNICIAN_MATCH_WEIGHTS['service_match']
            + $components['distance'] * TECHNICIAN_MATCH_WEIGHTS['distance']
            + $components['rating'] * TECHNICIAN_MATCH_WEIGHTS['rating']
            + $components['experience'] * TECHNICIAN_MATCH_WEIGHTS['experience']
            + $components['availability'] * TECHNICIAN_MATCH_WEIGHTS['availability']
        );

        $recommendations[] = [
            'technician_id' => (int) $row['technician_id'],
            'full_name' => $row['full_name'],
            'profile_image' => $row['profile_image'],
            'bio' => $row['bio'],
            'experience_years' => (int) $row['experience_years'],
            'base_location' => $row['base_location'],
            'is_available' => (bool) $row['is_available'],
            'avg_rating' => (float) $row['avg_rating'],
            'category_name' => $row['category_name'],
            'distance_km' => $distanceKm,
            'components' => $components,
            'match_percentage' => $matchPercentage,
        ];
    }

    usort($recommendations, static function (array $a, array $b): int {
        $scoreOrder = $b['match_percentage'] <=> $a['match_percentage'];
        if ($scoreOrder !== 0) {
            return $scoreOrder;
        }

        $distanceA = $a['distance_km'] ?? PHP_FLOAT_MAX;
        $distanceB = $b['distance_km'] ?? PHP_FLOAT_MAX;
        $distanceOrder = $distanceA <=> $distanceB;
        if ($distanceOrder !== 0) {
            return $distanceOrder;
        }

        return strcasecmp($a['full_name'], $b['full_name']);
    });

    return $recommendations;
}
