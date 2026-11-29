<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth_check.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/functions.php';

if (empty($_SESSION['user_id'])) {
    $returnParameters = [];
    foreach (['category_id', 'technician_id'] as $key) {
        $value = $_GET[$key] ?? null;
        $id = is_string($value)
            ? filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
            : false;
        if ($id !== false) {
            $returnParameters[$key] = $id;
        }
    }
    if (!isset($returnParameters['category_id'])) {
        unset($returnParameters['technician_id']);
    }

    $returnUrl = APP_BASE_URL . '/customer/book_service.php';
    if ($returnParameters !== []) {
        $returnUrl .= '?' . http_build_query($returnParameters);
    }
    header('Location: ' . APP_BASE_URL . '/auth/login.php?return_to=' . rawurlencode($returnUrl));
    exit;
}

require_role('customer');

$customerStatement = $pdo->prepare('SELECT id, address FROM customers WHERE user_id = :user_id LIMIT 1');
$customerStatement->execute(['user_id' => $_SESSION['user_id']]);
$customer = $customerStatement->fetch();
if (!$customer) {
    http_response_code(403);
    exit('A customer profile is required to book a service.');
}
$identityDocument = get_identity_document($pdo, (int) $_SESSION['user_id']);
$canBook = $identityDocument === null || $identityDocument['status'] === 'approved';

$categories = $pdo->query(
    'SELECT id, name FROM service_categories WHERE is_active = 1 ORDER BY name'
)->fetchAll();
$errors = [];
$values = [
    'problem_description' => '',
    'service_address' => (string) ($customer['address'] ?? ''),
    'preferred_datetime' => (new DateTimeImmutable('+1 hour'))->format('Y-m-d\TH:i'),
    'customer_lat' => '',
    'customer_lng' => '',
];
$requestCategoryValue = $_SERVER['REQUEST_METHOD'] === 'POST'
    ? ($_POST['category_id'] ?? null)
    : ($_GET['category_id'] ?? null);
