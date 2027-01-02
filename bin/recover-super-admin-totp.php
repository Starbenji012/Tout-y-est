<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

final class TotpRecoveryRefused extends RuntimeException
{
}

final class TotpRecoveryInputError extends RuntimeException
{
}

$passwordInput = null;
$password = null;
$database = null;
$exitCode = 4;

try {
    // Ignore and erase the legacy environment channel; secrets are accepted only on redirected stdin.
    putenv('ADMIN_TOTP_RECOVERY_PASSWORD');
    unset($_ENV['ADMIN_TOTP_RECOVERY_PASSWORD'], $_SERVER['ADMIN_TOTP_RECOVERY_PASSWORD']);

    $targetId = filter_var($argv[1] ?? null, FILTER_VALIDATE_INT);
    if (count($argv) !== 2 || $targetId === false || $targetId < 1) {
        fwrite(STDERR, "Usage: php bin/recover-super-admin-totp.php <super-admin-id> (mot de passe via entrée standard masquée)\n");
        $exitCode = 2;
        throw new TotpRecoveryInputError();
    }
    if (!function_exists('stream_isatty') || stream_isatty(STDIN)) {
        fwrite(STDERR, "Saisie refusée : lancez la commande depuis un prompt masqué qui transmet le mot de passe sur stdin.\n");
        $exitCode = 2;
        throw new TotpRecoveryInputError();
    }

    $passwordInput = fgets(STDIN, 4098);
    if (!is_string($passwordInput) || !str_ends_with($passwordInput, "\n")) {
        fwrite(STDERR, "Saisie refusée : mot de passe absent ou trop long.\n");
        $exitCode = 2;
        throw new TotpRecoveryInputError();
    }
    $password = substr($passwordInput, 0, -1);
    if (str_ends_with($password, "\r")) {
        $password = substr($password, 0, -1);
    }
    if ($password === '' || strlen($password) > 4096) {
        fwrite(STDERR, "Saisie refusée : mot de passe absent ou trop long.\n");
        $exitCode = 2;
        throw new TotpRecoveryInputError();
    }

    $root = dirname(__DIR__);
    require_once $root . '/App/core/Database.php';
    require_once $root . '/App/services/AdminActivityLogger.php';
    $config = require $root . '/Config/database.php';

    $database = \App\Core\Database::connect($config);
    $database->beginTransaction();
    $query = $database->prepare('SELECT mot_de_passe,role,statut FROM utilisateur WHERE id_utilisateur=? FOR UPDATE');
    $query->execute([(int) $targetId]);
    $account = $query->fetch(PDO::FETCH_ASSOC);
    if (!is_array($account)
        || $account['role'] !== 'super_admin'
        || strtolower((string) $account['statut']) !== 'actif'
        || !password_verify($password, (string) $account['mot_de_passe'])) {
        throw new TotpRecoveryRefused('Compte ou authentification refusés.');
    }

    $database->prepare('DELETE FROM admin_totp_recovery_code WHERE id_utilisateur=?')->execute([(int) $targetId]);
    $database->prepare('DELETE FROM admin_totp WHERE id_utilisateur=?')->execute([(int) $targetId]);
    $database->prepare('UPDATE utilisateur SET auth_session_version=auth_session_version+1,admin_access_version=admin_access_version+1 WHERE id_utilisateur=?')->execute([(int) $targetId]);
    (new \App\Services\AdminActivityLogger($database))->record(
        null,
        'system',
        'admin_totp_cli_recovery',
        'user',
        (int) $targetId,
        'Réinitialisation TOTP de secours exécutée localement; nouvel enrôlement requis.',
    );
    $database->commit();
    fwrite(STDOUT, "Facteur TOTP réinitialisé. Toutes les sessions sont invalidées; un nouvel enrôlement est requis.\n");
    $exitCode = 0;
} catch (TotpRecoveryRefused) {
    if ($database instanceof PDO && $database->inTransaction()) {
        $database->rollBack();
    }
    fwrite(STDERR, "Récupération refusée : un Super Admin actif et son mot de passe courant sont requis.\n");
    $exitCode = 3;
} catch (TotpRecoveryInputError) {
    $exitCode = 2;
} catch (Throwable $error) {
    if ($database instanceof PDO && $database->inTransaction()) {
        $database->rollBack();
    }
    error_log('Administrative TOTP CLI recovery failed: ' . get_class($error));
    fwrite(STDERR, "Récupération impossible; consultez le journal serveur. Aucune donnée de compte n'est affichée.\n");
    if ($exitCode === 0) {
        $exitCode = 4;
    }
} finally {
    if (is_string($passwordInput) && function_exists('sodium_memzero')) {
        sodium_memzero($passwordInput);
    }
    if (is_string($password) && function_exists('sodium_memzero')) {
        sodium_memzero($password);
    }
    $passwordInput = null;
    $password = null;
    putenv('ADMIN_TOTP_RECOVERY_PASSWORD');
    unset($_ENV['ADMIN_TOTP_RECOVERY_PASSWORD'], $_SERVER['ADMIN_TOTP_RECOVERY_PASSWORD']);
}

exit($exitCode);
