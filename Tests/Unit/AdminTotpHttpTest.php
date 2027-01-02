<?php
declare(strict_types=1);

// Parcours HTTP du vrai point d'entrée, isolé dans une base et un stockage de session jetables.
$root = dirname(__DIR__, 2);
require_once $root . '/vendor/autoload.php';
$config = require $root . '/Config/database.php';
if (($config['database'] ?? '') !== 'tout_y_est' || !in_array($config['host'] ?? '', ['localhost', '127.0.0.1', '::1'], true)) {
    throw new RuntimeException('Configuration MariaDB locale attendue.');
}
$adminDatabase = new PDO(
    'mysql:host=' . $config['host'] . ';port=' . $config['port'] . ';dbname=tout_y_est;charset=utf8mb4',
    $config['username'], $config['password'], $config['options'],
);
$databaseName = 'tout_y_est_totp_http_' . bin2hex(random_bytes(8));
$temporary = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'tye-totp-http-' . bin2hex(random_bytes(8));
if (!mkdir($temporary, 0700)) throw new RuntimeException('Dossier temporaire HTTP indisponible.');
$server = null;
$pipes = [];
$key = bin2hex(random_bytes(32));
$totpKey = base64_encode(random_bytes(32));
$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

try {
    $schema = file_get_contents($root . '/Database/schema.sql');
    if (!is_string($schema)) throw new RuntimeException('Schéma de test introuvable.');
    $adminDatabase->exec(str_replace('tout_y_est', $databaseName, $schema));
    $db = new PDO(
        'mysql:host=' . $config['host'] . ';port=' . $config['port'] . ';dbname=' . $databaseName . ';charset=utf8mb4',
        $config['username'], $config['password'], $config['options'],
    );
    $insert = $db->prepare('INSERT INTO utilisateur(id_utilisateur,nom,prenom,email,mot_de_passe,role,statut,email_verified_at) VALUES(1,?,?,?,?,?,?,UTC_TIMESTAMP())');
    $insert->execute(['TEST','Admin','totp-admin@example.invalid',password_hash('Isolated-Totp-Admin-81', PASSWORD_DEFAULT),'admin','actif']);

    $routerTemplate = <<<'PHP'
<?php
$root = __ROOT__;
$key = __KEY__;
$databaseName = __DATABASE__;
$temporary = __TEMPORARY__;
putenv('DB_DATABASE=' . $databaseName);
putenv('APP_ENV=development');
putenv('AUTH_RATE_LIMIT_KEY=' . bin2hex(random_bytes(32)));
putenv('ADMIN_TOTP_ENCRYPTION_KEY=' . __TOTP_KEY__);
putenv('MAIL_TRANSPORT=disabled');
ini_set('session.save_path', $temporary);
if (is_file($root . '/Public' . parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH))) return false;
require $root . '/Public/index.php';
PHP;
    $router = str_replace(
        ['__ROOT__', '__KEY__', '__DATABASE__', '__TEMPORARY__', '__TOTP_KEY__'],
        [var_export($root, true), var_export($key, true), var_export($databaseName, true), var_export($temporary, true), var_export($totpKey, true)],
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
    $environment['AUTH_RATE_LIMIT_KEY'] = bin2hex(random_bytes(32));
    $environment['ADMIN_TOTP_ENCRYPTION_KEY'] = $totpKey;
    $environment['MAIL_TRANSPORT'] = 'disabled';
    $server = proc_open(
        [PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $root . '/Public', $temporary . '/router.php'],
        [0 => ['pipe','r'], 1 => ['file',$temporary . '/server.log','a'], 2 => ['file',$temporary . '/server.log','a']],
        $pipes, $root, $environment, ['bypass_shell'=>true],
    );
    if (!is_resource($server)) throw new RuntimeException('Serveur PHP de test indisponible.');
    fclose($pipes[0]);
    $base = 'http://127.0.0.1:' . $port;
    $newSession = static function () use ($base): Closure {
        $cookie = '';
        return static function (string $path, string $method = 'GET', array $form = []) use ($base, &$cookie): array {
            $headers = ['Connection: close'];
            if ($cookie !== '') $headers[] = 'Cookie: ' . $cookie;
            $options = ['method'=>$method,'header'=>implode("\r\n",$headers),'ignore_errors'=>true,'follow_location'=>0,'timeout'=>10];
            if ($method === 'POST') { $options['content']=http_build_query($form); $options['header'].="\r\nContent-Type: application/x-www-form-urlencoded"; }
            $body = @file_get_contents($base . $path, false, stream_context_create(['http'=>$options]));
            $responseHeaders = $http_response_header ?? [];
            preg_match('/\s(\d{3})\s/',$responseHeaders[0] ?? '',$match);
            $location = '';
            foreach ($responseHeaders as $header) {
                if (preg_match('/^Location:\s*(.+)$/i',$header,$m)) $location=trim($m[1]);
                if (preg_match('/^Set-Cookie:\s*([^=;]+)=([^;]*)/i',$header,$m)) $cookie=$m[2]===''?'':$m[1].'='.$m[2];
            }
            return [(int)($match[1] ?? 0),is_string($body)?$body:'',$location];
        };
    };
    $tokenFrom = static function (string $html) use ($assert): string {
        $assert(preg_match('/name="_token"\s+value="([^"]+)"/',$html,$match)===1,'Jeton CSRF manquant sur le formulaire TOTP HTTP.');
        return html_entity_decode($match[1],ENT_QUOTES|ENT_HTML5,'UTF-8');
    };
    $codeFromRfcFormula = static function (string $encodedSecret, int $timestamp): string {
        $secret = ParagonIE\ConstantTime\Base32::decodeUpper($encodedSecret);
        $counter = intdiv($timestamp,30);
        $hash = hash_hmac('sha1',pack('N2',0,$counter),$secret,true);
        $offset = ord($hash[strlen($hash)-1]) & 0x0f;
        $binary = ((ord($hash[$offset]) & 0x7f)<<24)|((ord($hash[$offset+1]) & 0xff)<<16)|((ord($hash[$offset+2]) & 0xff)<<8)|(ord($hash[$offset+3]) & 0xff);
        return str_pad((string)($binary % 1_000_000),6,'0',STR_PAD_LEFT);
    };
    $request = $newSession();
    [$status,$html] = $request('/connexion');
    $assert($status===200,'Connexion indisponible par Public/index.php.');
    [$status,,$location] = $request('/connexion','POST',['_token'=>$tokenFrom($html),'mode'=>'login','email'=>'totp-admin@example.invalid','password'=>'Isolated-Totp-Admin-81','return_to'=>'/admin/commandes']);
    $assert($status===303,'Connexion Admin HTTP isolée refusée.');
    [$status,,$location] = $request('/admin/commandes');
    $assert($status===303&&str_starts_with($location,'/administration/acces?'),'Accès direct Admin non protégé avant la confirmation des facteurs.');
    [$status,$html] = $request('/administration/acces?return=%2Fadmin%2Fcommandes');
    $assert($status===200,'Formulaire de confirmation du mot de passe absent.');
    [$status,,$location] = $request('/administration/acces','POST',['_token'=>$tokenFrom($html),'password'=>'Isolated-Totp-Admin-81','return_to'=>'/admin/commandes']);
    $assert($status===303&&$location==='/administration/totp/configurer','Le premier accès n’a pas imposé l’enrôlement TOTP.');
    [$status,$html] = $request('/administration/totp/configurer');
    $assert($status===200&&str_contains($html,'QR code local de configuration TOTP')&&str_contains($html,'Afficher la clé manuelle')
        &&preg_match('/data-totp-secret>([A-Z2-7]+)</',$html,$secretMatch)===1
        &&preg_match('/name="setup_fingerprint"\s+value="([a-f0-9]{64})"/',$html,$fingerprintMatch)===1,
        'Enrôlement HTTP sans QR local, clé manuelle masquée ou liaison de session.');
    $secret = html_entity_decode($secretMatch[1],ENT_QUOTES|ENT_HTML5,'UTF-8');
    $oldFingerprint = $fingerprintMatch[1];
    [$status,,$location] = $request('/administration/totp/recommencer','POST',['_token'=>$tokenFrom($html)]);
    $assert($status===303&&$location==='/administration/totp/configurer','Redémarrage de l’enrôlement protégé par POST et CSRF.');
    $staleCode = $codeFromRfcFormula($secret,time());
    [$status] = $request('/administration/totp/configurer','POST',['_token'=>$tokenFrom($html),'setup_fingerprint'=>$oldFingerprint,'code'=>$staleCode]);
    $assert($status===409,'Un formulaire provenant de l’ancien QR est refusé après redémarrage.');
    [$status,$html] = $request('/administration/totp/configurer');
    $assert($status===200&&preg_match('/data-totp-secret>([A-Z2-7]+)</',$html,$secretMatch)===1
        &&preg_match('/name="setup_fingerprint"\s+value="([a-f0-9]{64})"/',$html,$fingerprintMatch)===1,
        'Le nouvel enrôlement HTTP ne fournit pas une nouvelle clé liée au formulaire.');
    $secret = html_entity_decode($secretMatch[1],ENT_QUOTES|ENT_HTML5,'UTF-8');
    $assert(!hash_equals($oldFingerprint,$fingerprintMatch[1]),'Le redémarrage invalide l’empreinte de l’ancien secret.');
    $code = $codeFromRfcFormula($secret,time());
    [$status,$html] = $request('/administration/totp/configurer','POST',['_token'=>$tokenFrom($html),'setup_fingerprint'=>$fingerprintMatch[1],'code'=>$code]);
    $assert($status===200&&str_contains($html,'Vos codes de récupération')&&substr_count($html,'<li><code>')===10,'Activation HTTP ou affichage unique des dix codes échoué.');
    [$status,,$location] = $request('/administration/totp/codes-confirmer','POST',['_token'=>$tokenFrom($html),'saved'=>'1']);
    $assert($status===303&&$location==='/admin/commandes','Confirmation des codes de récupération n’a pas autorisé l’administration.');
    [$status] = $request('/admin/commandes');
    $assert($status===200,'La route Admin reste inaccessible après enrôlement TOTP.');
    [$status] = $request('/compte');
    $assert($status===200,'La protection TOTP a bloqué l’accès boutique du compte Admin.');
    [$status,$settingsHtml] = $request('/admin/securite/totp');
    $assert($status===200&&str_contains($settingsHtml,'Vérification requise')&&str_contains($settingsHtml,'/admin/securite/totp/autoriser')
        &&!str_contains($settingsHtml,'État :')&&!str_contains($settingsHtml,'Non configurée'),'Les réglages restent masqués et demandent un facteur frais sans état trompeur.');
    $settingsCode=$codeFromRfcFormula($secret,time()+30);
    [$status,,$location] = $request('/admin/securite/totp/codes','POST',['_token'=>$tokenFrom($settingsHtml),'code'=>$settingsCode]);
    $assert($status===303&&$location==='/admin/securite/totp'&&(int)$db->query('SELECT COUNT(*) FROM admin_totp_recovery_code WHERE id_utilisateur=1 AND used_at IS NULL')->fetchColumn()===10,'Un POST direct aux opérations sensibles sans step-up ne consomme pas de facteur et ne modifie rien.');
    $validWindow=[];
    foreach ([-60,-30,0,30,60] as $offset) $validWindow[]=$codeFromRfcFormula($secret,time()+$offset);
    $badCode='000000';
    while (in_array($badCode,$validWindow,true)) $badCode=str_pad((string)((((int)$badCode)+1)%1_000_000),6,'0',STR_PAD_LEFT);
    [$status,$settingsHtml] = $request('/admin/securite/totp/autoriser','POST',['_token'=>$tokenFrom($settingsHtml),'code'=>$badCode]);
    $assert($status===422&&str_contains($settingsHtml,'Vérification requise')&&str_contains($settingsHtml,'Code invalide, expiré ou déjà utilisé')
        &&!str_contains($settingsHtml,'Non configurée'),'Un code invalide laisse les réglages verrouillés avec des indications utiles.');
    $assert((int)$db->query("SELECT COUNT(*) FROM journal_activite_admin WHERE action='admin_totp_verification_failed' AND resultat='failure' AND id_cible=1")->fetchColumn()>=1,'L’échec de step-up est journalisé sans le code TOTP.');
    $settingsCode=$codeFromRfcFormula($secret,time()+30);
    [$status,,$location] = $request('/admin/securite/totp/autoriser','POST',['_token'=>$tokenFrom($settingsHtml),'code'=>$settingsCode]);
    $assert($status===303&&$location==='/admin/securite/totp','Une vérification TOTP valide ouvre les réglages sans rejouer une opération.');
    [$status,$settingsHtml] = $request('/admin/securite/totp');
    $assert($status===200&&str_contains($settingsHtml,'État :')&&str_contains($settingsHtml,'Activée')
        &&str_contains($settingsHtml,'Codes de récupération')&&str_contains($settingsHtml,'Application d’authentification')
        &&!str_contains($settingsHtml,'Vérification requise')
        &&strpos($settingsHtml,'Codes de récupération')<strpos($settingsHtml,'Application d’authentification'),'Les deux sections sensibles ne sont rendues qu’après step-up et sont verticales.');
    [$status,,$location] = $request('/admin/administrateurs/totp/reinitialiser','POST',['_token'=>$tokenFrom($settingsHtml),'id_utilisateur'=>'1','code'=>'000000']);
    $assert($status===303&&$location==='/admin/administrateurs'&&(int)$db->query('SELECT COUNT(*) FROM admin_totp WHERE id_utilisateur=1 AND enabled_at IS NOT NULL')->fetchColumn()===1,'Un Admin ordinaire ne peut pas réinitialiser un facteur et revient au contexte Administrateurs.');
    $assert((int)$db->query("SELECT COUNT(*) FROM journal_activite_admin WHERE action='admin_totp_reset_refused' AND resultat='refused' AND id_cible=1")->fetchColumn()===1,'Le refus de réinitialisation par un Admin est journalisé une seule fois.');
    $state = $db->query('SELECT enabled_at,factor_version,last_used_timestep FROM admin_totp WHERE id_utilisateur=1')->fetch(PDO::FETCH_ASSOC);
    $assert(is_array($state)&&$state['enabled_at']!==null&&(int)$state['factor_version']===2&&$state['last_used_timestep']!==null,'État TOTP activé non persisté en base isolée.');

    echo "ADMIN_TOTP_HTTP_OK (Public/index.php, mot de passe, enrôlement/CSRF, recovery, accès Admin/boutique, refus de réinitialisation par Admin).\n";
} finally {
    if (is_resource($server)) { @proc_terminate($server); foreach ($pipes as $pipe) if (is_resource($pipe)) @fclose($pipe); @proc_close($server); }
    if (preg_match('/^tout_y_est_totp_http_[a-f0-9]{16}$/D',$databaseName)) $adminDatabase->exec('DROP DATABASE `' . $databaseName . '`');
    foreach (glob($temporary . DIRECTORY_SEPARATOR . '*') ?: [] as $file) @unlink($file);
    @rmdir($temporary);
}
