<?php
declare(strict_types=1);

const IDENTITY_DOCUMENT_TYPES = [
    'national_id' => 'Government-issued ID',
    'driving_license' => 'Driving license',
    'education_certificate' => 'Education or professional certificate',
    'other' => 'Other supporting document',
];
const IDENTITY_DOCUMENT_MAX_BYTES = 5242880;

function identity_document_directory(): string
{
    return dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'technician_tracking_private';
}

function get_identity_document(PDO $pdo, int $userId): ?array
{
    $statement = $pdo->prepare(
        'SELECT id, user_id, document_type, stored_filename, mime_type, status,
                rejection_reason, reviewed_at, created_at
         FROM identity_documents
         WHERE user_id = :user_id
         LIMIT 1'
    );
    $statement->execute(['user_id' => $userId]);
    $document = $statement->fetch();

    return $document ?: null;
}

function account_has_approved_identity_document(PDO $pdo, int $userId): bool
{
    $document = get_identity_document($pdo, $userId);

    return $document === null || $document['status'] === 'approved';
}

function validate_identity_document_upload(mixed $upload): array
{
    if (!is_array($upload) || !isset($upload['error']) || !is_int($upload['error'])) {
        return ['error' => 'Choose an identity or qualification document to upload.'];
    }
    if ($upload['error'] === UPLOAD_ERR_NO_FILE) {
        return ['error' => 'A document is required to submit this account for verification.'];
    }
    if ($upload['error'] !== UPLOAD_ERR_OK) {
        return ['error' => 'The document upload failed. Choose a PDF, JPEG, or PNG file up to 5 MB.'];
    }
    if (!isset($upload['tmp_name']) || !is_string($upload['tmp_name'])
        || !is_uploaded_file($upload['tmp_name'])) {
        return ['error' => 'The uploaded document is invalid. Select the file again and retry.'];
    }

    $size = filesize($upload['tmp_name']);
    if ($size === false || $size < 1 || $size > IDENTITY_DOCUMENT_MAX_BYTES) {
        return ['error' => 'The document must be larger than 0 bytes and no more than 5 MB.'];
    }
    if (!class_exists('finfo')) {
        return ['error' => 'The server cannot verify document file types because the fileinfo extension is unavailable.'];
    }

    $fileInfo = new finfo(FILEINFO_MIME_TYPE);
    $mimeType = $fileInfo->file($upload['tmp_name']);
    $allowedTypes = [
        'application/pdf' => 'pdf',
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
    ];
    if (!is_string($mimeType) || !isset($allowedTypes[$mimeType])) {
        return ['error' => 'Upload a valid PDF, JPEG, or PNG document.'];
    }

    if ($mimeType === 'application/pdf') {
        $header = file_get_contents($upload['tmp_name'], false, null, 0, 5);
        if ($header !== '%PDF-') {
            return ['error' => 'The PDF document could not be validated.'];
        }
    } else {
        $imageInfo = getimagesize($upload['tmp_name']);
        if ($imageInfo === false || ($imageInfo['mime'] ?? '') !== $mimeType
            || $imageInfo[0] > 6000 || $imageInfo[1] > 6000) {
            return ['error' => 'Upload a valid JPEG or PNG document no larger than 6,000 by 6,000 pixels.'];
        }
    }

    return [
        'error' => null,
        'temporary_path' => $upload['tmp_name'],
        'mime_type' => $mimeType,
        'extension' => $allowedTypes[$mimeType],
    ];
}

function store_identity_document(array $validatedUpload): string
{
    $temporaryPath = $validatedUpload['temporary_path'] ?? null;
    $extension = $validatedUpload['extension'] ?? null;
    if (!is_string($temporaryPath)
        || !is_string($extension)
        || !in_array($extension, ['pdf', 'jpg', 'png'], true)) {
        throw new InvalidArgumentException('Validated identity document details are required.');
    }

    $directory = identity_document_directory();
    if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
        throw new RuntimeException('The private document directory could not be created.');
    }
    if (!is_writable($directory)) {
        throw new RuntimeException('The private document directory is not writable by the web server.');
    }

    $storedFilename = bin2hex(random_bytes(16)) . '.' . $extension;
    if (!move_uploaded_file($temporaryPath, $directory . DIRECTORY_SEPARATOR . $storedFilename)) {
        throw new RuntimeException('The uploaded document could not be saved securely.');
    }

    return $storedFilename;
}

function identity_document_file_path(string $storedFilename): ?string
{
    if (preg_match('/\A[a-f0-9]{32}\.(pdf|jpg|png)\z/i', $storedFilename) !== 1) {
        return null;
    }

    $path = identity_document_directory() . DIRECTORY_SEPARATOR . $storedFilename;

    return is_file($path) ? $path : null;
}

function remove_identity_document_file(string $storedFilename): void
{
    $path = identity_document_file_path($storedFilename);
    if ($path !== null && !unlink($path)) {
        error_log('Unable to remove a private identity document file.');
    }
}
