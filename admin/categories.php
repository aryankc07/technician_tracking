<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth_check.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/functions.php';

require_active_admin($pdo);

$errors = [];
$formName = '';
$formDescription = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfValue = $_POST['csrf_token'] ?? null;
    $csrfToken = is_string($csrfValue) ? $csrfValue : null;
    $actionValue = $_POST['action'] ?? null;
    $action = is_string($actionValue) ? $actionValue : '';
    $categoryValue = $_POST['category_id'] ?? null;
    $categoryId = !array_key_exists('category_id', $_POST) || $categoryValue === ''
        ? null
        : (is_string($categoryValue)
            ? filter_var($categoryValue, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
            : false);

    if ($action === 'save') {
        $formName = is_string($_POST['name'] ?? null) ? trim($_POST['name']) : '';
        $formDescription = is_string($_POST['description'] ?? null) ? trim($_POST['description']) : '';
    }
    $nameLength = preg_match_all('/./us', $formName);
    $descriptionLength = preg_match_all('/./us', $formDescription);

    if (!verify_csrf_token($csrfToken)) {
        http_response_code(419);
        $errors[] = 'Your form session expired. Reload the page and try again.';
    } elseif (!in_array($action, ['save', 'toggle'], true)) {
        $errors[] = 'Choose a valid category action.';
    } elseif ($categoryId === false) {
        $errors[] = 'Choose a valid service category.';
    } elseif ($action === 'toggle' && $categoryId === null) {
        $errors[] = 'Choose a valid service category.';
    } elseif ($action === 'save'
        && ($formName === '' || strlen($formName) > 400
            || $nameLength === false || $nameLength > 100
            || $formDescription === '' || strlen($formDescription) > 2000
            || $descriptionLength === false || $descriptionLength > 500)) {
        $errors[] = 'Enter a category name (up to 100 characters) and description (up to 500 characters).';
    } elseif ($action === 'save' && $categoryId === null) {
        try {
            $insert = $pdo->prepare(
                'INSERT INTO service_categories (name, description)
                 VALUES (:name, :description)'
            );
            $insert->execute(['name' => $formName, 'description' => $formDescription]);
            header('Location: ' . APP_BASE_URL . '/admin/categories.php?saved=1');
            exit;
        } catch (PDOException $exception) {
            if (($exception->errorInfo[1] ?? null) === 1062) {
                $errors[] = 'A service category with that name already exists.';
            } else {
                throw $exception;
            }
        }
    } else {
        try {
            if ($action === 'save') {
                $update = $pdo->prepare(
                    'UPDATE service_categories
                     SET name = :name, description = :description
                     WHERE id = :category_id'
                );
                $update->execute([
                    'name' => $formName,
                    'description' => $formDescription,
                    'category_id' => $categoryId,
                ]);
                if ($update->rowCount() === 0) {
                    $exists = $pdo->prepare('SELECT id FROM service_categories WHERE id = :category_id');
                    $exists->execute(['category_id' => $categoryId]);
                    if (!$exists->fetch()) {
                        $errors[] = 'Service category not found.';
                    }
                }
            } else {
                $toggle = $pdo->prepare(
                    'UPDATE service_categories SET is_active = 1 - is_active WHERE id = :category_id'
                );
                $toggle->execute(['category_id' => $categoryId]);
                if ($toggle->rowCount() !== 1) {
                    $errors[] = 'Service category not found.';
                }
            }

            if ($errors === []) {
                header('Location: ' . APP_BASE_URL . '/admin/categories.php?saved=1');
                exit;
            }
        } catch (PDOException $exception) {
            if (($exception->errorInfo[1] ?? null) === 1062) {
                $errors[] = 'A service category with that name already exists.';
            } else {
                throw $exception;
            }
        }
    }
}

