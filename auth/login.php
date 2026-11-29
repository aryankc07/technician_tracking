<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth_check.php';
require_once __DIR__ . '/../config/database.php';

initialize_demo_account_passwords($pdo);

$returnToValue = $_SERVER['REQUEST_METHOD'] === 'POST'
    ? ($_POST['return_to'] ?? null)
    : ($_GET['return_to'] ?? null);
$loginReturnUrl = customer_booking_return_url($returnToValue);

if (!empty($_SESSION['user_id']) && isset($_SESSION['role'])) {
    redirect_to_role_home((string) $_SESSION['role']);
}

$error = '';
$email = '';
$registrationNotice = match ($_GET['registered'] ?? '') {
    'customer' => 'Your account and document were submitted. Sign in to check the verification status; booking is available after approval.',
    'technician' => 'Your account and document were submitted. Sign in to check verification; technician jobs require document and application approval.',
    default => '',
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $emailValue = $_POST['email'] ?? '';
    $passwordValue = $_POST['password'] ?? '';
    $csrfValue = $_POST['csrf_token'] ?? null;
    $email = is_string($emailValue) ? strtolower(trim($emailValue)) : '';
    $password = is_string($passwordValue) ? $passwordValue : '';
    $csrfToken = is_string($csrfValue) ? $csrfValue : null;

    if (!verify_csrf_token($csrfToken)) {
        http_response_code(419);
        $error = 'Your form session expired. Reload the page and try again.';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 190 || $password === '') {
        $error = 'Email or password is incorrect.';
    } else {
        $statement = $pdo->prepare(
            'SELECT id, full_name, email, password_hash, role, status
             FROM users
             WHERE email = :email
             LIMIT 1'
        );
        $statement->execute(['email' => $email]);
        $user = $statement->fetch();

        if (!$user || !password_verify($password, $user['password_hash'])) {
            $error = 'Email or password is incorrect.';
        } elseif ($user['status'] === 'blocked') {
            $error = 'This account has been blocked. Please contact the administrator.';
        } else {
            session_regenerate_id(true);
            $_SESSION['user_id'] = (int) $user['id'];
            $_SESSION['role'] = $user['role'];
            $_SESSION['full_name'] = $user['full_name'];
            if ($user['role'] === 'technician') {
                $approvalQuery = $pdo->prepare(
                    'SELECT approval_status FROM technicians WHERE user_id = :user_id LIMIT 1'
                );
                $approvalQuery->execute(['user_id' => $user['id']]);
                $approvalStatus = $approvalQuery->fetchColumn();
                $_SESSION['approval_status'] = is_string($approvalStatus) ? $approvalStatus : '';
            }

            if (password_needs_rehash($user['password_hash'], PASSWORD_DEFAULT)) {
                $rehash = $pdo->prepare('UPDATE users SET password_hash = :password_hash WHERE id = :id');
                $rehash->execute([
                    'password_hash' => password_hash($password, PASSWORD_DEFAULT),
                    'id' => $user['id'],
                ]);
            }

            if ($user['role'] === 'customer' && $loginReturnUrl !== null) {
                header('Location: ' . $loginReturnUrl);
                exit;
            }
            redirect_to_role_home((string) $user['role']);
        }
    }
}

$pageTitle = 'Sign in';
require __DIR__ . '/../includes/header.php';
?>
<section class="auth-section">
    <div class="card auth-card">
        <div class="card-body">
            <p class="small text-uppercase text-primary fw-bold mb-2">Welcome back</p>
            <h1 class="h2 auth-heading">Sign in to your account</h1>
            <p class="auth-intro mb-4">Access bookings and service updates from your account.</p>

            <?php if ($registrationNotice !== ''): ?>
                <div class="alert notice-card py-3" role="status"><?= e($registrationNotice) ?></div>
            <?php endif; ?>
            <?php if ($error !== ''): ?>
                <div class="alert alert-danger" role="alert"><?= e($error) ?></div>
            <?php endif; ?>

            <form method="post" action="<?= e(APP_BASE_URL) ?>/auth/login.php">
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                <?php if ($loginReturnUrl !== null): ?>
                    <input type="hidden" name="return_to" value="<?= e($loginReturnUrl) ?>">
                <?php endif; ?>
                <div class="mb-3">
                    <label class="form-label" for="email">Email address</label>
                    <input class="form-control" id="email" name="email" type="email" maxlength="190"
                           autocomplete="username" value="<?= e($email) ?>" required autofocus>
                </div>
                <div class="mb-4">
                    <label class="form-label" for="password">Password</label>
                    <input class="form-control" id="password" name="password" type="password"
                           autocomplete="current-password" required>
                </div>
                <button class="btn btn-primary btn-lg w-100" type="submit">Sign in</button>
            </form>

            <p class="text-center mt-4 mb-0">
                New here? <a class="fw-semibold" href="<?= e(APP_BASE_URL) ?>/auth/register.php">Create an account</a>
            </p>
        </div>
    </div>
</section>
<?php require __DIR__ . '/../includes/footer.php'; ?>
