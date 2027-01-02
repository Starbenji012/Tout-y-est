<?php

declare(strict_types=1);

$root = dirname(__DIR__, 2);
$config = require $root . '/Config/database.php';
if (($config['database'] ?? '') !== 'tout_y_est' || !in_array($config['host'] ?? '', ['localhost', '127.0.0.1', '::1'], true)) {
    throw new RuntimeException('Serveur local requis; test CLI isolé uniquement.');
}

$connect = static fn (string $database): PDO => new PDO(
    'mysql:host=' . $config['host'] . ';port=' . $config['port'] . ';dbname=' . $database . ';charset=utf8mb4',
    $config['username'],
    $config['password'],
    $config['options'],
);
$source = $connect($config['database']);
$databaseName = 'tout_y_est_super_admin_cli_' . bin2hex(random_bytes(8));
$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};

try {
    $source->exec('CREATE DATABASE `' . $databaseName . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    $db = $connect($databaseName);
    $db->exec(
        "CREATE TABLE utilisateur (
            id_utilisateur BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            nom VARCHAR(100) NOT NULL,
            prenom VARCHAR(100) NOT NULL,
            email VARCHAR(254) NOT NULL UNIQUE,
            telephone VARCHAR(30) NULL,
            mot_de_passe VARCHAR(255) NOT NULL,
            role VARCHAR(20) NOT NULL,
            statut VARCHAR(20) NOT NULL,
            auth_session_version BIGINT UNSIGNED NOT NULL DEFAULT 1,
            date_creation DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB",
    );
    $db->exec(
        "CREATE TABLE admin_invitation (
            id_invitation BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            id_utilisateur BIGINT UNSIGNED NOT NULL,
            token_hash CHAR(64) NOT NULL,
            date_creation_utc DATETIME NOT NULL,
            date_expiration_utc DATETIME NOT NULL,
            date_envoi_utc DATETIME NULL,
            date_acceptation_utc DATETIME NULL,
            date_revocation_utc DATETIME NULL
        ) ENGINE=InnoDB",
    );
    $db->exec(
        "CREATE TABLE journal_activite_admin (
            id_activite BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            id_auteur BIGINT UNSIGNED NULL,
            role_auteur VARCHAR(20) NOT NULL,
            action VARCHAR(80) NOT NULL,
            type_cible VARCHAR(40) NOT NULL,
            id_cible BIGINT UNSIGNED NULL,
            resume VARCHAR(500) NOT NULL,
            resultat VARCHAR(20) NOT NULL,
            date_creation_utc DATETIME NOT NULL
        ) ENGINE=InnoDB",
    );

    $passwordHash = password_hash('test-only-password', PASSWORD_DEFAULT);
    $insert = $db->prepare('INSERT INTO utilisateur (nom, prenom, email, mot_de_passe, role, statut, auth_session_version) VALUES (?, ?, ?, ?, ?, ?, ?)');
    $insert->execute(['Admin', 'Actif', 'active-admin@example.invalid', $passwordHash, 'admin', 'actif', 7]);
    $activeAdminId = (int) $db->lastInsertId();
    $insert->execute(['Admin', 'Inactif', 'inactive-admin@example.invalid', password_hash('unused', PASSWORD_DEFAULT), 'admin', 'inactif', 3]);
    $inactiveAdminId = (int) $db->lastInsertId();
    $insert->execute(['Client', 'Actif', 'client@example.invalid', password_hash('unused', PASSWORD_DEFAULT), 'client', 'actif', 2]);
    $clientId = (int) $db->lastInsertId();
    $insert->execute(['Admin', 'Second', 'second-admin@example.invalid', password_hash('unused', PASSWORD_DEFAULT), 'admin', 'actif', 4]);
    $secondAdminId = (int) $db->lastInsertId();

    $runPromotion = static function (int $userId) use ($root, $databaseName): array {
        $environment = getenv();
        $environment['DB_DATABASE'] = $databaseName;
        $pipes = [];
        $process = proc_open(
            [PHP_BINARY, $root . '/bin/bootstrap-super-admin.php', '--promote-admin', (string) $userId],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $root,
            $environment,
        );
        if (!is_resource($process)) {
            throw new RuntimeException('Impossible de lancer la commande CLI isolée.');
        }

        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $output, $error];
    };
    $readAccount = static function (PDO $pdo, int $id): array {
        $query = $pdo->prepare('SELECT nom, prenom, email, mot_de_passe, role, statut, auth_session_version FROM utilisateur WHERE id_utilisateur = ?');
        $query->execute([$id]);
        return $query->fetch() ?: [];
    };

    [$inactiveExit] = $runPromotion($inactiveAdminId);
    $assert($inactiveExit !== 0 && $readAccount($db, $inactiveAdminId)['role'] === 'admin', 'Un Admin inactif ne doit pas être promu.');
    [$clientExit] = $runPromotion($clientId);
    $assert($clientExit !== 0 && $readAccount($db, $clientId)['role'] === 'client', 'Un compte Client ne doit pas être promu.');

    $before = $readAccount($db, $activeAdminId);
    [$promotionExit, $promotionOutput, $promotionError] = $runPromotion($activeAdminId);
    $assert($promotionExit === 0, 'La promotion de l’Admin actif a échoué : ' . $promotionError);
    $after = $readAccount($db, $activeAdminId);
    $assert($after['role'] === 'super_admin', 'Le rôle doit être super_admin après promotion.');
    $assert((int) $after['auth_session_version'] === (int) $before['auth_session_version'] + 1, 'La version de session doit être incrémentée.');
    foreach (['nom', 'prenom', 'email', 'mot_de_passe', 'statut'] as $field) {
        $assert($after[$field] === $before[$field], 'La promotion a modifié un champ protégé : ' . $field);
    }
    $assert(str_contains($promotionOutput, 'Promotion initiale terminee'), 'Confirmation CLI attendue.');
    $bootstrapSource = file_get_contents($root . '/bin/bootstrap-super-admin.php');
    $assert(is_string($bootstrapSource) && str_contains($bootstrapSource, 'AdminInvitationPolicy::VALIDITY_HOURS'), 'Les invitations émises par la commande CLI utilisent la durée centralisée.');

    [$duplicateExit] = $runPromotion($secondAdminId);
    $assert($duplicateExit !== 0 && $readAccount($db, $secondAdminId)['role'] === 'admin', 'Une promotion doit être refusée si un Super Admin existe déjà.');
    $assert((int) $db->query('SELECT COUNT(*) FROM admin_invitation')->fetchColumn() === 0, 'La promotion ne doit ni inviter ni envoyer de mail.');

    $audit = $db->query('SELECT id_auteur, role_auteur, action, type_cible, id_cible, resume FROM journal_activite_admin')->fetch();
    $assert(is_array($audit), 'Entrée de journal attendue.');
    $assert($audit['id_auteur'] === null && $audit['role_auteur'] === 'system', 'Aucun utilisateur ne doit être inventé comme auteur CLI.');
    $assert($audit['action'] === 'super_admin_bootstrap_promoted_cli' && $audit['type_cible'] === 'user', 'Origine CLI absente du journal.');
    $assert((int) $audit['id_cible'] === $activeAdminId && str_contains($audit['resume'], 'commande CLI'), 'Cible ou origine du journal incorrecte.');

    echo "SuperAdminBootstrapCliTest: OK\n";
} finally {
    $source->exec('DROP DATABASE IF EXISTS `' . $databaseName . '`');
}
