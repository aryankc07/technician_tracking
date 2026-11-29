<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth_check.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/functions.php';

require_active_admin($pdo);

$includeLeafletAssets = true;
$pageScript = '/assets/js/admin-map.js';
$pageTitle = 'Live Technician Map';
require __DIR__ . '/../includes/header.php';
?>
<section class="container py-5">
    <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-end gap-3 mb-4">
        <div>
            <p class="small text-uppercase text-primary fw-bold mb-1">Administration</p>
            <h1 class="h2 mb-1">Live technician map</h1>
            <p class="text-muted mb-0">Approved technicians with a saved location. Positions refresh every 10 seconds. Switch between street and satellite imagery using the map control.</p>
        </div>
        <a class="btn btn-outline-secondary" href="<?= e(APP_BASE_URL) ?>/admin/dashboard.php">Back to dashboard</a>
    </div>

    <div id="admin-technician-map" data-api-url="<?= e(APP_BASE_URL) ?>/api/get_all_technicians.php"
         class="section-card p-3 p-lg-4">
        <div class="d-flex flex-column flex-sm-row justify-content-between gap-3 mb-3">
            <p id="admin-map-status" class="small text-muted mb-0" role="status" aria-live="polite">
                Loading technician locations...
            </p>
            <div class="d-flex flex-wrap gap-3 small" aria-label="Map legend">
                <span><i class="map-legend-dot is-available"></i>Available</span>
                <span><i class="map-legend-dot is-busy"></i>Busy</span>
                <span><i class="map-legend-dot is-unavailable"></i>Unavailable</span>
                <span><i class="map-legend-dot is-stale"></i>Offline / stale</span>
            </div>
        </div>
        <div id="admin-technician-map-canvas" class="tracking-map"
             aria-label="Map showing technicians who have shared their latest location"></div>
        <p id="admin-map-tile-status" class="small text-muted mt-2 mb-0" role="status" aria-live="polite">
            Street map selected. Map imagery requires an internet connection.
        </p>
        <p class="form-text mt-2 mb-0">
            Location accuracy is device-reported when available. Positions older than 60 seconds are marked offline or stale.
        </p>
    </div>
</section>
<?php require __DIR__ . '/../includes/footer.php'; ?>
