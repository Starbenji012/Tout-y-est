<?php
declare(strict_types=1);

// Toutes les créations et modifications restent dans une base jetable locale.
$root = dirname(__DIR__, 2);
require_once $root . '/vendor/autoload.php';
spl_autoload_register(static function (string $class) use ($root): void {
    if (!str_starts_with($class, 'App\\')) {
        return;
    }

    $parts = explode('\\', substr($class, 4));
    $parts[0] = strtolower($parts[0]);
    $file = $root . '/App/' . implode('/', $parts) . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});

/** @var array{host:string,port:int,database:string,username:string,password:string,options:array} $config */
$config = require $root . '/Config/database.php';
if (!in_array($config['host'], ['localhost', '127.0.0.1', '::1'], true)) {
    throw new RuntimeException('Serveur local requis.');
}

/** @param array{host:string,port:int,database:string,username:string,password:string,options:array} $config */
function adminCouriersConnect(array $config, string $database): PDO
{
    return new PDO(
        'mysql:host=' . $config['host'] . ';port=' . $config['port'] . ';dbname=' . $database . ';charset=utf8mb4',
        $config['username'],
        $config['password'],
        $config['options']
    );
}

function adminCouriersBuildService(PDO $database): App\Services\AdminCourierService
{
    return new App\Services\AdminCourierService(
        $database,
        new App\Services\AdminAccessService(new App\Models\User($database))
    );
}

/** @param list<string> $arguments @param array{host:string,port:int,database:string,username:string,password:string,options:array} $config */
function adminCouriersRunWorker(array $arguments, string $root, array $config): never
{
    $databaseName = $arguments[2] ?? '';
    if (!preg_match('/^tout_y_est_couriers_test_[a-f0-9]{16}$/D', $databaseName)) {
        throw new RuntimeException('Base refusée.');
    }

    $database = adminCouriersConnect($config, $databaseName);
    App\Core\Session::set('user', ['id' => (int) ($arguments[3] ?? 0), 'role' => 'admin']);
    $_SERVER['REQUEST_METHOD'] = $arguments[5] ?? 'POST';
    $_POST = json_decode(base64_decode($arguments[6] ?? ''), true, 512, JSON_THROW_ON_ERROR);
    $_POST += ['_token' => App\Middleware\CsrfMiddleware::token()];
    ob_start();
    register_shutdown_function(static function (): void {
        echo json_encode([
            'status' => http_response_code(),
            'html' => ob_get_clean(),
            'flash' => App\Core\Session::get('_admin_courier_flash'),
        ], JSON_THROW_ON_ERROR);
    });

    $controller = new App\Controllers\Admin\CourierController(adminCouriersBuildService($database), new App\Core\Request());
    $action = $arguments[4] ?? '';
    $controller->{$action}();
    exit;
}

final class AdminCouriersTestRunner
{
    private PDO $database;
    private string $temporaryDatabase;
    private App\Services\AdminCourierService $service;
    private App\Models\Courier $courierModel;
    private int $courierId;

    /** @param array{host:string,port:int,database:string,username:string,password:string,options:array} $config */
    public function __construct(
        private readonly string $root,
        private readonly array $config
    ) {
    }

    public function run(): void
    {
        $this->database = adminCouriersConnect($this->config, $this->config['database']);
        $this->temporaryDatabase = 'tout_y_est_couriers_test_' . bin2hex(random_bytes(8));

        try {
            $this->createFixture();
            $this->testPermissionsAndAvailability();
            $this->testOrderHistoryAndWorkflow();
            $this->testHttpSecurityAndViews();
            echo "ADMIN_COURIERS_OK (création, noms, disponibilité, snapshots, affectation, CSRF, droits BDD, PRG, XSS, navigation, schéma en attente).\n";
        } finally {
            $this->dropFixture();
        }
    }

    private function createFixture(): void
    {
        $schema = file_get_contents($this->root . '/Database/schema.sql');
        if (!is_string($schema) || !str_contains($schema, '-- BEGIN S1.15')) {
            throw new RuntimeException('Schéma de test indisponible.');
        }
        $legacySchema = explode('-- BEGIN S1.15', $schema, 2)[0];
        $this->database->exec(str_replace('tout_y_est', $this->temporaryDatabase, $legacySchema));
        $this->database->exec("INSERT INTO utilisateur(id_utilisateur,nom,prenom,email,mot_de_passe,role,statut) VALUES(1,'Admin','TEST','admin@example.invalid','unused','admin','actif'),(2,'Client','TEST','client@example.invalid','unused','client','actif'),(3,'Inactive','TEST','inactive@example.invalid','unused','admin','inactif')");
        $this->service = adminCouriersBuildService($this->database);
        $this->courierModel = new App\Models\Courier($this->database);
    }

