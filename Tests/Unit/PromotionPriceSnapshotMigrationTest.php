<?php
declare(strict_types=1);

$root = dirname(__DIR__, 2);
$config = require $root . '/Config/database.php';
if (!in_array($config['host'], ['localhost','127.0.0.1','::1'], true)) throw new RuntimeException('Test réservé à MariaDB/MySQL local.');
$admin = new PDO('mysql:host='.$config['host'].';port='.$config['port'].';charset=utf8mb4', $config['username'], $config['password'], $config['options']);
$name = 'tout_y_est_promo_snapshot_test_' . bin2hex(random_bytes(8));
$connect = static fn (): PDO => new PDO('mysql:host='.$config['host'].';port='.$config['port'].';dbname='.$name.';charset=utf8mb4', $config['username'], $config['password'], $config['options']);
$assert = static function (bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); };

try {
    $admin->exec('CREATE DATABASE `'.$name.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    $db = $connect();
    $db->exec('CREATE TABLE ligne_commande (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, total_ligne DECIMAL(12,2) NOT NULL) ENGINE=InnoDB');
    $db->exec('INSERT INTO ligne_commande(total_ligne) VALUES (12.00)');
    $migration = file_get_contents($root.'/Database/migrations/V1_order_item_promotion_percentage_snapshot.sql');
    if (!is_string($migration)) throw new RuntimeException('Migration de snapshot absente.');
    $db->exec($migration);
    $db->exec($migration);
    $column = $db->query("SELECT IS_NULLABLE,DATA_TYPE,NUMERIC_PRECISION,NUMERIC_SCALE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ligne_commande' AND COLUMN_NAME='pourcentage_promotion_snapshot'")->fetch(PDO::FETCH_ASSOC);
    $assert($column === ['IS_NULLABLE'=>'YES','DATA_TYPE'=>'decimal','NUMERIC_PRECISION'=>5,'NUMERIC_SCALE'=>2], 'Colonne nullable DECIMAL(5,2), migration rejouable');
    $assert($db->query('SELECT pourcentage_promotion_snapshot FROM ligne_commande WHERE id=1')->fetchColumn() === null, 'La ligne historique reste sans taux reconstruit');
    $db->exec('INSERT INTO ligne_commande(total_ligne,pourcentage_promotion_snapshot) VALUES (12.00,12.50)');
    try { $db->exec('INSERT INTO ligne_commande(total_ligne,pourcentage_promotion_snapshot) VALUES (12.00,100.00)'); throw new RuntimeException('Un pourcentage invalide a été accepté.'); }
    catch (PDOException) {}
    $assert((int)$db->query('SELECT COUNT(*) FROM ligne_commande')->fetchColumn() === 2, 'Les snapshots valides sont préservés et les valeurs 100 % refusées');
    echo "PROMOTION_PRICE_SNAPSHOT_MIGRATION_OK\n";
} finally {
    if (!preg_match('/^tout_y_est_promo_snapshot_test_[a-f0-9]{16}$/D', $name)) throw new RuntimeException('Nom de base jetable refusé.');
    $admin->exec('DROP DATABASE IF EXISTS `'.$name.'`');
}
