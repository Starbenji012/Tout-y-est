<?php

declare(strict_types=1);

// Parcours HTTP réel confiné à une base jetable et au serveur loopback du test.
$root = dirname(__DIR__, 2);
require_once $root . '/vendor/autoload.php';
spl_autoload_register(static function (string $class) use ($root): void {
    if (!str_starts_with($class, 'App\\')) return;
    $parts = explode('\\', substr($class, 4));
    $parts[0] = strtolower($parts[0]);
    $file = $root . '/App/' . implode('/', $parts) . '.php';
    if (is_file($file)) require_once $file;
});
$config = require $root . '/Config/database.php';
if (($config['database'] ?? '') !== 'tout_y_est' || !in_array($config['host'] ?? '', ['localhost', '127.0.0.1', '::1'], true)) {
    throw new RuntimeException('Configuration MariaDB locale attendue.');
}

$adminDatabase = new PDO(
    'mysql:host=' . $config['host'] . ';port=' . $config['port'] . ';dbname=tout_y_est;charset=utf8mb4',
    $config['username'],
    $config['password'],
    $config['options'],
);
$databaseName = 'tout_y_est_auth_http_' . bin2hex(random_bytes(8));
$temporary = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'tye-auth-http-' . bin2hex(random_bytes(8));
if (!mkdir($temporary, 0700)) throw new RuntimeException('Dossier temporaire HTTP indisponible.');
$server = null;
$pipes = [];
$key = bin2hex(random_bytes(32));
$authRateKey = bin2hex(random_bytes(32));
$totpKey = base64_encode(random_bytes(32));
$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

