<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth_check.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/functions.php';

$adminId = require_active_admin($pdo);
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfValue = $_POST['csrf_token'] ?? null;
    $csrfToken = is_string($csrfValue) ? $csrfValue : null;
    $documentIdValue = $_POST['document_id'] ?? null;
    $documentId = is_string($documentIdValue)
        ? filter_var($documentIdValue, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
        : false;
    $actionValue = $_POST['action'] ?? null;
    $action = is_string($actionValue) ? $actionValue : '';
    $reasonValue = $_POST['rejection_reason'] ?? '';
    $rejectionReason = is_string($reasonValue) ? trim($reasonValue) : '';

    if (!verify_csrf_token($csrfToken)) {
        http_response_code(419);
        $errors[] = 'Your form session expired. Reload the page and try again.';
    } elseif ($documentId === false || !in_array($action, ['approve', 'reject'], true)) {
        $errors[] = 'Choose a valid document review action.';
    } elseif ($action === 'reject' && (strlen($rejectionReason) < 10 || strlen($rejectionReason) > 500)) {
        $errors[] = 'Give a rejection reason between 10 and 500 characters.';
    } else {
        try {
            $pdo->beginTransaction();
            $lockDocument = $pdo->prepare(
                'SELECT d.id, d.user_id, d.status, d.stored_filename, u.role, u.full_name
                 FROM identity_documents AS d
                 INNER JOIN users AS u ON u.id = d.user_id
                 WHERE d.id = :document_id
                 FOR UPDATE'
            );
            $lockDocument->execute(['document_id' => $documentId]);
            $document = $lockDocument->fetch();

            if (!$document) {
                $pdo->rollBack();
                http_response_code(404);
                $errors[] = 'Identity document not found.';
            } elseif (!in_array($document['role'], ['customer', 'technician'], true)) {
                $pdo->rollBack();
                $errors[] = 'Documents can only be reviewed for customer and technician accounts.';
            } elseif ($document['status'] !== 'pending') {
                $pdo->rollBack();
                $errors[] = 'Only pending documents can be reviewed.';
            } elseif (identity_document_file_path((string) $document['stored_filename']) === null) {
                $pdo->rollBack();
                $errors[] = 'The uploaded document file is missing and cannot be reviewed.';
            } else {
                $newStatus = $action === 'approve' ? 'approved' : 'rejected';
                $updateDocument = $pdo->prepare(
                    'UPDATE identity_documents
                     SET status = :status,
                         rejection_reason = :rejection_reason,
                         reviewed_by_user_id = :reviewed_by,
                         reviewed_at = CURRENT_TIMESTAMP
                     WHERE id = :id AND status = :current_status'
                );
                $updateDocument->execute([
                    'status' => $newStatus,
                    'rejection_reason' => $action === 'reject' ? $rejectionReason : null,
                    'reviewed_by' => $adminId,
                    'id' => $document['id'],
                    'current_status' => 'pending',
                ]);
                if ($updateDocument->rowCount() !== 1) {
                    throw new RuntimeException('The document review could not be saved. Reload the queue and try again.');
                }

                $userMessage = $action === 'approve'
                    ? 'Your identity document has been approved.'
                    : 'Your identity document was not approved. Review the reason and resubmit it.';
                if ($action === 'approve' && $document['role'] === 'technician') {
                    $userMessage .= ' Your technician application still needs separate approval.';
                }
                add_notification(
                    $pdo,
                    (int) $document['user_id'],
                    'Identity verification updated',
                    $userMessage,
                    '/account/verification.php'
                );

                $pdo->commit();
                header('Location: ' . APP_BASE_URL . '/admin/verifications.php?updated=' . rawurlencode($newStatus));
                exit;
            }
        } catch (PDOException $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        } catch (RuntimeException $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $errors[] = $exception->getMessage();
        }
    }
}

$statusValue = $_GET['status'] ?? 'pending';
$statusFilter = is_string($statusValue)
    && in_array($statusValue, ['pending', 'approved', 'rejected', 'all'], true)
    ? $statusValue
    : 'pending';
$query = 'SELECT d.id, d.user_id, d.document_type, d.stored_filename, d.mime_type,
                 d.status, d.rejection_reason, d.created_at, d.reviewed_at,
                 u.full_name, u.email, u.role
          FROM identity_documents AS d
          INNER JOIN users AS u ON u.id = d.user_id';
if ($statusFilter !== 'all') {
    $query .= ' WHERE d.status = :status';
}
$query .= " ORDER BY FIELD(d.status, 'pending', 'rejected', 'approved'), d.created_at ASC";
$documentStatement = $pdo->prepare($query);
if ($statusFilter !== 'all') {
    $documentStatement->execute(['status' => $statusFilter]);
} else {
    $documentStatement->execute();
}
$documents = $documentStatement->fetchAll();
$pendingCount = (int) $pdo->query(
    "SELECT COUNT(*) FROM identity_documents WHERE status = 'pending'"
)->fetchColumn();

