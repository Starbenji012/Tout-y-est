<?php

declare(strict_types=1);

// Migration et donnees exclusivement dans une base locale jetable.
$root = dirname(__DIR__, 2);
require_once $root . '/App/services/PromotionService.php';
require_once $root . '/App/services/MoneyService.php';
require_once $root . '/App/models/Product.php';
require_once $root . '/App/services/ProductService.php';
$config = require $root . '/Config/database.php';
if (!in_array($config['host'], ['localhost', '127.0.0.1', '::1'], true)) throw new RuntimeException('Test limite a MariaDB/MySQL local.');
$database = new PDO('mysql:host=' . $config['host'] . ';port=' . $config['port'] . ';charset=utf8mb4', $config['username'], $config['password'], $config['options']);
$name = 'tout_y_est_promotion_test_' . bin2hex(random_bytes(8));
$percent100Name = $name . '_pct100';
$connect = static fn (): PDO => new PDO('mysql:host=' . $config['host'] . ';port=' . $config['port'] . ';dbname=' . $name . ';charset=utf8mb4', $config['username'], $config['password'], $config['options']);
$assert = static function (bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); };

try {
    $database->exec('CREATE DATABASE `' . $name . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    $db = $connect();
    $schema = file_get_contents($root . '/Database/schema.sql');
    if (!is_string($schema)) throw new RuntimeException('Schema de reference absent.');
    $db->exec(str_replace('tout_y_est', $name, $schema));

    // Reconstituer les colonnes de l'installation anterieure dans cette base jetable.
    $db->exec('DROP TABLE promotion_categorie');
    $db->exec('ALTER TABLE promotion DROP CONSTRAINT chk_promotion_dates_utc_confirmees, DROP CONSTRAINT chk_promotion_utc_metadata, DROP INDEX idx_promotion_statut_dates, DROP INDEX idx_promotion_fin, DROP COLUMN date_creation_utc, DROP COLUMN date_mise_a_jour_utc, DROP COLUMN dates_utc_confirmees');
    $db->exec('ALTER TABLE promotion DROP CONSTRAINT chk_promotion_pourcentage, ADD CONSTRAINT chk_promotion_pourcentage CHECK (pourcentage > 0 AND pourcentage <= 100)');
    $db->exec("INSERT INTO promotion(nom,pourcentage,date_debut,date_fin,statut) VALUES('Ancienne campagne',10,'2025-02-01 08:00:00','2025-02-02 08:00:00','actif')");
    $migration = file_get_contents($root . '/Database/migrations/V1_promotions_foundation.sql');
    if (!is_string($migration)) throw new RuntimeException('Migration Promotions absente.');
    $db->exec($migration);
    $legacy = $db->query("SELECT date_debut,date_fin,date_creation_utc,date_mise_a_jour_utc,dates_utc_confirmees FROM promotion WHERE nom='Ancienne campagne'")->fetch(PDO::FETCH_ASSOC);
    $assert($legacy === ['date_debut'=>'2025-02-01 08:00:00','date_fin'=>'2025-02-02 08:00:00','date_creation_utc'=>null,'date_mise_a_jour_utc'=>null,'dates_utc_confirmees'=>0], 'Dates historiques intactes et fuseau non confirme');
    $db->exec($migration);
    $assert((int)$db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='promotion_categorie'")->fetchColumn()===1, 'Migration rejouable et association categorie presente');
    $metadata = $db->query("SELECT COLUMN_NAME,IS_NULLABLE,COLUMN_DEFAULT FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='promotion' AND COLUMN_NAME IN ('date_creation_utc','date_mise_a_jour_utc','dates_utc_confirmees') ORDER BY COLUMN_NAME")->fetchAll(PDO::FETCH_ASSOC);
    $metadataByName = array_column($metadata, null, 'COLUMN_NAME');
    $assert(count($metadataByName)===3 && $metadataByName['date_creation_utc']['IS_NULLABLE']==='YES'
        && $metadataByName['date_mise_a_jour_utc']['IS_NULLABLE']==='YES'
        && $metadataByName['dates_utc_confirmees']['IS_NULLABLE']==='NO', 'Metadonnees UTC avec valeurs historiques inconnues conservables');
    $foreignKeys = $db->query("SELECT COLUMN_NAME,REFERENCED_TABLE_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='promotion_categorie' AND REFERENCED_TABLE_NAME IS NOT NULL ORDER BY COLUMN_NAME")->fetchAll(PDO::FETCH_ASSOC);
    $assert($foreignKeys===[['COLUMN_NAME'=>'id_categorie','REFERENCED_TABLE_NAME'=>'categorie'],['COLUMN_NAME'=>'id_promotion','REFERENCED_TABLE_NAME'=>'promotion']], 'Cles etrangeres campagne-categorie');
    $indexes = $db->query("SELECT GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) AS columns_list,NON_UNIQUE FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='promotion_categorie' GROUP BY INDEX_NAME,NON_UNIQUE ORDER BY columns_list")->fetchAll(PDO::FETCH_ASSOC);
    $assert(count($indexes)===2 && $indexes[0]['columns_list']==='id_categorie,id_promotion' && $indexes[1]['columns_list']==='id_promotion,id_categorie', 'Index composite dans les deux sens');

    try {
        $db->exec("INSERT INTO promotion(nom,pourcentage,date_debut,date_fin,statut,dates_utc_confirmees) VALUES('Limite interdite',100,'2030-01-01 00:00:00','2030-01-02 00:00:00','actif',1)");
        throw new RuntimeException('Reduction de 100 % acceptee.');
    } catch (PDOException) { $assert(true, 'CHECK strictement inferieur a 100'); }

    $db->exec("INSERT INTO categorie(id_categorie,nom,slug,statut) VALUES(1,'Cat A','cat-a','actif'),(2,'Cat B','cat-b','actif'),(3,'Cat C','cat-c','actif')");
    $db->exec("INSERT INTO produit(id_produit,id_categorie,nom,slug,description,statut) VALUES(1,1,'P1','p1','','actif'),(2,2,'P2','p2','','actif'),(3,2,'P3','p3','','actif'),(4,2,'P4','p4','','actif'),(5,3,'P5','p5','','actif')");
    $db->exec("INSERT INTO variante_produit(id_variante,id_produit,sku,prix_reference,devise_reference,stock,statut) VALUES(1,1,'PROMO-1',100,'USD',2,'actif'),(2,2,'PROMO-2',80,'USD',2,'actif'),(3,3,'PROMO-3',60,'USD',2,'actif'),(4,4,'PROMO-4',40,'USD',2,'actif'),(5,5,'PROMO-5',20,'USD',2,'actif'),(6,1,'PROMO-1B',50,'USD',2,'actif')");
    $insert = $db->prepare('INSERT INTO promotion(id_promotion,nom,pourcentage,date_debut,date_fin,statut,dates_utc_confirmees,date_creation_utc,date_mise_a_jour_utc) VALUES(?,?,?,?,?,?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP())');
    $campaigns = [
        [10,'Cat decimale',12.50,'2030-01-01 09:00:00','2030-01-01 12:00:00','actif',1],
        [11,'Direct gagnant',12.50,'2030-01-01 09:00:00','2030-01-01 12:30:00','actif',1],
        [12,'Egalite ID perdante',12.50,'2030-01-01 09:00:00','2030-01-01 12:30:00','actif',1],
        [13,'Taux superieur',13.25,'2030-01-01 09:00:00','2030-01-01 11:00:00','actif',1],
        [14,'Debut inclusif',7.25,'2030-01-01 10:00:00','2030-01-01 11:00:00','actif',1],
        [15,'Fin exclusive',99.00,'2030-01-01 09:00:00','2030-01-01 10:00:00','actif',1],
        [16,'Categorie P2',6.75,'2030-01-01 09:00:00','2030-01-01 12:00:00','actif',1],
        [17,'Historique non confirme',99.99,'2030-01-01 09:00:00','2030-01-01 12:00:00','actif',0],
        [18,'Statut inactif',80.00,'2030-01-01 09:00:00','2030-01-01 12:00:00','inactif',1],
        [19,'Egalite fin proche',8.50,'2030-01-01 09:00:00','2030-01-01 11:00:00','actif',1],
        [20,'Egalite fin loin bas ID',8.50,'2030-01-01 09:00:00','2030-01-01 12:00:00','actif',1],
        [21,'Egalite fin loin haut ID',8.50,'2030-01-01 09:00:00','2030-01-01 12:00:00','actif',1],
        [22,'Debut inclusif',7.25,'2030-01-01 10:00:00','2030-01-01 11:00:00','actif',1],
        [23,'Fin exclusive',99.00,'2030-01-01 09:00:00','2030-01-01 10:00:00','actif',1],
    ];
    foreach ($campaigns as $campaign) $insert->execute($campaign);
    $db->exec('INSERT INTO promotion_categorie(id_promotion,id_categorie) VALUES(10,1),(16,2)');
    $db->exec('INSERT INTO beneficier(id_produit,id_promotion) VALUES(1,11),(1,12),(1,13),(1,14),(1,15),(1,17),(1,18),(3,19),(3,20),(3,21),(4,22),(5,23)');

    $at = new DateTimeImmutable('2030-01-01 10:00:00', new DateTimeZone('UTC'));
    $resolved = (new App\Services\PromotionService($db))->resolveForProducts([1,2,3,4,5,1], $at);
    $assert($resolved[1] === ['id'=>13,'name'=>'Taux superieur','percentage'=>'13.25','endsAtUtc'=>'2030-01-01 11:00:00'], 'Meilleur taux, sans cumul');
    $assert($resolved[2] === ['id'=>16,'name'=>'Categorie P2','percentage'=>'6.75','endsAtUtc'=>'2030-01-01 12:00:00'], 'Ciblage categorie');
    $assert($resolved[3]['id']===20 && $resolved[3]['percentage']==='8.50', 'Egalite departagee par fin puis identifiant stable');
    $assert($resolved[4]['id']===22 && $resolved[4]['percentage']==='7.25', 'Date de debut inclusive');
    $assert(!isset($resolved[5]), 'Date de fin exclusive');
    $assert(App\Services\PromotionService::normalizePercentage('0.01')==='0.01' && App\Services\PromotionService::normalizePercentage('12.5')==='12.50' && App\Services\PromotionService::normalizePercentage('99.99')==='99.99', 'Precision DECIMAL(5,2) conservee');
    foreach (['0','0.00','100','100.00','12.345','-1'] as $invalid) {
        try { App\Services\PromotionService::normalizePercentage($invalid); throw new RuntimeException('Pourcentage invalide accepte: ' . $invalid); }
        catch (InvalidArgumentException) {}
    }
    $assert(App\Services\PromotionService::adminDateToUtc('2030-01-01T10:00')==='2030-01-01 09:00:00', 'Saisie Africa/Kinshasa convertie explicitement en UTC');
    $assert((new App\Services\MoneyService())->discounted(10000,'12.50')===8750, 'Pourcentage decimal applique au centime');
    $db->exec("INSERT INTO promotion(id_promotion,nom,pourcentage,date_debut,date_fin,statut,dates_utc_confirmees,date_creation_utc,date_mise_a_jour_utc) VALUES(30,'Public decimal',14.75,DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 DAY),DATE_ADD(UTC_TIMESTAMP(),INTERVAL 1 DAY),'actif',1,UTC_TIMESTAMP(),UTC_TIMESTAMP())");
    $db->exec('INSERT INTO beneficier(id_produit,id_promotion) VALUES(1,30)');
    $publicProduct=(new App\Services\ProductService(new App\Models\Product($db),new App\Services\MoneyService()))->findProduct(1);
    $assert($publicProduct!==null && $publicProduct['promotionId']===30 && $publicProduct['promotionRate']==='14.75' && $publicProduct['priceAmount']==='85.25' && $publicProduct['discount']==='14.75', 'Fiche publique et prix USD preservent le taux decimal et la campagne retenue');
    $productModel = new App\Models\Product($db);
    $filters = ['search'=>'','categories'=>[],'priceMin'=>null,'priceMax'=>null,'statuses'=>['promotion'],'availability'=>''];
    $catalog = $productModel->findCatalog($filters,'promotion',20,0);
    $assert(count($catalog)===1 && (int)$catalog[0]['id_produit']===1 && $productModel->countCatalog($filters)===1, 'Catalogue, filtre offre et comptage utilisent le même résolveur');
    $filters['priceMin']=85.25;$filters['priceMax']=85.25;
    $assert($productModel->countCatalog($filters)===1, 'Filtre de prix arrondi au même centime que MoneyService');

    $cartProducts=(new App\Services\ProductService($productModel,new App\Services\MoneyService()))->findCartProductsByVariantIds([1,6]);
    $cartByVariant=[];foreach($cartProducts as $item)$cartByVariant[(int)$item['variantId']]=$item;
    $assert($cartByVariant[1]['priceAmount']==='85.25' && $cartByVariant[6]['priceAmount']==='42.63' && $cartByVariant[6]['promotionId']===30, 'Variantes a prix distincts, taux commun et arrondis MoneyService');

    $database->exec('CREATE DATABASE `' . $percent100Name . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    $legacy100 = new PDO('mysql:host=' . $config['host'] . ';port=' . $config['port'] . ';dbname=' . $percent100Name . ';charset=utf8mb4', $config['username'], $config['password'], $config['options']);
    $legacy100->exec("CREATE TABLE promotion(id_promotion BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,nom VARCHAR(150) NOT NULL,pourcentage DECIMAL(5,2) NOT NULL,date_debut DATETIME NOT NULL,date_fin DATETIME NOT NULL,statut VARCHAR(20) NOT NULL,CONSTRAINT chk_promotion_pourcentage CHECK(pourcentage>0 AND pourcentage<=100),CONSTRAINT chk_promotion_dates CHECK(date_fin>date_debut)) ENGINE=InnoDB");
    $legacy100->exec('CREATE TABLE categorie(id_categorie BIGINT UNSIGNED PRIMARY KEY) ENGINE=InnoDB');
    $legacy100->exec('CREATE TABLE beneficier(id_produit BIGINT UNSIGNED NOT NULL,id_promotion BIGINT UNSIGNED NOT NULL) ENGINE=InnoDB');
    $legacy100->exec("INSERT INTO promotion(nom,pourcentage,date_debut,date_fin,statut) VALUES('Legacy 100',100,'2030-01-01','2030-01-02','actif')");
    try { $legacy100->exec($migration); throw new RuntimeException('Migration a accepte une campagne historique a 100 %.'); }
    catch (PDOException) {
        $assert((int)$legacy100->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='promotion' AND COLUMN_NAME='dates_utc_confirmees'")->fetchColumn()===0
            && (int)$legacy100->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='promotion_categorie'")->fetchColumn()===0, 'Precontrole pour 100 % echoue avant toute modification partielle');
    }
    echo "PROMOTION_FOUNDATION_OK (migration jetable/rejeu, historique non converti, categories, frontieres UTC, egalites, decimales, MoneyService).\n";
} finally {
    if (preg_match('/^tout_y_est_promotion_test_[a-f0-9]{16}$/D', $name)!==1) throw new RuntimeException('Nom de base jetable inattendu; nettoyage annule.');
    if (preg_match('/^tout_y_est_promotion_test_[a-f0-9]{16}_pct100$/D', $percent100Name)!==1) throw new RuntimeException('Nom de base legacy inattendu; nettoyage annule.');
    $database->exec('DROP DATABASE IF EXISTS `' . $percent100Name . '`');
    $database->exec('DROP DATABASE `' . $name . '`');
}
