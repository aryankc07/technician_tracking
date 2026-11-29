<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth_check.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/functions.php';

$technician = current_technician($pdo);
$jobsStatement = $pdo->prepare(
    "SELECT b.id, b.problem_description, b.service_address, b.preferred_datetime, b.status,
            c.name AS category_name, u.full_name AS customer_name
     FROM bookings AS b
     INNER JOIN customers AS customer ON customer.id = b.customer_id
     INNER JOIN users AS u ON u.id = customer.user_id
     INNER JOIN service_categories AS c ON c.id = b.category_id
     WHERE b.technician_id = :technician_id
       AND b.status IN ('pending', 'accepted', 'on_the_way', 'in_progress')
     ORDER BY CASE b.status
                  WHEN 'pending' THEN 1
                  WHEN 'accepted' THEN 2
                  WHEN 'on_the_way' THEN 3
                  ELSE 4
              END,
              b.preferred_datetime ASC,
              b.created_at DESC"
);
$jobsStatement->execute(['technician_id' => $technician['id']]);
$jobs = $jobsStatement->fetchAll();

$statusClasses = [
    'pending' => 'text-bg-warning',
    'accepted' => 'text-bg-primary',
    'on_the_way' => 'text-bg-info',
    'in_progress' => 'text-bg-primary',
];

$pageTitle = 'My Jobs';
require __DIR__ . '/../includes/header.php';
?>
<section class="container py-5">
    <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-end gap-3 mb-4">
        <div>
            <p class="small text-uppercase text-primary fw-bold mb-1">Technician workspace</p>
            <h1 class="h2 mb-1">My jobs</h1>
            <p class="text-muted mb-0">Review requests assigned to you and keep each job status current.</p>
        </div>
        <a class="btn btn-outline-primary" href="<?= e(APP_BASE_URL) ?>/technician/history.php">View history</a>
    </div>

    <?php if ($jobs === []): ?>
        <div class="section-card p-5 text-center">
            <h2 class="h5">No open requests</h2>
            <p class="text-muted mb-0">New requests assigned to your services will appear here.</p>
        </div>
    <?php else: ?>
        <div class="row g-3">
            <?php foreach ($jobs as $job): ?>
                <?php
                $status = (string) $job['status'];
                $statusClass = $statusClasses[$status] ?? 'text-bg-secondary';
                $preferredDate = new DateTimeImmutable($job['preferred_datetime']);
                ?>
                <div class="col-12">
                    <article class="section-card p-4">
                        <div class="d-flex flex-column flex-lg-row justify-content-between gap-3">
                            <div>
                                <div class="d-flex flex-wrap gap-2 align-items-center mb-2">
                                    <h2 class="h5 mb-0"><?= e($job['category_name']) ?></h2>
                                    <span class="badge <?= e($statusClass) ?>"><?= e(ucwords(str_replace('_', ' ', $status))) ?></span>
                                    <span class="small text-muted">Booking #<?= (int) $job['id'] ?></span>
                                </div>
                                <p class="mb-2"><?= e($job['problem_description']) ?></p>
                                <p class="small text-muted mb-0">
                                    Customer: <strong><?= e($job['customer_name']) ?></strong>
                                    · <?= e($job['service_address']) ?>
                                    · Preferred <?= e($preferredDate->format('M j, Y g:i A')) ?>
                                </p>
                            </div>
                            <a class="btn btn-outline-primary align-self-lg-center"
                               href="<?= e(APP_BASE_URL) ?>/technician/job_details.php?id=<?= (int) $job['id'] ?>">
                                View job
                            </a>
                        </div>
                    </article>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</section>
<?php require __DIR__ . '/../includes/footer.php'; ?>
