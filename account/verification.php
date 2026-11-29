<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth_check.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/functions.php';

require_role(['customer', 'technician']);
$userId = (int) $_SESSION['user_id'];
$document = get_identity_document($pdo, $userId);
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfValue = $_POST['csrf_token'] ?? null;
    $csrfToken = is_string($csrfValue) ? $csrfValue : null;
    $documentTypeValue = $_POST['document_type'] ?? '';
    $documentType = is_string($documentTypeValue) ? $documentTypeValue : '';
    $upload = validate_identity_document_upload($_FILES['verification_document'] ?? null);

    if (!verify_csrf_token($csrfToken)) {
        http_response_code(419);
        $errors[] = 'Your form session expired. Reload the page and try again.';
    }
    if (!array_key_exists($documentType, IDENTITY_DOCUMENT_TYPES)) {
        $errors[] = 'Choose a valid document type.';
    }
    if ($upload['error'] !== null) {
        $errors[] = $upload['error'];
    }
    if ($document === null || $document['status'] !== 'rejected') {
        $errors[] = 'Only a rejected document can be replaced. Check the current verification status below.';
    }

    if ($errors === []) {
        $newFilename = null;
        try {
            $pdo->beginTransaction();
            $lockDocument = $pdo->prepare(
                'SELECT id, stored_filename, status
                 FROM identity_documents
                 WHERE user_id = :user_id
                 FOR UPDATE'
            );
            $lockDocument->execute(['user_id' => $userId]);
            $lockedDocument = $lockDocument->fetch();
            if (!$lockedDocument || $lockedDocument['status'] !== 'rejected') {
                $pdo->rollBack();
                $errors[] = 'The verification status changed. Reload the page before trying again.';
            } else {
                $newFilename = store_identity_document($upload);
                $updateDocument = $pdo->prepare(
                    "UPDATE identity_documents
                     SET document_type = :document_type,
                         stored_filename = :stored_filename,
                         mime_type = :mime_type,
                         status = 'pending',
                         rejection_reason = NULL,
                         reviewed_by_user_id = NULL,
                         reviewed_at = NULL
                     WHERE id = :id AND status = 'rejected'"
                );
                $updateDocument->execute([
                    'document_type' => $documentType,
                    'stored_filename' => $newFilename,
                    'mime_type' => $upload['mime_type'],
                    'id' => $lockedDocument['id'],
                ]);
                if ($updateDocument->rowCount() !== 1) {
                    throw new RuntimeException('The document could not be resubmitted. Reload the page and try again.');
                }

                $admins = $pdo->query(
                    "SELECT id FROM users WHERE role = 'admin' AND status = 'active'"
                )->fetchAll(PDO::FETCH_COLUMN);
                foreach ($admins as $adminId) {
                    add_notification(
                        $pdo,
                        (int) $adminId,
                        'Identity document resubmitted',
                        'A ' . (string) $_SESSION['role'] . ' resubmitted a document for verification.',
                        '/admin/verifications.php'
                    );
                }

                $pdo->commit();
                remove_identity_document_file((string) $lockedDocument['stored_filename']);
                header('Location: ' . APP_BASE_URL . '/account/verification.php?submitted=1');
                exit;
            }
        } catch (PDOException $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($newFilename !== null) {
                remove_identity_document_file($newFilename);
            }
            throw $exception;
        } catch (RuntimeException $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($newFilename !== null) {
                remove_identity_document_file($newFilename);
            }
            $errors[] = $exception->getMessage();
        }
    }
}

$document = get_identity_document($pdo, $userId);
$notice = ($_GET['submitted'] ?? '') === '1'
    ? 'Your new document has been submitted for administrator review.'
    : '';
$pageTitle = 'Identity Verification';
require __DIR__ . '/../includes/header.php';
?>
<section class="container py-5">
    <div class="page-heading mb-4">
        <p class="small text-uppercase text-primary fw-bold mb-1">Account verification</p>
        <h1 class="h2 mb-2">Identity document</h1>
        <p class="text-muted mb-0">Your document is stored privately and can only be reviewed by an administrator.</p>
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

    <?php if ($document === null): ?>
        <div class="alert alert-info" role="status">
            This account predates document verification and has no document on file. Existing account access is unchanged.
        </div>
    <?php else: ?>
        <?php
        $statusClass = match ($document['status']) {
            'approved' => 'text-bg-success',
            'rejected' => 'text-bg-danger',
            default => 'text-bg-warning',
        };
        ?>
        <section class="section-card p-4 mb-4">
            <h2 class="h5">Current status</h2>
            <p class="mb-2">
                <span class="badge <?= e($statusClass) ?>"><?= e(ucfirst($document['status'])) ?></span>
                <span class="ms-2"><?= e(IDENTITY_DOCUMENT_TYPES[$document['document_type']] ?? 'Document') ?></span>
            </p>
            <?php if ($document['status'] === 'pending'): ?>
                <p class="text-muted mb-0">An administrator is reviewing your document. You can sign in while it is pending.</p>
            <?php elseif ($document['status'] === 'approved'): ?>
                <p class="text-muted mb-0">Your identity document is approved.
                    <?= $_SESSION['role'] === 'technician' ? 'The technician application has a separate approval step.' : 'You can now book services.' ?>
                </p>
            <?php else: ?>
                <p class="mb-1">Reason: <?= e($document['rejection_reason'] ?: 'The administrator requested a clearer or more suitable document.') ?></p>
                <p class="text-muted mb-0">Upload a replacement document below to request another review.</p>
            <?php endif; ?>
        </section>

        <?php if ($document['status'] === 'rejected'): ?>
            <section class="section-card p-4">
                <h2 class="h5">Resubmit document</h2>
                <form method="post" enctype="multipart/form-data" class="mt-3">
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                    <div class="mb-3">
                        <label class="form-label" for="document_type">Document type</label>
                        <select class="form-select" id="document_type" name="document_type" required>
                            <?php foreach (IDENTITY_DOCUMENT_TYPES as $documentType => $label): ?>
                                <option value="<?= e($documentType) ?>"
                                    <?= $document['document_type'] === $documentType ? 'selected' : '' ?>>
                                    <?= e($label) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="verification_document">Replacement file</label>
                        <input class="form-control" id="verification_document" name="verification_document"
                               type="file" accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png" required>
                        <div class="form-text">PDF, JPEG, or PNG; maximum 5 MB.</div>
                    </div>
                    <button class="btn btn-primary" type="submit">Submit for review</button>
                </form>
            </section>
        <?php endif; ?>
    <?php endif; ?>
</section>
<?php require __DIR__ . '/../includes/footer.php'; ?>
