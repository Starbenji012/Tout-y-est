<?php
declare(strict_types=1);

$database = getenv('DB_DATABASE');
if (PHP_SAPI !== 'cli-server'
    || !is_string($database)
    || preg_match('/^tout_y_est_invite_http_[a-f0-9]{16}$/D', $database) !== 1
    || !in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)) {
    http_response_code(404);
    exit;
}

$requestedPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$requestedFile = dirname(__DIR__, 2) . '/Public' . ($requestedPath ?: '/');
if (is_file($requestedFile)) return false;
$testSessionPath = getenv('TYE_INVITATION_TEST_SESSION');
if (is_string($testSessionPath) && is_dir($testSessionPath)) ini_set('session.save_path', $testSessionPath);
require dirname(__DIR__, 2) . '/Public/index.php';
