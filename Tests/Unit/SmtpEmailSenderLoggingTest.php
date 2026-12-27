<?php

declare(strict_types=1);

$root = dirname(__DIR__, 2);
require_once $root . '/vendor/autoload.php';
require_once $root . '/App/contracts/EmailSender.php';
require_once $root . '/App/contracts/OrderNotificationEmailSender.php';
require_once $root . '/App/contracts/PasswordResetSender.php';
require_once $root . '/App/services/SmtpEmailSender.php';

use App\Services\SmtpEmailSender;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};

$listener = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
$assert(is_resource($listener), 'Impossible de réserver un port local pour simuler un échec SMTP.');
$address = stream_socket_get_name($listener, false);
$port = (int) substr((string) $address, strrpos((string) $address, ':') + 1);
fclose($listener);

$logPath = tempnam(sys_get_temp_dir(), 'smtp_sender_log_test_');
$assert(is_string($logPath), 'Impossible de créer le journal temporaire du test.');
$previousErrorLog = (string) ini_get('error_log');
$previousLogErrors = (string) ini_get('log_errors');
ini_set('error_log', $logPath);
ini_set('log_errors', '1');

$username = 'smtp-user-private@example.test';
$password = 'TEST_SECRET_APP_PASSWORD_987654321';
$senderAddress = 'sender-private@example.test';
$recipientAddress = 'recipient-private@example.test';
$subject = 'PRIVATE_SUBJECT_MUST_NOT_BE_LOGGED';
$body = 'PRIVATE_BODY_AND_TOKEN_abcdef1234567890';

try {
    $mailer = new SmtpEmailSender([
        'transport' => 'smtp',
        'host' => '127.0.0.1',
        'port' => $port,
        'encryption' => 'tls',
        'username' => $username,
        'password' => $password,
        'from_address' => $senderAddress,
        'from_name' => 'Test',
        'app_url' => 'http://localhost',
    ]);

    $sent = $mailer->sendOrderNotification($recipientAddress, 'Client test', $subject, $body);
    $log = (string) file_get_contents($logPath);

    $assert($sent === false, 'Le serveur SMTP local fermé aurait dû provoquer un échec simulé.');
    $assert(str_contains($log, 'ORDER_NOTIFICATION_MAIL_SEND_FAILED'), 'L’événement d’échec doit être journalisé.');
    $assert(str_contains($log, 'error_info'), 'ErrorInfo PHPMailer doit être journalisé.');
    $assert(str_contains($log, 'smtp_error'), 'Le champ d’erreur SMTP doit être présent, même vide si indisponible.');

    foreach ([$username, $password, $senderAddress, $recipientAddress, $subject, $body] as $privateValue) {
        $assert(!str_contains($log, $privateValue), 'Une donnée confidentielle ou un contenu de message apparaît dans le journal.');
    }
    $assert(!preg_match('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', $log), 'Une adresse e-mail complète apparaît dans le journal.');

    fwrite(STDOUT, "SmtpEmailSenderLoggingTest: OK\n");
} finally {
    ini_set('error_log', $previousErrorLog);
    ini_set('log_errors', $previousLogErrors);
    if (is_file($logPath)) {
        unlink($logPath);
    }
}
