<?php
declare(strict_types=1);

// Base dédiée générée et supprimée par ce test; aucun e-mail réel n'est émis.
$root = dirname(__DIR__, 2);
require_once $root . '/vendor/autoload.php';
require_once $root . '/App/contracts/OrderNotificationEmailSender.php';
require_once $root . '/App/services/OrderNotificationOutbox.php';

final class NotificationTestSender implements App\Contracts\OrderNotificationEmailSender
{
    public function __construct(private readonly PDO $database, private readonly bool $fail = false, private readonly bool $pause = false) {}
    public function sendOrderNotification(string $email, string $name, string $subject, string $body): bool
    {
        if ($this->pause) usleep(350000);
        $query = $this->database->prepare('INSERT INTO notification_test_sends(email) VALUES(?)');
        $query->execute([$email]);
        return !$this->fail;
    }
}

$config = require $root . '/Config/database.php';
if (!in_array($config['host'], ['localhost','127.0.0.1','::1'], true)) throw new RuntimeException('Serveur de test non local refusé.');
$connect = static fn(string $name): PDO => new PDO(
    'mysql:host='.$config['host'].';port='.$config['port'].';dbname='.$name.';charset=utf8mb4',
    $config['username'], $config['password'], $config['options'],
);
if (($argv[1] ?? '') === 'worker') {
    $workerName = (string) ($argv[2] ?? '');
    if (!preg_match('/^tout_y_est_notification_test_[a-f0-9]{16}$/D', $workerName)) throw new RuntimeException('Base worker refusée.');
    $workerDb = $connect($workerName);
    $worker = new App\Services\OrderNotificationOutbox($workerDb, new NotificationTestSender($workerDb, false, true));
    echo json_encode($worker->processBatch(1), JSON_THROW_ON_ERROR);
    exit;
}
$admin = new PDO('mysql:host='.$config['host'].';port='.$config['port'].';charset=utf8mb4', $config['username'], $config['password'], $config['options']);
$name = 'tout_y_est_notification_test_' . bin2hex(random_bytes(8));
if (!preg_match('/^tout_y_est_notification_test_[a-f0-9]{16}$/D', $name)) throw new RuntimeException('Nom de base jetable invalide.');
$admin->exec('CREATE DATABASE `'.$name.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');

try {
    $db = $connect($name);
    $db->exec("CREATE TABLE utilisateur(id_utilisateur INT PRIMARY KEY,email VARCHAR(254),nom VARCHAR(100),prenom VARCHAR(100)) ENGINE=InnoDB;
        CREATE TABLE commande(id_commande BIGINT UNSIGNED PRIMARY KEY,id_utilisateur INT,numero_commande VARCHAR(50),total DECIMAL(12,2),statut VARCHAR(32)) ENGINE=InnoDB;
        CREATE TABLE livraison(id_commande BIGINT UNSIGNED PRIMARY KEY,telephone_snapshot VARCHAR(30),adresse_snapshot VARCHAR(100),commune_snapshot VARCHAR(100)) ENGINE=InnoDB;
        CREATE TABLE notification_test_sends(id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,email VARCHAR(254)) ENGINE=InnoDB;
        INSERT INTO utilisateur VALUES(1,'client@example.test','Test','Alice');
        INSERT INTO commande VALUES(1,1,'TYE-TEST-1',45,'confirmee'),(2,1,'TYE-TEST-2',20,'en_livraison'),(3,1,'TYE-TEST-3',30,'livree');
        INSERT INTO livraison VALUES(1,'+243800000001','Avenue test','Commune test'),(2,'+243800000001','Avenue test','Commune test'),(3,'+243800000001','Avenue test','Commune test')");
    $migration = file_get_contents($root . '/Database/migrations/V1_notifications_outbox.sql');
    $db->exec($migration);
    $db->exec($migration);

    $assert = static function(bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); };
    $sender = new NotificationTestSender($db);
    $outbox = new App\Services\OrderNotificationOutbox($db, $sender, 'gerant@example.test');

    $db->beginTransaction();
    $outbox->enqueueOrderConfirmed(1);
    $db->rollBack();
    $assert((int)$db->query('SELECT COUNT(*) FROM notification_outbox')->fetchColumn() === 0, 'Rollback métier : aucune notification conservée.');

    $db->beginTransaction();
    $outbox->enqueueOrderConfirmed(1);
    $outbox->enqueueOrderConfirmed(1);
    $db->commit();
    $assert((int)$db->query("SELECT COUNT(*) FROM notification_outbox WHERE evenement='order_confirmed'")->fetchColumn() === 2, 'Confirmation idempotente : une ligne client et une ligne gérant.');

    $db->beginTransaction();
    $outbox->enqueueDeliveryStarted(1);
    $outbox->enqueueDeliveryStarted(1);
    $outbox->enqueueDeliveryCompleted(1);
    $db->commit();
    $assert((int)$db->query('SELECT COUNT(*) FROM notification_outbox')->fetchColumn() === 4, 'Événements de livraison distincts et dédupliqués.');
    $processed = $outbox->processBatch(10);
    $assert($processed['sent'] === 4 && (int)$db->query("SELECT COUNT(*) FROM notification_outbox WHERE statut='sent'")->fetchColumn() === 4, 'Worker envoie le lot hors transaction.');
    $assert($outbox->processBatch(10) === ['sent'=>0,'retry'=>0,'failed'=>0], 'Un message déjà envoyé n’est pas rejoué.');

    // Deux processus concurrents tentent de réclamer le même travail; un seul obtient le bail.
    $db->beginTransaction(); $outbox->enqueueDeliveryStarted(2); $db->commit();
    $workers = [];
    for ($i=0; $i<2; $i++) {
        $process = proc_open([PHP_BINARY, __FILE__, 'worker', $name], [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']], $pipes, $root);
        if (!is_resource($process)) throw new RuntimeException('Worker de test impossible à démarrer.');
        fclose($pipes[0]); $workers[] = [$process,$pipes];
    }
    foreach ($workers as [$process,$pipes]) {
        $stdout = stream_get_contents($pipes[1]); $stderr = stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]);
        if (proc_close($process) !== 0) throw new RuntimeException('Worker concurrent en échec : '.$stderr.$stdout);
    }
    $assert((int)$db->query("SELECT COUNT(*) FROM notification_test_sends WHERE email='client@example.test'")->fetchColumn() === 4, 'Un seul worker envoie le message concurrent.');

    $db->beginTransaction(); $outbox->enqueueDeliveryCompleted(2); $db->commit();
    $failing = new App\Services\OrderNotificationOutbox($db, new NotificationTestSender($db, true), 'gerant@example.test');
    for ($attempt=1; $attempt<=5; $attempt++) {
        $db->exec("UPDATE notification_outbox SET disponible_at=NOW() WHERE evenement='delivery_completed' AND id_commande=2");
        $result = $failing->processBatch(1);
        $assert($result[$attempt === 5 ? 'failed' : 'retry'] === 1, 'État de reprise SMTP numéro '.$attempt.'.');
    }
    $retryRow = $db->query("SELECT statut,tentatives FROM notification_outbox WHERE id_commande=2 AND evenement='delivery_completed'")->fetch(PDO::FETCH_ASSOC);
    $assert($retryRow['statut'] === 'failed' && (int)$retryRow['tentatives'] === 5, 'Nombre maximal de tentatives appliqué.');
    $assert($db->query('SELECT statut FROM commande WHERE id_commande=3')->fetchColumn() === 'livree', 'Un échec SMTP ne modifie pas l’état métier.');
    echo "ORDER_NOTIFICATION_OUTBOX_OK (rollback, idempotence, concurrence, reprises, états métier).\n";
} finally {
    if (!preg_match('/^tout_y_est_notification_test_[a-f0-9]{16}$/D', $name)) throw new RuntimeException('Nettoyage de base refusé.');
    $admin->exec('DROP DATABASE `'.$name.'`');
}
