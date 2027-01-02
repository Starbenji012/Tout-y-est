<?php
declare(strict_types=1);

$root = dirname(__DIR__, 2);
spl_autoload_register(static function (string $class) use ($root): void {
    if (!str_starts_with($class, 'App\\')) return;
    $parts = explode('\\', substr($class, 4));
    $parts[0] = strtolower($parts[0]);
    $path = $root . '/App/' . implode('/', $parts) . '.php';
    if (is_file($path)) require_once $path;
});
require_once $root . '/vendor/autoload.php';
$config = require $root . '/Config/database.php';
if (($config['database'] ?? '') !== 'tout_y_est' || !in_array($config['host'] ?? '', ['localhost','127.0.0.1','::1'], true)) throw new RuntimeException('Serveur local requis; seule une base temporaire sera modifiée.');
$connect = static fn (string $name): PDO => new PDO('mysql:host='.$config['host'].';port='.$config['port'].';dbname='.$name.';charset=utf8mb4',$config['username'],$config['password'],$config['options']);
$source = $connect($config['database']);
$name = 'tout_y_est_totp_test_' . bin2hex(random_bytes(8));
$assert = static function (bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); };
$reject = static function (callable $call, int $status) use ($assert): void {
    try { $call(); } catch (DomainException $error) { $assert($error->getCode() === $status, 'Code attendu '.$status.', reçu '.$error->getCode()); return; }
    throw new RuntimeException('Refus attendu, accepté par le service.');
};
$rfcTotp = static function (string $secret, string $digest, int $timestamp, int $digits = 8): string {
    $counter = intdiv($timestamp, 30);
    $hash = hash_hmac($digest, pack('N2', 0, $counter), $secret, true);
    $offset = ord($hash[strlen($hash) - 1]) & 0x0f;
    $binary = ((ord($hash[$offset]) & 0x7f) << 24)
        | ((ord($hash[$offset + 1]) & 0xff) << 16)
        | ((ord($hash[$offset + 2]) & 0xff) << 8)
        | (ord($hash[$offset + 3]) & 0xff);
    return str_pad((string) ($binary % (10 ** $digits)), $digits, '0', STR_PAD_LEFT);
};
$rfcSecrets = [
    'sha1' => '12345678901234567890',
    'sha256' => '12345678901234567890123456789012',
    'sha512' => '1234567890123456789012345678901234567890123456789012345678901234',
];
$rfcExpected = [
    'sha1' => ['94287082','07081804','14050471','89005924','69279037','65353130'],
    'sha256' => ['46119246','68084774','67062674','91819424','90698825','77737706'],
    'sha512' => ['90693936','25091201','99943326','93441116','38618901','47863826'],
];
$rfcTimestamps = [59,1111111109,1111111111,1234567890,2000000000,20000000000];
foreach ($rfcSecrets as $digest => $rawSecret) {
    $base32 = ParagonIE\ConstantTime\Base32::encodeUpper($rawSecret);
    foreach ($rfcTimestamps as $index => $timestamp) {
        $expected = $rfcExpected[$digest][$index];
        $assert($rfcTotp($rawSecret, $digest, $timestamp) === $expected, 'Le calcul indépendant correspond au vecteur RFC 6238 '.$digest.' #'.$index.'.');
        $assert(OTPHP\TOTP::create($base32, 30, $digest, 8, 0, new OTPHP\InternalClock())->at($timestamp) === $expected, 'OTPHP correspond au vecteur RFC 6238 '.$digest.' #'.$index.'.');
    }
}
$db = null;
try {
    $source->exec('CREATE DATABASE `'.$name.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    $db = $connect($name);
    $db->exec("CREATE TABLE utilisateur(id_utilisateur BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,nom VARCHAR(100) NOT NULL,prenom VARCHAR(100) NOT NULL,email VARCHAR(254) NOT NULL,mot_de_passe VARCHAR(255) NOT NULL,role VARCHAR(20) NOT NULL,statut VARCHAR(20) NOT NULL,auth_session_version BIGINT UNSIGNED NOT NULL DEFAULT 1,admin_access_suspended_at DATETIME NULL,admin_access_version BIGINT UNSIGNED NOT NULL DEFAULT 1) ENGINE=InnoDB");
    $db->exec("CREATE TABLE auth_rate_limit(scope VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,subject_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,failure_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,window_started_at DATETIME NOT NULL,blocked_until DATETIME NULL,expires_at DATETIME NOT NULL,PRIMARY KEY(scope,subject_hash),INDEX idx_auth_rate_limit_expiration(expires_at)) ENGINE=InnoDB");
    $db->exec("CREATE TABLE journal_activite_admin(id_activite BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,id_auteur BIGINT UNSIGNED NULL,role_auteur VARCHAR(20) NOT NULL,action VARCHAR(80) NOT NULL,type_cible VARCHAR(40) NOT NULL,id_cible BIGINT UNSIGNED NULL,resume VARCHAR(500) NOT NULL,resultat VARCHAR(20) NOT NULL,date_creation_utc DATETIME NOT NULL) ENGINE=InnoDB");
    $migration = file_get_contents($root.'/Database/migrations/V1_admin_totp.sql');
    if (!is_string($migration)) throw new RuntimeException('Migration TOTP introuvable.');
    $insert = $db->prepare("INSERT INTO utilisateur(nom,prenom,email,mot_de_passe,role,statut) VALUES(?,?,?,?,?,'actif')");
    $hash = password_hash('Isolated-Admin-Password-27', PASSWORD_DEFAULT);
    $insert->execute(['Test','Owner','owner@example.invalid',$hash,'super_admin']); $owner = (int) $db->lastInsertId();
    $insert->execute(['Test','Admin','admin@example.invalid',password_hash('Isolated-Admin-Password-28',PASSWORD_DEFAULT),'admin']); $admin = (int) $db->lastInsertId();
    $db->exec($migration);
    $assert((int)$db->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('admin_totp','admin_totp_recovery_code')")->fetchColumn()===2,'Migration créée dans la base temporaire.');
    $limiter = new App\Services\AuthRateLimiter($db, bin2hex(random_bytes(32)));
    $logger = new App\Services\AdminActivityLogger($db);
    $key = base64_encode(random_bytes(32));
    $now = new DateTimeImmutable('2031-01-01 00:00:00', new DateTimeZone('UTC'));
    $service = new App\Services\AdminTotpService($db,$limiter,$key,$logger,$now);
    $assert($service->isReady(),'Configuration chiffrante et bibliothèques présentes.');
    $badConfig = new App\Services\AdminTotpService($db,$limiter,'invalid',$logger,$now);
    $assert(!$badConfig->isReady(),'Clé TOTP invalide ferme le service.');

    $setup = $service->beginSetup($owner,'initial');
    $assert(str_starts_with($setup['uri'],'otpauth://totp/')&&str_contains($setup['qr_svg'],'<svg')&&preg_match('/^[A-Z2-7]{32}$/D',$setup['secret'])===1,'Secret Base32 de 160 bits et QR SVG produits localement.');
    $uri = parse_url($setup['uri']);
    parse_str((string) ($uri['query'] ?? ''), $uriParameters);
    $assert(($uri['scheme'] ?? '')==='otpauth'&&($uri['host'] ?? '')==='totp'&&rawurldecode(ltrim((string)($uri['path']??''),'/'))==='Tout y est:owner@example.invalid'
        &&($uriParameters['issuer']??'')==='Tout y est'&&($uriParameters['secret']??'')===$setup['secret']
        &&strtolower((string)($uriParameters['algorithm']??'sha1'))==='sha1'&&(int)($uriParameters['digits']??6)===6&&(int)($uriParameters['period']??30)===30,
        'URI otpauth au format Google Authenticator : issuer et e-mail, Base32, SHA1, six chiffres et période 30 s.');
    $storedCipher = (string)$db->query('SELECT pending_secret_cipher FROM admin_totp WHERE id_utilisateur='.$owner)->fetchColumn();
    $assert(!str_contains($storedCipher,$setup['secret']),'Le secret TOTP n’est pas enregistré en clair.');
    $pending = $service->pendingSetup($owner);
    $assert(is_array($pending)&&$pending['secret']===$setup['secret']&&$pending['fingerprint']===$setup['fingerprint']&&$pending['uri']===$setup['uri'],'Le secret montré par le QR et le formulaire reste celui persisté pendant le même enrôlement.');
    $reject(static fn()=>$service->completeSetup($owner,'000000','127.0.0.1',$owner,'super_admin',$setup['fingerprint']),422);
    $assert((int)$db->query("SELECT COUNT(*) FROM journal_activite_admin WHERE action='admin_totp_setup_failed' AND resultat='failure' AND id_cible=".$owner)->fetchColumn()===1,'Les échecs d’enrôlement sont journalisés sans code ni secret.');
    App\Core\Session::start();
    App\Core\Session::set('user',['id'=>$owner,'email'=>'owner@example.invalid','role'=>'super_admin','authSessionVersion'=>1]);
    $pendingAccess = new App\Services\AdminAccessService(new App\Models\User($db),$service);
    $reject(static fn()=>$pendingAccess->requireCurrentAdmin(),428);
    $expiredService = new App\Services\AdminTotpService($db,$limiter,$key,$logger,$now->modify('+601 seconds'));
    $reject(static fn()=>$expiredService->completeSetup($owner,'000000','127.0.0.1',$owner,'super_admin',$setup['fingerprint']),410);
    $timestamp = intdiv($now->getTimestamp(),30)*30;
    $staleSetup = $setup;
    $setup = $service->beginSetup($owner,'initial');
    $oldCode = $rfcTotp(ParagonIE\ConstantTime\Base32::decodeUpper($staleSetup['secret']),'sha1',$timestamp,6);
    $reject(static fn()=>$service->completeSetup($owner,$oldCode,'127.0.0.1',$owner,'super_admin',$staleSetup['fingerprint']),409);
    $pending = $service->pendingSetup($owner);
    $assert($setup['secret']!==$staleSetup['secret']&&is_array($pending)&&$pending['secret']===$setup['secret'],'Un nouvel enrôlement remplace l’ancien secret provisoire et le relit sans divergence.');
    $code = $rfcTotp(ParagonIE\ConstantTime\Base32::decodeUpper($setup['secret']),'sha1',$timestamp,6);
    $codes = $service->completeSetup($owner,$code,'127.0.0.1',$owner,'super_admin',$setup['fingerprint']);
    $state = $service->status($owner);
    $assert($state['enabled']&&$state['recovery_count']===10&&count($codes)===10,'Activation après le premier code et dix codes de récupération.');
    $hashes = $db->query('SELECT code_hash FROM admin_totp_recovery_code WHERE id_utilisateur='.$owner)->fetchAll(PDO::FETCH_COLUMN);
    $recoveryKey = hash_hkdf('sha256', base64_decode($key, true), 32, 'tout-y-est/admin-totp/recovery/v1');
    $expectedRecoveryHash = hash_hmac('sha256', str_replace('-', '', $codes[0]), $recoveryKey);
    $assert(count($hashes)===10&&hash_equals($expectedRecoveryHash,(string)$hashes[0]),'Codes de récupération stockés en empreintes HMAC non réversibles.');

    App\Core\Session::start();
    App\Core\Session::set('user',['id'=>$owner,'email'=>'owner@example.invalid','role'=>'super_admin','authSessionVersion'=>1]);
    $access = new App\Services\AdminAccessService(new App\Models\User($db),$service);
    $reject(static fn()=>$access->requireCurrentAdmin(),428);
    $access->markTotpProof($owner); $access->authorizeCurrentAdmin($owner,1);
    $assert($access->requireCurrentAdmin()===$owner,'Le passage Admin est autorisé après un code TOTP vérifié.');
    $reject(static fn()=>$service->verifyAndConsume($owner,$code,'127.0.0.1',$owner,'super_admin'),422);
    $assert((int)$db->query("SELECT COUNT(*) FROM journal_activite_admin WHERE action='admin_totp_enabled' AND resultat='success'")->fetchColumn()===1,'Activation journalisée sans secret.');
    $settingsIdentity = $access->currentAdminIdentity();
    $access->markTotpSettingsProof($settingsIdentity,$state['version'],1000);
    $assert($access->hasRecentTotpSettingsProof($settingsIdentity,$state['version'],1299),'La preuve dédiée aux réglages reste valide avant cinq minutes.');
    $assert(!$access->hasRecentTotpSettingsProof($settingsIdentity,$state['version'],1300),'La preuve dédiée aux réglages expire à cinq minutes exactes.');
    $access->markTotpSettingsProof($settingsIdentity,$state['version'],1000);
    $assert(!$access->hasRecentTotpSettingsProof($settingsIdentity,$state['version']+1,1100),'Un changement de version du facteur invalide immédiatement la preuve des réglages.');
    $access->markTotpSettingsProof($settingsIdentity,$state['version']);
    $assert(!$access->hasRecentTotpSettingsProof(array_replace($settingsIdentity,['admin_access_version'=>$settingsIdentity['admin_access_version']+1]),$state['version']),'Un changement des droits Admin invalide la preuve des réglages.');
    $access->markTotpSettingsProof($settingsIdentity,$state['version']);
    $access->revokeCurrentAdminAuthorization();
    $assert(!App\Core\Session::get(App\Services\AdminAccessService::TOTP_SETTINGS_PROOF_KEY),'Quitter l’administration retire aussi la preuve des réglages.');

    $recoverCode = $codes[0];
    $service->verifyAndConsume($owner,$recoverCode,'127.0.0.1',$owner,'super_admin');
    $assert($service->status($owner)['recovery_count']===9,'Code de récupération consommé une fois.');
    $reject(static fn()=>$service->verifyAndConsume($owner,$recoverCode,'127.0.0.1',$owner,'super_admin'),422);
    $assert((int)$db->query("SELECT COUNT(*) FROM journal_activite_admin WHERE action='admin_totp_verification_failed' AND resultat='failure' AND id_cible=".$owner)->fetchColumn()>=1,'Les vérifications TOTP échouées sont journalisées sans enregistrer le code soumis.');
    $limited = new App\Services\AdminTotpService($db,new App\Services\AuthRateLimiter($db,bin2hex(random_bytes(32))),$key,$logger,$now);
    for($i=0;$i<4;$i++) $reject(static fn()=>$limited->verifyAndConsume($owner,'bad-code','192.0.2.50',$owner,'super_admin'),422);
    $reject(static fn()=>$limited->verifyAndConsume($owner,'bad-code','192.0.2.50',$owner,'super_admin'),429);

    $rotate = $service->beginSetup($owner,'rotation');
    $rotateCode = $rfcTotp(ParagonIE\ConstantTime\Base32::decodeUpper($rotate['secret']),'sha1',$timestamp+30,6);
    $newCodes = $service->completeSetup($owner,$rotateCode,'127.0.0.1',$owner,'super_admin',$rotate['fingerprint']);
    $assert(count($newCodes)===10&&$service->status($owner)['version']===3,'Rotation invalide la version de facteur et remplace les recovery codes.');

    $accountBefore = $db->query('SELECT mot_de_passe,role,auth_session_version,admin_access_version FROM utilisateur WHERE id_utilisateur='.$admin)->fetch(PDO::FETCH_ASSOC);
    $adminSetup = $service->beginSetup($admin,'initial');
    $adminCode = $rfcTotp(ParagonIE\ConstantTime\Base32::decodeUpper($adminSetup['secret']),'sha1',$timestamp,6);
    $service->completeSetup($admin,$adminCode,'127.0.0.1',$admin,'admin',$adminSetup['fingerprint']);
    $service->resetTarget($admin,$owner,'super_admin');
    $resetState = $service->status($admin);
    $accountAfter = $db->query('SELECT mot_de_passe,role,auth_session_version,admin_access_version FROM utilisateur WHERE id_utilisateur='.$admin)->fetch(PDO::FETCH_ASSOC);
    $assert(!$resetState['enabled']&&$resetState['recovery_count']===0&&$accountBefore['mot_de_passe']===$accountAfter['mot_de_passe']&&$accountBefore['role']===$accountAfter['role']&&(int)$accountBefore['auth_session_version']===(int)$accountAfter['auth_session_version']&&(int)$accountAfter['admin_access_version']===(int)$accountBefore['admin_access_version']+1,'Réinitialisation retire le facteur et les codes, invalide uniquement les autorisations Admin, sans toucher au mot de passe/rôle/sessions boutique.');

    $successMessage = "OK - migration isolée, chiffrement AEAD, QR local, enrôlement, activation, anti-rejeu, récupération unique, limitation persistante, rotation et reset ciblés.";
} finally {
    if ($db instanceof PDO) $db = null;
    $source->exec('DROP DATABASE IF EXISTS `'.$name.'`');
    if (session_status() === PHP_SESSION_ACTIVE) App\Core\Session::destroy();
}
echo ($successMessage ?? 'Test TOTP non terminé.') . "\n";
