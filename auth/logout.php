<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth_check.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit('Use the sign-out form to end your session.');
}

$csrfValue = $_POST['csrf_token'] ?? null;
$csrfToken = is_string($csrfValue) ? $csrfValue : null;
if (!verify_csrf_token($csrfToken)) {
    http_response_code(419);
    exit('Your form session expired. Return to the application and try again.');
}

$_SESSION = [];
$cookie = session_get_cookie_params();
setcookie(session_name(), '', [
    'expires' => time() - 42000,
    'path' => $cookie['path'],
    'domain' => $cookie['domain'],
    'secure' => $cookie['secure'],
    'httponly' => $cookie['httponly'],
    'samesite' => $cookie['samesite'] ?? 'Lax',
]);
session_destroy();

header('Location: ' . APP_BASE_URL . '/auth/login.php');
exit;
