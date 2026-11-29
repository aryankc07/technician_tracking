<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth_check.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/functions.php';

$userId = require_active_admin($pdo);
$profileStatement = $pdo->prepare(
    "SELECT full_name, email, phone
     FROM users
     WHERE id = :user_id AND role = 'admin' AND status = 'active'
     LIMIT 1"
);
$profileStatement->execute(['user_id' => $userId]);
$profile = $profileStatement->fetch();
if (!$profile) {
    http_response_code(403);
    exit('An active administrator profile is required.');
}

$errors = [];
$values = [
    'full_name' => (string) $profile['full_name'],
    'email' => (string) $profile['email'],
    'phone' => (string) $profile['phone'],
];
$notice = ($_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['updated'] ?? '') === '1')
    ? 'Your administrator profile was updated.'
    : '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    foreach ($values as $field => $default) {
        $submittedValue = $_POST[$field] ?? '';
        $values[$field] = is_string($submittedValue) ? trim($submittedValue) : '';
    }
    $values['email'] = strtolower($values['email']);
    $csrfValue = $_POST['csrf_token'] ?? null;
    $csrfToken = is_string($csrfValue) ? $csrfValue : null;

    if (!verify_csrf_token($csrfToken)) {
        http_response_code(419);
        $errors[] = 'Your form session expired. Reload the page and try again.';
    }
    if (!is_valid_person_name($values['full_name'])) {
        $errors[] = 'Enter a name between 2 and 120 characters using letters, spaces, apostrophes, or hyphens.';
    }
    if (!filter_var($values['email'], FILTER_VALIDATE_EMAIL) || strlen($values['email']) > 190) {
        $errors[] = 'Enter a valid email address (maximum 190 characters).';
    }
    if (!is_valid_phone_number($values['phone'])) {
        $errors[] = 'Enter a valid phone number.';
    }

    if ($errors === []) {
        $emailCheck = $pdo->prepare(
            'SELECT id FROM users WHERE email = :email AND id <> :user_id LIMIT 1'
        );
        $emailCheck->execute(['email' => $values['email'], 'user_id' => $userId]);
        if ($emailCheck->fetch()) {
            $errors[] = 'Another account already uses this email address.';
        }
    }

    if ($errors === []) {
        try {
            $updateProfile = $pdo->prepare(
                "UPDATE users
                 SET full_name = :full_name, email = :email, phone = :phone
                 WHERE id = :user_id AND role = 'admin' AND status = 'active'"
            );
            $updateProfile->execute([
                'full_name' => $values['full_name'],
                'email' => $values['email'],
                'phone' => $values['phone'],
                'user_id' => $userId,
            ]);
            $_SESSION['full_name'] = $values['full_name'];
            header('Location: ' . APP_BASE_URL . '/admin/profile.php?updated=1');
            exit;
        } catch (PDOException $exception) {
            if ($exception->getCode() === '23000') {
                $errors[] = 'Another account already uses this email address.';
            } else {
                throw $exception;
            }
        }
    }
}

$pageTitle = 'Administrator Profile';
require __DIR__ . '/../includes/header.php';
?>
<section class="container py-5">
    <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-end gap-3 mb-4">
        <div>
            <p class="small text-uppercase text-primary fw-bold mb-1">Administrator account</p>
            <h1 class="h2 mb-2">My profile</h1>
            <p class="text-muted mb-0">View and update your administrator contact details.</p>
        </div>
        <a class="btn btn-outline-secondary" href="<?= e(APP_BASE_URL) ?>/admin/dashboard.php">Back to dashboard</a>
    </div>

    <?php if ($notice !== ''): ?>
        <div class="alert alert-success" role="status"><?= e($notice) ?></div>
    <?php endif; ?>
    <?php if ($errors !== []): ?>
        <div class="alert alert-danger" role="alert">
            <ul class="mb-0">
                <?php foreach ($errors as $message): ?>
                    <li><?= e($message) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <section class="section-card p-4 p-md-5">
        <form method="post" action="<?= e(APP_BASE_URL) ?>/admin/profile.php">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <div class="row g-3">
                <div class="col-md-6">
                    <label class="form-label" for="full_name">Full name</label>
                    <input class="form-control" id="full_name" name="full_name" type="text" minlength="2"
                           maxlength="120" autocomplete="name" value="<?= e($values['full_name']) ?>" required>
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="email">Email address</label>
                    <input class="form-control" id="email" name="email" type="email" maxlength="190"
                           autocomplete="email" value="<?= e($values['email']) ?>" required>
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="phone">Telephone</label>
                    <input class="form-control" id="phone" name="phone" type="tel" minlength="7" maxlength="20"
                           pattern="\+?[0-9\s().-]{7,20}" autocomplete="tel" value="<?= e($values['phone']) ?>" required>
                </div>
                <div class="col-12">
                    <button class="btn btn-primary" type="submit">Save profile</button>
                </div>
            </div>
        </form>
    </section>
</section>
<?php require __DIR__ . '/../includes/footer.php'; ?>
