<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth_check.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/functions.php';

require_role('customer');

$userId = (int) $_SESSION['user_id'];
$profileStatement = $pdo->prepare(
    'SELECT u.id, u.full_name, u.email, u.phone, u.profile_image, c.address
     FROM users AS u
     INNER JOIN customers AS c ON c.user_id = u.id
     WHERE u.id = :user_id
     LIMIT 1'
);
$profileStatement->execute(['user_id' => $userId]);
$profile = $profileStatement->fetch();
if (!$profile) {
    http_response_code(403);
    exit('A customer profile is required to edit this information.');
}

$errors = [];
$values = [
    'full_name' => $profile['full_name'],
    'email' => $profile['email'],
    'phone' => $profile['phone'],
    'address' => (string) ($profile['address'] ?? ''),
];
$notice = ($_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['updated'] ?? '') === '1')
    ? 'Your profile was updated.'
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
    if (strlen($values['address']) > 255) {
        $errors[] = 'The address must be 255 characters or fewer.';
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

    $newImageName = null;
    $temporaryImagePath = null;
    $fileInput = $_FILES['profile_image'] ?? null;
    if ($fileInput !== null) {
        if (!is_array($fileInput) || !isset($fileInput['error']) || !is_int($fileInput['error'])) {
            $errors[] = 'The uploaded profile image could not be read.';
        } elseif ($fileInput['error'] !== UPLOAD_ERR_NO_FILE) {
            if ($fileInput['error'] !== UPLOAD_ERR_OK) {
                $errors[] = 'The profile image upload failed. Choose an image smaller than 2 MB.';
            } elseif (!isset($fileInput['tmp_name']) || !is_string($fileInput['tmp_name'])
                || !is_uploaded_file($fileInput['tmp_name'])) {
                $errors[] = 'The uploaded profile image is invalid.';
            } else {
                $temporaryImagePath = $fileInput['tmp_name'];
                $imageSize = filesize($temporaryImagePath);
                $allowedMimeTypes = [
                    'image/jpeg' => 'jpg',
                    'image/png' => 'png',
                    'image/webp' => 'webp',
                ];
                if (!class_exists('finfo')) {
                    $errors[] = 'The server cannot validate image uploads because the fileinfo extension is unavailable.';
                } elseif ($imageSize === false || $imageSize < 1 || $imageSize > 2 * 1024 * 1024) {
                    $errors[] = 'The profile image must be smaller than 2 MB.';
                } else {
                    $fileInfo = new finfo(FILEINFO_MIME_TYPE);
                    $mimeType = $fileInfo->file($temporaryImagePath);
                    $imageInfo = getimagesize($temporaryImagePath);

                    if (!is_string($mimeType) || !isset($allowedMimeTypes[$mimeType])
                        || $imageInfo === false || ($imageInfo['mime'] ?? '') !== $mimeType
                        || $imageInfo[0] > 6000 || $imageInfo[1] > 6000) {
                        $errors[] = 'Upload a valid JPEG, PNG, or WebP image no larger than 6,000 by 6,000 pixels.';
                    } else {
                        $newImageName = bin2hex(random_bytes(16)) . '.' . $allowedMimeTypes[$mimeType];
                    }
                }
            }
        }
    }

    if ($errors === [] && $newImageName !== null) {
        $uploadsDirectory = __DIR__ . '/../uploads';
        if (!is_dir($uploadsDirectory) || !is_writable($uploadsDirectory)) {
            $errors[] = 'The profile image folder is not writable by the web server.';
        } elseif (!move_uploaded_file($temporaryImagePath, $uploadsDirectory . '/' . $newImageName)) {
            $errors[] = 'The profile image could not be saved. Please try again.';
        }
    }

    if ($errors === []) {
        try {
            $pdo->beginTransaction();
            if ($newImageName === null) {
                $updateUser = $pdo->prepare(
                    'UPDATE users SET full_name = :full_name, email = :email, phone = :phone WHERE id = :user_id'
                );
                $updateUser->execute([
                    'full_name' => $values['full_name'],
                    'email' => $values['email'],
                    'phone' => $values['phone'],
                    'user_id' => $userId,
                ]);
            } else {
                $updateUser = $pdo->prepare(
                    'UPDATE users
                     SET full_name = :full_name, email = :email, phone = :phone, profile_image = :profile_image
                     WHERE id = :user_id'
                );
                $updateUser->execute([
                    'full_name' => $values['full_name'],
                    'email' => $values['email'],
                    'phone' => $values['phone'],
                    'profile_image' => $newImageName,
                    'user_id' => $userId,
                ]);
            }

            $updateCustomer = $pdo->prepare('UPDATE customers SET address = :address WHERE user_id = :user_id');
            $updateCustomer->execute([
                'address' => $values['address'] !== '' ? $values['address'] : null,
                'user_id' => $userId,
            ]);
            $pdo->commit();
        } catch (PDOException $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($newImageName !== null) {
                $newImagePath = __DIR__ . '/../uploads/' . $newImageName;
                if (is_file($newImagePath) && !unlink($newImagePath)) {
                    error_log('Unable to remove an uncommitted customer profile image.');
                }
            }
            if ($exception->getCode() === '23000') {
                $errors[] = 'Another account already uses this email address.';
            } else {
                throw $exception;
            }
        }

        if ($errors === []) {
            $oldImageName = basename((string) ($profile['profile_image'] ?? ''));
            if ($newImageName !== null
                && preg_match('/\\A[a-f0-9]{32}\\.(jpg|png|webp)\\z/i', $oldImageName) === 1) {
                $oldImagePath = __DIR__ . '/../uploads/' . $oldImageName;
                if (is_file($oldImagePath) && !unlink($oldImagePath)) {
                    $notice = 'Profile saved, but the previous photo could not be removed.';
                }
            }

            $_SESSION['full_name'] = $values['full_name'];
            if ($notice === '') {
                header('Location: ' . APP_BASE_URL . '/customer/profile.php?updated=1');
                exit;
            }
        }
    }
}

