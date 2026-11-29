<?php
declare(strict_types=1);

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/auth_check.php';

initialize_demo_account_passwords($pdo);

$locations = [
    'kathmandu' => ['label' => 'Kathmandu - Thamel', 'latitude' => 27.7152, 'longitude' => 85.3123],
    'new-road' => ['label' => 'Kathmandu - New Road', 'latitude' => 27.7048, 'longitude' => 85.3076],
    'baneshwor' => ['label' => 'Kathmandu - Baneshwor', 'latitude' => 27.6915, 'longitude' => 85.3420],
    'patan' => ['label' => 'Lalitpur - Patan Dhoka', 'latitude' => 27.6766, 'longitude' => 85.3247],
    'jawalakhel' => ['label' => 'Lalitpur - Jawalakhel', 'latitude' => 27.6738, 'longitude' => 85.3150],
    'bhaktapur' => ['label' => 'Bhaktapur - Durbar Square', 'latitude' => 27.6720, 'longitude' => 85.4280],
];

$categoryStatement = $pdo->query(
    'SELECT id, name, description FROM service_categories WHERE is_active = 1 ORDER BY name'
);
$categories = $categoryStatement->fetchAll();

$selectedCategoryId = null;
$selectedCategoryName = '';
$selectedLocation = 'kathmandu';
$recommendationOriginLabel = '';
$recommendations = [];
$searchError = '';
$isPost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
$input = $isPost ? $_POST : $_GET;
$searchSubmitted = isset($input['search']) && $input['search'] === '1';
$useCurrentLocation = isset($input['use_current_location'])
    && $input['use_current_location'] === '1';

if ($isPost) {
    $csrfValue = $_POST['csrf_token'] ?? null;
    $csrfToken = is_string($csrfValue) ? $csrfValue : null;
    if (!verify_csrf_token($csrfToken)) {
        $searchSubmitted = true;
        $searchError = 'Your search session expired. Reload the page and try again.';
    }
}

$locationValue = $input['location'] ?? null;
if (is_string($locationValue) && isset($locations[$locationValue])) {
    $selectedLocation = $locationValue;
} elseif ($searchSubmitted && $searchError === '') {
    $searchError = 'Choose a location from the list.';
}

