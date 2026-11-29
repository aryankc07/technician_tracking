<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth_check.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/functions.php';

require_active_admin($pdo);
$idValue = $_GET['id'] ?? null;
$documentId = is_string($idValue)
    ? filter_var($idValue, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
    : false;
if ($documentId === false) {
    http_response_code(400);
    exit('A valid document ID is required.');
}

$statement = $pdo->prepare(
    'SELECT stored_filename, mime_type
     FROM identity_documents
     WHERE id = :id
     LIMIT 1'
);
$statement->execute(['id' => $documentId]);
$document = $statement->fetch();
if (!$document) {
    http_response_code(404);
    exit('Identity document not found.');
}

$path = identity_document_file_path((string) $document['stored_filename']);
if ($path === null) {
    http_response_code(404);
    exit('The stored identity document file is not available.');
}
if (!class_exists('finfo')) {
    http_response_code(500);
    exit('Document verification is unavailable on this server.');
}
$fileInfo = new finfo(FILEINFO_MIME_TYPE);
$mimeType = $fileInfo->file($path);
$allowedTypes = ['application/pdf', 'image/jpeg', 'image/png'];
if (!is_string($mimeType) || !in_array($mimeType, $allowedTypes, true)
    || $mimeType !== $document['mime_type']) {
    http_response_code(500);
    exit('The stored document failed its file-type check.');
}
$fileSize = filesize($path);
if ($fileSize === false) {
    http_response_code(500);
    exit('The stored document size could not be verified.');
}

$extension = match ($mimeType) {
    'application/pdf' => 'pdf',
    'image/jpeg' => 'jpg',
    'image/png' => 'png',
};
header('Content-Type: ' . $mimeType);
header('Content-Disposition: attachment; filename="identity-document-' . (int) $documentId . '.' . $extension . '"');
header('Content-Length: ' . (string) $fileSize);
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
if (readfile($path) === false) {
    error_log('Unable to stream a private identity document.');
}
exit;
