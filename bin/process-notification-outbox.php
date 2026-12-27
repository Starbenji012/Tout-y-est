<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

$root = dirname(__DIR__);
require_once $root . '/vendor/autoload.php';
require_once $root . '/App/core/Database.php';
require_once $root . '/App/contracts/OrderNotificationEmailSender.php';
require_once $root . '/App/contracts/EmailSender.php';
require_once $root . '/App/contracts/PasswordResetSender.php';
require_once $root . '/App/services/SmtpEmailSender.php';
require_once $root . '/App/services/OrderNotificationOutbox.php';

$databaseConfig = require $root . '/Config/database.php';
$mailConfig = require $root . '/Config/mail.php';
$database = App\Core\Database::connect($databaseConfig);
$sender = new App\Services\SmtpEmailSender($mailConfig);
$outbox = new App\Services\OrderNotificationOutbox($database, $sender, (string) ($mailConfig['manager_email'] ?? ''));
$limit = isset($argv[1]) && ctype_digit($argv[1]) ? (int) $argv[1] : 50;
$result = $outbox->processBatch($limit);
fwrite(STDOUT, json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . PHP_EOL);