$profileStatement->execute(['user_id' => $userId]);
$profile = $profileStatement->fetch();
$imageName = basename((string) ($profile['profile_image'] ?? ''));
$imagePath = preg_match('/\\A[a-f0-9]{32}\\.(jpg|png|webp)\\z/i', $imageName) === 1
    && is_file(__DIR__ . '/../uploads/' . $imageName)
    ? APP_BASE_URL . '/uploads/' . rawurlencode($imageName)
    : APP_BASE_URL . '/assets/images/technician-avatar.svg';

$pageTitle = 'My Profile';
require __DIR__ . '/../includes/header.php';
?>
<section class="container py-5">
    <div class="page-heading mb-4">
        <p class="small text-uppercase text-primary fw-bold mb-1">Customer account</p>
        <h1 class="h2 mb-2">My profile</h1>
        <p class="text-muted mb-0">Keep your contact and service address up to date.</p>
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

    <div class="section-card p-4 p-md-5">
        <form method="post" action="<?= e(APP_BASE_URL) ?>/customer/profile.php" enctype="multipart/form-data">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <div class="d-flex flex-column flex-sm-row gap-3 align-items-sm-center mb-4">
                <img class="technician-avatar" src="<?= e($imagePath) ?>" alt="Your profile image" width="88" height="88">
                <div>
                    <label class="form-label" for="profile_image">Profile image <span class="text-muted fw-normal">(optional)</span></label>
                    <input class="form-control" id="profile_image" name="profile_image" type="file"
                           accept="image/jpeg,image/png,image/webp">
                    <div class="form-text">JPEG, PNG, or WebP; maximum 2 MB and 6,000 by 6,000 pixels.</div>
                </div>
            </div>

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
                    <label class="form-label" for="phone">Phone</label>
                    <input class="form-control" id="phone" name="phone" type="tel" minlength="7" maxlength="20"
                           pattern="\+?[0-9\s().-]{7,20}" autocomplete="tel" value="<?= e($values['phone']) ?>" required>
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="address">Service address</label>
                    <input class="form-control" id="address" name="address" type="text" maxlength="255"
                           autocomplete="street-address" value="<?= e($values['address']) ?>">
                </div>
            </div>
            <div class="d-flex flex-column flex-sm-row gap-2 mt-4">
                <button class="btn btn-primary" type="submit">Save profile</button>
                <a class="btn btn-outline-secondary" href="<?= e(APP_BASE_URL) ?>/customer/my_bookings.php">View my bookings</a>
            </div>
        </form>
    </div>
</section>
<?php require __DIR__ . '/../includes/footer.php'; ?>