$selectedCategoryId = is_string($requestCategoryValue)
    ? filter_var($requestCategoryValue, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
    : false;
$selectedCategoryName = '';
$availableTechnicians = [];
$selectedTechnicianId = null;
$technicianIdValue = $_SERVER['REQUEST_METHOD'] === 'POST'
    ? ($_POST['technician_id'] ?? null)
    : ($_GET['technician_id'] ?? null);

if ($selectedCategoryId !== false && $selectedCategoryId !== null) {
    foreach ($categories as $category) {
        if ((int) $category['id'] === $selectedCategoryId) {
            $selectedCategoryName = $category['name'];
            break;
        }
    }

    if ($selectedCategoryName === '') {
        $errors[] = 'Choose an active service category.';
        $selectedCategoryId = false;
    } else {
        $technicianStatement = $pdo->prepare(
            "SELECT t.id, u.full_name, t.experience_years, t.base_location, t.avg_rating
             FROM technicians AS t
             INNER JOIN users AS u ON u.id = t.user_id
             INNER JOIN technician_services AS ts ON ts.technician_id = t.id
             WHERE ts.category_id = :category_id
               AND t.approval_status = :approval_status
               AND t.is_available = :is_available
               AND t.is_restricted = 0
               AND u.status = :user_status
               AND NOT EXISTS (
                   SELECT 1 FROM identity_documents AS customer_document
                   WHERE customer_document.user_id = u.id AND customer_document.status <> 'approved'
               )
               AND NOT EXISTS (
                   SELECT 1 FROM bookings AS active_booking
                   WHERE active_booking.technician_id = t.id
                     AND active_booking.status IN ('accepted', 'on_the_way', 'in_progress')
               )
             ORDER BY t.avg_rating DESC, t.experience_years DESC, u.full_name ASC"
        );
        $technicianStatement->execute([
            'category_id' => $selectedCategoryId,
            'approval_status' => 'approved',
            'is_available' => 1,
            'user_status' => 'active',
        ]);
        $availableTechnicians = $technicianStatement->fetchAll();
    }
} elseif ($requestCategoryValue !== null) {
    $errors[] = 'Choose a valid service category.';
}

if (is_string($technicianIdValue)) {
    $parsedTechnicianId = filter_var($technicianIdValue, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($parsedTechnicianId !== false) {
        $selectedTechnicianId = $parsedTechnicianId;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    foreach ($values as $field => $default) {
        $submittedValue = $_POST[$field] ?? '';
        $values[$field] = is_string($submittedValue) ? trim($submittedValue) : '';
    }
    $csrfValue = $_POST['csrf_token'] ?? null;
    $csrfToken = is_string($csrfValue) ? $csrfValue : null;

    if (!verify_csrf_token($csrfToken)) {
        http_response_code(419);
        $errors[] = 'Your form session expired. Reload the page and try again.';
    }
    if (!$canBook) {
        $errors[] = 'Your identity document must be approved before you can submit a booking.';
    }
    if ($selectedCategoryId === false || $selectedCategoryId === null) {
        $errors[] = 'Choose an active service category.';
    }
    if ($selectedTechnicianId === null) {
        $errors[] = 'Choose an available technician for this service.';
    }
    if (strlen($values['problem_description']) < 10 || strlen($values['problem_description']) > 2000) {
        $errors[] = 'Describe the problem in 10 to 2,000 characters.';
    }
    if ($values['service_address'] === '' || strlen($values['service_address']) > 255) {
        $errors[] = 'Enter a service address of up to 255 characters.';
    }

    $preferredDate = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $values['preferred_datetime']);
    $dateErrors = DateTimeImmutable::getLastErrors();
    if ($preferredDate === false
        || ($dateErrors !== false && ($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0))
        || $preferredDate->format('Y-m-d\TH:i') !== $values['preferred_datetime']) {
        $errors[] = 'Choose a valid preferred date and time.';
    } elseif ($preferredDate <= new DateTimeImmutable('now')) {
        $errors[] = 'The preferred service time must be in the future.';
    }

    $latitude = null;
    $longitude = null;
    $latitudeInput = $values['customer_lat'];
    $longitudeInput = $values['customer_lng'];
    if (($latitudeInput === '') !== ($longitudeInput === '')) {
        $errors[] = 'Enter both map coordinates, or leave both blank.';
    } elseif ($latitudeInput !== '' && $longitudeInput !== '') {
        if (!is_numeric($latitudeInput) || !is_numeric($longitudeInput)) {
            $errors[] = 'Map coordinates must be numeric.';
        } else {
            $latitude = (float) $latitudeInput;
            $longitude = (float) $longitudeInput;
            if (!is_finite($latitude) || $latitude < -90 || $latitude > 90
                || !is_finite($longitude) || $longitude < -180 || $longitude > 180) {
                $errors[] = 'Latitude must be -90 to 90 and longitude must be -180 to 180.';
            }
        }
    }

    if ($errors === []) {
        try {
            $pdo->beginTransaction();
            $eligibility = $pdo->prepare(
                'SELECT t.id, u.id AS user_id
                 FROM technicians AS t
                 INNER JOIN users AS u ON u.id = t.user_id
                 INNER JOIN technician_services AS ts ON ts.technician_id = t.id
                 INNER JOIN service_categories AS c ON c.id = ts.category_id
                 WHERE t.id = :technician_id
                   AND ts.category_id = :category_id
                   AND t.approval_status = :approval_status
                   AND t.is_available = :is_available
                   AND t.is_restricted = 0
                   AND u.status = :user_status
                   AND NOT EXISTS (
                       SELECT 1 FROM identity_documents AS technician_document
                       WHERE technician_document.user_id = u.id
                         AND technician_document.status <> \'approved\'
                   )
                   AND c.is_active = :category_active
                   AND NOT EXISTS (
                       SELECT 1 FROM bookings AS active_booking
                       WHERE active_booking.technician_id = t.id
                         AND active_booking.status IN (:accepted, :on_the_way, :in_progress)
                   )
                 FOR UPDATE'
            );
            $eligibility->execute([
                'technician_id' => $selectedTechnicianId,
                'category_id' => $selectedCategoryId,
                'approval_status' => 'approved',
                'is_available' => 1,
                'user_status' => 'active',
                'category_active' => 1,
                'accepted' => 'accepted',
                'on_the_way' => 'on_the_way',
                'in_progress' => 'in_progress',
            ]);

            $eligibleTechnician = $eligibility->fetch();
            if (!$eligibleTechnician) {
                $pdo->rollBack();
                $errors[] = 'That technician is no longer available for this service. Please choose another.';
            } else {
                $insertBooking = $pdo->prepare(
                    'INSERT INTO bookings
                     (customer_id, technician_id, category_id, problem_description, service_address,
                      customer_lat, customer_lng, preferred_datetime, status)
                     VALUES
                     (:customer_id, :technician_id, :category_id, :problem_description, :service_address,
                      :customer_lat, :customer_lng, :preferred_datetime, :status)'
                );
                $insertBooking->execute([
                    'customer_id' => (int) $customer['id'],
                    'technician_id' => $selectedTechnicianId,
                    'category_id' => $selectedCategoryId,
                    'problem_description' => $values['problem_description'],
                    'service_address' => $values['service_address'],
                    'customer_lat' => $latitude,
                    'customer_lng' => $longitude,
                    'preferred_datetime' => $preferredDate->format('Y-m-d H:i:s'),
                    'status' => 'pending',
                ]);
                $bookingId = (int) $pdo->lastInsertId();
                add_notification(
                    $pdo,
                    (int) $eligibleTechnician['user_id'],
                    'New service request',
                    'Booking #' . $bookingId . ' for ' . $selectedCategoryName . ' is ready for your review.',
                    '/technician/job_details.php?id=' . $bookingId
                );
                $pdo->commit();
                header('Location: ' . APP_BASE_URL . '/customer/my_bookings.php?booked=1');
                exit;
            }
        } catch (PDOException $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }
}

if ($selectedTechnicianId !== null && !array_filter(
    $availableTechnicians,
    static fn (array $technician): bool => (int) $technician['id'] === $selectedTechnicianId
)) {
    $selectedTechnicianId = null;
}

$pageTitle = 'Book a Service';
$pageScript = '/assets/js/booking-location.js';
require __DIR__ . '/../includes/header.php';
?>
<section class="container py-5">
    <div class="page-heading mb-4">
        <p class="small text-uppercase text-primary fw-bold mb-1">Customer booking</p>
        <h1 class="h2 mb-2">Book a service</h1>
        <p class="text-muted mb-0">Choose a service and an approved, available technician for your request.</p>
    </div>

    <?php if ($errors !== []): ?>
        <div class="alert alert-danger" role="alert">
            <ul class="mb-0">
                <?php foreach ($errors as $message): ?>
                    <li><?= e($message) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>
    <?php if (!$canBook): ?>
        <div class="alert <?= $identityDocument['status'] === 'rejected' ? 'alert-warning' : 'alert-info' ?>" role="status">
            <?php if ($identityDocument['status'] === 'rejected'): ?>
                Your identity document was not approved. Review the reason and resubmit it to book a service.
            <?php else: ?>
                Booking is disabled until an administrator approves your identity document.
            <?php endif; ?>
            <a class="alert-link" href="<?= e(APP_BASE_URL) ?>/account/verification.php">Check verification status</a>
        </div>
    <?php endif; ?>

    <section class="section-card p-4 mb-4">
        <h2 class="h5">1. Choose a service</h2>
        <form class="row g-3 align-items-end" method="get" action="<?= e(APP_BASE_URL) ?>/customer/book_service.php">
            <div class="col-md-8">
                <label class="form-label" for="category_id">Service category</label>
                <select class="form-select" id="category_id" name="category_id" required>
                    <option value="">Select a category</option>
                    <?php foreach ($categories as $category): ?>
                        <option value="<?= (int) $category['id'] ?>"
                            <?= $selectedCategoryId === (int) $category['id'] ? 'selected' : '' ?>>
                            <?= e($category['name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-4">
                <button class="btn btn-outline-primary w-100" type="submit">Show available technicians</button>
            </div>
        </form>
    </section>

    <?php if ($selectedCategoryId !== false && $selectedCategoryId !== null && $selectedCategoryName !== ''): ?>
        <section class="section-card p-4">
            <h2 class="h5">2. Request <?= e($selectedCategoryName) ?></h2>
            <div class="alert alert-warning mt-3" role="note">
                <strong>Important service charge notice:</strong>
                A fixed visit charge of Rs. 300 is payable when the technician reaches your home.
                If the work takes more than 1 hour, additional time charges may apply, and materials used may be charged separately.
                Please confirm any extra charges with the technician before work begins. This booking form does not calculate or collect charges.
            </div>
            <?php if (!$canBook): ?>
                <p class="text-muted mb-0">Submit an approved identity document before placing a service request.</p>
            <?php elseif ($availableTechnicians === []): ?>
                <p class="text-muted mb-0">There are no approved, available technicians for this category right now.</p>
            <?php else: ?>
                <form method="post" action="<?= e(APP_BASE_URL) ?>/customer/book_service.php">
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="category_id" value="<?= (int) $selectedCategoryId ?>">

                    <div class="mb-3">
                        <label class="form-label" for="technician_id">Technician</label>
                        <select class="form-select" id="technician_id" name="technician_id" required>
                            <option value="">Choose a technician</option>
                            <?php foreach ($availableTechnicians as $technician): ?>
                                <option value="<?= (int) $technician['id'] ?>"
                                    <?= $selectedTechnicianId === (int) $technician['id'] ? 'selected' : '' ?>>
                                    <?= e($technician['full_name']) ?>
                                    · <?= number_format((float) $technician['avg_rating'], 1) ?>/5
                                    · <?= (int) $technician['experience_years'] ?> years
                                    · <?= e($technician['base_location']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="problem_description">Describe the problem</label>
                        <textarea class="form-control" id="problem_description" name="problem_description"
                                  rows="4" minlength="10" maxlength="2000" required><?= e($values['problem_description']) ?></textarea>
                    </div>
                    <div class="row g-3">
                        <div class="col-md-7">
                            <label class="form-label" for="service_address">Service address</label>
                            <input class="form-control" id="service_address" name="service_address" type="text"
                                   maxlength="255" value="<?= e($values['service_address']) ?>" required>
                        </div>
                        <div class="col-md-5">
                            <label class="form-label" for="preferred_datetime">Preferred date and time</label>
                            <input class="form-control" id="preferred_datetime" name="preferred_datetime"
                                   type="datetime-local" value="<?= e($values['preferred_datetime']) ?>" required>
                        </div>
                    </div>
                    <fieldset class="mt-4">
                        <legend class="h6">Map coordinates <span class="text-muted fw-normal">(optional)</span></legend>
                        <p class="form-text">Provide both coordinates for live tracking. You can enter them manually or ask your browser for the device's current position.</p>
                        <div class="mb-3">
                            <button id="use-current-location" class="btn btn-sm btn-outline-primary" type="button">
                                Use my current device location
                            </button>
                            <span id="booking-location-feedback" class="small text-muted ms-sm-2" role="status" aria-live="polite">
                                Your location is requested only after you press the button.
                            </span>
                        </div>
                        <div class="row g-3">
                            <div class="col-sm-6">
                                <label class="form-label" for="customer_lat">Latitude</label>
                                <input class="form-control" id="customer_lat" name="customer_lat" type="number"
                                       min="-90" max="90" step="any" value="<?= e($values['customer_lat']) ?>">
                            </div>
                            <div class="col-sm-6">
                                <label class="form-label" for="customer_lng">Longitude</label>
                                <input class="form-control" id="customer_lng" name="customer_lng" type="number"
                                       min="-180" max="180" step="any" value="<?= e($values['customer_lng']) ?>">
                            </div>
                        </div>
                    </fieldset>
                    <div class="d-flex flex-column flex-sm-row gap-2 mt-4">
                        <button class="btn btn-primary btn-lg" type="submit">Submit booking request</button>
                        <a class="btn btn-outline-secondary btn-lg" href="<?= e(APP_BASE_URL) ?>/">Back to search</a>
                    </div>
                </form>
            <?php endif; ?>
        </section>
    <?php endif; ?>
</section>
<?php require __DIR__ . '/../includes/footer.php'; ?>
