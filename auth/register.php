<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth_check.php';
require_once __DIR__ . '/../config/database.php';

if (!empty($_SESSION['user_id']) && isset($_SESSION['role'])) {
    redirect_to_role_home((string) $_SESSION['role']);
}

$errors = [];
$values = [
    'full_name' => '',
    'email' => '',
    'phone' => '',
    'role' => 'customer',
    'address' => '',
    'base_location' => '',
    'experience_years' => '',
    'bio' => '',
    'document_type' => 'national_id',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    foreach ($values as $field => $default) {
        $submittedValue = $_POST[$field] ?? $default;
        $values[$field] = is_string($submittedValue) ? trim($submittedValue) : '';
    }
    $values['email'] = strtolower($values['email']);
    $passwordValue = $_POST['password'] ?? '';
    $confirmValue = $_POST['confirm_password'] ?? '';
    $csrfValue = $_POST['csrf_token'] ?? null;
    $password = is_string($passwordValue) ? $passwordValue : '';
    $confirmPassword = is_string($confirmValue) ? $confirmValue : '';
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
        $errors[] = 'Enter a valid phone number between 7 and 20 characters.';
    }
    if (!in_array($values['role'], ['customer', 'technician'], true)) {
        $errors[] = 'Choose a valid account type.';
    }
    if (strlen($password) < 8) {
        $errors[] = 'Password must be at least 8 characters long.';
    }
    if ($password !== $confirmPassword) {
        $errors[] = 'The password confirmation does not match.';
    }

    $experienceYears = null;
    if ($values['role'] === 'technician') {
        $experienceYears = filter_var(
            $values['experience_years'],
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 0, 'max_range' => 60]]
        );
        if ($experienceYears === false) {
            $errors[] = 'Enter experience as a whole number from 0 to 60.';
        }
        if ($values['base_location'] === '' || strlen($values['base_location']) > 180) {
            $errors[] = 'Enter a service location (maximum 180 characters).';
        }
        if (strlen($values['bio']) > 5000) {
            $errors[] = 'The technician introduction must be 5,000 characters or fewer.';
        }
    } elseif (strlen($values['address']) > 255) {
        $errors[] = 'The address must be 255 characters or fewer.';
    }

    if (!array_key_exists($values['document_type'], IDENTITY_DOCUMENT_TYPES)) {
        $errors[] = 'Choose a valid document type.';
    }
    $validatedDocument = validate_identity_document_upload($_FILES['verification_document'] ?? null);
    if ($validatedDocument['error'] !== null) {
        $errors[] = $validatedDocument['error'];
    }

    if ($errors === []) {
        $existing = $pdo->prepare('SELECT id FROM users WHERE email = :email LIMIT 1');
        $existing->execute(['email' => $values['email']]);
        if ($existing->fetch()) {
            $errors[] = 'An account already uses this email address.';
        }
    }

    if ($errors === []) {
        $storedFilename = null;
        try {
            $pdo->beginTransaction();
            $userStatus = $values['role'] === 'technician' ? 'pending' : 'active';
            $insertUser = $pdo->prepare(
                'INSERT INTO users (full_name, email, phone, password_hash, role, status)
                 VALUES (:full_name, :email, :phone, :password_hash, :role, :status)'
            );
            $insertUser->execute([
                'full_name' => $values['full_name'],
                'email' => $values['email'],
                'phone' => $values['phone'],
                'password_hash' => password_hash($password, PASSWORD_DEFAULT),
                'role' => $values['role'],
                'status' => $userStatus,
            ]);
            $userId = (int) $pdo->lastInsertId();

            if ($values['role'] === 'customer') {
                $insertProfile = $pdo->prepare(
                    'INSERT INTO customers (user_id, address) VALUES (:user_id, :address)'
                );
                $insertProfile->execute([
                    'user_id' => $userId,
                    'address' => $values['address'] !== '' ? $values['address'] : null,
                ]);
            } else {
                $insertProfile = $pdo->prepare(
                    'INSERT INTO technicians
                     (user_id, bio, experience_years, base_location, is_available, approval_status)
                     VALUES (:user_id, :bio, :experience_years, :base_location, 1, :approval_status)'
                );
                $insertProfile->execute([
                    'user_id' => $userId,
                    'bio' => $values['bio'] !== '' ? $values['bio'] : null,
                    'experience_years' => $experienceYears,
                    'base_location' => $values['base_location'],
                    'approval_status' => 'pending',
                ]);
            }

            $storedFilename = store_identity_document($validatedDocument);
            $insertDocument = $pdo->prepare(
                'INSERT INTO identity_documents
                 (user_id, document_type, stored_filename, mime_type, status)
                 VALUES (:user_id, :document_type, :stored_filename, :mime_type, :status)'
            );
            $insertDocument->execute([
                'user_id' => $userId,
                'document_type' => $values['document_type'],
                'stored_filename' => $storedFilename,
                'mime_type' => $validatedDocument['mime_type'],
                'status' => 'pending',
            ]);

            $admins = $pdo->query(
                "SELECT id FROM users WHERE role = 'admin' AND status = 'active'"
            )->fetchAll(PDO::FETCH_COLUMN);
            foreach ($admins as $adminId) {
                add_notification(
                    $pdo,
                    (int) $adminId,
                    'Identity document submitted',
                    'A new ' . $values['role'] . ' submitted a document for verification.',
                    '/admin/verifications.php'
                );
            }

            $pdo->commit();
            header('Location: ' . APP_BASE_URL . '/auth/login.php?registered=' . rawurlencode($values['role']));
            exit;
        } catch (PDOException $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($storedFilename !== null) {
                remove_identity_document_file($storedFilename);
            }
            if ($exception->getCode() === '23000') {
                $errors[] = 'An account already uses this email address.';
            } else {
                throw $exception;
            }
        } catch (RuntimeException $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($storedFilename !== null) {
                remove_identity_document_file($storedFilename);
            }
            $errors[] = $exception->getMessage();
        }
    }
}