    private function testPermissionsAndAvailability(): void
    {
        foreach ([0 => 401, 2 => 403, 3 => 403, 999 => 403] as $actor => $code) {
            App\Core\Session::set('user', ['id' => $actor, 'role' => 'admin']);
            $this->reject(fn () => $this->service->listing(), $code);
            $this->reject(fn () => $this->service->save(null, 'TEST Interdit'), $code);
            $this->reject(fn () => $this->service->setAvailability(1, 'actif'), $code);
        }

        App\Core\Session::set('user', ['id' => 1]);
        $listing = $this->service->listing();
        $this->assert($listing['installed'] && $listing['couriers'] === [], 'État vide');
        foreach (['', 'A', str_repeat('A', 121), "Nom\0Interdit", "Nom\nInterdit", "\xff"] as $invalid) {
            $this->reject(fn () => $this->service->save(null, $invalid));
        }

        $created = $this->service->save(null, '  TEST   Gérant  ');
        $this->courierId = $created['id'];
        $row = $this->courierModel->listing()[0];
        $this->assert($created['message'] === 'Livreur ajouté. Il est indisponible par défaut.', 'Message de création distinct');
        $this->assert($this->service->setAvailability($this->courierId, 'actif')['message'] === 'Livreur désormais disponible.', 'Message activation');
        $this->assert($this->service->setAvailability($this->courierId, 'inactif')['message'] === 'Livreur désormais indisponible.', 'Message désactivation');
        $this->assert($row['nom'] === 'TEST Gérant' && $row['statut'] === 'inactif', 'Nom normalisé, création indisponible');
        $this->service->setAvailability($this->courierId, 'actif');
        $this->assert(count($this->courierModel->active()) === 1, 'Disponible proposé');
        $this->service->setAvailability($this->courierId, 'actif');
        $this->assert(count($this->courierModel->listing()) === 1, 'Cible explicite idempotente');
        $this->service->setAvailability($this->courierId, 'inactif');
        $this->assert($this->courierModel->active() === [], 'Indisponible non proposé');
        $this->service->setAvailability($this->courierId, 'actif');
        $this->assert(count($this->courierModel->active()) === 1, 'Retour disponible');
        $this->reject(fn () => $this->service->setAvailability($this->courierId, 'paye'));
        $this->reject(fn () => $this->service->save(999, 'TEST absent'), 404);
    }

    private function testOrderHistoryAndWorkflow(): void
    {
        $this->database->exec("INSERT INTO commande(id_commande,id_utilisateur,numero_commande,statut,sous_total,frais_livraison,total,devise_reference,taux_usd_cdf) VALUES(1,2,'TYE-TEST-COURSIER','confirmee',20,5,25,'USD',2450)");
        $this->database->exec("INSERT INTO livraison(id_commande,nom_destinataire_snapshot,prenom_destinataire_snapshot,telephone_snapshot,commune_snapshot,adresse_snapshot,frais_snapshot) VALUES(1,'Destinataire','TEST','TEST','TEST','Adresse historique',5)");
        $this->database->exec("INSERT INTO paiement(id_commande,id_mode_paiement,montant,statut,taux_usd_cdf) VALUES(1,1,25,'a_encaisser',2450)");
        $orders = new App\Services\AdminOrderService(
            $this->database,
            new App\Services\AdminAccessService(new App\Models\User($this->database)),
            new App\Services\MoneyService()
        );
        $orders->prepare(1);
        $this->service->setAvailability($this->courierId, 'inactif');
        $this->reject(fn () => $orders->ship(1, $this->courierId));
        $this->service->setAvailability($this->courierId, 'actif');
        $orders->ship(1, $this->courierId);

        $before = $this->snapshots();
        $this->service->save($this->courierId, 'TEST Collaborateur');
        $this->service->setAvailability($this->courierId, 'inactif');
        $this->assert($before === $this->snapshots(), 'Renommage et indisponibilité ne modifient aucun historique');
        $orders->deliver(1);
        $delivery = (new App\Models\Delivery($this->database))->forOrder(1);
        $this->assert($delivery['nom_livreur_snapshot'] === 'TEST Gérant' && (int) $delivery['id_livreur'] === $this->courierId, 'Livreur historique conservé après livraison');
    }