$categories = $pdo->query(
    'SELECT c.id, c.name, c.description, c.is_active,
            (SELECT COUNT(*) FROM technician_services AS ts WHERE ts.category_id = c.id) AS technician_count,
            (SELECT COUNT(*) FROM bookings AS b WHERE b.category_id = c.id) AS booking_count
     FROM service_categories AS c
     ORDER BY c.is_active DESC, c.name ASC'
)->fetchAll();
$notice = ($_GET['saved'] ?? '') === '1' ? 'Service category changes saved.' : '';
$pageTitle = 'Manage Categories';
require __DIR__ . '/../includes/header.php';
?>
<section class="container py-5">
    <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-end gap-3 mb-4">
        <div>
            <p class="small text-uppercase text-primary fw-bold mb-1">Administration</p>
            <h1 class="h2 mb-1">Service categories</h1>
            <p class="text-muted mb-0">Create, edit, or deactivate categories while preserving existing bookings.</p>
        </div>
        <a class="btn btn-outline-secondary" href="<?= e(APP_BASE_URL) ?>/admin/dashboard.php">Back to dashboard</a>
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

    <section class="section-card p-4 mb-4">
        <h2 class="h5">Add a category</h2>
        <form method="post" class="row g-3">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="save">
            <div class="col-lg-4">
                <label class="form-label" for="new-category-name">Name</label>
                <input class="form-control" id="new-category-name" name="name" maxlength="100" required
                       value="<?= e($formName) ?>">
            </div>
            <div class="col-lg-6">
                <label class="form-label" for="new-category-description">Description</label>
                <input class="form-control" id="new-category-description" name="description" maxlength="500" required
                       value="<?= e($formDescription) ?>">
            </div>
            <div class="col-lg-2 d-flex align-items-end">
                <button class="btn btn-primary w-100" type="submit">Add category</button>
            </div>
        </form>
    </section>

    <div class="section-card p-3 p-lg-4">
        <div class="table-responsive">
            <table class="table align-middle">
                <thead>
                <tr>
                    <th scope="col">Category</th>
                    <th scope="col">Usage</th>
                    <th scope="col">Status</th>
                    <th scope="col">Save changes</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($categories as $category): ?>
                    <tr>
                        <td colspan="4">
                            <form method="post" class="category-edit-row row g-2 align-items-end">
                                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                <input type="hidden" name="action" value="save">
                                <input type="hidden" name="category_id" value="<?= (int) $category['id'] ?>">
                                <div class="col-lg-3">
                                    <label class="form-label small" for="category-name-<?= (int) $category['id'] ?>">Name</label>
                                    <input class="form-control" id="category-name-<?= (int) $category['id'] ?>"
                                           name="name" maxlength="100" required value="<?= e($category['name']) ?>">
                                </div>
                                <div class="col-lg-5">
                                    <label class="form-label small" for="category-description-<?= (int) $category['id'] ?>">Description</label>
                                    <input class="form-control" id="category-description-<?= (int) $category['id'] ?>"
                                           name="description" maxlength="500" required value="<?= e($category['description']) ?>">
                                </div>
                                <div class="col-lg-2 small text-muted">
                                    <?= (int) $category['technician_count'] ?> technicians<br>
                                    <?= (int) $category['booking_count'] ?> bookings
                                </div>
                                <div class="col-lg-1">
                                    <span class="badge <?= (bool) $category['is_active'] ? 'text-bg-success' : 'text-bg-secondary' ?>">
                                        <?= (bool) $category['is_active'] ? 'Active' : 'Inactive' ?>
                                    </span>
                                </div>
                                <div class="col-lg-1">
                                    <button class="btn btn-sm btn-primary w-100" type="submit">Save</button>
                                </div>
                            </form>
                            <form method="post" class="mt-2">
                                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                <input type="hidden" name="action" value="toggle">
                                <input type="hidden" name="category_id" value="<?= (int) $category['id'] ?>">
                                <button class="btn btn-sm btn-outline-secondary" type="submit">
                                    <?= (bool) $category['is_active'] ? 'Deactivate category' : 'Reactivate category' ?>
                                </button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <?php if ($categories === []): ?>
                    <tr><td colspan="4" class="text-muted">No service categories exist.</td></tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</section>
<?php require __DIR__ . '/../includes/footer.php'; ?>
