<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/App/core/Session.php';
require_once dirname(__DIR__, 2) . '/App/middleware/CsrfMiddleware.php';
require_once dirname(__DIR__, 2) . '/App/middleware/AdminMiddleware.php';
require_once dirname(__DIR__, 2) . '/App/core/Response.php';
require_once dirname(__DIR__, 2) . '/App/controllers/ErrorController.php';
require_once dirname(__DIR__, 2) . '/App/controllers/Admin/AccessController.php';
require_once dirname(__DIR__, 2) . '/App/services/AdminNavigation.php';
require_once dirname(__DIR__, 2) . '/App/contracts/PasswordResetSender.php';
require_once dirname(__DIR__, 2) . '/App/models/User.php';
require_once dirname(__DIR__, 2) . '/App/models/PasswordResetToken.php';
require_once dirname(__DIR__, 2) . '/App/services/AuthRateLimiter.php';
require_once dirname(__DIR__, 2) . '/App/services/AuthSessionService.php';
require_once dirname(__DIR__, 2) . '/App/services/AdminAccessService.php';
require_once dirname(__DIR__, 2) . '/App/services/AuthService.php';
require_once dirname(__DIR__, 2) . '/App/services/LoginThrottleService.php';
require_once dirname(__DIR__, 2) . '/App/services/PasswordResetService.php';

use App\Contracts\PasswordResetSender;
use App\Core\Session;
use App\Middleware\AdminMiddleware;
use App\Controllers\Admin\AccessController;
use App\Models\PasswordResetToken;
use App\Models\User;
use App\Services\AdminAccessService;
use App\Services\AuthRateLimiter;
use App\Services\AuthService;
use App\Services\AuthSessionService;
use App\Services\LoginThrottleService;
use App\Services\PasswordResetService;

