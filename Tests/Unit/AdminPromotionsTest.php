<?php
declare(strict_types=1);

$root = dirname(__DIR__, 2);
ini_set('session.save_path', sys_get_temp_dir());
spl_autoload_register(static function (string $class) use ($root): void {
    if (!str_starts_with($class, 'App\\')) return;
    $parts = explode('\\', substr($class, 4));
    $parts[0] = strtolower($parts[0]);
    $file = $root . '/App/' . implode('/', $parts) . '.php';
    if (is_file($file)) require_once $file;
});
$config = require $root . '/Config/database.php';
if (($config['database'] ?? '') !== 'tout_y_est' || !in_array($config['host'] ?? '', ['localhost','127.0.0.1','::1'], true)) throw new RuntimeException('Serveur local requis.');
$connect = static fn(string $name): PDO => new PDO('mysql:host='.$config['host'].';port='.$config['port'].';dbname='.$name.';charset=utf8mb4', $config['username'], $config['password'], $config['options']);
$source = $connect($config['database']);
$name = 'tout_y_est_admin_promotions_test_' . bin2hex(random_bytes(8));
$assert = static function (bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); };
$reject = static function (callable $call, int $status) use ($assert): void {
    try { $call(); } catch (DomainException $error) { $assert($error->getCode() === $status, 'Code de refus inattendu : ' . $error->getCode()); return; }
    throw new RuntimeException('Action invalide acceptée.');
};
try {
    $source->exec('CREATE DATABASE `' . $name . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    $db = $connect($name);
    $assert($db->query('SELECT DATABASE()')->fetchColumn() === $name, 'Base jetable active.');
    $db->exec("CREATE TABLE utilisateur(id_utilisateur BIGINT UNSIGNED PRIMARY KEY,role VARCHAR(30) NOT NULL,statut VARCHAR(20) NOT NULL,auth_session_version BIGINT UNSIGNED NOT NULL DEFAULT 1) ENGINE=InnoDB;
        CREATE TABLE journal_activite_admin(id_activite BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,id_auteur BIGINT UNSIGNED NULL,role_auteur VARCHAR(20) NOT NULL,action VARCHAR(80) NOT NULL,type_cible VARCHAR(40) NOT NULL,id_cible BIGINT UNSIGNED NULL,resume VARCHAR(500) NOT NULL,resultat VARCHAR(20) NOT NULL,date_creation_utc DATETIME NOT NULL) ENGINE=InnoDB;
        CREATE TABLE categorie(id_categorie BIGINT UNSIGNED PRIMARY KEY,nom VARCHAR(100) NOT NULL,statut VARCHAR(20) NOT NULL) ENGINE=InnoDB;
        CREATE TABLE produit(id_produit BIGINT UNSIGNED PRIMARY KEY,id_categorie BIGINT UNSIGNED NOT NULL,nom VARCHAR(180) NOT NULL,statut VARCHAR(20) NOT NULL,FOREIGN KEY(id_categorie) REFERENCES categorie(id_categorie)) ENGINE=InnoDB;
        CREATE TABLE promotion(id_promotion BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,nom VARCHAR(150) NOT NULL,pourcentage DECIMAL(5,2) NOT NULL,date_debut DATETIME NOT NULL,date_fin DATETIME NOT NULL,statut VARCHAR(20) NOT NULL,date_creation_utc DATETIME NULL,date_mise_a_jour_utc DATETIME NULL,dates_utc_confirmees TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,CONSTRAINT chk_promotion_pourcentage CHECK(pourcentage>0 AND pourcentage<100),CONSTRAINT chk_promotion_dates CHECK(date_fin>date_debut),CONSTRAINT chk_promotion_dates_utc_confirmees CHECK(dates_utc_confirmees IN (0,1)),CONSTRAINT chk_promotion_utc_metadata CHECK(dates_utc_confirmees=0 OR (date_creation_utc IS NOT NULL AND date_mise_a_jour_utc IS NOT NULL)),INDEX idx_promotion_statut_dates(statut,dates_utc_confirmees,date_debut,date_fin),INDEX idx_promotion_fin(date_fin,id_promotion)) ENGINE=InnoDB;
        CREATE TABLE beneficier(id_produit BIGINT UNSIGNED NOT NULL,id_promotion BIGINT UNSIGNED NOT NULL,PRIMARY KEY(id_produit,id_promotion),INDEX idx_beneficier_promotion(id_promotion),FOREIGN KEY(id_produit) REFERENCES produit(id_produit),FOREIGN KEY(id_promotion) REFERENCES promotion(id_promotion)) ENGINE=InnoDB;
        CREATE TABLE promotion_categorie(id_promotion BIGINT UNSIGNED NOT NULL,id_categorie BIGINT UNSIGNED NOT NULL,PRIMARY KEY(id_promotion,id_categorie),INDEX idx_promotion_categorie_categorie(id_categorie,id_promotion),FOREIGN KEY(id_promotion) REFERENCES promotion(id_promotion),FOREIGN KEY(id_categorie) REFERENCES categorie(id_categorie)) ENGINE=InnoDB");
    $db->exec("INSERT INTO utilisateur(id_utilisateur,role,statut) VALUES(1,'admin','actif'),(2,'admin','inactif'),(3,'client','actif')");
    $db->exec("INSERT INTO categorie(id_categorie,nom,statut) VALUES(1,'Accessoires','actif'),(2,'Maison','inactif')");
    $db->exec("INSERT INTO produit(id_produit,id_categorie,nom,statut) VALUES(1,1,'Montre test','actif'),(2,2,'Lampe test','brouillon')");
    App\Core\Session::start();
    App\Core\Session::set('user', ['id'=>1,'role'=>'admin','authSessionVersion'=>1]);
    $access = new App\Services\AdminAccessService(new App\Models\User($db));
    $access->authorizeCurrentAdmin(1,1);
    $model = new App\Models\Promotion($db);
    $service = new App\Services\AdminPromotionService($db, $access, $model,new App\Services\AdminActivityLogger($db));
    $utcNow = new DateTimeImmutable($model->utcNow(), new DateTimeZone('UTC'));
    $local = static fn(DateTimeImmutable $date): string => $date->setTimezone(new DateTimeZone('Africa/Kinshasa'))->format('Y-m-d\\TH:i');
    $start1 = $local($utcNow->modify('+2 hours'));
    $end1 = $local($utcNow->modify('+7 hours'));
    $first = $service->save(['nom'=>'Vente spéciale','pourcentage'=>'12.50','type_cible'=>'products','id_produits'=>['1'],'id_categorie'=>'','date_debut'=>$start1,'date_fin'=>$end1]);
    $assert((int)$db->query("SELECT COUNT(*) FROM journal_activite_admin WHERE action='promotion_created' AND id_cible=".(int)$first['id'])->fetchColumn()===1,'Promotion et événement enregistrés dans la transaction.');
    $row = $model->find($first['id']);
    $assert($row['pourcentage']==='12.50' && (int)$row['dates_utc_confirmees']===1, 'Décimale exacte et confirmation UTC.');
    $assert($row['date_debut']===App\Services\PromotionService::adminDateToUtc($start1), 'Conversion Kinshasa vers UTC.');
    $assert($model->productTargets($first['id'])===[1] && $model->categoryTargets($first['id'])===[], 'Ciblage direct enregistré.');
    $assert($service->searchProducts('Montre')[0]['id_produit']==1, 'Recherche Admin des produits.');
    $assert($service->listing(['statut'=>'programmee'])['total']===1, 'Statut programmée calculé.');

    $second = $service->save(['nom'=>'Autre offre','pourcentage'=>'20.25','type_cible'=>'products','id_produits'=>['1'],'id_categorie'=>'','date_debut'=>$local($utcNow->modify('+3 hours')),'date_fin'=>$local($utcNow->modify('+5 hours'))]);
    $assert(count($second['overlaps'])===1 && (int)$second['overlaps'][0]['id_promotion']===$first['id'], 'Chevauchement détecté sans bloquer l’enregistrement.');
    $category = $service->save(['nom'=>'Offre accessoires','pourcentage'=>'8.75','type_cible'=>'category','id_produits'=>['1'],'id_categorie'=>'1','date_debut'=>$local($utcNow->modify('+3 hours')),'date_fin'=>$local($utcNow->modify('+6 hours'))]);
    $assert($model->categoryTargets($category['id'])===[1] && $model->productTargets($category['id'])===[], 'Ciblage catégorie exclusif, même si le navigateur a envoyé d’anciens choix produits.');
    $assert(count($category['overlaps'])===2, 'Chevauchements catégorie-produit détectés.');

    $updated = $service->save(['id_promotion'=>(string)$first['id'],'nom'=>'Vente spéciale modifiée','pourcentage'=>'12.75','type_cible'=>'products','id_produits'=>['2'],'id_categorie'=>'','date_debut'=>$local($utcNow->modify('+2 hours')),'date_fin'=>$end1]);
    $assert($model->find($first['id'])['pourcentage']==='12.75' && $model->productTargets($first['id'])===[2], 'Modification et remplacement atomique du ciblage.');
    $assert($service->listing(['q'=>'Lampe'])['total']>=1, 'Recherche Admin campagne via nom du produit ciblé.');

    $service->deactivate($first['id']);
    $assert($service->listing(['statut'=>'desactivee'])['total']===1, 'Désactivation visible dans le filtre.');
    $service->reactivate($first['id']);
    $assert($model->find($first['id'])['statut']==='actif', 'Réactivation avant la fin.');
    $reject(static fn()=>$service->save(['nom'=>'Pourcentage nul','pourcentage'=>'0','type_cible'=>'products','id_produits'=>['1'],'id_categorie'=>'','date_debut'=>$start1,'date_fin'=>$end1]), 422);
    $reject(static fn()=>$service->save(['nom'=>'Pourcentage entier','pourcentage'=>'100','type_cible'=>'products','id_produits'=>['1'],'id_categorie'=>'','date_debut'=>$start1,'date_fin'=>$end1]), 422);
    $reject(static fn()=>$service->save(['nom'=>'Cible manquante','pourcentage'=>'10','type_cible'=>'products','id_produits'=>[],'id_categorie'=>'','date_debut'=>$start1,'date_fin'=>$end1]), 422);

    $pastStart = $utcNow->modify('-4 hours')->format('Y-m-d H:i:s');
    $pastEnd = $utcNow->modify('-1 hour')->format('Y-m-d H:i:s');
    $expired = $db->prepare("INSERT INTO promotion(nom,pourcentage,date_debut,date_fin,statut,date_creation_utc,date_mise_a_jour_utc,dates_utc_confirmees) VALUES('Terminée test',5,:start,:end,'actif',UTC_TIMESTAMP(),UTC_TIMESTAMP(),1)");
    $expired->execute(['start'=>$pastStart,'end'=>$pastEnd]);
    $expiredId = (int)$db->lastInsertId();
    $assert($service->listing(['statut'=>'terminee'])['total']===1, 'Campagne terminée identifiée.');
    $reject(static fn()=>$service->save(['id_promotion'=>(string)$expiredId,'nom'=>'Tentative édition','pourcentage'=>'5','type_cible'=>'products','id_produits'=>['1'],'id_categorie'=>'','date_debut'=>$start1,'date_fin'=>$end1]), 409);
    $db->prepare("UPDATE promotion SET statut='inactif' WHERE id_promotion=?")->execute([$expiredId]);
    $reject(static fn()=>$service->reactivate($expiredId), 409);

    App\Core\Session::set('user', ['id'=>2,'role'=>'admin','authSessionVersion'=>1]);
    $reject(static fn()=>$service->listing(), 403);
    App\Core\Session::set('user', ['id'=>3,'role'=>'client','authSessionVersion'=>1]);
    $reject(static fn()=>$service->listing(), 403);
    App\Core\Session::set('user', ['id'=>1,'role'=>'admin','authSessionVersion'=>1]);$access->authorizeCurrentAdmin(1,1);
    App\Core\Controller::configureAdminAccess($access);
    $controller = new App\Controllers\Admin\PromotionController($service, new App\Core\Request());
    $_SERVER['REQUEST_METHOD']='POST'; $_GET=[];
    $_POST=['_token'=>'invalid','id_promotion'=>'0','nom'=>'Pas enregistré','pourcentage'=>'10','type_cible'=>'products','id_produits'=>['1'],'id_categorie'=>'','date_debut'=>$start1,'date_fin'=>$end1];
    $beforeCsrf=(int)$db->query('SELECT COUNT(*) FROM promotion')->fetchColumn();
    $assert(!App\Middleware\CsrfMiddleware::isValid($_POST['_token']), 'Le jeton invalide du scénario doit être refusé par le middleware.');
    ob_start(); $controller->save(); $csrfHtml=(string)ob_get_clean();
    $csrfStatus = http_response_code();
    $assert($csrfStatus===419, 'Le contrôleur doit répondre 419 au CSRF invalide.');
    $assert(str_contains($csrfHtml,'Session expirée'), 'Le refus CSRF doit être présenté clairement. Réponse reçue : ' . json_encode($csrfHtml, JSON_UNESCAPED_UNICODE));
    $assert((int)$db->query('SELECT COUNT(*) FROM promotion')->fetchColumn()===$beforeCsrf, 'Aucune création après un CSRF invalide.');
    $before=(int)$db->query('SELECT COUNT(*) FROM promotion')->fetchColumn();
    $_POST['_token']=App\Middleware\CsrfMiddleware::token(); $_POST['pourcentage']='0';
    http_response_code(200); ob_start(); $controller->save(); $validationHtml=(string)ob_get_clean();
    $assert(http_response_code()===422 && str_contains($validationHtml,'pourcentage') && str_contains($validationHtml,'value="0"'), 'Erreur inline et saisie conservée.');
    $assert((int)$db->query('SELECT COUNT(*) FROM promotion')->fetchColumn()===$before, 'Aucune écriture sur CSRF ou validation invalide.');
    echo "AdminPromotionsTest: OK\n";
} finally {
    if (isset($db)) $db = null;
    $source->exec('DROP DATABASE IF EXISTS `' . $name . '`');
}
