<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth_check.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/functions.php';

require_active_admin($pdo);

$summary = $pdo->query(
    "SELECT COUNT(*) AS total,
            COALESCE(SUM(status = 'completed'), 0) AS completed,
            COALESCE(SUM(status IN ('accepted', 'on_the_way', 'in_progress')), 0) AS active,
            COALESCE(SUM(status = 'cancelled'), 0) AS cancelled
     FROM bookings"
)->fetch();
$categoryStatement = $pdo->query(
    "SELECT c.name, COUNT(b.id) AS total_bookings,
            COALESCE(SUM(b.status = 'completed'), 0) AS completed_bookings,
            ROUND(AVG(r.rating), 2) AS average_rating
     FROM service_categories AS c
     LEFT JOIN bookings AS b ON b.category_id = c.id
     LEFT JOIN reviews AS r ON r.booking_id = b.id
     GROUP BY c.id, c.name
     ORDER BY total_bookings DESC, c.name ASC"
);
$categoryRows = $categoryStatement->fetchAll();
$technicianStatement = $pdo->query(
    "SELECT u.full_name, t.base_location, t.avg_rating,
            COUNT(DISTINCT CASE WHEN b.status = 'completed' THEN b.id END) AS completed_jobs,
            COUNT(DISTINCT b.id) AS total_jobs
     FROM technicians AS t
     INNER JOIN users AS u ON u.id = t.user_id
     LEFT JOIN bookings AS b ON b.technician_id = t.id
     GROUP BY t.id, u.full_name, t.base_location, t.avg_rating
     ORDER BY completed_jobs DESC, t.avg_rating DESC, u.full_name ASC
     LIMIT 10"
);
$technicianRows = $technicianStatement->fetchAll();

$pageTitle = 'Reports';
require __DIR__ . '/../includes/header.php';
?>
<section class="container py-5">
    <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-end gap-3 mb-4">
        <div>
            <p class="small text-uppercase text-primary fw-bold mb-1">Administration</p>
            <h1 class="h2 mb-1">Reports</h1>
            <p class="text-muted mb-0">Service totals and technician performance from recorded bookings and reviews.</p>
        </div>
        <a class="btn btn-outline-secondary" href="<?= e(APP_BASE_URL) ?>/admin/dashboard.php">Back to dashboard</a>
    </div>

    <div class="row g-3 mb-4">
        <?php foreach ([
            ['All bookings', (int) $summary['total']],
            ['Completed', (int) $summary['completed']],
            ['Active now', (int) $summary['active']],
            ['Cancelled', (int) $summary['cancelled']],
        ] as [$label, $value]): ?>
            <div class="col-6 col-lg-3">
                <div class="dashboard-stat section-card p-3 h-100">
                    <span class="text-muted small"><?= e($label) ?></span>
                    <strong class="d-block fs-3"><?= (int) $value ?></strong>
                </div>
            </div>
        <?php endforeach; ?>
    </div>

    <section class="section-card p-3 p-lg-4 mb-4">
        <h2 class="h5">Service category performance</h2>
        <?php if ($categoryRows === []): ?>
            <p class="text-muted mb-0">No categories are available.</p>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table align-middle mb-0">
                    <thead>
                    <tr>
                        <th scope="col">Category</th>
                        <th scope="col">Bookings</th>
                        <th scope="col">Completed</th>
                        <th scope="col">Average review</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($categoryRows as $row): ?>
                        <tr>
                            <th scope="row"><?= e($row['name']) ?></th>
                            <td><?= (int) $row['total_bookings'] ?></td>
                            <td><?= (int) $row['completed_bookings'] ?></td>
                            <td><?= $row['average_rating'] === null ? 'No reviews' : number_format((float) $row['average_rating'], 2) . ' / 5' ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>

    <section class="section-card p-3 p-lg-4">
        <h2 class="h5">Technician performance</h2>
        <?php if ($technicianRows === []): ?>
            <p class="text-muted mb-0">No technician accounts are available.</p>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table align-middle mb-0">
                    <thead>
                    <tr>
                        <th scope="col">Technician</th>
                        <th scope="col">Base location</th>
                        <th scope="col">Completed jobs</th>
                        <th scope="col">All bookings</th>
                        <th scope="col">Average rating</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($technicianRows as $row): ?>
                        <tr>
                            <th scope="row"><?= e($row['full_name']) ?></th>
                            <td><?= e($row['base_location']) ?></td>
                            <td><?= (int) $row['completed_jobs'] ?></td>
                            <td><?= (int) $row['total_jobs'] ?></td>
                            <td><?= number_format((float) $row['avg_rating'], 2) ?> / 5</td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>
</section>
<?php require __DIR__ . '/../includes/footer.php'; ?>