$pageTitle = 'Create account';
require __DIR__ . '/../includes/header.php';
?>
<section class="auth-section">
    <div class="card auth-card">
        <div class="card-body">
            <p class="small text-uppercase text-primary fw-bold mb-2">Join the service network</p>
            <h1 class="h2 auth-heading">Create your account</h1>
            <p class="auth-intro mb-4">Customers can request help; technicians can apply to offer services.</p>

            <?php if ($errors !== []): ?>
                <div class="alert alert-danger" role="alert">
                    <ul class="mb-0">
                        <?php foreach ($errors as $message): ?>
                            <li><?= e($message) ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>

            <form method="post" enctype="multipart/form-data" action="<?= e(APP_BASE_URL) ?>/auth/register.php">
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                <div class="mb-3">
                    <label class="form-label" for="full_name">Full name</label>
                    <input class="form-control" id="full_name" name="full_name" type="text" minlength="2"
                           maxlength="120" autocomplete="name" value="<?= e($values['full_name']) ?>" required>
                </div>
                <div class="row g-3">
                    <div class="col-md-7">
                        <label class="form-label" for="email">Email address</label>
                        <input class="form-control" id="email" name="email" type="email" maxlength="190"
                               autocomplete="email" value="<?= e($values['email']) ?>" required>
                    </div>
                    <div class="col-md-5">
                        <label class="form-label" for="phone">Phone</label>
                        <input class="form-control" id="phone" name="phone" type="tel" minlength="7"
                               maxlength="20" pattern="\+?[0-9\s().-]{7,20}" autocomplete="tel"
                               title="Use 7 to 20 digits, spaces, or phone punctuation."
                               value="<?= e($values['phone']) ?>" required>
                    </div>
                </div>
                <div class="mt-3 mb-3">
                    <label class="form-label" for="role">I want to</label>
                    <select class="form-select" id="role" name="role" required>
                        <option value="customer" <?= $values['role'] === 'customer' ? 'selected' : '' ?>>Book a service as a customer</option>
                        <option value="technician" <?= $values['role'] === 'technician' ? 'selected' : '' ?>>Apply as a technician</option>
                    </select>
                </div>

                <div id="customerFields" class="mb-3">
                    <label class="form-label" for="address">Home/service address <span class="text-muted fw-normal">(optional)</span></label>
                    <input class="form-control" id="address" name="address" type="text" maxlength="255"
                           autocomplete="street-address" value="<?= e($values['address']) ?>">
                </div>

                <div id="technicianFields" class="border rounded-3 bg-light p-3 mb-3">
                    <p class="fw-semibold mb-3">Technician details</p>
                    <div class="mb-3">
                        <label class="form-label" for="base_location">Main service location</label>
                        <input class="form-control" id="base_location" name="base_location" type="text"
                               maxlength="180" value="<?= e($values['base_location']) ?>">
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="experience_years">Years of experience</label>
                        <input class="form-control" id="experience_years" name="experience_years" type="number"
                               min="0" max="60" step="1" value="<?= e($values['experience_years']) ?>">
                    </div>
                    <div>
                        <label class="form-label" for="bio">Short introduction <span class="text-muted fw-normal">(optional)</span></label>
                        <textarea class="form-control" id="bio" name="bio" rows="3" maxlength="5000"><?= e($values['bio']) ?></textarea>
                    </div>
                    <p class="form-text mb-0 mt-2">Technician applications need administrator approval before jobs can be accepted.</p>
                </div>

                <div class="border rounded-3 bg-light p-3 mb-4">
                    <p class="fw-semibold mb-2">Identity verification</p>
                    <p class="form-text mt-0">
                        Upload one clear government ID, driving license, education/professional certificate, or other supporting document.
                        You can sign in while it is reviewed; customers need approval to book, and technicians need approval before using job features.
                    </p>
                    <div class="mb-3">
                        <label class="form-label" for="document_type">Document type</label>
                        <select class="form-select" id="document_type" name="document_type" required>
                            <?php foreach (IDENTITY_DOCUMENT_TYPES as $documentType => $label): ?>
                                <option value="<?= e($documentType) ?>"
                                    <?= $values['document_type'] === $documentType ? 'selected' : '' ?>>
                                    <?= e($label) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label class="form-label" for="verification_document">Document file</label>
                        <input class="form-control" id="verification_document" name="verification_document"
                               type="file" accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png" required>
                        <div class="form-text">PDF, JPEG, or PNG; maximum 5 MB. If the form has errors, select the file again before resubmitting.</div>
                    </div>
                </div>

                <div class="row g-3 mb-4">
                    <div class="col-md-6">
                        <label class="form-label" for="password">Password</label>
                        <input class="form-control" id="password" name="password" type="password" minlength="8"
                               autocomplete="new-password" required>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="confirm_password">Confirm password</label>
                        <input class="form-control" id="confirm_password" name="confirm_password" type="password"
                               minlength="8" autocomplete="new-password" required>
                    </div>
                </div>
                <button class="btn btn-primary btn-lg w-100" type="submit">Create account</button>
            </form>

            <p class="text-center mt-4 mb-0">
                Already registered? <a class="fw-semibold" href="<?= e(APP_BASE_URL) ?>/auth/login.php">Sign in</a>
            </p>
        </div>
    </div>
</section>
<script>
    const accountRole = document.getElementById('role');
    const technicianFields = document.getElementById('technicianFields');
    const customerFields = document.getElementById('customerFields');
    const baseLocation = document.getElementById('base_location');
    const experienceYears = document.getElementById('experience_years');
    const passwordInput = document.getElementById('password');
    const confirmPasswordInput = document.getElementById('confirm_password');

    function updateRegistrationFields() {
        const isTechnician = accountRole.value === 'technician';
        technicianFields.hidden = !isTechnician;
        customerFields.hidden = isTechnician;
        baseLocation.required = isTechnician;
        experienceYears.required = isTechnician;
    }

    accountRole.addEventListener('change', updateRegistrationFields);
    updateRegistrationFields();

    function validatePasswordMatch() {
        confirmPasswordInput.setCustomValidity(
            confirmPasswordInput.value === passwordInput.value ? '' : 'Passwords do not match.'
        );
    }

    passwordInput.addEventListener('input', validatePasswordMatch);
    confirmPasswordInput.addEventListener('input', validatePasswordMatch);
</script>
<?php require __DIR__ . '/../includes/footer.php'; ?>
