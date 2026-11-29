<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth_check.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/functions.php';

require_active_admin($pdo);

$technicianRatings = $pdo->query(
    "SELECT u.full_name, t.base_location,
            COALESCE(review_stats.review_count, 0) AS review_count,
            review_stats.average_rating,
            COALESCE(job_stats.completed_jobs, 0) AS completed_jobs
     FROM technicians AS t
     INNER JOIN users AS u ON u.id = t.user_id
     LEFT JOIN (
         SELECT technician_id, COUNT(*) AS review_count, AVG(rating) AS average_rating
         FROM reviews
         GROUP BY technician_id
     ) AS review_stats ON review_stats.technician_id = t.id
     LEFT JOIN (
         SELECT technician_id, SUM(status = 'completed') AS completed_jobs
         FROM bookings
         GROUP BY technician_id
     ) AS job_stats ON job_stats.technician_id = t.id
     ORDER BY CASE WHEN COALESCE(review_stats.review_count, 0) = 0 THEN 1 ELSE 0 END,
              review_stats.average_rating DESC,
              COALESCE(review_stats.review_count, 0) DESC,
              COALESCE(job_stats.completed_jobs, 0) DESC,
              u.full_name ASC"
)->fetchAll();

$technicianJobs = $pdo->query(
    "SELECT u.full_name, t.base_location,
            COUNT(b.id) AS total_jobs,
            COALESCE(SUM(b.status = 'completed'), 0) AS completed_jobs
     FROM technicians AS t
     INNER JOIN users AS u ON u.id = t.user_id
     LEFT JOIN bookings AS b ON b.technician_id = t.id
     GROUP BY t.id, u.full_name, t.base_location
     ORDER BY completed_jobs DESC, total_jobs DESC, u.full_name ASC"
)->fetchAll();

$customerUsage = $pdo->query(
    "SELECT u.full_name, c.address,
            COALESCE(booking_stats.completed_services, 0) AS completed_services,
            COALESCE(booking_stats.total_bookings, 0) AS total_bookings
     FROM customers AS c
     INNER JOIN users AS u ON u.id = c.user_id
     LEFT JOIN (
         SELECT customer_id,
                COUNT(*) AS total_bookings,
                SUM(status = 'completed') AS completed_services
         FROM bookings
         GROUP BY customer_id
     ) AS booking_stats ON booking_stats.customer_id = c.id
     ORDER BY completed_services DESC, total_bookings DESC, u.full_name ASC"
)->fetchAll();

$pageTitle = 'Performance Rankings';
require __DIR__ . '/../includes/header.php';
?>
<section class="container py-5">
    <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-end gap-3 mb-4">
        <div>
            <p class="small text-uppercase text-primary fw-bold mb-1">Administration</p>
            <h1 class="h2 mb-1">Performance rankings</h1>
            <p class="text-muted mb-0">Compare technician ratings and completed work, and see customer service usage.</p>
        </div>
        <a class="btn btn-outline-secondary" href="<?= e(APP_BASE_URL) ?>/admin/dashboard.php">Back to dashboard</a>
    </div>

    <section class="section-card p-3 p-lg-4 mb-4">
        <h2 class="h5">Top-rated technicians</h2>
        <p class="text-muted small">Ranked by average review rating. Technicians without reviews appear last.</p>
        <?php if ($technicianRatings === []): ?>
            <p class="text-muted mb-0">No technician accounts are available.</p>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table align-middle mb-0">
                    <thead>
                    <tr>
                        <th scope="col">Rank</th>
                        <th scope="col">Technician</th>
                        <th scope="col">Base location</th>
                        <th scope="col">Average rating</th>
                        <th scope="col">Reviews</th>
                        <th scope="col">Completed jobs</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($technicianRatings as $index => $technician): ?>
                        <tr>
                            <th scope="row"><?= $index + 1 ?></th>
                            <td><?= e($technician['full_name']) ?></td>
                            <td><?= e($technician['base_location']) ?></td>
                            <td>
                                <?= (int) $technician['review_count'] === 0
                                    ? 'Not rated'
                                    : number_format((float) $technician['average_rating'], 2) . ' / 5' ?>
                            </td>
                            <td><?= (int) $technician['review_count'] ?></td>
                            <td><?= (int) $technician['completed_jobs'] ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>

    <section class="section-card p-3 p-lg-4 mb-4">
        <h2 class="h5">Technician jobs completed</h2>
        <p class="text-muted small">Ranked from the most completed jobs to the fewest; every technician is included.</p>
        <?php if ($technicianJobs === []): ?>
            <p class="text-muted mb-0">No technician accounts are available.</p>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table align-middle mb-0">
                    <thead>
                    <tr>
                        <th scope="col">Rank</th>
                        <th scope="col">Technician</th>
                        <th scope="col">Base location</th>
                        <th scope="col">Completed jobs</th>
                        <th scope="col">All bookings</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($technicianJobs as $index => $technician): ?>
                        <tr>
                            <th scope="row"><?= $index + 1 ?></th>
                            <td><?= e($technician['full_name']) ?></td>
                            <td><?= e($technician['base_location']) ?></td>
                            <td><?= (int) $technician['completed_jobs'] ?></td>
                            <td><?= (int) $technician['total_jobs'] ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>

    <section class="section-card p-3 p-lg-4">
        <h2 class="h5">Customer service usage</h2>
        <p class="text-muted small">Ranked from most to fewest completed services; all customer accounts are included.</p>
        <?php if ($customerUsage === []): ?>
            <p class="text-muted mb-0">No customer accounts are available.</p>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table align-middle mb-0">
                    <thead>
                    <tr>
                        <th scope="col">Rank</th>
                        <th scope="col">Customer</th>
                        <th scope="col">Address</th>
                        <th scope="col">Completed services</th>
                        <th scope="col">All bookings</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($customerUsage as $index => $customer): ?>
                        <tr>
                            <th scope="row"><?= $index + 1 ?></th>
                            <td><?= e($customer['full_name']) ?></td>
                            <td><?= e($customer['address'] ?? 'Not provided') ?></td>
                            <td><?= (int) $customer['completed_services'] ?></td>
                            <td><?= (int) $customer['total_bookings'] ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>
</section>
<?php require __DIR__ . '/../includes/footer.php'; ?>