if ($searchSubmitted && $searchError === '') {
    $categoryValue = $input['category_id'] ?? null;
    $parsedCategoryId = is_string($categoryValue)
        ? filter_var($categoryValue, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
        : false;

    if ($parsedCategoryId === false) {
        $searchError = 'Choose a service category to find matching technicians.';
    } else {
        foreach ($categories as $category) {
            if ((int) $category['id'] === $parsedCategoryId) {
                $selectedCategoryName = $category['name'];
                break;
            }
        }

        if ($selectedCategoryName === '') {
            $searchError = 'That service category is not currently available.';
        } else {
            $selectedCategoryId = $parsedCategoryId;
            $origin = $locations[$selectedLocation];
            $recommendationOriginLabel = $origin['label'];

            if ($useCurrentLocation) {
                $latitudeValue = $input['origin_latitude'] ?? null;
                $longitudeValue = $input['origin_longitude'] ?? null;
                $latitude = is_string($latitudeValue) && is_numeric($latitudeValue)
                    ? (float) $latitudeValue
                    : null;
                $longitude = is_string($longitudeValue) && is_numeric($longitudeValue)
                    ? (float) $longitudeValue
                    : null;

                if ($latitude === null || $latitude < -90 || $latitude > 90
                    || $longitude === null || $longitude < -180 || $longitude > 180) {
                    $searchError = 'Your current location could not be read. Choose an area or try the location button again.';
                } else {
                    $origin['latitude'] = $latitude;
                    $origin['longitude'] = $longitude;
                    $recommendationOriginLabel = 'your current location';
                }
            }

            if ($searchError === '') {
                $recommendations = recommend_technicians(
                    $pdo,
                    $selectedCategoryId,
                    $origin['latitude'],
                    $origin['longitude']
                );
            }
        }
    }
}

$pageTitle = 'Find a Technician';
$pageScript = '/assets/js/nearby-search.js';
require __DIR__ . '/includes/header.php';
?>
<section class="home-hero">
    <div class="container py-5 py-lg-6">
        <div class="row align-items-center g-4">
            <div class="col-lg-7">
                <p class="hero-eyebrow">Reliable help around the Kathmandu Valley</p>
                <h1 class="display-5 fw-bold hero-title">Find the Right Technician Near You</h1>
                <p class="lead hero-copy">Compare trusted local service professionals by distance, experience, and customer rating.</p>
            </div>
            <div class="col-lg-5">
                <div class="search-panel">
                    <h2 class="h5 fw-bold mb-3">What needs fixing?</h2>
                    <form id="technician-search-form" method="post" action="<?= e(APP_BASE_URL) ?>/">
                        <input type="hidden" name="search" value="1">
                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                        <input type="hidden" id="use-current-location" name="use_current_location" value="0">
                        <input type="hidden" id="origin-latitude" name="origin_latitude" value="">
                        <input type="hidden" id="origin-longitude" name="origin_longitude" value="">
                        <div class="mb-3">
                            <label class="form-label" for="category_id">Service category</label>
                            <select class="form-select" id="category_id" name="category_id" required>
                                <option value="">Select a service</option>
                                <?php foreach ($categories as $category): ?>
                                    <option value="<?= (int) $category['id'] ?>"
                                        <?= $selectedCategoryId === (int) $category['id'] ? 'selected' : '' ?>>
                                        <?= e($category['name']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="mb-3">
                            <label class="form-label" for="location">Your area</label>
                            <select class="form-select" id="location" name="location" required>
                                <?php foreach ($locations as $key => $location): ?>
                                    <option value="<?= e($key) ?>" <?= $selectedLocation === $key ? 'selected' : '' ?>>
                                        <?= e($location['label']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <button class="btn btn-primary btn-lg w-100" type="submit">Find technicians</button>
                        <button class="btn btn-outline-primary w-100 mt-2" id="find-nearby-button" type="button" disabled>
                            Use my current location
                        </button>
                        <p id="nearby-search-status" class="small text-muted mb-0 mt-2" role="status" aria-live="polite">
                            Choose a service and area, or use your current location for a closer match.
                        </p>
                    </form>
                    <p class="small text-muted mb-0 mt-3">Your precise location is used only if you choose it for this search and is not saved. Otherwise, recommendations use your selected area and technician-shared locations.</p>
                </div>
            </div>
        </div>
    </div>
</section>

<section class="container py-5">
    <?php if ($searchError !== ''): ?>
        <div class="alert alert-warning" role="alert"><?= e($searchError) ?></div>
    <?php elseif ($searchSubmitted && $selectedCategoryId !== null): ?>
        <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-end gap-2 mb-4">
            <div>
                <p class="small text-uppercase text-primary fw-bold mb-1">Recommended for you</p>
                <h2 class="h3 mb-1"><?= e($selectedCategoryName) ?></h2>
                <p class="text-muted mb-0">
                    Near <?= e($recommendationOriginLabel) ?> · <?= count($recommendations) ?>
                    available technician<?= count($recommendations) === 1 ? '' : 's' ?>
                </p>
            </div>
            <p class="small text-muted mb-0">Match weights: service 30%, distance 30%, rating 20%, experience 15%, availability 5%.</p>
        </div>

        <?php if ($recommendations === []): ?>
            <div class="empty-state section-card p-4 p-md-5 text-center">
                <h3 class="h5">No available technicians found for this category</h3>
                <p class="text-muted mb-0">Try another area or check again later. Only approved technicians who offer this service are shown.</p>
            </div>
        <?php else: ?>
            <div class="row g-4">
                <?php foreach ($recommendations as $technician): ?>
                    <?php
                    $imageName = basename((string) ($technician['profile_image'] ?? ''));
                    $imagePath = $imageName !== '' && is_file(__DIR__ . '/uploads/' . $imageName)
                        ? APP_BASE_URL . '/uploads/' . rawurlencode($imageName)
                        : APP_BASE_URL . '/assets/images/technician-avatar.svg';
                    $bookingUrl = APP_BASE_URL . '/customer/book_service.php?' . http_build_query([
                        'technician_id' => $technician['technician_id'],
                        'category_id' => $selectedCategoryId,
                    ]);
                    $modalId = 'technicianProfile' . $technician['technician_id'];
                    $ratingStars = max(0, min(5, (int) round($technician['avg_rating'])));
                    $factorLabels = [
                        'service_match' => 'Service match',
                        'distance' => 'Distance',
                        'rating' => 'Rating',
                        'experience' => 'Experience',
                        'availability' => 'Availability',
                    ];
                    ?>
                    <div class="col-md-6 col-xl-4">
                        <article class="card technician-card h-100">
                            <div class="card-body d-flex flex-column">
                                <div class="d-flex gap-3 align-items-center mb-3">
                                    <img class="technician-avatar" src="<?= e($imagePath) ?>"
                                         alt="<?= e($technician['full_name']) ?>" width="72" height="72">
                                    <div class="min-w-0">
                                        <span class="badge text-bg-success mb-1">Available</span>
                                        <h3 class="h5 mb-1 text-truncate"><?= e($technician['full_name']) ?></h3>
                                        <p class="small text-muted mb-0"><?= e($technician['category_name']) ?></p>
                                    </div>
                                </div>

                                <div class="d-flex justify-content-between align-items-center score-highlight mb-3">
                                    <span class="fw-semibold">Match score</span>
                                    <span class="match-score"><?= number_format($technician['match_percentage'], 1) ?>%</span>
                                </div>

                                <div class="technician-facts mb-3">
                                    <div><span>Experience</span><strong><?= (int) $technician['experience_years'] ?> years</strong></div>
                                    <div>
                                        <span>Rating</span>
                                        <strong>
                                            <span class="rating-stars" aria-hidden="true"><?= str_repeat('&#9733;', $ratingStars) ?><?= str_repeat('&#9734;', 5 - $ratingStars) ?></span>
                                            <?= number_format($technician['avg_rating'], 1) ?> / 5
                                        </strong>
                                    </div>
                                    <div>
                                        <span>Approx. distance</span>
                                        <strong><?= $technician['distance_km'] === null
                                            ? 'Not shared'
                                            : number_format($technician['distance_km'], 1) . ' km' ?></strong>
                                    </div>
                                    <div><span>Service area</span><strong><?= e($technician['base_location']) ?></strong></div>
                                </div>

                                <div class="score-breakdown mb-4">
                                    <p class="small fw-bold mb-2">Score breakdown</p>
                                    <?php foreach ($factorLabels as $factor => $label): ?>
                                        <div class="factor-row">
                                            <span><?= e($label) ?> <small>(<?= (int) round(TECHNICIAN_MATCH_WEIGHTS[$factor] * 100) ?>%)</small></span>
                                            <strong><?= (int) round($technician['components'][$factor] * 100) ?>%</strong>
                                        </div>
                                    <?php endforeach; ?>
                                </div>

                                <div class="mt-auto d-flex gap-2">
                                    <button class="btn btn-outline-primary flex-fill" type="button"
                                            data-bs-toggle="modal" data-bs-target="#<?= e($modalId) ?>">
                                        View Profile
                                    </button>
                                    <a class="btn btn-primary flex-fill" href="<?= e($bookingUrl) ?>">Book Now</a>
                                </div>
                            </div>
                        </article>
                    </div>

                    <div class="modal fade" id="<?= e($modalId) ?>" tabindex="-1"
                         aria-labelledby="<?= e($modalId) ?>Title" aria-hidden="true">
                        <div class="modal-dialog modal-dialog-centered">
                            <div class="modal-content">
                                <div class="modal-header">
                                    <h2 class="modal-title h5" id="<?= e($modalId) ?>Title"><?= e($technician['full_name']) ?></h2>
                                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                                </div>
                                <div class="modal-body">
                                    <p class="text-primary fw-semibold"><?= e($technician['category_name']) ?></p>
                                    <p><?= $technician['bio'] !== null && $technician['bio'] !== ''
                                        ? nl2br(e($technician['bio']))
                                        : 'This technician has not added an introduction yet.' ?></p>
                                    <dl class="row mb-0">
                                        <dt class="col-5">Experience</dt>
                                        <dd class="col-7"><?= (int) $technician['experience_years'] ?> years</dd>
                                        <dt class="col-5">Customer rating</dt>
                                        <dd class="col-7"><?= number_format($technician['avg_rating'], 1) ?> / 5</dd>
                                        <dt class="col-5">Service area</dt>
                                        <dd class="col-7"><?= e($technician['base_location']) ?></dd>
                                        <dt class="col-5">Approx. distance</dt>
                                        <dd class="col-7"><?= $technician['distance_km'] === null
                                            ? 'Location not shared'
                                            : number_format($technician['distance_km'], 1) . ' km' ?></dd>
                                    </dl>
                                </div>
                                <div class="modal-footer">
                                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Close</button>
                                    <a class="btn btn-primary" href="<?= e($bookingUrl) ?>">Book this technician</a>
                                </div>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    <?php else: ?>
        <div class="row align-items-center g-4">
            <div class="col-lg-7">
                <p class="small text-uppercase text-primary fw-bold mb-2">Services for your home and business</p>
                <h2 class="h3 mb-3">Local expertise, matched to your needs</h2>
                <p class="text-muted mb-0">Choose a service and area above to compare approved, available technicians. Match scores are calculated from the technician and location data in this system.</p>
            </div>
            <div class="col-lg-5">
                <div class="category-list section-card p-4">
                    <h3 class="h6 fw-bold mb-3">Services available</h3>
                    <?php if ($categories === []): ?>
                        <p class="text-muted mb-0">No active service categories are available right now.</p>
                    <?php else: ?>
                        <div class="d-flex flex-wrap gap-2">
                            <?php foreach ($categories as $category): ?>
                                <span class="category-chip"><?= e($category['name']) ?></span>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    <?php endif; ?>
</section>

<?php require __DIR__ . '/includes/footer.php'; ?>
