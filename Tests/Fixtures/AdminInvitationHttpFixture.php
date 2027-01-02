<?php
declare(strict_types=1);

// This fixture is intentionally restricted to a disposable database on the local MariaDB server.
$root = dirname(__DIR__, 2);
require_once $root . '/App/services/AdminInvitationPolicy.php';
$config = require $root . '/Config/database.php';
$name = $argv[2] ?? '';
if (PHP_SAPI !== 'cli'
    || ($config['database'] ?? '') !== 'tout_y_est'
    || !in_array($config['host'] ?? '', ['localhost', '127.0.0.1', '::1'], true)
    || preg_match('/^tout_y_est_invite_http_[a-f0-9]{16}$/D', $name) !== 1) {
    fwrite(STDERR, "Refus: environnement local ou nom de base de test invalide.\n");
    exit(2);
}

$connect = static fn(string $database): PDO => new PDO(
    'mysql:host=' . $config['host'] . ';port=' . $config['port'] . ';dbname=' . $database . ';charset=utf8mb4',
    $config['username'],
    $config['password'],
    $config['options'],
);
$source = $connect($config['database']);
$command = $argv[1] ?? '';

if ($command === 'setup') {
    $schema = file_get_contents($root . '/Database/schema.sql');
    if (!is_string($schema)) throw new RuntimeException('Schéma de test inaccessible.');
    $schema = str_replace(
        ['CREATE DATABASE IF NOT EXISTS tout_y_est', 'USE tout_y_est;'],
        ['CREATE DATABASE IF NOT EXISTS `' . $name . '`', 'USE `' . $name . '`;'],
        $schema,
    );
    try {
        $source->exec($schema);
        $db = $connect($name);
        // Build the pre-change constraint and apply the migration under test on this disposable database.
        $db->exec("ALTER TABLE journal_activite_admin DROP CONSTRAINT chk_journal_activite_admin_resultat, ADD CONSTRAINT chk_journal_activite_admin_resultat CHECK (resultat IN ('success','failure'))");
        $outcomeMigration = file_get_contents($root . '/Database/migrations/V1_admin_activity_refused.sql');
        if (!is_string($outcomeMigration)) throw new RuntimeException('Migration des résultats du journal inaccessible.');
        $db->exec($outcomeMigration);
        $superPassword = 'InvitationTestSuper1234';
        $super = $db->prepare("INSERT INTO utilisateur(nom,prenom,email,mot_de_passe,role,statut,email_verified_at) VALUES('Test','Super','super@example.invalid',?,'super_admin','actif',UTC_TIMESTAMP())");
        $super->execute([password_hash($superPassword, PASSWORD_DEFAULT)]);
        $tokens = [];
        for ($index = 1; $index <= 3; $index++) {
            $token = bin2hex(random_bytes(32));
            $user = $db->prepare("INSERT INTO utilisateur(nom,prenom,email,mot_de_passe,role,statut) VALUES('Invitation','Test $index',?,'', 'admin','inactif')");
            $user->execute(["admin-test-$index@example.invalid"]);
            $invitation = $db->prepare('INSERT INTO admin_invitation(id_utilisateur,id_createur,token_hash,date_creation_utc,date_expiration_utc,date_envoi_utc) VALUES(?,?,?,UTC_TIMESTAMP(),DATE_ADD(UTC_TIMESTAMP(),INTERVAL ' . \App\Services\AdminInvitationPolicy::VALIDITY_HOURS . ' HOUR),UTC_TIMESTAMP())');
            $invitation->execute([(int)$db->lastInsertId(), 1, hash('sha256', $token)]);
            $tokens[] = $token;
        }
        $adminPassword='SuspendedAdminTest1234';
        $admin=$db->prepare("INSERT INTO utilisateur(nom,prenom,email,mot_de_passe,role,statut,email_verified_at) VALUES('Admin','Suspendu','suspended-admin@example.invalid',?,'admin','actif',UTC_TIMESTAMP())");
        $admin->execute([password_hash($adminPassword,PASSWORD_DEFAULT)]);
        $clientPassword='ClientAccessTest1234';
        $client=$db->prepare("INSERT INTO utilisateur(nom,prenom,email,mot_de_passe,role,statut,email_verified_at) VALUES('Client','Test','client-access@example.invalid',?,'client','actif',UTC_TIMESTAMP())");
        $client->execute([password_hash($clientPassword,PASSWORD_DEFAULT)]);
        echo json_encode(['tokens' => $tokens, 'superEmail' => 'super@example.invalid', 'superPassword' => $superPassword,'adminEmail'=>'suspended-admin@example.invalid','adminPassword'=>$adminPassword,'clientEmail'=>'client-access@example.invalid','clientPassword'=>$clientPassword], JSON_THROW_ON_ERROR);
    } catch (Throwable $error) {
        $source->exec('DROP DATABASE IF EXISTS `' . $name . '`');
        throw $error;
    }
    exit;
}

