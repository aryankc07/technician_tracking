<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth_check.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/functions.php';

require_active_admin($pdo);

$summary = $pdo->query(
    "SELECT
        (SELECT COUNT(*) FROM users WHERE role = 'customer') AS total_customers,
        (SELECT COUNT(*) FROM technicians) AS total_technicians,
        (SELECT COUNT(*) FROM bookings WHERE status IN ('accepted', 'on_the_way', 'in_progress')) AS active_bookings,
        (SELECT COUNT(*) FROM bookings WHERE status = 'completed') AS completed_services,
        (SELECT COUNT(*)
         FROM technicians AS t
         INNER JOIN users AS u ON u.id = t.user_id
         INNER JOIN technician_locations AS tl ON tl.technician_id = t.id
         WHERE t.approval_status = 'approved'
           AND u.status = 'active'
           AND TIMESTAMPDIFF(MICROSECOND, tl.updated_at, CURRENT_TIMESTAMP(6)) <= 60000000) AS technicians_online,
        (SELECT COALESCE(AVG(rating), 0) FROM reviews) AS average_rating,
        (SELECT COUNT(*) FROM complaints WHERE status IN ('open', 'under_review')) AS open_complaints,
        (SELECT COUNT(*) FROM identity_documents WHERE status = 'pending') AS pending_verifications"
)->fetch();

$categoryRows = $pdo->query(
    'SELECT c.name, COUNT(b.id) AS booking_count
     FROM service_categories AS c
     LEFT JOIN bookings AS b ON b.category_id = c.id
     GROUP BY c.id, c.name
     ORDER BY booking_count DESC, c.name ASC'
)->fetchAll();
$categoryLabels = array_map(static fn (array $row): string => (string) $row['name'], $categoryRows);
$categoryCounts = array_map(static fn (array $row): int => (int) $row['booking_count'], $categoryRows);

$bookingStatuses = ['pending', 'accepted', 'rejected', 'on_the_way', 'in_progress', 'completed', 'cancelled'];
$statusRows = $pdo->query(
    'SELECT status, COUNT(*) AS booking_count FROM bookings GROUP BY status'
)->fetchAll();
$statusCountsByName = [];
foreach ($statusRows as $row) {
    $statusCountsByName[(string) $row['status']] = (int) $row['booking_count'];
}
$statusCounts = array_map(
    static fn (string $status): int => $statusCountsByName[$status] ?? 0,
    $bookingStatuses
);
$statusLabels = array_map(
    static fn (string $status): string => ucwords(str_replace('_', ' ', $status)),
    $bookingStatuses
);

$monthStart = new DateTimeImmutable('first day of this month 00:00:00');
$firstMonth = $monthStart->modify('-11 months');
$monthlyStatement = $pdo->prepare(
    "SELECT DATE_FORMAT(created_at, '%Y-%m') AS booking_month, COUNT(*) AS booking_count
     FROM bookings
     WHERE created_at >= :month_start
     GROUP BY booking_month
     ORDER BY booking_month"
);
$monthlyStatement->execute(['month_start' => $firstMonth->format('Y-m-d H:i:s')]);
$monthlyCountsByName = [];
foreach ($monthlyStatement->fetchAll() as $row) {
    $monthlyCountsByName[(string) $row['booking_month']] = (int) $row['booking_count'];
}
$monthlyLabels = [];
$monthlyCounts = [];
for ($monthOffset = 0; $monthOffset < 12; $monthOffset++) {
    $month = $firstMonth->modify('+' . $monthOffset . ' months');
    $monthKey = $month->format('Y-m');
    $monthlyLabels[] = $month->format('M Y');
    $monthlyCounts[] = $monthlyCountsByName[$monthKey] ?? 0;
}

$chartData = json_encode([
    'categories' => ['labels' => $categoryLabels, 'counts' => $categoryCounts],
    'statuses' => ['labels' => $statusLabels, 'counts' => $statusCounts],
    'months' => ['labels' => $monthlyLabels, 'counts' => $monthlyCounts],
], JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

$pageTitle = 'Admin Dashboard';
$includeChartJs = true;
$pageScript = '/assets/js/admin-dashboard.js';
require __DIR__ . '/../includes/header.php';
?>
<section class="container py-5">
    <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-end gap-3 mb-4">
        <div>
            <p class="small text-uppercase text-primary fw-bold mb-1">Administration</p>
            <h1 class="h2 mb-1">Dashboard</h1>
            <p class="text-muted mb-0">Current service activity and platform performance.</p>
        </div>
        <div class="d-flex flex-wrap gap-2">
            <a class="btn btn-outline-danger" href="<?= e(APP_BASE_URL) ?>/admin/complaints.php">
                Review complaints <span class="badge text-bg-danger"><?= (int) $summary['open_complaints'] ?></span>
            </a>
            <a class="btn btn-outline-warning" href="<?= e(APP_BASE_URL) ?>/admin/verifications.php">
                Review identity documents <span class="badge text-bg-warning"><?= (int) $summary['pending_verifications'] ?></span>
            </a>
            <a class="btn btn-outline-primary" href="<?= e(APP_BASE_URL) ?>/admin/bookings.php">Manage bookings</a>
            <a class="btn btn-outline-primary" href="<?= e(APP_BASE_URL) ?>/admin/live_map.php">Live technician map</a>
            <a class="btn btn-outline-primary" href="<?= e(APP_BASE_URL) ?>/admin/performance.php">Performance rankings</a>
        </div>
    </div>

    <div class="row g-3 mb-4">
        <?php
        $statCards = [
            ['Total customers', (int) $summary['total_customers']],
            ['Total technicians', (int) $summary['total_technicians']],
            ['Active bookings', (int) $summary['active_bookings']],
            ['Completed services', (int) $summary['completed_services']],
            ['Technicians online', (int) $summary['technicians_online']],
            ['Average rating', number_format((float) $summary['average_rating'], 2) . ' / 5'],
        ];
        ?>
        <?php foreach ($statCards as [$label, $value]): ?>
            <div class="col-6 col-lg-4 col-xl-2">
                <div class="dashboard-stat section-card p-3 h-100">
                    <span class="text-muted small"><?= e($label) ?></span>
                    <strong class="d-block fs-3"><?= e($value) ?></strong>
                </div>
            </div>
        <?php endforeach; ?>
    </div>

    <script type="application/json" id="admin-chart-data"><?= $chartData ?></script>
    <div class="row g-4">
        <div class="col-lg-7">
            <section class="section-card p-4 h-100">
                <h2 class="h5">Bookings by category</h2>
                <div class="admin-chart-container">
                    <canvas id="bookings-by-category" aria-label="Bookings by service category" role="img"></canvas>
                </div>
            </section>
        </div>
        <div class="col-lg-5">
            <section class="section-card p-4 h-100">
                <h2 class="h5">Bookings by status</h2>
                <div class="admin-chart-container">
                    <canvas id="bookings-by-status" aria-label="Bookings by status" role="img"></canvas>
                </div>
            </section>
        </div>
        <div class="col-12">
            <section class="section-card p-4">
                <h2 class="h5">Monthly bookings</h2>
                <div class="admin-chart-container admin-chart-container-wide">
                    <canvas id="monthly-bookings" aria-label="Monthly bookings during the last 12 months" role="img"></canvas>
                </div>
            </section>
        </div>
    </div>
</section>
<?php require __DIR__ . '/../includes/footer.php'; ?>