    private function testHttpSecurityAndViews(): void
    {
        $this->assert($this->callController(1, 'save', ['nom' => 'TEST CSRF', '_token' => 'invalide'])['status'] === 419, 'CSRF');
        $this->assert($this->callController(2, 'save', ['nom' => 'TEST Interdit'])['status'] === 403, 'Client refusé contrôleur');
        $this->assert($this->callController(3, 'save', ['nom' => 'TEST Interdit'])['status'] === 403, 'Admin inactif refusé contrôleur');
        $this->assert($this->callController(0, 'index', [], 'GET')['status'] === 303, 'Visiteur redirigé connexion');
        $this->assert($this->callController(1, 'save', ['nom' => 'TEST GET'], 'GET')['status'] === 405, 'Mutation GET interdite');
        $this->assert($this->callController(1, 'save', ['nom' => ['invalide']])['status'] === 422, 'Nom tableau refusé');
        $this->assert($this->callController(1, 'save', ['nom' => 'TEST', 'user_id' => 1])['status'] === 422, 'Identité client refusée');
        $prg = $this->callController(1, 'save', ['nom' => 'TEST <script>alert(1)</script>']);
        $this->assert($prg['status'] === 303 && $prg['html'] === '' && is_string($prg['flash']), 'Création PRG et succès');
        $newId = (int) $this->database->query('SELECT MAX(id_livreur) FROM livreur')->fetchColumn();
        $this->assert($this->callController(1, 'availability', ['id_livreur' => $newId, 'statut' => 'actif'])['status'] === 303, 'Disponibilité PRG');

        $view = $this->callController(1, 'index', [], 'GET');
        $this->assert($view['status'] === false || $view['status'] === 200, 'Page GET');
        $this->assert(!str_contains($view['html'], '<script>alert(1)</script>') && str_contains($view['html'], '&lt;script&gt;'), 'Échappement nom');
        $this->assert(str_contains($view['html'], 'Disponible') && str_contains($view['html'], 'Indisponible') && str_contains($view['html'], 'Rendre disponible') && str_contains($view['html'], 'Rendre indisponible'), 'États et actions lisibles');
        $this->assert(str_contains($view['html'], 'href="/admin/livreurs" aria-current="page"') && !str_contains($view['html'], 'href="/admin/zones-livraison" aria-current="page"'), 'Navigation active');

        $this->database->exec('RENAME TABLE livreur TO livreur_pending');
        $pending = $this->callController(1, 'index', [], 'GET');
        $this->assert(str_contains($pending['html'], 'mise à jour prévue') && !str_contains($pending['html'], 'data-courier-form'), 'Avant migration : pas de bouton mort');
        $this->database->exec('RENAME TABLE livreur_pending TO livreur');
        $this->database->exec("UPDATE utilisateur SET role='client' WHERE id_utilisateur=1");
        $this->reject(fn () => $this->service->save($this->courierId, 'TEST Interdit'), 403);
    }

    private function callController(int $actor, string $action, array $input, string $method = 'POST'): array
    {
        $process = proc_open(
            [PHP_BINARY, __FILE__, 'worker', $this->temporaryDatabase, (string) $actor, $action, $method, base64_encode(json_encode($input, JSON_THROW_ON_ERROR))],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        if (!is_resource($process)) {
            throw new RuntimeException('Processus HTTP de test indisponible.');
        }

        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $this->assert(proc_close($process) === 0, $error);
        return json_decode($output, true, 512, JSON_THROW_ON_ERROR);
    }

    private function snapshots(): string
    {
        $result = [];
        foreach (['commande', 'livraison', 'paiement', 'journal_commande'] as $table) {
            $result[$table] = $this->database->query('SELECT * FROM ' . $table)->fetchAll();
        }
        return serialize($result);
    }

    private function reject(Closure $operation, int $expectedCode = 422): void
    {
        try {
            $operation();
        } catch (DomainException $exception) {
            $this->assert($exception->getCode() === $expectedCode, 'Code de refus ' . $exception->getCode() . ' attendu ' . $expectedCode);
            return;
        }
        throw new RuntimeException('Opération refusée attendue.');
    }

    private function assert(bool $condition, string $message): void
    {
        if (!$condition) {
            throw new RuntimeException($message);
        }
    }

    private function dropFixture(): void
    {
        if ($this->database->inTransaction()) {
            $this->database->rollBack();
        }
        if (!preg_match('/^tout_y_est_couriers_test_[a-f0-9]{16}$/D', $this->temporaryDatabase)) {
            throw new RuntimeException('Nettoyage refusé');
        }
        $this->database->exec('USE `' . $this->config['database'] . '`');
        $this->database->exec('DROP DATABASE IF EXISTS `' . $this->temporaryDatabase . '`');
    }
}

App\Core\Session::start();
if (($argv[1] ?? '') === 'worker') {
    adminCouriersRunWorker($argv, $root, $config);
}
(new AdminCouriersTestRunner($root, $config))->run();
