<?php
declare(strict_types=1);

// Fixtures et collisions uniquement dans une base jetable locale, jamais tout_y_est.
$root = dirname(__DIR__,2);
require_once $root . '/vendor/autoload.php';
spl_autoload_register(static function(string $class) use($root): void {
    if (!str_starts_with($class,'App\\')) return;
    $parts=explode('\\',substr($class,4)); $parts[0]=strtolower($parts[0]);
    $file=$root.'/App/'.implode('/',$parts).'.php'; if(is_file($file)) require_once $file;
});
$config=require $root.'/Config/database.php';
if(!in_array($config['host'],['localhost','127.0.0.1','::1'],true)) throw new RuntimeException('Serveur local requis.');
$connect=static fn(string $name):PDO=>new PDO('mysql:host='.$config['host'].';port='.$config['port'].';dbname='.$name.';charset=utf8mb4',$config['username'],$config['password'],$config['options']);
$build=static fn(PDO $db):App\Services\AdminOrderService=>new App\Services\AdminOrderService($db,new App\Services\AdminAccessService(new App\Models\User($db)),new App\Services\MoneyService(new App\Models\Setting($db)));
$orderService=static function(PDO $db):App\Services\OrderService {
    $users=new App\Models\User($db); $cart=new App\Models\Cart($db); $zones=new App\Models\DeliveryZone($db); $addresses=new App\Models\UserAddress($db);
    $money=new App\Services\MoneyService(new App\Models\Setting($db));
    $checkout=new App\Services\CheckoutService(new App\Services\CartService(new App\Services\ProductService(new App\Models\Product($db)),$cart,$money),new App\Services\AuthService($users),$users,$addresses,$zones,$money);
    return new App\Services\OrderService($db,$users,$cart,new App\Models\ProductVariant($db),$zones,$addresses,new App\Models\Order($db),new App\Models\OrderItem($db),new App\Models\Delivery($db),$checkout,$money);
};
App\Core\Session::start();
if(($argv[1]??'')==='worker') {
    $name=$argv[2]; if(!preg_match('/^tout_y_est_admin_orders_test_[a-f0-9]{16}$/D',$name)) throw new RuntimeException('Base refusée.');
    $db=$connect($name); $action=$argv[3]; $id=(int)$argv[4];
    App\Core\Session::set('user',['id'=>3,'role'=>'client']);
    if($action==='html-prepare') {
        $_SERVER['REQUEST_METHOD']='POST';$_SERVER['HTTP_ACCEPT']='text/html';
        $_POST=['commande'=>$id,'_token'=>App\Middleware\CsrfMiddleware::token()];
        register_shutdown_function(static function():void {echo json_encode(['status'=>http_response_code(),'flash'=>App\Core\Session::get('_admin_order_flash')]);});
        (new App\Controllers\Admin\OrderController($build($db),new App\Core\Request()))->prepare();exit;
    }
    try {
        $result=match($action) {
            'confirm'=>(new App\Services\PaymentService($db))->confirmCash(1,$id),
            'expire'=>['released'=>$orderService($db)->releaseReservation($id)],
            'cancel'=>$build($db)->cancel($id,'TEST annulation'),
            'ship'=>$build($db)->ship($id,1),
            default=>$build($db)->{$action}($id),
        };
        echo json_encode(['ok'=>true]+$result);
    } catch(DomainException $error) {echo json_encode(['ok'=>false,'code'=>$error->getCode()]);}
    exit;
}
$db=$connect($config['database']); $name='tout_y_est_admin_orders_test_'.bin2hex(random_bytes(8));
$assert=static function(bool $ok,string $message):void {if(!$ok)throw new RuntimeException($message);};
$reject=static function(callable $fn,int $code=409)use($assert):void {
    try{$fn();}catch(DomainException $error){$assert($error->getCode()===$code,'Code de refus '.$error->getCode().' attendu '.$code);return;}
    throw new RuntimeException('Action interdite acceptée.');
};
try {
    // Conserver la couverture des installations S1.14, sans migration implicite de la base réelle.
    $db->exec(str_replace('tout_y_est',$name,explode('-- BEGIN S1.15',file_get_contents($root.'/Database/schema.sql'),2)[0]));
    // S1.12 uniquement dans cette base jetable : ajout réel puis rejeu sans perte.
    $courierMigration=file_get_contents($root.'/Database/migrations/S1.12_delivery_courier.sql');
    $db->exec('ALTER TABLE livraison DROP COLUMN nom_livreur_snapshot');
    $db->exec($courierMigration);$db->exec($courierMigration);
    // S1.13 ajout et rejeu réels, exclusivement dans la base jetable.
    $identityMigration=file_get_contents($root.'/Database/migrations/S1.13_courier_identity.sql');
    $db->exec('ALTER TABLE livraison DROP INDEX uq_livraison_livreur_engage, DROP COLUMN id_livreur_engage');
    $db->exec('ALTER TABLE livraison DROP FOREIGN KEY fk_livraison_livreur');
    $db->exec('ALTER TABLE livraison DROP COLUMN id_livreur');$db->exec('DROP TABLE livreur');
    $db->exec($identityMigration);$db->exec($identityMigration);
    $db->exec("INSERT INTO livreur(id_livreur,nom,statut) VALUES(1,'TEST Livreur','actif'),(2,'TEST Inactif','inactif'),(3,'TEST Autre','actif')");
    $migration=file_get_contents($root.'/Database/migrations/S1.11_admin_order_actions.sql');
    $db->exec('DROP TABLE journal_commande'); $db->exec($migration); $db->exec($migration);
    $db->exec(file_get_contents($root.'/Database/migrations/S1.14_courier_dispatch.sql'));
    $db->exec("INSERT INTO utilisateur(id_utilisateur,nom,prenom,email,mot_de_passe,role,statut,email_verified_at) VALUES
        (1,'TEST','Client','client@example.invalid','unused','client','actif',NOW()),
        (2,'TEST','Autre','other@example.invalid','unused','client','actif',NOW()),
        (3,'TEST','Admin','admin@example.invalid','unused','admin','actif',NOW()),
        (4,'TEST','Inactive','inactive@example.invalid','unused','admin','inactif',NOW()),
        (5,'TEST','Demoted','demoted@example.invalid','unused','client','actif',NOW())");
    $db->exec("INSERT INTO categorie(id_categorie,nom,slug,statut) VALUES(1,'TEST','test','actif')");
    $db->exec("INSERT INTO produit(id_produit,id_categorie,nom,slug,description,statut) VALUES(1,1,'TEST snapshot','test','TEST','actif')");
    $db->exec("INSERT INTO variante_produit(id_variante,id_produit,sku,prix_reference,stock,statut) VALUES(1,1,'TEST-ADMIN',20,1000,'actif')");
    $db->exec("INSERT INTO zone_livraison(id_zone_livraison,nom,frais_reference,statut) VALUES(1,'TEST zone',5,'actif')");
    $db->exec('INSERT INTO panier(id_panier,id_utilisateur) VALUES(1,1)');
    App\Core\Session::set('user',['id'=>3,'role'=>'client']); // La BDD prime même sur un rôle session périmé.
    $service=$build($db); $payments=new App\Services\PaymentService($db);
    $make=static function(bool $confirm=true)use($db,$orderService,$payments):int {
        $db->exec('INSERT INTO ligne_panier(id_panier,id_variante,quantite) VALUES(1,1,2) ON DUPLICATE KEY UPDATE quantite=2');
        $draft=['address'=>['nom_destinataire'=>'TEST','prenom_destinataire'=>'Client','telephone'=>'+243812345678','commune'=>'TEST','adresse'=>'TEST adresse','id_zone_livraison'=>1]];
        $id=$orderService($db)->create(1,$draft,bin2hex(random_bytes(32)))['id'];
        if($confirm)$payments->confirmCash(1,$id);
        return $id;
    };
    $order=static fn(int $id):array=>(new App\Models\Order($db))->find($id);
    $payment=static fn(int $id):array=>(new App\Models\Payment($db))->forOrder($id)[0];
    $shipping=static fn(int $id):array=>(new App\Models\Delivery($db))->forOrder($id);
    $stock=static fn():int=>(int)$db->query('SELECT stock FROM variante_produit WHERE id_variante=1')->fetchColumn();
    // Les assertions historiques comptent les transitions ; CourierDispatchTest vérifie séparément chaque affectation.
    $events=static function(int $id)use($db):array {$q=$db->prepare("SELECT * FROM journal_commande WHERE id_commande=? AND action<>'assign' ORDER BY id_journal");$q->execute([$id]);return $q->fetchAll();};
    $allState=static fn(int $id):array=>[$order($id),$payment($id),$shipping($id),$stock(),$events($id)];
    $actionHtml=static function(int $id)use($service,$order,$payment,$shipping,$root,$db):string {
        $couriers=$service->couriersForAssignment($id);$row=$order($id);$actions=$service->availableActions($row,[$payment($id)],$shipping($id));$order=['number'=>$row['numero_commande'],'delivery'=>$shipping($id)];
        $items=(new App\Models\OrderItem($db))->forOrder($id);
        $escape=static fn($value):string=>htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        ob_start();require $root.'/App/views/admin/order-actions.php';return ob_get_clean();
    };
    $finish=static function(int $id)use($service):void {$service->prepare($id);$service->ship($id,1);$service->deliver($id);};
    // V1 manuel : mêmes transactions/journal, sans affectation ni dispatch de livreur.
    $notificationSender=new class implements App\Contracts\OrderNotificationEmailSender {public function sendOrderNotification(string $email,string $name,string $subject,string $body):bool{return true;}};
    $notificationOutbox=new App\Services\OrderNotificationOutbox($db,$notificationSender,'gerant@example.invalid');
    $manual=new App\Services\AdminOrderService($db,new App\Services\AdminAccessService(new App\Models\User($db)),new App\Services\MoneyService(new App\Models\Setting($db)),new App\Services\DeliveryWorkflowMode(App\Services\DeliveryWorkflowMode::MANUAL),$notificationOutbox);
    $manualId=$make();$manualInitial=$shipping($manualId);
    $manual->prepare($manualId);
    $assert($order($manualId)['statut']==='en_preparation'&&$shipping($manualId)['id_livreur']===null&&$shipping($manualId)['nom_livreur_snapshot']===null,'Mode manuel : prêt sans affectation automatique');
    $manualActions=$manual->availableActions($order($manualId),[$payment($manualId)],$shipping($manualId));
    $manualReader=new App\Services\AdminOrderReadService(new App\Services\AdminAccessService(new App\Models\User($db)),new App\Models\AdminOrderRead($db),new App\Models\OrderItem($db),new App\Models\Delivery($db),new App\Models\Payment($db),new App\Models\AdminOrderJournal($db),new App\Services\MoneyService(),null,$manual);
    $manualPreview=$manualReader->detail($order($manualId)['numero_commande']);
    $assert($manualPreview['manualDelivery']&&isset($manualPreview['actions']['ship'])&&$manualPreview['couriers']===[],'Interface de commande manuelle sans choix de livreur');
    $manualHtml=(static function(array $manualPreview,int $manualId,callable $order,callable $shipping,string $root):string {
        $escape=static fn($v):string=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');$row=$order($manualId);$order=['number'=>$row['numero_commande'],'delivery'=>$shipping($manualId)];$actions=$manualPreview['actions'];$couriers=$manualPreview['couriers'];$courierNotice=$manualPreview['courierNotice'];$manualDelivery=true;
        ob_start();require $root.'/App/views/admin/order-actions.php';return ob_get_clean();
    })($manualPreview,$manualId,$order,$shipping,$root);
    $assert(str_contains($manualHtml,'data-order-action="ship"')&&!str_contains($manualHtml,'name="id_livreur"'),'Formulaire de départ manuel sans champ livreur');
    $assert(isset($manualActions['ship'])&&!isset($manualActions['assign']),'Mode manuel : départ proposé sans action d’affectation');
    $manual->ship($manualId);
    $assert((int)$db->query("SELECT COUNT(*) FROM notification_outbox WHERE id_commande=$manualId AND evenement='delivery_started'")->fetchColumn()===1,'Départ manuel enregistre une notification client dans la même transaction');
    $assert($order($manualId)['statut']==='en_livraison'&&$payment($manualId)['statut']==='a_encaisser','Mode manuel : départ distinct du paiement');
    $manual->deliver($manualId);
    $assert((int)$db->query("SELECT COUNT(*) FROM notification_outbox WHERE id_commande=$manualId AND evenement='delivery_completed'")->fetchColumn()===1,'Livraison manuelle enregistre une notification client');
    $assert($order($manualId)['statut']==='livree'&&$payment($manualId)['statut']==='a_encaisser','Mode manuel : livraison ne marque pas payé');
    $assert(isset($manual->availableActions($order($manualId),[$payment($manualId)],$shipping($manualId))['collectCash']),'Mode manuel : encaissement disponible uniquement après livraison');
    $manualPaid=$manual->collectCash($manualId);$manualState=$allState($manualId);
    $assert($payment($manualId)['statut']==='paye'&&$manual->collectCash($manualId)['reused']&&$allState($manualId)===$manualState,'Mode manuel : encaissement idempotent, sans deuxième paiement');
    $assert($manualInitial['id_livreur']===null&&$shipping($manualId)['id_livreur']===null,'Mode manuel : aucun livreur écrit dans les snapshots');
    $preservedId=$make();$db->exec("UPDATE livraison SET id_livreur=1,nom_livreur_snapshot='TEST snapshot historique' WHERE id_commande=$preservedId");
    $manual->prepare($preservedId);$manual->ship($preservedId);$manual->deliver($preservedId);
    $assert($shipping($preservedId)['id_livreur']===1&&$shipping($preservedId)['nom_livreur_snapshot']==='TEST snapshot historique','Mode manuel : affectation/snapshot historique conservés');
    $reject(fn()=>$manual->assign($manualId,1,0),404);
    $manualAssignment=new App\Services\CourierAssignmentService($db,new App\Services\DeliveryWorkflowMode(App\Services\DeliveryWorkflowMode::MANUAL));
    $manualAssignment->dispatch(3);$reject(fn()=>$manualAssignment->assign($manualId,1,3,null),404);
    $manualQueued=$make();$manualTours=new App\Services\CourierTourService($db,new App\Services\DeliveryWorkflowMode(App\Services\DeliveryWorkflowMode::MANUAL));$manualTours->dispatch(3);
    $assert($order($manualQueued)['statut']==='confirmee'&&$shipping($manualQueued)['id_livreur']===null,'Mode manuel : dispatch automatique de tournée neutralisé');
    $adminCourierManual=new App\Services\AdminCourierService($db,new App\Services\AdminAccessService(new App\Models\User($db)),new App\Services\DeliveryWorkflowMode(App\Services\DeliveryWorkflowMode::MANUAL));
    $reject(fn()=>$adminCourierManual->listing(),404);
    $id=$make(); $initial=$allState($id);
    $html=$actionHtml($id);$assert(str_contains($html,'data-order-action="prepare"')&&str_contains($html,'data-order-action="cancel"')&&!str_contains($html,'data-order-action="ship"'),'UI confirmée');
    $reject(fn()=>$service->ship($id,1)); $reject(fn()=>$service->deliver($id)); $reject(fn()=>$service->collectCash($id));
    $assert($allState($id)===$initial,'Refus sans effet');
    $assert(!$service->prepare($id)['reused'],'Préparation'); $prepared=$allState($id);
    $assert($order($id)['statut']==='en_preparation' && $shipping($id)['date_preparation']!==null && $stock()===$initial[3],'Préparation sans stock');
    $assert($service->prepare($id)['reused'] && $allState($id)===$prepared,'Retry préparation sans date/journal supplémentaire');
    $html=$actionHtml($id);$assert(str_contains($html,'name="id_livreur"')&&str_contains($html,'data-order-action="ship"')&&!str_contains($html,'data-order-action="prepare"'),'UI préparation et affectation');
    $assert(array_keys($service->availableActions($order($id),[$payment($id)],$shipping($id)))===['ship','cancel'],'Actions préparation');
    $reader=new App\Services\AdminOrderReadService(new App\Services\AdminAccessService(new App\Models\User($db)),new App\Models\AdminOrderRead($db),new App\Models\OrderItem($db),new App\Models\Delivery($db),new App\Models\Payment($db),new App\Models\AdminOrderJournal($db),new App\Services\MoneyService(),null,$service);
    $preview=$reader->detail($order($id)['numero_commande']);
    $courierIds=array_map('intval',array_column($preview['couriers'],'id_livreur'));sort($courierIds);
    $assert(isset($preview['actions']['ship'])&&$courierIds===[1,3],'Sélection : uniquement livreurs actifs');
    $db->exec("UPDATE livreur SET statut='inactif' WHERE id_livreur IN (1,3)");
    $preview=$reader->detail($order($id)['numero_commande']);$assert(!isset($preview['actions']['ship'])&&$preview['courierNotice']!==null,'Pas de bouton mort sans livreur actif');
    $db->exec("UPDATE livreur SET statut='actif' WHERE id_livreur IN (1,3)");
    foreach([0,-1,2,999999] as $invalid)$reject(fn()=>$service->ship($id,$invalid),422);
    $assert($allState($id)===$prepared,'Livreur invalide : aucune mutation');
    $service->ship($id,1); $shipped=$allState($id);
    $html=$actionHtml($id);$assert(str_contains($html,'data-order-action="deliver"')&&!str_contains($html,'data-order-action="cancel"'),'UI en livraison');
    $assert($shipping($id)['nom_livreur_snapshot']==='TEST Livreur','Livreur enregistré');
    $assert((int)$shipping($id)['id_livreur']===1,'Relation persistante vers le livreur');
    try{$db->exec('DELETE FROM livreur WHERE id_livreur=1');throw new RuntimeException('Livreur assigné supprimé');}catch(PDOException $e){$assert((int)$e->errorInfo[1]===1451,'FK livreur RESTRICT');}
    $shipLog=$events($id)[1];$assert(json_decode($shipLog['donnees_complementaires'],true)['livreur']==='TEST Livreur'&&(int)$shipLog['id_administrateur']===3,'Livreur distinct de l’acteur');
    $reject(fn()=>$service->ship($id,3));
    $assert($order($id)['statut']==='en_livraison' && $shipping($id)['date_expedition']!==null,'Expédition');
    $reject(fn()=>$service->prepare($id)); $reject(fn()=>$service->cancel($id,'TEST annulation'));
    $assert($service->ship($id,1)['reused'] && $allState($id)===$shipped,'Retry expédition');
    $db->exec("UPDATE livreur SET nom='TEST Nom modifié',statut='inactif' WHERE id_livreur=1");
    $assert($service->ship($id,1)['reused']&&$allState($id)===$shipped,'Retry identité désactivée/renommée : snapshot intact');
    $db->exec("UPDATE livreur SET nom='TEST Livreur',statut='actif' WHERE id_livreur=1");
    $service->deliver($id); $delivered=$allState($id);
    $assert($order($id)['statut']==='livree' && $payment($id)['statut']==='a_encaisser' && $shipping($id)['date_livraison']!==null && $stock()===$initial[3],'Livrée ne signifie pas payée');
    $assert($shipping($id)['nom_livreur_snapshot']==='TEST Livreur'&&json_decode($events($id)[2]['donnees_complementaires'],true)['livreur']==='TEST Livreur','Livreur conservé après livraison');
    $assert(isset($service->availableActions($order($id),[$payment($id)],$shipping($id))['collectCash']),'Encaissement seul après livraison');
    $html=$actionHtml($id);$assert(str_contains($html,'data-order-action="collectCash"')&&!str_contains($html,'name="montant"'),'UI encaissement sans montant client');
    $assert($service->deliver($id)['reused'] && $allState($id)===$delivered,'Retry livraison');
    $reject(fn()=>$service->cancel($id,'TEST annulation'));
    // Le taux actuel et la désactivation du cash n'altèrent pas les commandes historiques.
    $db->exec("UPDATE parametre SET valeur='{\"reference\":\"USD\",\"alternative\":\"CDF\",\"usd_cdf_rate\":\"9999\"}' WHERE cle='monetary_config'");
    $db->exec("UPDATE mode_paiement SET statut='inactif'");
    $service->collectCash($id); $paid=$allState($id);
    $assert($order($id)['statut']==='livree' && $payment($id)['statut']==='paye' && $payment($id)['montant_reglement']==='45.00' && $payment($id)['devise_reglement']==='USD' && $payment($id)['date_paiement']!==null,'Encaissement USD historique');
    $assert($service->collectCash($id)['reused'] && $allState($id)===$paid,'Encaissement unique');
    $assert($service->availableActions($order($id),[$payment($id)],$shipping($id))===[],'Aucune action après encaissement');
    $assert(!str_contains($actionHtml($id),'data-order-action="'),'Aucune action UI après encaissement');
    $assert($service->deliver($id)['reused'] && $allState($id)===$paid,'Livraison déjà faite après encaissement');
    $reject(fn()=>$service->cancel($id,'TEST annulation'));
    $assert(count((new App\Models\Payment($db))->forOrder($id))===1 && $stock()===$initial[3],'Paiement unique, stock engagé');
    foreach(['numero_commande','sous_total','frais_livraison','total','devise_reference','taux_usd_cdf','cle_idempotence'] as $key)$assert($initial[0][$key]===$order($id)[$key],'Snapshot préservé : '.$key);
    $log=$events($id); $before=json_decode($log[0]['ancien_etat'],true);$after=json_decode($log[0]['nouvel_etat'],true);
    $assert(count($log)===4 && $before['commande']==='confirmee' && $after['commande']==='en_preparation' && (int)$log[0]['id_administrateur']===3,'Journal acteur/états');
    $data=json_decode($log[3]['donnees_complementaires'],true);
    $assert($data['devise']==='USD' && $data['montant']==='45.00' && $data['taux_usd_cdf']==='2450.0000' && (int)$log[3]['id_paiement']===(int)$payment($id)['id_paiement'],'Journal financier historique');
    $assert($payments->confirmCash(1,$id)['reused'] && $payments->confirmedForUser(1,$id)['order']['statut']==='livree','Anciennes requêtes cash restent sans double effet');
    $history=new App\Services\CustomerOrderService(new App\Models\Order($db),new App\Models\OrderItem($db),new App\Models\Delivery($db),new App\Services\MoneyService());
    $assert($history->detail(1,$id)['order']['paymentStatus']==='Payé','Historique client compatible');
    $db->exec("UPDATE mode_paiement SET statut='actif'");
    $db->exec("UPDATE parametre SET valeur='{\"reference\":\"USD\",\"alternative\":\"CDF\",\"usd_cdf_rate\":\"2450\"}' WHERE cle='monetary_config'");
    $cdf=$make(); $db->exec("UPDATE commande SET devise_paiement='CDF',total_paiement=110250 WHERE id_commande=$cdf");
    $db->exec("UPDATE parametre SET valeur='{\"reference\":\"USD\",\"alternative\":\"CDF\",\"usd_cdf_rate\":\"9999\"}' WHERE cle='monetary_config'");
    $finish($cdf);$service->collectCash($cdf);
    $assert($payment($cdf)['devise_reglement']==='CDF' && $payment($cdf)['montant_reglement']==='110250.00' && $order($cdf)['total']==='45.00','CDF en francs entiers au taux snapshot');
    $inactiveMode=$make();$db->exec("UPDATE mode_paiement SET statut='inactif'");
    $finish($inactiveMode);$service->collectCash($inactiveMode);
    $assert($payment($inactiveMode)['statut']==='paye','Ancien cash gérable même après désactivation du mode');
    $db->exec("UPDATE mode_paiement SET statut='actif'");
    $badMoney=$make();$finish($badMoney);$before=$allState($badMoney);
    $db->exec("UPDATE paiement SET taux_usd_cdf=1 WHERE id_commande=$badMoney");
    $reject(fn()=>$service->collectCash($badMoney));
    $assert($payment($badMoney)['statut']==='a_encaisser' && count($events($badMoney))===3,'Snapshot financier incohérent refusé');
    foreach([false,true] as $prep) {
        $cancel=$make(); if($prep)$service->prepare($cancel); $reserved=$stock();
        $reject(fn()=>$service->cancel($cancel,''),422); $reject(fn()=>$service->cancel($cancel,str_repeat('x',501)),422);
        $service->cancel($cancel,'TEST annulation'); $cancelled=$allState($cancel);
        $assert($order($cancel)['statut']==='annulee' && $payment($cancel)['statut']==='annule' && $shipping($cancel)['statut']==='annulee' && $order($cancel)['stock_restitue_at']!==null && $stock()===$reserved+2,'Annulation et restitution');
        $assert($service->cancel($cancel,'TEST annulation')['reused'] && $allState($cancel)===$cancelled,'Retry annulation');
        $assert(json_decode(end($cancelled[4])['donnees_complementaires'],true)['motif']==='TEST annulation','Motif conservé');
        $reject(fn()=>$service->cancel($cancel,'Autre motif')); $reject(fn()=>$service->collectCash($cancel));
        $assert(!$payments->cancelCash($cancel) && $stock()===$reserved+2,'Entrée annulation existante conservée');
    }
    $bad=$make();$db->exec("UPDATE livraison SET date_expedition=NOW() WHERE id_commande=$bad");$reject(fn()=>$service->prepare($bad));
    $restored=$make();$db->exec("UPDATE commande SET stock_restitue_at=NOW() WHERE id_commande=$restored");
    $reject(fn()=>$service->prepare($restored));$reject(fn()=>$service->cancel($restored,'TEST annulation'));
    $duplicate=$make();(new App\Models\Payment($db))->createCash($order($duplicate),(int)$payment($duplicate)['id_mode_paiement']);
    $reject(fn()=>$service->prepare($duplicate));$assert($events($duplicate)===[],'Plusieurs paiements ambigus refusés');
    $pending=$make(false);$reject(fn()=>$service->prepare($pending));
    $db->exec("UPDATE commande SET reservation_expire_at=DATE_SUB(NOW(),INTERVAL 1 MINUTE) WHERE id_commande=$pending");
    $orderService($db)->releaseReservation($pending);$reject(fn()=>$service->prepare($pending));
    // Toute panne du journal annule aussi les dates, le paiement et la restitution.
    foreach(['prepare','ship','deliver','cancel','collectCash'] as $action) {
        $rollback=$make();
        if(in_array($action,['ship','deliver'],true))$service->prepare($rollback);
        if($action==='deliver')$service->ship($rollback,1);
        if($action==='collectCash')$finish($rollback);
        $before=$allState($rollback);
        $db->exec("CREATE TRIGGER fail_admin_journal BEFORE INSERT ON journal_commande FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='TEST journal failure'");
        try {
            if($action==='cancel')$service->cancel($rollback,'TEST annulation');elseif($action==='ship')$service->ship($rollback,1);else $service->{$action}($rollback);
            throw new RuntimeException('Erreur journal attendue.');
        } catch(PDOException) {} finally {$db->exec('DROP TRIGGER fail_admin_journal');}
        $assert($allState($rollback)===$before && !$db->inTransaction(),'Rollback complet : '.$action);
        // Ces fixtures ne doivent pas monopoliser le seul livreur utilisé par les scénarios suivants.
        if($order($rollback)['statut']==='en_livraison')$service->deliver($rollback);
        elseif(in_array($order($rollback)['statut'],['confirmee','en_preparation'],true))$service->cancel($rollback,'TEST nettoyage fixture');
    }
    // Le contrôleur et le service contrôlent chacun l'acteur réel, jamais les champs clients.
    $controller=new App\Controllers\Admin\OrderController($service,new App\Core\Request());
    $api=static function(int $actor,string $action,int $id,array $extra=[],string $method='POST')use($controller):array {
        App\Core\Session::set('user',['id'=>$actor,'role'=>'admin']); $_SERVER['REQUEST_METHOD']=$method;
        $_POST=array_replace(['commande'=>$id,'_token'=>App\Middleware\CsrfMiddleware::token()],$extra);
        ob_start();$controller->{$action}();$json=json_decode(ob_get_clean(),true,512,JSON_THROW_ON_ERROR);return [http_response_code(),$json];
    };
    $secure=$make();
    foreach([0=>401,2=>403,4=>403,5=>403,99999=>403] as $actor=>$status)$assert($api($actor,'prepare',$secure)[0]===$status,'Accès '.$actor);
    $assert($api(3,'prepare',$secure,['_token'=>'invalid'])[0]===419,'CSRF');
    $assert($api(3,'prepare',$secure,[],'GET')[0]===405,'GET interdit');
    foreach(['user_id','admin_id','statut','montant','devise','id_utilisateur','etat_paiement'] as $field)$assert($api(3,'prepare',$secure,[$field=>'1'])[0]===422,'Champ client interdit : '.$field);
    $assert($api(3,'prepare',0)[0]===422 && $api(3,'prepare',999999)[0]===404,'ID validé');
    $db->exec("UPDATE utilisateur SET role='client' WHERE id_utilisateur=3");$assert($api(3,'prepare',$secure)[0]===403,'Révocation BDD immédiate');
    $db->exec("UPDATE utilisateur SET role='admin' WHERE id_utilisateur=3");
    $assert($api(3,'prepare',$secure)[0]===200 && $api(3,'prepare',$secure)[1]['reused'],'API + retry');
    $assert($api(3,'ship',$secure,[])[0]===422&&$api(3,'ship',$secure,['id_livreur'=>2])[0]===422,'Livreur absent/inactif refusé API');
    $assert($api(3,'ship',$secure,['livreur'=>'Nom imposé'])[0]===422,'Nom libre non accepté');
    $assert($api(3,'cancel',$secure,['motif'=>'TEST annulation'])[0]===200,'API annulation');
    $manualController=new App\Controllers\Admin\OrderController($manual,new App\Core\Request());
    $manualApi=static function(string $action,int $id,array $extra=[])use($manualController):array {
        App\Core\Session::set('user',['id'=>3,'role'=>'admin']);$_SERVER['REQUEST_METHOD']='POST';$_SERVER['HTTP_ACCEPT']='application/json';
        $_POST=array_replace(['commande'=>$id,'_token'=>App\Middleware\CsrfMiddleware::token()],$extra);
        ob_start();$manualController->{$action}();$json=json_decode(ob_get_clean(),true,512,JSON_THROW_ON_ERROR);return [http_response_code(),$json];
    };
    $manualHttp=$make();
    $assert($manualApi('prepare',$manualHttp)[0]===200,'Route Admin directe : préparation manuelle autorisée');
    $assert($manualApi('ship',$manualHttp,['id_livreur'=>1])[0]===422,'Route Admin manuelle : paramètre livreur interdit');
    $assert($manualApi('ship',$manualHttp)[0]===200&&$payment($manualHttp)['statut']==='a_encaisser','Route Admin directe : départ manuel sans encaissement');
    $assert((int)$db->query("SELECT COUNT(*) FROM notification_outbox WHERE id_commande=$manualHttp AND evenement='delivery_started'")->fetchColumn()===1,'Route Admin manuelle : notification de départ en Outbox');
    $assert($manualApi('deliver',$manualHttp)[0]===200&&$payment($manualHttp)['statut']==='a_encaisser','Route Admin directe : livraison ne paie pas');
    $assert($manualApi('collectCash',$manualHttp)[0]===200&&$payment($manualHttp)['statut']==='paye','Route Admin directe : encaissement distinct et contrôlé');
    $prg=$make();$reserved=$stock();
    $process=proc_open([PHP_BINARY,__FILE__,'worker',$name,'html-prepare',(string)$prg],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    fclose($pipes[0]);$output=stream_get_contents($pipes[1]);$error=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);
    $assert(proc_close($process)===0,$error);$prgResult=json_decode($output,true,512,JSON_THROW_ON_ERROR);
    $assert($prgResult['status']===303&&$prgResult['flash']['reference']===$order($prg)['numero_commande']&&$order($prg)['statut']==='en_preparation'&&$stock()===$reserved,'POST HTML puis redirection GET et message serveur');
    $service->cancel($prg,'TEST nettoyage PRG');
    // Deux processus PHP distincts entrent en concurrence sur le même verrou de commande.
    $race=static function(int $id,array $actions)use($db,$name,$assert):array {
        $db->beginTransaction(); (new App\Models\Order($db))->find($id,true); $workers=[];
        foreach($actions as $action){$p=proc_open([PHP_BINARY,__FILE__,'worker',$name,$action,(string)$id],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);fclose($pipes[0]);$workers[]=[$p,$pipes];}
        usleep(200000);$db->commit();$results=[];
        foreach($workers as [$p,$pipes]){$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$assert(proc_close($p)===0,$err);$results[]=json_decode($out,true,512,JSON_THROW_ON_ERROR);}
        return $results;
    };
    $double=$make();$results=$race($double,['prepare','prepare']);
    $assert($results[0]['ok'] && $results[1]['ok'] && $results[0]['reused']!==$results[1]['reused'] && count($events($double))===1,'Préparation concurrente unique');
    $service->ship($double,1);$service->deliver($double);$results=$race($double,['collectCash','collectCash']);
    $assert($results[0]['ok'] && $results[1]['ok'] && count($events($double))===4 && count((new App\Models\Payment($db))->forOrder($double))===1,'Encaissement concurrent unique');
    $collectRace=$make();$finish($collectRace);$reserved=$stock();$results=$race($collectRace,['collectCash','cancel']);
    $assert($payment($collectRace)['statut']==='paye' && !$results[1]['ok'] && $stock()===$reserved,'Encaissement/annulation : aucune restitution après livraison');
    $opposite=$make();$service->prepare($opposite);$reserved=$stock();$results=$race($opposite,['ship','cancel']);
    $assert(count(array_filter($results,fn($r)=>$r['ok']))===1,'Expédition/annulation : un seul gagnant');
    $assert($stock()===$reserved+($order($opposite)['statut']==='annulee'?2:0),'Stock collision');
    $doubleCancel=$make();$reserved=$stock();$results=$race($doubleCancel,['cancel','cancel']);
    $assert($results[0]['ok'] && $results[1]['ok'] && $stock()===$reserved+2 && count($events($doubleCancel))===1,'Double annulation concurrente');
    $cashRace=$make(false);$reserved=$stock();$race($cashRace,['confirm','prepare']);
    $assert(in_array($order($cashRace)['statut'],['confirmee','en_preparation'],true) && $stock()===$reserved && count((new App\Models\Payment($db))->forOrder($cashRace))===1,'Collision confirmation cash/Admin');
    $expiry=$make(false);$db->exec("UPDATE commande SET reservation_expire_at=DATE_SUB(NOW(),INTERVAL 1 MINUTE) WHERE id_commande=$expiry");$reserved=$stock();$race($expiry,['expire','prepare']);
    $assert($order($expiry)['statut']==='expiree' && $stock()===$reserved+2 && $events($expiry)===[],'Collision expiration/Admin');
    $count=(int)$db->query('SELECT COUNT(*) FROM journal_commande')->fetchColumn();$db->exec($migration);
    $assert((int)$db->query('SELECT COUNT(*) FROM journal_commande')->fetchColumn()===$count,'Migration rejouable sans perte');
    $routes=file_get_contents($root.'/Routes/web.php');
    foreach(['preparer','mettre-en-livraison','livrer','encaisser-cash','annuler','cloturer-non-livree'] as $path)$assert(str_contains($routes,'/api/admin/commandes/'.$path),'Route explicite '.$path);
    echo "ADMIN_ORDER_ACTIONS_OK (droits BDD, CSRF, transitions, USD/CDF historique, annulation unique, journal atomique, rollback, concurrence, compatibilité).\n";
} finally {
    if($db->inTransaction())$db->rollBack();
    if(!preg_match('/^tout_y_est_admin_orders_test_[a-f0-9]{16}$/D',$name))throw new RuntimeException('Nettoyage refusé.');
    $db->exec('USE `'.$config['database'].'`');$db->exec('DROP DATABASE IF EXISTS `'.$name.'`');
}
