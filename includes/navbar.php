<?php
declare(strict_types=1);

$isSignedIn = !empty($_SESSION['user_id']) && isset($_SESSION['role']);
$role = $isSignedIn ? (string) $_SESSION['role'] : '';
?>
<nav class="navbar navbar-expand-lg navbar-dark site-navbar">
    <div class="container">
        <a class="navbar-brand fw-bold" href="<?= e(APP_BASE_URL) ?>/">
            <span class="brand-mark">T</span> Technician Tracking
        </a>
        <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#mainNavigation"
                aria-controls="mainNavigation" aria-expanded="false" aria-label="Toggle navigation">
            <span class="navbar-toggler-icon"></span>
        </button>
        <div class="collapse navbar-collapse" id="mainNavigation">
            <ul class="navbar-nav ms-auto align-items-lg-center gap-lg-2">
                <?php if ($isSignedIn): ?>
                    <li class="nav-item">
                        <a class="nav-link" href="<?= e(role_home_url($role)) ?>">Dashboard</a>
                    </li>
                    <?php if ($role === 'customer'): ?>
                        <li class="nav-item">
                            <a class="nav-link" href="<?= e(APP_BASE_URL) ?>/customer/my_bookings.php">My bookings</a>
                        </li>
                        <li class="nav-item">
                            <a class="nav-link" href="<?= e(APP_BASE_URL) ?>/customer/profile.php">Profile</a>
                        </li>
                    <?php elseif ($role === 'technician'): ?>
                        <?php if (($_SESSION['approval_status'] ?? '') === 'approved'): ?>
                            <li class="nav-item">
                                <a class="nav-link" href="<?= e(APP_BASE_URL) ?>/technician/jobs.php">My jobs</a>
                            </li>
                            <li class="nav-item">
                                <a class="nav-link" href="<?= e(APP_BASE_URL) ?>/technician/history.php">History</a>
                            </li>
                            <li class="nav-item">
                                <a class="nav-link" href="<?= e(APP_BASE_URL) ?>/technician/availability.php">Availability</a>
                            </li>
                        <?php endif; ?>
                        <li class="nav-item">
                            <a class="nav-link" href="<?= e(APP_BASE_URL) ?>/technician/profile.php">Profile</a>
                        </li>
                    <?php elseif ($role === 'admin'): ?>
                        <li class="nav-item dropdown">
                            <button class="nav-link dropdown-toggle" id="admin-navigation-toggle" type="button"
                                    data-bs-toggle="dropdown" aria-expanded="false">
                                Admin tools
                            </button>
                            <ul class="dropdown-menu dropdown-menu-end" aria-labelledby="admin-navigation-toggle">
                                <li><a class="dropdown-item" href="<?= e(APP_BASE_URL) ?>/admin/customers.php">Customers</a></li>
                                <li><a class="dropdown-item" href="<?= e(APP_BASE_URL) ?>/admin/technicians.php">Technicians</a></li>
                                <li><a class="dropdown-item" href="<?= e(APP_BASE_URL) ?>/admin/verifications.php">Identity verification</a></li>
                                <li><a class="dropdown-item" href="<?= e(APP_BASE_URL) ?>/admin/complaints.php">Customer complaints</a></li>
                                <li><a class="dropdown-item" href="<?= e(APP_BASE_URL) ?>/admin/categories.php">Categories</a></li>
                                <li><a class="dropdown-item" href="<?= e(APP_BASE_URL) ?>/admin/bookings.php">Bookings</a></li>
                                <li><a class="dropdown-item" href="<?= e(APP_BASE_URL) ?>/admin/reviews.php">Reviews</a></li>
                                <li><a class="dropdown-item" href="<?= e(APP_BASE_URL) ?>/admin/reports.php">Reports</a></li>
                                <li><a class="dropdown-item" href="<?= e(APP_BASE_URL) ?>/admin/performance.php">Performance rankings</a></li>
                                <li><a class="dropdown-item" href="<?= e(APP_BASE_URL) ?>/admin/live_map.php">Live map</a></li>
                            </ul>
                        </li>
                    <?php endif; ?>
                    <?php if (in_array($role, ['customer', 'technician'], true)): ?>
                        <li class="nav-item">
                            <a class="nav-link" href="<?= e(APP_BASE_URL) ?>/account/verification.php">Verification</a>
                        </li>
                    <?php endif; ?>
                    <li class="nav-item dropdown" id="notification-center"
                        data-notifications-url="<?= e(APP_BASE_URL) ?>/api/notifications.php"
                        data-csrf-token="<?= e(csrf_token()) ?>">
                        <button class="nav-link dropdown-toggle" id="notification-toggle" type="button"
                                data-bs-toggle="dropdown" aria-expanded="false">
                            Notifications
                            <span class="badge rounded-pill text-bg-danger" id="notification-unread-count" hidden>0</span>
                        </button>
                        <div class="dropdown-menu dropdown-menu-end notification-menu p-0" aria-labelledby="notification-toggle">
                            <div class="notification-menu-header d-flex justify-content-between align-items-center gap-3 p-3">
                                <strong>Notifications</strong>
                                <button class="btn btn-sm btn-link p-0" id="notification-mark-all" type="button" disabled>
                                    Mark all read
                                </button>
                            </div>
                            <div class="notification-list" id="notification-list" aria-live="polite">
                                <p class="small text-muted p-3 mb-0" id="notification-status" role="status">Loading notifications...</p>
                            </div>
                        </div>
                    </li>
                    <li class="nav-item">
                        <?php if ($role === 'admin'): ?>
                            <a class="nav-link nav-user" href="<?= e(APP_BASE_URL) ?>/admin/profile.php">
                                <?= e($_SESSION['full_name'] ?? 'Account') ?>
                            </a>
                        <?php else: ?>
                            <span class="nav-link nav-user"><?= e($_SESSION['full_name'] ?? 'Account') ?></span>
                        <?php endif; ?>
                    </li>
                    <li class="nav-item">
                        <form action="<?= e(APP_BASE_URL) ?>/auth/logout.php" method="post" class="d-inline">
                            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                            <button class="btn btn-sm btn-outline-light nav-logout" type="submit">Sign out</button>
                        </form>
                    </li>
                <?php else: ?>
                    <li class="nav-item">
                        <a class="nav-link" href="<?= e(APP_BASE_URL) ?>/">Home</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link" href="<?= e(APP_BASE_URL) ?>/auth/login.php">Sign in</a>
                    </li>
                    <li class="nav-item">
                        <a class="btn btn-sm btn-light text-primary fw-semibold px-3" href="<?= e(APP_BASE_URL) ?>/auth/register.php">
                            Create account
                        </a>
                    </li>
                <?php endif; ?>
            </ul>
        </div>
    </div>
</nav>
