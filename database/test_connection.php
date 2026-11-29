<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/functions.php';

initialize_demo_account_passwords($pdo);
$tableCount = (int) $pdo->query(
    "SELECT COUNT(*) FROM information_schema.tables
     WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE'"
)->fetchColumn();
$pageTitle = 'Database connection test';
require __DIR__ . '/../includes/header.php';
?>
<section class="container py-5">
    <div class="section-card mx-auto p-4 p-md-5" style="max-width: 720px;">
        <p class="small text-uppercase text-primary fw-bold mb-2">Stage 1 check</p>
        <h1 class="h3">Database connection successful</h1>
        <p class="text-muted">PDO connected to <code><?= e($databaseName) ?></code>.</p>
        <p class="mb-0">Tables found: <strong><?= $tableCount ?></strong></p>
    </div>
</section>
<?php require __DIR__ . '/../includes/footer.php'; ?>
