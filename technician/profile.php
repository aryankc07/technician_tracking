<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth_check.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/functions.php';

$technician = current_technician($pdo, false);
$categories = $pdo->query(
    'SELECT id, name FROM service_categories WHERE is_active = 1 ORDER BY name'
)->fetchAll();

$serviceStatement = $pdo->prepare(
    'SELECT category_id FROM technician_services WHERE technician_id = :technician_id'
);
$serviceStatement->execute(['technician_id' => $technician['id']]);
$selectedCategories = array_map('intval', $serviceStatement->fetchAll(PDO::FETCH_COLUMN));

$values = [
    'full_name' => $technician['full_name'],
    'email' => $technician['email'],
    'phone' => $technician['phone'],
    'bio' => (string) ($technician['bio'] ?? ''),
    'experience_years' => (string) $technician['experience_years'],
    'base_location' => $technician['base_location'],
];
$errors = [];
$notice = (($_GET['updated'] ?? '') === '1') ? 'Your technician profile was updated.' : '';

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
    if (strlen($values['bio']) > 5000) {
        $errors[] = 'The introduction must be 5,000 characters or fewer.';
    }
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

    $categoryValues = $_POST['service_category_ids'] ?? [];
    $selectedCategories = [];
    if (!is_array($categoryValues)) {
        $errors[] = 'Choose one or more service categories.';
    } else {
        $availableCategoryIds = array_map(static fn (array $category): int => (int) $category['id'], $categories);
        foreach ($categoryValues as $categoryValue) {
            $categoryId = is_string($categoryValue)
                ? filter_var($categoryValue, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
                : false;
            if ($categoryId === false || !in_array($categoryId, $availableCategoryIds, true)) {
                $errors[] = 'Choose only active service categories.';
                $selectedCategories = [];
                break;
            }
            if (!in_array($categoryId, $selectedCategories, true)) {
                $selectedCategories[] = $categoryId;
            }
        }
        if ($selectedCategories === []) {
            $errors[] = 'Choose at least one service category.';
        }
    }

    if ($errors === []) {
        $emailCheck = $pdo->prepare(
            'SELECT id FROM users WHERE email = :email AND id <> :user_id LIMIT 1'
        );
        $emailCheck->execute(['email' => $values['email'], 'user_id' => $technician['user_id']]);
        if ($emailCheck->fetch()) {
            $errors[] = 'Another account already uses this email address.';
        }
    }

    if ($errors === []) {
        try {
            $pdo->beginTransaction();
            $updateUser = $pdo->prepare(
                'UPDATE users SET full_name = :full_name, email = :email, phone = :phone WHERE id = :user_id'
            );
            $updateUser->execute([
                'full_name' => $values['full_name'],
                'email' => $values['email'],
                'phone' => $values['phone'],
                'user_id' => $technician['user_id'],
            ]);

            $updateTechnician = $pdo->prepare(
                'UPDATE technicians
                 SET bio = :bio, experience_years = :experience_years, base_location = :base_location
                 WHERE id = :technician_id'
            );
            $updateTechnician->execute([
                'bio' => $values['bio'] !== '' ? $values['bio'] : null,
                'experience_years' => $experienceYears,
                'base_location' => $values['base_location'],
                'technician_id' => $technician['id'],
            ]);

            $deleteServices = $pdo->prepare('DELETE FROM technician_services WHERE technician_id = :technician_id');
            $deleteServices->execute(['technician_id' => $technician['id']]);
            $insertService = $pdo->prepare(
                'INSERT INTO technician_services (technician_id, category_id)
                 VALUES (:technician_id, :category_id)'
            );
            foreach ($selectedCategories as $categoryId) {
                $insertService->execute([
                    'technician_id' => $technician['id'],
                    'category_id' => $categoryId,
                ]);
            }

            $pdo->commit();
            $_SESSION['full_name'] = $values['full_name'];
            header('Location: ' . APP_BASE_URL . '/technician/profile.php?updated=1');
            exit;
        } catch (PDOException $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($exception->getCode() === '23000') {
                $errors[] = 'Another account already uses this email address.';
            } else {
                throw $exception;
            }
        }
    }
}

$pageTitle = 'Technician Profile';
require __DIR__ . '/../includes/header.php';
?>
<section class="container py-5">
    <div class="page-heading mb-4">
        <p class="small text-uppercase text-primary fw-bold mb-1">Technician workspace</p>
        <h1 class="h2 mb-2">My profile</h1>
        <p class="text-muted mb-0">Your service categories and location help customers find the right technician.</p>
    </div>

    <?php if ($technician['approval_status'] === 'pending'): ?>
        <div class="alert alert-info" role="status">Your application is pending approval. Complete your profile while it is under review.</div>
    <?php elseif ($technician['approval_status'] === 'rejected'): ?>
        <div class="alert alert-warning" role="status">Your technician application was rejected. Contact the administrator for details.</div>
    <?php endif; ?>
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
        <form method="post" action="<?= e(APP_BASE_URL) ?>/technician/profile.php">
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
                    <label class="form-label" for="phone">Phone</label>
                    <input class="form-control" id="phone" name="phone" type="tel" minlength="7" maxlength="20"
                           pattern="\+?[0-9\s().-]{7,20}" autocomplete="tel" value="<?= e($values['phone']) ?>" required>
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="experience_years">Years of experience</label>
                    <input class="form-control" id="experience_years" name="experience_years" type="number"
                           min="0" max="60" step="1" value="<?= e($values['experience_years']) ?>" required>
                </div>
                <div class="col-12">
                    <label class="form-label" for="base_location">Main service location</label>
                    <input class="form-control" id="base_location" name="base_location" type="text" maxlength="180"
                           value="<?= e($values['base_location']) ?>" required>
                </div>
                <div class="col-12">
                    <label class="form-label" for="bio">Professional introduction</label>
                    <textarea class="form-control" id="bio" name="bio" rows="4" maxlength="5000"><?= e($values['bio']) ?></textarea>
                </div>
                <fieldset class="col-12">
                    <legend class="form-label">Services you provide</legend>
                    <div class="row g-2">
                        <?php foreach ($categories as $category): ?>
                            <?php $categoryId = (int) $category['id']; ?>
                            <div class="col-sm-6 col-lg-4">
                                <label class="form-check service-check">
                                    <input class="form-check-input" type="checkbox" name="service_category_ids[]"
                                           value="<?= $categoryId ?>"
                                        <?= in_array($categoryId, $selectedCategories, true) ? 'checked' : '' ?>>
                                    <span class="form-check-label"><?= e($category['name']) ?></span>
                                </label>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </fieldset>
            </div>
            <div class="d-flex flex-column flex-sm-row gap-2 mt-4">
                <button class="btn btn-primary" type="submit">Save profile</button>
                <a class="btn btn-outline-secondary" href="<?= e(APP_BASE_URL) ?>/technician/dashboard.php">Back to dashboard</a>
            </div>
        </form>
    </div>
</section>
<?php require __DIR__ . '/../includes/footer.php'; ?>