$root = dirname(__DIR__, 2);
$config = require $root . '/Config/database.php';
$source = new PDO(
    'mysql:host=' . $config['host'] . ';port=' . $config['port'] . ';dbname=' . $config['database'] . ';charset=' . $config['charset'],
    $config['username'],
    $config['password'],
    $config['options'],
);
$name = 'tout_y_est_auth_security_test_' . bin2hex(random_bytes(8));
if (!preg_match('/^tout_y_est_auth_security_test_[a-f0-9]{16}$/D', $name)) throw new RuntimeException('Temporary database name rejected.');
$source->exec('CREATE DATABASE `' . $name . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$database = null;
$sessionDirectory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . $name;
mkdir($sessionDirectory, 0700);
session_save_path($sessionDirectory);
session_name('TYEAUTH' . substr(bin2hex(random_bytes(4)), 0, 8));

try {
    $assert = static function (bool $condition, string $message): void {
        if (!$condition) throw new RuntimeException($message);
    };
    $assert(!AuthRateLimiter::configurationIsSafe('production', ''), 'Production accepted a missing rate-limit key.');
    $assert(!AuthRateLimiter::configurationIsSafe('PRODUCTION', str_repeat('x', 31)), 'Production accepted a short rate-limit key.');
    $assert(AuthRateLimiter::configurationIsSafe('production', str_repeat('x', 32)), 'Production rejected a 32-character rate-limit key.');
    $assert(AuthRateLimiter::configurationIsSafe('development', ''), 'Development should retain its explicit fallback behavior.');

    $database = new PDO(
        'mysql:host=' . $config['host'] . ';port=' . $config['port'] . ';dbname=' . $name . ';charset=' . $config['charset'],
        $config['username'],
        $config['password'],
        $config['options'],
    );
    $database->exec("CREATE TABLE utilisateur (
        id_utilisateur BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        nom VARCHAR(100) NOT NULL, prenom VARCHAR(100) NOT NULL,
        email VARCHAR(254) NOT NULL UNIQUE, telephone VARCHAR(30) NULL,
        mot_de_passe VARCHAR(255) NOT NULL, role VARCHAR(20) NOT NULL DEFAULT 'client',
        statut VARCHAR(20) NOT NULL DEFAULT 'actif', date_creation DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        email_verified_at DATETIME NULL
    ) ENGINE=InnoDB");
    $insert = $database->prepare('INSERT INTO utilisateur(nom,prenom,email,mot_de_passe,role,statut) VALUES(?,?,?,?,?,?)');
    $insert->execute(['Test', 'Admin', 'admin@example.invalid', password_hash('AncienAdminMot1', PASSWORD_DEFAULT), 'admin', 'actif']);
    $insert->execute(['Test', 'Suspendu', 'inactive@example.invalid', password_hash('AncienAdminMot1', PASSWORD_DEFAULT), 'admin', 'inactif']);
    $insert->execute(['Test', 'Client', 'client@example.invalid', password_hash('AncienClientMot1', PASSWORD_DEFAULT), 'client', 'actif']);

    $migration = file_get_contents($root . '/Database/migrations/V1_auth_security_hardening.sql');
    if (!is_string($migration)) throw new RuntimeException('Migration file unavailable.');
    foreach (array_filter(array_map('trim', explode(';', $migration))) as $statement) {
        if (str_starts_with($statement, '--')) {
            $statement = preg_replace('/\A(?:--[^\r\n]*[\r\n]+)+/', '', $statement) ?? $statement;
        }
        if (trim($statement) !== '') $database->exec($statement);
    }
    $columns = $database->query('SHOW COLUMNS FROM utilisateur')->fetchAll(PDO::FETCH_COLUMN);
    $assert(in_array('auth_session_version', $columns, true), 'Migration did not add auth_session_version.');
    $assert((int) $database->query('SELECT COUNT(*) FROM auth_rate_limit')->fetchColumn() === 0, 'New limiter table should be empty.');
    $assert((int) $database->query('SELECT COUNT(*) FROM utilisateur')->fetchColumn() === 3, 'Existing user rows were not preserved.');
    $assert((int) $database->query('SELECT MIN(auth_session_version) FROM utilisateur')->fetchColumn() === 1, 'Existing users must receive the initial session version.');

    $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    $limiter = new AuthRateLimiter($database, 'isolated-auth-test-key', $now);
    $loginThrottle = new LoginThrottleService($limiter);
    $email = 'attempts@example.invalid';
    $ip = '192.0.2.10';
    for ($i = 1; $i < 5; $i++) {
        $state = $loginThrottle->recordFailure($email, $ip);
        $assert($state['available'] && !$state['blocked'], 'Login attempts were blocked before the threshold.');
    }
    $blocked = $loginThrottle->recordFailure($email, $ip);
    $assert($blocked['available'] && $blocked['blocked'] && $blocked['retryAfter'] >= 30, 'Account/IP threshold did not activate a timed restriction.');
    $assert($loginThrottle->status('other@example.invalid', $ip)['blocked'], 'IP restriction did not apply across account identifiers.');
    $assert($loginThrottle->status($email, '192.0.2.11')['blocked'], 'Account restriction did not apply across IP addresses.');

    $progressiveEmail = 'progressive@example.invalid';
    $progressiveIp = '192.0.2.20';
    for ($i = 0; $i < 5; $i++) $loginThrottle->recordFailure($progressiveEmail, $progressiveIp);
    $afterFirstDelay = new AuthRateLimiter($database, 'isolated-auth-test-key', $now->modify('+31 seconds'));
    $longer = (new LoginThrottleService($afterFirstDelay))->recordFailure($progressiveEmail, $progressiveIp);
    $assert($longer['retryAfter'] >= 60, 'Restriction did not increase after a later failure.');
    $afterSecondDelay = new AuthRateLimiter($database, 'isolated-auth-test-key', $now->modify('+92 seconds'));
    $longerAgain = (new LoginThrottleService($afterSecondDelay))->recordFailure($progressiveEmail, $progressiveIp);
    $assert($longerAgain['retryAfter'] >= 120, 'Progressive delay did not reach the configured cap.');
    $afterWindow = new AuthRateLimiter($database, 'isolated-auth-test-key', $now->modify('+11 minutes'));
    $resetWindow = (new LoginThrottleService($afterWindow))->recordFailure($progressiveEmail, $progressiveIp);
    $assert(!$resetWindow['blocked'] && $resetWindow['count'] === 1, 'Restriction did not expire with its failure window.');

    $user = new User($database);
    $auth = new AuthService($user);
    $badPassword = $auth->login(['email' => 'admin@example.invalid', 'password' => 'Incorrect1']);
    $validAdminPassword = $auth->login(['email' => 'admin@example.invalid', 'password' => 'AncienAdminMot1']);
    $missingAccount = $auth->login(['email' => 'missing@example.invalid', 'password' => 'Incorrect1']);
    $inactiveAccount = $auth->login(['email' => 'inactive@example.invalid', 'password' => 'AncienAdminMot1']);
    $assert(($badPassword['errors'][0] ?? '') === ($missingAccount['errors'][0] ?? ''), 'Invalid credentials disclose account existence.');
    $assert(($badPassword['errors'][0] ?? '') === ($inactiveAccount['errors'][0] ?? ''), 'Inactive account response discloses account state.');
    $assert(($validAdminPassword['success'] ?? false) && ($validAdminPassword['user']['role'] ?? '') === 'admin', 'Existing administrator password did not verify for reauthentication.');

    Session::start();
    $admin = $user->findByEmail('admin@example.invalid');
    Session::set('user', ['id' => (int) $admin['id_utilisateur'], 'role' => 'admin']);
    (new AuthSessionService($user))->enforceCurrent();
    $assert(Session::get('user') === null, 'A pre-migration session without authSessionVersion remained authenticated.');
    Session::set('user', ['id' => (int) $admin['id_utilisateur'], 'role' => 'admin', 'authSessionVersion' => (int) $admin['auth_session_version']]);
    $access = new AdminAccessService($user);
    try {
        $access->requireCurrentAdmin();
        throw new RuntimeException('Administrative access was granted without reauthentication.');
    } catch (DomainException $error) {
        $assert($error->getCode() === 428, 'Missing administrative authorization did not require reauthentication.');
    }
    http_response_code(200);
    ob_start();
    (new AdminMiddleware($access))->handle(static function (): void { throw new RuntimeException('Protected middleware route was reached before reauthentication.'); });
    $middlewareReauthBody = (string) ob_get_clean();
    $assert(http_response_code() === 428 && str_contains($middlewareReauthBody, 'Confirmez votre mot de passe'), 'Admin middleware did not preserve the reauthentication-required response.');
    http_response_code(200);
    ob_start();
    $htmlGuardAllowed = (new AccessController())->guard($access, '/admin/commandes');
    $htmlGuardBody = (string) ob_get_clean();
    $assert(!$htmlGuardAllowed && $htmlGuardBody === '' && http_response_code() === 303, 'Direct Admin page access did not request reauthentication.');
    http_response_code(200);
    ob_start();
    $apiGuardAllowed = (new AccessController())->guard($access, '/api/admin/commandes/preparer', true);
    $apiGuardBody = (string) ob_get_clean();
    $assert(!$apiGuardAllowed && http_response_code() === 428 && str_contains($apiGuardBody, 'admin_reauthentication_required'), 'Direct Admin API access did not fail closed with a reauthentication response.');
    $access->authorizeCurrentAdmin((int) $admin['id_utilisateur'], (int) $admin['auth_session_version']);
    $access->requireCurrentAdmin();
    $access->revokeCurrentAdminAuthorization();
    $assert(is_array(Session::get('user')), 'Leaving the administration destroyed the client session.');
    try {
        $access->requireCurrentAdmin();
        throw new RuntimeException('Revoked administrator authorization remained active.');
    } catch (DomainException $error) {
        $assert($error->getCode() === 428, 'Leaving the administration did not revoke only its authorization.');
    }
    Session::set(AdminAccessService::AUTHORIZATION_SESSION_KEY, [
        'user_id' => (int) $admin['id_utilisateur'],
        'session_version' => (int) $admin['auth_session_version'],
        'last_activity' => time() - AdminAccessService::AUTHORIZATION_IDLE_SECONDS - 1,
    ]);
    try {
        $access->requireCurrentAdmin();
        throw new RuntimeException('Expired administrative authorization remained active.');
    } catch (DomainException $error) {
        $assert($error->getCode() === 428, 'Idle authorization expiry did not require reauthentication.');
    }
    $access->authorizeCurrentAdmin((int) $admin['id_utilisateur'], (int) $admin['auth_session_version']);
    $reached = 0;
    (new AdminMiddleware($access))->handle(static function () use (&$reached): void { $reached++; });
    $assert($reached === 1, 'Active administrator did not pass middleware.');
    Session::set('user', ['id' => 3, 'role' => 'client', 'authSessionVersion' => 1]);
    try {
        $access->requireCurrentAdmin();
        throw new RuntimeException('Client role bypassed current administrator authorization.');
    } catch (DomainException $error) {
        $assert($error->getCode() === 403, 'Client role did not receive an administrator access denial.');
    }
    Session::set('user', ['id' => 2, 'role' => 'admin', 'authSessionVersion' => 1]);
    http_response_code(200);
    ob_start();
    (new AdminMiddleware($access))->handle(static function () use (&$reached): void { $reached++; });
    $deniedOutput = (string) ob_get_clean();
    $assert($reached === 1 && http_response_code() === 403 && str_contains($deniedOutput, 'Accès interdit'), 'Inactive administrator passed middleware.');

    $database->exec("CREATE TABLE password_reset_token (
        id_password_reset BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        id_utilisateur BIGINT UNSIGNED NOT NULL UNIQUE,
        token_hash CHAR(64) NOT NULL UNIQUE,
        expires_at DATETIME NOT NULL,
        date_creation DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB");
    $sender = new class implements PasswordResetSender {
        public array $tokens = [];
        public function isConfigured(): bool { return true; }
        public function sendPasswordReset(string $email, string $name, string $token): bool { $this->tokens[] = $token; return true; }
    };
    $unavailableReset = new PasswordResetService($user, new PasswordResetToken($database), $sender, $database, null, null);
    $assert(($unavailableReset->requestReset('admin@example.invalid', '192.0.2.32')['status'] ?? '') === 'requested', 'Missing limiter changed the generic reset response.');
    $assert($sender->tokens === [], 'Password reset was issued while rate limiting was unavailable.');
    $assert((new LoginThrottleService(null))->status('admin@example.invalid', '192.0.2.33')['blocked'], 'Login was not fail-closed without the limiter.');
    $tokenModel = new PasswordResetToken($database);
    $reset = new PasswordResetService($user, $tokenModel, $sender, $database, null, $limiter);
    $genericUnknown = $reset->requestReset('missing@example.invalid', '192.0.2.31');
    $assert(($genericUnknown['status'] ?? '') === 'requested' && $sender->tokens === [], 'Unknown reset account response was not generic.');
    // Advance the isolated clock between accepted requests so this assertion still exercises
    // the existing rolling quota instead of intentionally tripping the new 60-second gate.
    $requestTimes = [$now, $now->modify('+60 seconds'), $now->modify('+120 seconds'), $now->modify('+120 seconds')];
    foreach ($requestTimes as $requestTime) {
        $reset = new PasswordResetService(
            $user,
            $tokenModel,
            $sender,
            $database,
            $requestTime,
            new AuthRateLimiter($database, 'isolated-auth-test-key', $requestTime),
        );
        $reset->requestReset('admin@example.invalid', '192.0.2.30');
    }
    $assert(count($sender->tokens) === 3, 'Repeated reset requests were not capped per account.');
    $resetToken = (string) ($sender->tokens[2] ?? '');
    $assert(strlen($resetToken) === 64, 'Reset request did not issue the expected token.');
    $storedHash = (string) $database->query('SELECT token_hash FROM password_reset_token')->fetchColumn();
    $assert($storedHash === hash('sha256', $resetToken), 'Reset token was not stored as a hash.');
    $admin = $user->findByEmail('admin@example.invalid');
    Session::set('user', ['id' => 1, 'role' => 'admin', 'authSessionVersion' => (int) $admin['auth_session_version']]);
    $result = $reset->resetPassword($resetToken, 'NouveauAdminMot2', 'NouveauAdminMot2');
    $assert(($result['status'] ?? '') === 'reset', 'Password reset failed.');
    $assert((int) $user->findSessionState(1)['auth_session_version'] === 2, 'Password reset did not revoke prior sessions.');
    (new AuthSessionService($user))->enforceCurrent();
    $assert(Session::get('user') === null, 'A session from before password reset remained authenticated.');
    $assert(($auth->login(['email' => 'admin@example.invalid', 'password' => 'NouveauAdminMot2'])['success'] ?? false), 'New password did not authenticate.');

} finally {
    if (session_status() === PHP_SESSION_ACTIVE) Session::destroy();
    foreach (glob($sessionDirectory . DIRECTORY_SEPARATOR . 'sess_*') ?: [] as $file) @unlink($file);
    @rmdir($sessionDirectory);
    $database = null;
    if (preg_match('/^tout_y_est_auth_security_test_[a-f0-9]{16}$/D', $name)) {
        $source->exec('DROP DATABASE IF EXISTS `' . $name . '`');
    }
}

echo "AUTH_SECURITY_OK\n";
