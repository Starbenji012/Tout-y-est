<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__);
require_once $root . '/App/services/AdminInvitationPolicy.php';
$autoload = $root . '/vendor/autoload.php';
if (is_file($autoload)) {
    require_once $autoload;
}

$databaseConfig = require $root . '/Config/database.php';
$mailConfig = require $root . '/Config/mail.php';
$mode = $argv[1] ?? '';

if (($databaseConfig['driver'] ?? '') !== 'mysql') {
    fwrite(STDERR, "Configuration MySQL indisponible.\n");
    exit(2);
}

if ($mode === '--create') {
    if ($argc !== 5) {
        fwrite(STDERR, "Usage: php bin/bootstrap-super-admin.php --create \"Nom\" \"Prenom\" adresse@example.com\n");
        exit(2);
    }

    [$lastName, $firstName, $email] = array_slice($argv, 2, 3);
    $lastName = trim($lastName);
    $firstName = trim($firstName);
    $email = strtolower(trim($email));

    if (
        mb_strlen($lastName) < 2
        || mb_strlen($firstName) < 2
        || mb_strlen($lastName) > 100
        || mb_strlen($firstName) > 100
        || filter_var($email, FILTER_VALIDATE_EMAIL) === false
        || strlen($email) > 254
    ) {
        fwrite(STDERR, "Nom, prenom ou adresse invalide.\n");
        exit(2);
    }
} elseif ($mode === '--recover') {
    if ($argc !== 3 || filter_var($argv[2], FILTER_VALIDATE_EMAIL) === false) {
        fwrite(STDERR, "Usage: php bin/bootstrap-super-admin.php --recover adresse@example.com\n");
        exit(2);
    }

    $email = strtolower(trim($argv[2]));
} elseif ($mode === '--promote-admin') {
    if ($argc !== 3 || filter_var($argv[2], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
        fwrite(STDERR, "Usage: php bin/bootstrap-super-admin.php --promote-admin ID_ADMIN\n");
        exit(2);
    }

    $adminId = (int) $argv[2];
} else {
    fwrite(STDERR, "Mode requis : --create, --recover ou --promote-admin.\n");
    exit(2);
}

$lockName = 'tout_y_est_super_admin_bootstrap';
$lockAcquired = false;
$pdo = null;
$userId = 0;
$token = '';
$displayName = '';

try {
    $pdo = new PDO(
        'mysql:host=' . $databaseConfig['host']
            . ';port=' . $databaseConfig['port']
            . ';dbname=' . $databaseConfig['database']
            . ';charset=' . $databaseConfig['charset'],
        $databaseConfig['username'],
        $databaseConfig['password'],
        $databaseConfig['options'],
    );

    if ((int) $pdo->query("SELECT GET_LOCK('{$lockName}', 10)")->fetchColumn() !== 1) {
        throw new RuntimeException('La procedure initiale est deja en cours; reessayez plus tard.');
    }
    $lockAcquired = true;

    $pdo->beginTransaction();

    if ($mode === '--promote-admin') {
        // The named lock serializes all bootstrap modes; row locks protect the selected account.
        $superAdmins = $pdo->query(
            "SELECT id_utilisateur FROM utilisateur WHERE role = 'super_admin' FOR UPDATE",
        )->fetchAll(PDO::FETCH_COLUMN);
        if ($superAdmins !== []) {
            throw new RuntimeException('Promotion initiale refusee : un compte Super Admin existe deja.');
        }

        $findAdmin = $pdo->prepare(
            'SELECT id_utilisateur, role, statut FROM utilisateur WHERE id_utilisateur = ? FOR UPDATE',
        );
        $findAdmin->execute([$adminId]);
        $admin = $findAdmin->fetch();
        if (!$admin || $admin['role'] !== 'admin' || !in_array(strtolower((string) $admin['statut']), ['actif', 'active'], true)) {
            throw new RuntimeException('Promotion refusee : l identifiant doit correspondre a un Admin actif.');
        }

        $promote = $pdo->prepare(
            "UPDATE utilisateur
             SET role = 'super_admin', auth_session_version = auth_session_version + 1
             WHERE id_utilisateur = ? AND role = 'admin' AND LOWER(statut) IN ('actif', 'active')",
        );
        $promote->execute([$adminId]);
        if ($promote->rowCount() !== 1) {
            throw new RuntimeException('Promotion refusee : le compte a change pendant l operation.');
        }

        // A NULL author is intentional for an operator-run CLI action; the action records its origin.
        $audit = $pdo->prepare(
            "INSERT INTO journal_activite_admin
                (id_auteur, role_auteur, action, type_cible, id_cible, resume, resultat, date_creation_utc)
             VALUES (NULL, 'system', 'super_admin_bootstrap_promoted_cli', 'user', ?,
                'Promotion initiale depuis la commande CLI.', 'success', UTC_TIMESTAMP())",
        );
        $audit->execute([$adminId]);
        $pdo->commit();
        fwrite(STDOUT, "Promotion initiale terminee. Les sessions precedentes du compte ont ete revoquees.\n");
        exit(0);
    }

    $token = bin2hex(random_bytes(32));
    $tokenHash = hash('sha256', $token);

    if ($mode === '--create') {
        $existing = (int) $pdo->query("SELECT COUNT(*) FROM utilisateur WHERE role = 'super_admin'")->fetchColumn();
        if ($existing > 0) {
            throw new RuntimeException('Un Super Admin existe deja; creation initiale refusee.');
        }

        $insert = $pdo->prepare(
            "INSERT INTO utilisateur (nom, prenom, email, telephone, mot_de_passe, role, statut, date_creation)
             VALUES (?, ?, ?, NULL, ?, 'super_admin', 'inactif', UTC_TIMESTAMP())",
        );
        $insert->execute([$lastName, $firstName, $email, password_hash(bin2hex(random_bytes(48)), PASSWORD_DEFAULT)]);
        $userId = (int) $pdo->lastInsertId();
        $displayName = trim($firstName . ' ' . $lastName);
    } else {
        $active = $pdo->query(
            "SELECT id_utilisateur FROM utilisateur
             WHERE role = 'super_admin' AND LOWER(statut) IN ('actif', 'active') FOR UPDATE",
        )->fetchAll(PDO::FETCH_COLUMN);
        $find = $pdo->prepare(
            "SELECT id_utilisateur, nom, prenom, statut FROM utilisateur
             WHERE email = ? AND role = 'super_admin' AND LOWER(statut) IN ('actif', 'active', 'inactif', 'inactive') FOR UPDATE",
        );
        $find->execute([$email]);
        $user = $find->fetch();
        if (!$user) {
            throw new RuntimeException('Aucun compte Super Admin correspondant.');
        }

        $isActive = in_array(strtolower((string) $user['statut']), ['actif', 'active'], true);
        if (count($active) > 0 && (!$isActive || count($active) !== 1 || (int) $active[0] !== (int) $user['id_utilisateur'])) {
            throw new RuntimeException('Recuperation refusee : elle exige l absence d un autre Super Admin actif.');
        }
        if ($isActive) {
            $pdo->prepare(
                "UPDATE utilisateur SET statut = 'inactif', auth_session_version = auth_session_version + 1
                 WHERE id_utilisateur = ?",
            )->execute([$user['id_utilisateur']]);
        }

        $userId = (int) $user['id_utilisateur'];
        $displayName = trim((string) $user['prenom'] . ' ' . (string) $user['nom']);
    }

    $pdo->prepare(
        'UPDATE admin_invitation SET date_revocation_utc = UTC_TIMESTAMP()
         WHERE id_utilisateur = ? AND date_acceptation_utc IS NULL AND date_revocation_utc IS NULL',
    )->execute([$userId]);
    $pdo->prepare(
        'INSERT INTO admin_invitation (id_utilisateur, id_createur, token_hash, date_creation_utc, date_expiration_utc)
         VALUES (?, NULL, ?, UTC_TIMESTAMP(), DATE_ADD(UTC_TIMESTAMP(), INTERVAL ' . \App\Services\AdminInvitationPolicy::VALIDITY_HOURS . ' HOUR))',
    )->execute([$userId, $tokenHash]);
    $pdo->prepare(
        "INSERT INTO journal_activite_admin
            (id_auteur, role_auteur, action, type_cible, id_cible, resume, resultat, date_creation_utc)
         VALUES (NULL, 'system', ?, 'user', ?, 'Invitation initiale Super Admin preparee.', 'success', UTC_TIMESTAMP())",
    )->execute([$mode === '--create' ? 'super_admin_bootstrap_invited' : 'super_admin_recovery_invited', $userId]);
    $pdo->commit();
} catch (Throwable $error) {
    if ($pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'Echec de la procedure : ' . $error->getMessage() . "\n");
    exit(1);
} finally {
    if ($lockAcquired && $pdo instanceof PDO) {
        $pdo->query("SELECT RELEASE_LOCK('{$lockName}')");
    }
}

$sender = new \App\Services\SmtpEmailSender($mailConfig);
$sent = $sender->sendAdminInvitation($email, $displayName, $token);
if ($sent) {
    $pdo->prepare(
        'UPDATE admin_invitation SET date_envoi_utc = UTC_TIMESTAMP() WHERE id_utilisateur = ? AND token_hash = ?',
    )->execute([$userId, $tokenHash]);
    fwrite(STDOUT, "Invitation transmise. Le compte sera active apres definition du mot de passe.\n");
    exit(0);
}

fwrite(STDERR, "Le compte/invitation est prepare mais l e-mail n a pas ete transmis. Verifiez SMTP puis utilisez --recover seulement si aucun Super Admin actif n existe.\n");
exit(1);
