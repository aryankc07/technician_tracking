<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth_check.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/functions.php';

$technician = current_technician($pdo);
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfValue = $_POST['csrf_token'] ?? null;
    $csrfToken = is_string($csrfValue) ? $csrfValue : null;
    $availabilityValue = $_POST['is_available'] ?? null;
    $requestedAvailability = is_string($availabilityValue) && in_array($availabilityValue, ['0', '1'], true)
        ? (int) $availabilityValue
        : null;

    if (!verify_csrf_token($csrfToken)) {
        http_response_code(419);
        $errors[] = 'Your form session expired. Reload the page and try again.';
    } elseif ($requestedAvailability === null) {
        $errors[] = 'Choose a valid availability status.';
    } else {
        try {
            $pdo->beginTransaction();
            $lockedTechnician = $pdo->prepare(
                'SELECT t.id, t.is_available, t.is_restricted, t.approval_status, u.status AS user_status
                 FROM technicians AS t
                 INNER JOIN users AS u ON u.id = t.user_id
                 WHERE t.id = :technician_id
                 FOR UPDATE'
            );
            $lockedTechnician->execute(['technician_id' => $technician['id']]);
            $currentState = $lockedTechnician->fetch();

            if (!$currentState
                || $currentState['approval_status'] !== 'approved'
                || $currentState['user_status'] !== 'active') {
                $pdo->rollBack();
                $errors[] = 'Your technician account is no longer approved.';
            } elseif ((bool) $currentState['is_restricted'] && $requestedAvailability === 1) {
                $pdo->rollBack();
                $errors[] = 'An administrator has restricted new assignments. Contact the administrator before becoming available.';
            } else {
                $activeJobs = $pdo->prepare(
                    "SELECT id FROM bookings
                     WHERE technician_id = :technician_id
                       AND status IN ('accepted', 'on_the_way', 'in_progress')
                     LIMIT 1
                     FOR UPDATE"
                );
                $activeJobs->execute(['technician_id' => $technician['id']]);
                if ($activeJobs->fetch()) {
                    $pdo->rollBack();
                    $errors[] = 'Availability is managed by your active job and cannot be changed until it is completed.';
                } else {
                    $update = $pdo->prepare(
                        'UPDATE technicians SET is_available = :is_available WHERE id = :technician_id'
                    );
                    $update->execute([
                        'is_available' => $requestedAvailability,
                        'technician_id' => $technician['id'],
                    ]);
                    $pdo->commit();
                    header(
                        'Location: ' . APP_BASE_URL . '/technician/availability.php?updated='
                        . $requestedAvailability
                    );
                    exit;
                }
            }
        } catch (PDOException $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }
}

$stateStatement = $pdo->prepare('SELECT is_available, is_restricted FROM technicians WHERE id = :technician_id');
$stateStatement->execute(['technician_id' => $technician['id']]);
$availabilityState = $stateStatement->fetch();
$isAvailable = (bool) $availabilityState['is_available'];
$isRestricted = (bool) $availabilityState['is_restricted'];
$activeJobStatement = $pdo->prepare(
    "SELECT id FROM bookings
     WHERE technician_id = :technician_id
       AND status IN ('accepted', 'on_the_way', 'in_progress')
     LIMIT 1"
);
$activeJobStatement->execute(['technician_id' => $technician['id']]);
$hasActiveJob = (bool) $activeJobStatement->fetchColumn();
$notice = match ($_GET['updated'] ?? '') {
    '1' => 'You are now marked available for new service requests.',
    '0' => 'You are now marked unavailable for new service requests.',
    default => '',
};

$pageTitle = 'Availability';
require __DIR__ . '/../includes/header.php';
?>
<section class="container py-5">
    <div class="page-heading mb-4">
        <p class="small text-uppercase text-primary fw-bold mb-1">Technician workspace</p>
        <h1 class="h2 mb-2">Availability</h1>
        <p class="text-muted mb-0">Choose whether customers can request your services.</p>
    </div>

    <?php if ($notice !== ''): ?>
        <div class="alert alert-success" role="status"><?= e($notice) ?></div>
    <?php endif; ?>
    <?php if ($errors !== []): ?>
        <div class="alert alert-danger" role="alert">
            <?php foreach ($errors as $message): ?>
                <p class="mb-0"><?= e($message) ?></p>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <div class="section-card p-4 p-md-5">
        <p class="mb-3">Current status:
            <span class="badge <?= $isAvailable ? 'text-bg-success' : 'text-bg-secondary' ?>">
                <?= $isAvailable ? 'Available' : 'Unavailable' ?>
            </span>
        </p>
        <?php if ($isRestricted): ?>
            <div class="alert alert-warning">An administrator has restricted new assignments for your account. You can continue existing jobs, but cannot accept new requests or become available. Contact the administrator for details.</div>
        <?php else: ?>
            <p class="text-muted">You cannot change availability while a job is accepted, on the way, or in progress. Completing an active job normally makes you available again.</p>
        <?php endif; ?>
        <form method="post" action="<?= e(APP_BASE_URL) ?>/technician/availability.php" class="d-flex flex-wrap gap-2">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <button class="btn btn-success" name="is_available" value="1" type="submit"
                    <?= $isAvailable || $hasActiveJob || $isRestricted ? 'disabled' : '' ?>>Set available</button>
            <button class="btn btn-outline-secondary" name="is_available" value="0" type="submit"
                    <?= !$isAvailable || $hasActiveJob ? 'disabled' : '' ?>>Set unavailable</button>
        </form>
    </div>
</section>
<?php require __DIR__ . '/../includes/footer.php'; ?>
