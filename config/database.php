<?php
declare(strict_types=1);

date_default_timezone_set('Asia/Kathmandu');

$databaseHost = '127.0.0.1';
$databaseName = 'technician_tracking';
$databaseUser = 'root';
$databasePassword = '';

$dsn = "mysql:host={$databaseHost};dbname={$databaseName};charset=utf8mb4";

$pdo = new PDO($dsn, $databaseUser, $databasePassword, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
]);