if ($command === 'access-state') {
    $id=filter_var($argv[3]??null,FILTER_VALIDATE_INT);
    if($id===false||!in_array($id,[5,6],true))throw new RuntimeException('Identifiant de fixture invalide.');
    $db=$connect($name);$query=$db->prepare('SELECT role,statut,auth_session_version,admin_access_suspended_at,admin_access_version FROM utilisateur WHERE id_utilisateur=?');$query->execute([$id]);$row=$query->fetch();
    echo json_encode($row?['role'=>(string)$row['role'],'statut'=>(string)$row['statut'],'auth_session_version'=>(int)$row['auth_session_version'],'admin_suspended'=>$row['admin_access_suspended_at']!==null,'admin_access_version'=>(int)$row['admin_access_version']]:[],JSON_THROW_ON_ERROR);
    exit;
}

if ($command === 'activity-state') {
    $allowed = ['admin_access_suspended','admin_access_restored','admin_sessions_revoked','admin_route_access_refused','admin_invitation_created','admin_invitation_resent'];
    $db = $connect($name);
    $statement = $db->prepare('SELECT id_auteur,role_auteur,action,type_cible,id_cible,resume,resultat FROM journal_activite_admin WHERE action IN ('.implode(',', array_fill(0, count($allowed), '?')).') ORDER BY id_activite');
    $statement->execute($allowed);
    echo json_encode($statement->fetchAll(), JSON_THROW_ON_ERROR);
    exit;
}

if ($command === 'fail-invitation-write') {
    $db = $connect($name);
    $db->exec('DROP TABLE admin_invitation');
    echo json_encode(['prepared'=>true], JSON_THROW_ON_ERROR);
    exit;
}

if ($command === 'fixture-user-exists') {
    if (($argv[3] ?? '') !== 'failed-invitation@example.invalid') throw new RuntimeException('Identifiant de fixture invalide.');
    $db = $connect($name);
    $statement = $db->prepare('SELECT 1 FROM utilisateur WHERE email=?');
    $statement->execute([$argv[3]]);
    echo json_encode((bool) $statement->fetchColumn(), JSON_THROW_ON_ERROR);
    exit;
}

if ($command === 'status') {
    $id = filter_var($argv[3] ?? null, FILTER_VALIDATE_INT);
    if ($id === false || $id < 2 || $id > 4) throw new RuntimeException('Identifiant de fixture invalide.');
    $db = $connect($name);
    $query = $db->prepare('SELECT u.role,u.statut,u.auth_session_version,(i.date_acceptation_utc IS NOT NULL) AS invitation_used FROM utilisateur u LEFT JOIN admin_invitation i ON i.id_utilisateur=u.id_utilisateur WHERE u.id_utilisateur=? ORDER BY i.id_invitation DESC LIMIT 1');
    $query->execute([$id]);
    $row = $query->fetch();
    echo json_encode($row ? [
        'role' => (string)$row['role'],
        'statut' => (string)$row['statut'],
        'auth_session_version' => (int)$row['auth_session_version'],
        'invitation_used' => (int)$row['invitation_used'],
    ] : [], JSON_THROW_ON_ERROR);
    exit;
}

if ($command === 'cleanup') {
    $source->exec('DROP DATABASE IF EXISTS `' . $name . '`');
    echo "Disposable database removed.\n";
    exit;
}

throw new RuntimeException('Commande de fixture inconnue.');