try {
    $adminDatabase->exec(str_replace('tout_y_est', $databaseName, file_get_contents($root . '/Database/schema.sql')));
    $isolatedDatabase = new PDO(
        'mysql:host=' . $config['host'] . ';port=' . $config['port'] . ';dbname=' . $databaseName . ';charset=utf8mb4',
        $config['username'],
        $config['password'],
        $config['options'],
    );
    $insert = $isolatedDatabase->prepare(
        'INSERT INTO utilisateur (id_utilisateur, nom, prenom, email, mot_de_passe, role, statut, email_verified_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())',
    );
    $insert->execute([1, 'TEST', 'Admin', 'admin@example.invalid', password_hash('AdminPass1', PASSWORD_DEFAULT), 'admin', 'actif']);
    $insert->execute([2, 'TEST', 'Client', 'client@example.invalid', password_hash('ClientPass1', PASSWORD_DEFAULT), 'client', 'actif']);
    $fixtureTotp = new App\Services\AdminTotpService($isolatedDatabase, new App\Services\AuthRateLimiter($isolatedDatabase, $authRateKey), $totpKey, new App\Services\AdminActivityLogger($isolatedDatabase));
    $fixtureSetup = $fixtureTotp->beginSetup(1, 'initial');
    $fixtureStep = max(0, intdiv(time(), 30) - 1);
    $fixtureCode = OTPHP\TOTP::create($fixtureSetup['secret'], 30, 'sha1', 6, 0, new OTPHP\InternalClock())->at($fixtureStep * 30);
    $fixtureTotp->completeSetup(1, $fixtureCode, '127.0.0.1', 1, 'admin', $fixtureSetup['fingerprint']);

    $routerTemplate = <<<'PHP'
<?php
$root = __ROOT__;
$key = __KEY__;
$databaseName = __DATABASE__;
$temporary = __TEMPORARY__;
putenv('DB_DATABASE=' . $databaseName);
putenv('APP_ENV=development');
putenv('AUTH_RATE_LIMIT_KEY=' . __AUTH_RATE_KEY__);
putenv('ADMIN_TOTP_ENCRYPTION_KEY=' . __TOTP_KEY__);
putenv('MAIL_TRANSPORT=disabled');
ini_set('session.save_path', $temporary);
spl_autoload_register(static function (string $class) use ($root): void {
    if (!str_starts_with($class, 'App\\')) return;
    $parts = explode('\\', substr($class, 4));
    $parts[0] = strtolower($parts[0]);
    $file = $root . '/App/' . implode('/', $parts) . '.php';
    if (is_file($file)) require_once $file;
});
if (parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) === '/__test/age-admin-auth'
    && hash_equals($key, $_GET['key'] ?? '')) {
    \App\Core\Session::start();
    $authorization = \App\Core\Session::get(\App\Services\AdminAccessService::AUTHORIZATION_SESSION_KEY);
    if (is_array($authorization)) {
        $authorization['last_activity'] = time() - \App\Services\AdminAccessService::AUTHORIZATION_IDLE_SECONDS - 1;
        \App\Core\Session::set(\App\Services\AdminAccessService::AUTHORIZATION_SESSION_KEY, $authorization);
    }
    http_response_code(204);
    return;
}
if (is_file($root . '/Public' . parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH))) return false;
require $root . '/Public/index.php';
PHP;
    $router = str_replace(
        ['__ROOT__', '__KEY__', '__DATABASE__', '__TEMPORARY__', '__AUTH_RATE_KEY__', '__TOTP_KEY__'],
        [var_export($root, true), var_export($key, true), var_export($databaseName, true), var_export($temporary, true), var_export($authRateKey, true), var_export($totpKey, true)],
        $routerTemplate,
    );
    file_put_contents($temporary . '/router.php', $router);

    $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
    if (!$socket) throw new RuntimeException('Port loopback indisponible.');
    $port = (int) substr(strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
    fclose($socket);
    $environment = getenv();
    $environment['DB_HOST'] = (string) $config['host'];
    $environment['DB_PORT'] = (string) $config['port'];
    $environment['DB_USERNAME'] = (string) $config['username'];
    $environment['DB_PASSWORD'] = (string) $config['password'];
    $environment['DB_DATABASE'] = $databaseName;
    $environment['APP_ENV'] = 'development';
    $environment['AUTH_RATE_LIMIT_KEY'] = $authRateKey;
    $environment['ADMIN_TOTP_ENCRYPTION_KEY'] = $totpKey;
    $environment['MAIL_TRANSPORT'] = 'disabled';
    $server = proc_open(
        [PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $root . '/Public', $temporary . '/router.php'],
        [0 => ['pipe', 'r'], 1 => ['file', $temporary . '/server.log', 'a'], 2 => ['file', $temporary . '/server.log', 'a']],
        $pipes,
        $root,
        $environment,
        ['bypass_shell' => true],
    );
    if (!is_resource($server)) throw new RuntimeException('Serveur PHP de test indisponible.');
    fclose($pipes[0]);
    $base = 'http://127.0.0.1:' . $port;
    $newSession = static function () use ($base): Closure {
        $cookie = '';
        return static function (string $path, string $method = 'GET', array $form = []) use ($base, &$cookie): array {
            $headers = ['Connection: close'];
            if ($cookie !== '') $headers[] = 'Cookie: ' . $cookie;
            $options = ['method' => $method, 'header' => implode("\r\n", $headers), 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 10];
            if ($method === 'POST') {
                $options['content'] = http_build_query($form);
                $options['header'] .= "\r\nContent-Type: application/x-www-form-urlencoded";
            }
            $context = stream_context_create(['http' => $options]);
            $body = @file_get_contents($base . $path, false, $context);
            $responseHeaders = $http_response_header ?? [];
            preg_match('/\s(\d{3})\s/', $responseHeaders[0] ?? '', $statusMatch);
            $location = '';
            foreach ($responseHeaders as $header) {
                if (preg_match('/^Location:\s*(.+)$/i', $header, $match)) $location = trim($match[1]);
                if (preg_match('/^Set-Cookie:\s*([^=;]+)=([^;]*)/i', $header, $match)) {
                    $cookie = $match[2] === '' ? '' : $match[1] . '=' . $match[2];
                }
            }
            return [(int) ($statusMatch[1] ?? 0), is_string($body) ? $body : '', $location];
        };
    };
    $tokenFrom = static function (string $html) use ($assert): string {
        $hasToken = preg_match('/name="_token"\s+value="([^"]+)"/', $html, $match) === 1;
        $assert($hasToken, 'Jeton CSRF absent du formulaire HTTP. ' . substr(trim(strip_tags($html)), 0, 220));
        return html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
    };
    $nextTotpCode = static function () use ($isolatedDatabase, $fixtureSetup): string {
        $query = $isolatedDatabase->query('SELECT last_used_timestep FROM admin_totp WHERE id_utilisateur=1');
        $lastStep = (int) $query->fetchColumn();
        $step = max(intdiv(time(), 30), $lastStep + 1);
        while ($step > intdiv(time(), 30) + 1) usleep(250000);
        return OTPHP\TOTP::create($fixtureSetup['secret'], 30, 'sha1', 6, 0, new OTPHP\InternalClock())->at($step * 30);
    };

    $client = $newSession();
    [$status, $loginHtml] = $client('/connexion');
    $assert($status === 200, 'Formulaire client indisponible par le point d’entrée HTTP.');
    $clientLogin = ['_token' => $tokenFrom($loginHtml), 'mode' => 'login', 'email' => 'client@example.invalid', 'password' => 'ClientPass1', 'return_to' => '/compte'];
    [$status] = $client('/connexion', 'POST', $clientLogin);
    $assert($status === 303, 'Connexion client HTTP refusée.');
    [$status] = $client('/admin/commandes');
    $assert($status === 403, 'Un client connecté a obtenu l’accès Admin par URL directe.');

    $admin = $newSession();
    [$status, $loginHtml] = $admin('/connexion');
    $assert($status === 200, 'Formulaire Admin indisponible par le point d’entrée HTTP.');
    $adminLogin = ['_token' => $tokenFrom($loginHtml), 'mode' => 'login', 'email' => 'admin@example.invalid', 'password' => 'AdminPass1', 'return_to' => '/admin/commandes'];
    [$status] = $admin('/connexion', 'POST', $adminLogin);
    $assert($status === 303, 'Connexion Admin HTTP refusée.');
    [$status, , $location] = $admin('/admin/commandes');
    $assert($status === 303 && str_starts_with($location, '/administration/acces?'), 'Admin non réauthentifié a évité la confirmation du mot de passe.');
    [$status, $reauthHtml] = $admin('/administration/acces?return=%2Fadmin%2Fcommandes');
    $assert($status === 200 && str_contains($reauthHtml, 'Confirmez votre mot de passe'), 'Formulaire de réauthentification Admin absent.');
    $reauthToken = $tokenFrom($reauthHtml);
    [$status, $wrongHtml] = $admin('/administration/acces', 'POST', ['_token' => $reauthToken, 'password' => 'Incorrecte1', 'return_to' => '/admin/commandes']);
    $assert($status === 422 && str_contains($wrongHtml, 'ne correspond pas'), 'Mot de passe incorrect non refusé par la réauthentification HTTP.');
    [$status, , $location] = $admin('/administration/acces', 'POST', ['_token' => $reauthToken, 'password' => 'AdminPass1', 'return_to' => '/admin/commandes']);
    $assert($status === 303 && $location === '/administration/totp/verifier', 'Mot de passe correct sans passage au challenge TOTP HTTP.');
    [$status, $challengeHtml] = $admin('/administration/totp/verifier');
    [$status, , $location] = $admin('/administration/totp/verifier', 'POST', ['_token' => $tokenFrom($challengeHtml), 'code' => $nextTotpCode()]);
    $assert($status === 303 && $location === '/admin/commandes', 'Mot de passe et second facteur corrects non acceptés en réauthentification HTTP.');
    [$status, , $location] = $admin('/admin/commandes');
    $assert($status === 200, 'Admin réauthentifié ne peut pas accéder aux opérations protégées.');

    [$status, $apiBody] = $admin('/api/admin/commandes/preparer');
    $assert($status === 405 || $status === 428, 'Route API Admin n’a pas appliqué sa garde HTTP.');
    [$status] = $admin('/__test/age-admin-auth?key=' . rawurlencode($key));
    $assert($status === 204, 'Vieillissement de session Admin de test indisponible.');
    [$status, , $location] = $admin('/admin/commandes');
    $assert($status === 303 && str_starts_with($location, '/administration/acces?'), 'Autorisation Admin expirée après 15 minutes d’inactivité encore acceptée.');
    [$status, $reauthHtml] = $admin('/administration/acces?return=%2Fadmin%2Fcommandes');
    $reauthToken = $tokenFrom($reauthHtml);
    [$status, , $location] = $admin('/administration/acces', 'POST', ['_token' => $reauthToken, 'password' => 'AdminPass1', 'return_to' => '/admin/commandes']);
    $assert($status === 303 && $location === '/administration/totp/verifier', 'Réauthentification après expiration n’a pas demandé le TOTP.');
    [$status, $challengeHtml] = $admin('/administration/totp/verifier');
    [$status, , $location] = $admin('/administration/totp/verifier', 'POST', ['_token' => $tokenFrom($challengeHtml), 'code' => $nextTotpCode()]);
    $assert($status === 303 && $location === '/admin/commandes', 'Réauthentification complète après expiration refusée.');

    [$status, $adminHtml] = $admin('/admin/commandes');
    $assert($status === 200, 'Page Admin absente avant action Quitter.');
    $leaveToken = $tokenFrom($adminHtml);
    [$status, , $location] = $admin('/administration/quitter', 'POST', ['_token' => $leaveToken]);
    $assert($status === 303 && $location === '/boutique', 'Action Quitter l’administration refusée.');
    [$status] = $admin('/compte');
    $assert($status === 200, 'Quitter l’administration a détruit la session boutique.');
    [$status, , $location] = $admin('/admin/commandes');
    $assert($status === 303 && str_starts_with($location, '/administration/acces?'), 'Admin est resté autorisé après Quitter.');

    [$status, $resetHtml] = $admin('/mot-de-passe-oublie');
    $resetToken = $tokenFrom($resetHtml);
    [$status, $resetResult] = $admin('/mot-de-passe-oublie', 'POST', ['_token' => $resetToken, 'email' => 'admin@example.invalid']);
    $assert($status === 200 && str_contains($resetResult, 'Si un compte correspond'), 'Demande de reset générique absente après sortie Admin.');
    $retrySession = $newSession();
    [, $retryHtml] = $retrySession('/mot-de-passe-oublie');
    [$status, $retryResult] = $retrySession('/mot-de-passe-oublie', 'POST', [
        '_token' => $tokenFrom($retryHtml),
        'email' => 'admin@example.invalid',
    ]);
    $assert($status === 200 && str_contains($retryResult, 'Si un compte correspond'), 'Le délai de demande de reset a modifié la réponse HTTP générique.');
    $bucket = $isolatedDatabase->prepare('SELECT blocked_until FROM auth_rate_limit WHERE scope = ?');
    $bucket->execute(['password-reset-account']);
    $assert(is_string($bucket->fetchColumn()), 'Demande de reset HTTP non enregistrée dans le limiteur persistant isolé.');

    $expiredResetToken = bin2hex(random_bytes(32));
    $insertReset = $isolatedDatabase->prepare('INSERT INTO password_reset_token (id_utilisateur, token_hash, expires_at) VALUES (?, ?, ?)');
    $insertReset->execute([2, hash('sha256', $expiredResetToken), gmdate('Y-m-d H:i:s', time() - 1)]);
    $resetSession = $newSession();
    [$status, $expiredHtml] = $resetSession('/reinitialiser-mot-de-passe?token=' . rawurlencode($expiredResetToken));
    $assert($status === 200 && str_contains($expiredHtml, 'Lien expiré'), 'Un lien de réinitialisation expiré a été présenté comme valide en HTTP.');
    $isolatedDatabase->prepare('DELETE FROM password_reset_token WHERE id_utilisateur = ?')->execute([2]);

    $usableResetToken = bin2hex(random_bytes(32));
    $insertReset->execute([2, hash('sha256', $usableResetToken), gmdate('Y-m-d H:i:s', time() + 900)]);
    [$status, $resetForm] = $resetSession('/reinitialiser-mot-de-passe?token=' . rawurlencode($usableResetToken));
    $assert($status === 200 && str_contains($resetForm, 'name="password_confirmation"'), 'Lien de réinitialisation valide refusé dans le formulaire HTTP.');
    $resetPost = [
        '_token' => $tokenFrom($resetForm),
        'token' => $usableResetToken,
        'password' => 'ClientChanged1',
        'password_confirmation' => 'ClientChanged1',
    ];
    [$status, , $location] = $resetSession('/reinitialiser-mot-de-passe/appliquer', 'POST', $resetPost);
    $assert($status === 303 && $location === '/connexion?reset=success', 'Réinitialisation HTTP avec un lien valide échouée.');
    [$status, $reusedHtml] = $resetSession('/reinitialiser-mot-de-passe?token=' . rawurlencode($usableResetToken));
    $assert($status === 200 && str_contains($reusedHtml, 'Lien invalide'), 'Un lien de réinitialisation déjà consommé est réutilisable.');
    [$status, , $location] = $client('/compte');
    $assert($status === 303 && $location === '/connexion', 'L’ancienne session client est restée valide après le reset HTTP.');

    [$status, $accountHtml] = $admin('/compte');
    $logoutToken = $tokenFrom($accountHtml);
    [$status, , $location] = $admin('/deconnexion', 'POST', ['_token' => $logoutToken]);
    $assert($status === 303, 'Déconnexion complète HTTP refusée.');
    [$status, , $location] = $admin('/admin/commandes');
    $assert($status === 303 && str_starts_with($location, '/connexion?'), 'La déconnexion complète n’a pas supprimé la session Admin.');

    echo "AUTH_SECURITY_HTTP_OK (client/admin, accès direct, réauthentification, inactivité, quitter/déconnexion, reset générique, cooldown HTTP, expiration et usage unique du lien, sans SMTP).\n";
} finally {
    if (is_resource($server)) {
        @proc_terminate($server);
        foreach ($pipes as $pipe) if (is_resource($pipe)) @fclose($pipe);
        @proc_close($server);
    }
    if (preg_match('/^tout_y_est_auth_http_[a-f0-9]{16}$/D', $databaseName)) {
        $adminDatabase->exec('DROP DATABASE `' . $databaseName . '`');
    }
    foreach (glob($temporary . DIRECTORY_SEPARATOR . '*') ?: [] as $file) @unlink($file);
    @rmdir($temporary);
}
