<?php
declare(strict_types=1);

$root=dirname(__DIR__,2);
spl_autoload_register(static function(string $class)use($root):void{if(!str_starts_with($class,'App\\'))return;$parts=explode('\\',substr($class,4));$parts[0]=strtolower($parts[0]);$file=$root.'/App/'.implode('/',$parts).'.php';if(is_file($file))require_once $file;});
$config=require $root.'/Config/database.php';
if(!in_array($config['host'],['localhost','127.0.0.1','::1'],true))throw new RuntimeException('Tests réclamations : serveur local requis.');
$connect=static fn(string $name):PDO=>new PDO('mysql:host='.$config['host'].';port='.$config['port'].';dbname='.$name.';charset=utf8mb4',$config['username'],$config['password'],$config['options']);
$server=$connect($config['database']);$name='tout_y_est_claim_v1_test_'.bin2hex(random_bytes(8));$assert=static function(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);};
$reject=static function(callable $call,int $code)use($assert):void{try{$call();}catch(DomainException $error){$assert($error->getCode()===$code,'Code '.$error->getCode().' attendu '.$code);return;}throw new RuntimeException('Transition refusée attendue.');};
if(in_array(($argv[1]??''),['http-client-detail','http-admin-list','http-admin-detail','http-client-bad-csrf','http-admin-bad-csrf'],true)){
    $target=$argv[2]??'';if(!preg_match('/^tout_y_est_claim_v1_test_[a-f0-9]{16}$/D',$target))throw new RuntimeException('Base HTTP de test refusée.');
    putenv('DB_DATABASE='.$target);App\Core\Session::start();App\Core\Session::set('user',['id'=>str_starts_with(($argv[1]??''),'http-admin-')?3:1,'name'=>'TEST','email'=>'client@example.invalid','role'=>str_starts_with(($argv[1]??''),'http-admin-')?'admin':'client','authSessionVersion'=>1]);
    if(($argv[1]??'')==='http-client-detail'){$_SERVER['REQUEST_METHOD']='GET';$_SERVER['REQUEST_URI']='/compte/commande?commande='.(int)($argv[3]??0);$_GET=['commande'=>(int)($argv[3]??0)];require $root.'/Public/index.php';echo 'CLAIM_HTTP_ROUTE_OK';exit;}
    if(($argv[1]??'')==='http-admin-list'){$_SERVER['REQUEST_METHOD']='GET';$_SERVER['REQUEST_URI']='/admin/reclamations';$_GET=[];require $root.'/Public/index.php';echo 'CLAIM_ADMIN_ROUTE_OK';exit;}
    if(($argv[1]??'')==='http-admin-detail'){$_SERVER['REQUEST_METHOD']='GET';$_SERVER['REQUEST_URI']='/admin/reclamation?id='.(int)($argv[3]??0);$_GET=['id'=>(int)($argv[3]??0)];require $root.'/Public/index.php';echo 'CLAIM_ADMIN_DETAIL_ROUTE_OK';exit;}
    if(($argv[1]??'')==='http-admin-bad-csrf'){$_SERVER['REQUEST_METHOD']='POST';$_SERVER['REQUEST_URI']='/admin/reclamations/traiter';$_POST=['reclamation'=>(int)($argv[3]??0),'statut'=>'cloturee','reponse_client'=>'Réponse valide de test.','_token'=>'bad-token'];require $root.'/Public/index.php';exit;}
    $_SERVER['REQUEST_METHOD']='POST';$_SERVER['REQUEST_URI']='/compte/commande/reclamation';$_POST=['commande'=>(int)($argv[3]??0),'motif'=>'autre','description'=>'Description valide du problème observé.','_token'=>'bad-token'];require $root.'/Public/index.php';echo 'HTTP_STATUS='.http_response_code();exit;
}

