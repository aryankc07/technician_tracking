<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth_check.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/functions.php';

$technician = current_technician($pdo);
$historyStatement = $pdo->prepare(
    "SELECT b.id, b.problem_description, b.service_address, b.preferred_datetime, b.status,
            b.updated_at, c.name AS category_name, u.full_name AS customer_name
     FROM bookings AS b
     INNER JOIN customers AS customer ON customer.id = b.customer_id
     INNER JOIN users AS u ON u.id = customer.user_id
     INNER JOIN service_categories AS c ON c.id = b.category_id
     WHERE b.technician_id = :technician_id
       AND b.status IN ('completed', 'rejected', 'cancelled')
     ORDER BY b.updated_at DESC, b.id DESC"
);
$historyStatement->execute(['technician_id' => $technician['id']]);
$history = $historyStatement->fetchAll();

$pageTitle = 'Job History';
require __DIR__ . '/../includes/header.php';
?>
<section class="container py-5">
    <div class="d-flex justify-content-between align-items-end gap-3 mb-4">
        <div>
            <p class="small text-uppercase text-primary fw-bold mb-1">Technician workspace</p>
            <h1 class="h2 mb-1">Job history</h1>
            <p class="text-muted mb-0">Completed and closed requests assigned to you.</p>
        </div>
        <a class="btn btn-outline-primary" href="<?= e(APP_BASE_URL) ?>/technician/jobs.php">Open jobs</a>
    </div>

    <?php if ($history === []): ?>
        <div class="section-card p-5 text-center">
            <h2 class="h5">No completed or closed jobs yet</h2>
            <p class="text-muted mb-0">Finished service requests will appear here.</p>
        </div>
    <?php else: ?>
        <div class="table-responsive section-card p-3">
            <table class="table align-middle mb-0">
                <thead>
                <tr>
                    <th scope="col">Service</th>
                    <th scope="col">Customer</th>
                    <th scope="col">Preferred time</th>
                    <th scope="col">Status</th>
                    <th scope="col">Request</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($history as $job): ?>
                    <?php
                    $status = (string) $job['status'];
                    $statusClass = match ($status) {
                        'completed' => 'text-bg-success',
                        'rejected' => 'text-bg-danger',
                        default => 'text-bg-secondary',
                    };
                    ?>
                    <tr>
                        <td><?= e($job['category_name']) ?></td>
                        <td><?= e($job['customer_name']) ?></td>
                        <td><?= e((new DateTimeImmutable($job['preferred_datetime']))->format('M j, Y g:i A')) ?></td>
                        <td><span class="badge <?= e($statusClass) ?>"><?= e(ucwords(str_replace('_', ' ', $status))) ?></span></td>
                        <td><a href="<?= e(APP_BASE_URL) ?>/technician/job_details.php?id=<?= (int) $job['id'] ?>">View details</a></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>
<?php require __DIR__ . '/../includes/footer.php'; ?>