$notice = match ($_GET['updated'] ?? '') {
    'approved' => 'Identity document approved.',
    'rejected' => 'Identity document rejected. The user can review the reason and resubmit.',
    default => '',
};
$pageTitle = 'Identity Verification';
require __DIR__ . '/../includes/header.php';
?>
<section class="container py-5">
    <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-end gap-3 mb-4">
        <div>
            <p class="small text-uppercase text-primary fw-bold mb-1">Administration</p>
            <h1 class="h2 mb-1">Identity verification</h1>
            <p class="text-muted mb-0">Review customer and technician documents. Technician applications are approved separately.</p>
        </div>
        <a class="btn btn-outline-secondary" href="<?= e(APP_BASE_URL) ?>/admin/dashboard.php">Back to dashboard</a>
    </div>

    <?php if ($notice !== ''): ?>
        <div class="alert alert-success" role="status"><?= e($notice) ?></div>
    <?php endif; ?>
    <?php if ($errors !== []): ?>
        <div class="alert alert-danger" role="alert">
            <ul class="mb-0">
                <?php foreach ($errors as $message): ?>
                    <li><?= e($message) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <form method="get" class="section-card p-3 mb-3 d-flex flex-column flex-sm-row align-items-sm-end gap-2">
        <div>
            <label class="form-label mb-1" for="status-filter">Document status</label>
            <select class="form-select" name="status" id="status-filter">
                <?php foreach (['pending' => 'Pending', 'approved' => 'Approved', 'rejected' => 'Rejected', 'all' => 'All'] as $value => $label): ?>
                    <option value="<?= e($value) ?>" <?= $statusFilter === $value ? 'selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <button class="btn btn-primary" type="submit">Filter</button>
        <span class="small text-muted ms-sm-auto"><?= $pendingCount ?> pending document<?= $pendingCount === 1 ? '' : 's' ?></span>
    </form>

    <div class="section-card p-3 p-lg-4">
        <?php if ($documents === []): ?>
            <p class="text-muted mb-0">No documents match this filter.</p>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table align-middle">
                    <thead>
                    <tr>
                        <th scope="col">Account</th>
                        <th scope="col">Document</th>
                        <th scope="col">Submitted</th>
                        <th scope="col">Status / reason</th>
                        <th scope="col">Review</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($documents as $document): ?>
                        <?php
                        $statusClass = match ($document['status']) {
                            'approved' => 'text-bg-success',
                            'rejected' => 'text-bg-danger',
                            default => 'text-bg-warning',
                        };
                        $fileExists = identity_document_file_path((string) $document['stored_filename']) !== null;
                        ?>
                        <tr>
                            <td>
                                <strong class="d-block"><?= e($document['full_name']) ?></strong>
                                <span class="small text-muted"><?= e($document['email']) ?></span><br>
                                <span class="badge text-bg-light"><?= e(ucfirst($document['role'])) ?></span>
                            </td>
                            <td>
                                <span class="d-block"><?= e(IDENTITY_DOCUMENT_TYPES[$document['document_type']] ?? 'Document') ?></span>
                                <span class="small text-muted"><?= e($document['mime_type']) ?></span><br>
                                <?php if ($fileExists): ?>
                                    <a class="small" href="<?= e(APP_BASE_URL) ?>/admin/verification_document.php?id=<?= (int) $document['id'] ?>">
                                        Download document
                                    </a>
                                <?php else: ?>
                                    <span class="small text-danger">Document file is missing</span>
                                <?php endif; ?>
                            </td>
                            <td><?= e((new DateTimeImmutable($document['created_at']))->format('M j, Y g:i A')) ?></td>
                            <td>
                                <span class="badge <?= e($statusClass) ?>"><?= e(ucfirst($document['status'])) ?></span>
                                <?php if ($document['rejection_reason']): ?>
                                    <p class="small text-muted mt-2 mb-0"><?= e($document['rejection_reason']) ?></p>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ($document['status'] === 'pending'): ?>
                                    <div class="d-grid gap-2">
                                        <form method="post">
                                            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                            <input type="hidden" name="document_id" value="<?= (int) $document['id'] ?>">
                                            <button class="btn btn-sm btn-success w-100" name="action" value="approve" type="submit"
                                                <?= $fileExists ? '' : 'disabled' ?>>Approve</button>
                                        </form>
                                        <form method="post">
                                            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                            <input type="hidden" name="document_id" value="<?= (int) $document['id'] ?>">
                                            <label class="visually-hidden" for="reason-<?= (int) $document['id'] ?>">Rejection reason</label>
                                            <textarea class="form-control form-control-sm mb-1"
                                                      id="reason-<?= (int) $document['id'] ?>" name="rejection_reason"
                                                      minlength="10" maxlength="500" rows="2"
                                                      placeholder="Reason required to reject" required></textarea>
                                            <button class="btn btn-sm btn-outline-danger w-100" name="action" value="reject" type="submit">
                                                Reject
                                            </button>
                                        </form>
                                    </div>
                                <?php else: ?>
                                    <span class="small text-muted">
                                        <?= $document['reviewed_at'] ? e((new DateTimeImmutable($document['reviewed_at']))->format('M j, Y')) : 'Reviewed' ?>
                                    </span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</section>
<?php require __DIR__ . '/../includes/footer.php'; ?>