try{
    App\Core\Session::start();
    $schema=explode('-- BEGIN S1.15',file_get_contents($root.'/Database/schema.sql'),2)[0];
    $server->exec(str_replace('tout_y_est',$name,$schema));$db=$connect($name);
    // Reconstitue le contrat Outbox antérieur au lot, dont l'index unique soutient la FK commande.
    $db->exec('DROP TABLE reclamation');$db->exec('DROP TABLE notification_outbox');
    $db->exec("CREATE TABLE notification_outbox (
        id_notification BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,id_commande BIGINT UNSIGNED NOT NULL,
        evenement VARCHAR(32) NOT NULL,destinataire_role VARCHAR(16) NOT NULL,destinataire_email VARCHAR(254) NOT NULL,
        destinataire_nom VARCHAR(160) NOT NULL,sujet VARCHAR(255) NOT NULL,corps TEXT NOT NULL,
        statut VARCHAR(16) NOT NULL DEFAULT 'pending',tentatives TINYINT UNSIGNED NOT NULL DEFAULT 0,
        disponible_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,verrou_token CHAR(32) NULL,verrou_expire_at DATETIME NULL,
        envoye_at DATETIME NULL,derniere_erreur VARCHAR(64) NULL,date_creation DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY(id_notification),CONSTRAINT uq_notification_order_event_recipient UNIQUE(id_commande,evenement,destinataire_role,destinataire_email),
        CONSTRAINT chk_notification_recipient_role CHECK(destinataire_role IN ('client','gerant')),
        CONSTRAINT chk_notification_event CHECK(evenement IN ('order_confirmed','delivery_started','delivery_completed','order_cancelled')),
        CONSTRAINT chk_notification_status CHECK(statut IN ('pending','processing','sent','failed','cancelled')),
        CONSTRAINT fk_notification_order FOREIGN KEY(id_commande) REFERENCES commande(id_commande) ON DELETE RESTRICT ON UPDATE RESTRICT,
        INDEX idx_notification_ready(statut,disponible_at,id_notification),INDEX idx_notification_lease(statut,verrou_expire_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $migration=file_get_contents($root.'/Database/migrations/V1_customer_claims.sql');$db->exec($migration);$db->exec($migration);
    $assert((int)$db->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='notification_outbox' AND COLUMN_NAME='cle_deduplication'")->fetchColumn()===1,'Migration : clé Outbox présente une seule fois après rejeu');
    $assert((int)$db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='reclamation'")->fetchColumn()===1,'Migration : table réclamation présente après rejeu');
    $db->exec("INSERT INTO utilisateur(id_utilisateur,nom,prenom,email,mot_de_passe,role,statut,email_verified_at) VALUES
        (1,'TEST','Alice','alice@example.invalid','unused','client','actif',NOW()),(2,'TEST','Bob','bob@example.invalid','unused','client','actif',NOW()),(3,'TEST','Gérant','manager@example.invalid','unused','admin','actif',NOW())");
    $db->exec("INSERT INTO categorie(id_categorie,nom,slug,statut) VALUES(1,'TEST','test','actif');
        INSERT INTO produit(id_produit,id_categorie,nom,slug,description,statut) VALUES(1,1,'Produit test','produit-test','test','actif');
        INSERT INTO variante_produit(id_variante,id_produit,sku,prix_reference,devise_reference,stock,statut) VALUES(1,1,'CLAIM-SKU',10,'USD',12,'actif');
        INSERT INTO zone_livraison(id_zone_livraison,nom,frais_reference,statut,devise_reference) VALUES(1,'Zone test',5,'actif','USD')");
    $make=static function(string $status='livree',int $user=1)use($db):int{
        $count=(int)$db->query('SELECT COUNT(*)+1 FROM commande')->fetchColumn();$q=$db->prepare('INSERT INTO commande(id_utilisateur,numero_commande,statut,sous_total,frais_livraison,total,devise_reference,devise_paiement,taux_usd_cdf,total_paiement) VALUES(?,?,?,10,5,15,\'USD\',\'USD\',2450,15)');$q->execute([$user,'TYE-CLM-'.str_pad((string)$count,3,'0',STR_PAD_LEFT),$status]);$id=(int)$db->lastInsertId();
        $q=$db->prepare("INSERT INTO ligne_commande(id_commande,id_produit,id_variante,nom_produit_snapshot,sku_snapshot,description_variante_snapshot,quantite,prix_unitaire_applique,total_ligne) VALUES(?,1,1,'Produit test','CLAIM-SKU','Version test',1,10,10)");$q->execute([$id]);
        $q=$db->prepare("INSERT INTO paiement(id_commande,id_mode_paiement,montant,statut,taux_usd_cdf) SELECT ?,id_mode_paiement,15,'a_encaisser',2450 FROM mode_paiement WHERE nom='Espèces à la livraison'");$q->execute([$id]);
        $q=$db->prepare("INSERT INTO livraison(id_commande,id_zone_livraison,nom_destinataire_snapshot,prenom_destinataire_snapshot,telephone_snapshot,commune_snapshot,adresse_snapshot,nom_zone_snapshot,frais_snapshot,statut,date_livraison) VALUES(?,1,'TEST','Alice','+243800000000','Commune','Adresse','Zone test',5,?,IF(?='livree',NOW(),NULL))");$q->execute([$id,$status,$status]);return $id;
    };
    $sender=new class implements App\Contracts\OrderNotificationEmailSender{public int $calls=0;public function sendOrderNotification(string $email,string $name,string $subject,string $body):bool{$this->calls++;return true;}};
    $outbox=new App\Services\OrderNotificationOutbox($db,$sender,'manager@example.invalid');
    $model=new App\Models\CustomerClaim($db);$client=new App\Services\CustomerClaimService($db,$model,$outbox);
    $delivered=$make();$foreign=$make('livree',2);$notDelivered=$make('en_livraison');
    $clientRoute=escapeshellarg(PHP_BINARY).' '.escapeshellarg(__FILE__).' http-client-detail '.escapeshellarg($name).' '.$delivered;
    $clientHtml=shell_exec($clientRoute);$assert(is_string($clientHtml)&&str_contains($clientHtml,'CLAIM_HTTP_ROUTE_OK')&&str_contains($clientHtml,'Faire une réclamation'),'Le vrai Public/index.php rend le formulaire client seulement pour la commande livrée sans réclamation ouverte');
    $businessBefore=$db->query("SELECT c.statut,c.total,p.statut AS paiement,l.statut AS livraison,v.stock FROM commande c JOIN paiement p USING(id_commande) JOIN livraison l USING(id_commande) JOIN ligne_commande li USING(id_commande) JOIN variante_produit v USING(id_variante) WHERE c.id_commande={$delivered}")->fetch(PDO::FETCH_ASSOC);
    $rolledBackOrder=$make();$db->beginTransaction();$rolledBackClaim=$model->create($rolledBackOrder,1,'autre','Réclamation de contrôle transactionnel.');$outbox->enqueueClaimReceived($rolledBackClaim);$db->rollBack();
    $assert((int)$db->query("SELECT COUNT(*) FROM reclamation WHERE id_commande={$rolledBackOrder}")->fetchColumn()===0&&(int)$db->query("SELECT COUNT(*) FROM notification_outbox WHERE id_commande={$rolledBackOrder}")->fetchColumn()===0,'Rollback : réclamation et notifications restent atomiques');
    $reject(fn()=>$client->create(2,$delivered,'autre','Description valide du problème observé.'),404);
    $reject(fn()=>$client->create(1,$notDelivered,'autre','Description valide du problème observé.'),409);
    $reject(fn()=>$client->create(1,$delivered,'bad','Description valide du problème observé.'),422);
    $reject(fn()=>$client->create(1,$delivered,'autre',''),422);
    $id=$client->create(1,$delivered,'produit_endommage','Le produit est arrivé avec un élément endommagé.');
    $assert(count($client->forOrder(1,$delivered)['claims'])===1&&$client->forOrder(1,$delivered)['hasOpen'],'Client propriétaire consulte sa réclamation et son état ouvert');
    $reject(fn()=>$client->create(1,$delivered,'autre','Une seconde réclamation ouverte ne doit pas être acceptée.'),409);
    $db->beginTransaction();$outbox->enqueueClaimReceived($id);$db->commit();
    $assert((int)$db->query("SELECT COUNT(*) FROM notification_outbox WHERE id_commande={$delivered} AND evenement='claim_received'")->fetchColumn()===2,'Retry de notification d’une même réclamation sans doublon');
    try{$model->create($delivered,1,'autre','Violation directe de la contrainte unique ouverte.');throw new RuntimeException('La contrainte SQL doit bloquer une seconde réclamation ouverte.');}catch(PDOException $error){$assert((int)($error->errorInfo[1]??0)===1062,'La contrainte SQL unique protège aussi contre une course concurrente');}
    $outboxRows=$db->prepare("SELECT evenement,destinataire_role,cle_deduplication FROM notification_outbox WHERE id_commande=? ORDER BY evenement,destinataire_role");$outboxRows->execute([$delivered]);$notices=$outboxRows->fetchAll(PDO::FETCH_ASSOC);
    $assert(count($notices)===2&&count(array_unique(array_column($notices,'cle_deduplication')))===1,'Nouvelle réclamation : une notification client et une gérant, avec clé propre à la réclamation');
    $admin=new App\Services\AdminClaimService($db,new App\Services\AdminAccessService(new App\Models\User($db)),$model,$outbox);
    App\Core\Session::set('user',['id'=>1,'role'=>'admin']);$reject(fn()=>$admin->transition($id,'en_traitement'),403);
    App\Core\Session::set('user',['id'=>3,'role'=>'admin']);
    $list=$admin->listing();$assert(count($list['claims'])===1&&(int)$list['claims'][0]['id_reclamation']===$id,'Admin actif : liste jointe client/commande sans requête par ligne');
    $detail=$admin->detail($id);$assert($detail['claim']['description']==='Le produit est arrivé avec un élément endommagé.','Admin : contenu réclamation consultable');
    $adminDetailRoute=escapeshellarg(PHP_BINARY).' '.escapeshellarg(__FILE__).' http-admin-detail '.escapeshellarg($name).' '.$id;
    $adminDetailHtml=shell_exec($adminDetailRoute);$assert(is_string($adminDetailHtml)&&str_contains($adminDetailHtml,'CLAIM_ADMIN_DETAIL_ROUTE_OK')&&str_contains($adminDetailHtml,'Description du client'),'Le vrai Public/index.php charge la consultation Admin d’une réclamation');
    $badAdminCsrf=escapeshellarg(PHP_BINARY).' '.escapeshellarg(__FILE__).' http-admin-bad-csrf '.escapeshellarg($name).' '.$id;shell_exec($badAdminCsrf);
    $assert($model->find($id)['statut']==='recue','CSRF Admin invalide bloque la transition');
    $reject(fn()=>$admin->transition($id,'cloturee',''),422);$admin->transition($id,'en_traitement');
    $reject(fn()=>$admin->transition($id,'en_traitement'),409);$admin->transition($id,'cloturee','Nous avons vérifié votre signalement et vous remercions de nous en avoir informés.');
    $row=$model->find($id);$assert($row['statut']==='cloturee'&&$row['reponse_client']!==null&&$row['date_cloture']!==null,'Clôture exige et conserve une réponse client');
    $closedRoute=escapeshellarg(PHP_BINARY).' '.escapeshellarg(__FILE__).' http-client-detail '.escapeshellarg($name).' '.$delivered;
    $closedHtml=shell_exec($closedRoute);$assert(is_string($closedHtml)&&str_contains($closedHtml,'Faire une nouvelle réclamation')&&str_contains($closedHtml,'<details class="customer-claim customer-claim__composer">')&&str_contains($closedHtml,'Envoyée le'),'Après clôture, l’historique est visible et le formulaire reste replié derrière une action explicite');
    $clientNotices=$db->prepare("SELECT evenement,cle_deduplication FROM notification_outbox WHERE id_commande=? AND evenement IN ('claim_received','claim_closed')");$clientNotices->execute([$delivered]);$rows=$clientNotices->fetchAll(PDO::FETCH_ASSOC);
    $assert(count($rows)===3&&count(array_unique(array_column($rows,'cle_deduplication')))===1,'Réception (client/gérant) et clôture (client) dédupliquées par réclamation');
    $second=$client->create(1,$delivered,'article_manquant','Un article manque dans le colis que j’ai reçu.');
    $assert($second!==$id&&$client->forOrder(1,$delivered)['hasOpen']&&count($client->forOrder(1,$delivered)['claims'])===2,'Une nouvelle réclamation est possible après clôture, sans réutiliser la clé d’Outbox précédente');
    $businessAfter=$db->query("SELECT c.statut,c.total,p.statut AS paiement,l.statut AS livraison,v.stock FROM commande c JOIN paiement p USING(id_commande) JOIN livraison l USING(id_commande) JOIN ligne_commande li USING(id_commande) JOIN variante_produit v USING(id_variante) WHERE c.id_commande={$delivered}")->fetch(PDO::FETCH_ASSOC);
    $assert($businessAfter===$businessBefore,'Réclamation et clôture ne modifient ni commande, ni livraison, ni paiement, ni stock');
    $clientRoute=escapeshellarg(PHP_BINARY).' '.escapeshellarg(__FILE__).' http-client-detail '.escapeshellarg($name).' '.$delivered;
    $clientHtml=shell_exec($clientRoute);$assert(is_string($clientHtml)&&str_contains($clientHtml,'CLAIM_HTTP_ROUTE_OK')&&str_contains($clientHtml,'Mes réclamations'),'Le vrai point d’entrée rend l’historique des réclamations client');
    $adminRoute=escapeshellarg(PHP_BINARY).' '.escapeshellarg(__FILE__).' http-admin-list '.escapeshellarg($name);
    $adminHtml=shell_exec($adminRoute);$assert(is_string($adminHtml)&&str_contains($adminHtml,'CLAIM_ADMIN_ROUTE_OK')&&str_contains($adminHtml,'Réclamations'),'Le vrai Public/index.php charge la rubrique Admin Réclamations');
    $assert(App\Services\AdminNavigation::safeReturn('/admin/reclamation?id='.$id)==='/admin/reclamation?id='.$id,'Le retour après connexion accepte uniquement une URL sûre de détail de réclamation');
    $before=(int)$db->query('SELECT COUNT(*) FROM reclamation')->fetchColumn();$badCsrf=escapeshellarg(PHP_BINARY).' '.escapeshellarg(__FILE__).' http-client-bad-csrf '.escapeshellarg($name).' '.$delivered;$csrfResult=shell_exec($badCsrf);
    $assert((int)$db->query('SELECT COUNT(*) FROM reclamation')->fetchColumn()===$before&&str_contains((string)$csrfResult,'HTTP_STATUS=419'),'CSRF HTTP invalide refusé en 419 sans créer de réclamation');
    $assert($sender->calls===0,'Aucun e-mail réel : le test ne traite jamais l’Outbox');
    echo "CUSTOMER_CLAIMS_OK (migration/rejeu, propriété, statut livré, motifs/description, doublons, transitions concurrentes, Outbox par réclamation, données métier intactes, routes Public/index.php, CSRF).\n";
}finally{
    $server->exec('DROP DATABASE IF EXISTS `'.$name.'`');
}
