<?php
declare(strict_types=1);

// Toutes les mutations restent dans une base jetable locale.
$root=dirname(__DIR__,2);require_once $root.'/vendor/autoload.php';
spl_autoload_register(static function(string $class)use($root):void{if(!str_starts_with($class,'App\\'))return;$parts=explode('\\',substr($class,4));$parts[0]=strtolower($parts[0]);$file=$root.'/App/'.implode('/',$parts).'.php';if(is_file($file))require_once $file;});
$config=require $root.'/Config/database.php';
if(!in_array($config['host'],['localhost','127.0.0.1','::1'],true))throw new RuntimeException('Serveur local requis.');
$connect=static fn(string $name):PDO=>new PDO('mysql:host='.$config['host'].';port='.$config['port'].';dbname='.$name.';charset=utf8mb4',$config['username'],$config['password'],$config['options']);
$name='tout_y_est_cancel_v1_test_'.bin2hex(random_bytes(8));$server=$connect($config['database']);
if(($argv[1]??'')==='cleanup'){
    $cleaned=0;
    foreach($server->query("SELECT SCHEMA_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME LIKE 'tout_y_est_cancel_v1_test_%'")->fetchAll(PDO::FETCH_COLUMN) as $leftover){
        if(!preg_match('/^tout_y_est_cancel_v1_test_[a-f0-9]{16}$/D',(string)$leftover))throw new RuntimeException('Nettoyage refusé.');
        $server->exec('DROP DATABASE `'.$leftover.'`');$cleaned++;
    }
    echo "ORDER_CANCELLATION_TEST_DB_CLEANED count={$cleaned}\n";exit;
}
$assert=static function(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);};
$reject=static function(callable $fn,int $code)use($assert):void{try{$fn();}catch(DomainException $error){$assert($error->getCode()===$code,'Code '.$error->getCode().' attendu '.$code);return;}throw new RuntimeException('Transition interdite acceptée.');};
try{
    App\Core\Session::start();
    $base=explode('-- BEGIN S1.15',file_get_contents($root.'/Database/schema.sql'),2)[0];
    $server->exec(str_replace('tout_y_est',$name,$base));$db=$connect($name);
    $db->exec(file_get_contents($root.'/Database/migrations/S1.15_courier_tours.sql'));
    // Reproduit une installation V1 Outbox qui ne connaissait pas encore order_cancelled.
    $db->exec("ALTER TABLE notification_outbox DROP CONSTRAINT IF EXISTS chk_notification_event, ADD CONSTRAINT chk_notification_event CHECK (evenement IN ('order_confirmed','delivery_started','delivery_completed'))");
    $db->exec("ALTER TABLE notification_outbox DROP CONSTRAINT IF EXISTS chk_notification_status, ADD CONSTRAINT chk_notification_status CHECK (statut IN ('pending','processing','sent','failed'))");
    $migration=file_get_contents($root.'/Database/migrations/V1_order_cancellation.sql');$db->exec($migration);$db->exec($migration);
    $constraint=$db->query("SELECT CHECK_CLAUSE FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='notification_outbox' AND CONSTRAINT_NAME='chk_notification_event'")->fetchColumn();
    $statusMigration=file_get_contents($root.'/Database/migrations/V1_notification_outbox_cancellation_status.sql');$db->exec($statusMigration);$db->exec($statusMigration);
    $statusConstraint=$db->query("SELECT CHECK_CLAUSE FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='notification_outbox' AND CONSTRAINT_NAME='chk_notification_status'")->fetchColumn();
    $assert(is_string($statusConstraint)&&str_contains($statusConstraint,'cancelled'),'Migration de neutralisation Outbox rejouable');
    $assert(is_string($constraint)&&str_contains($constraint,'order_cancelled')&&!str_contains($constraint,'c_req_'),'Migration Outbox rejouable et limitée aux événements effectifs');
    $db->exec("INSERT INTO utilisateur(id_utilisateur,nom,prenom,email,mot_de_passe,role,statut,email_verified_at) VALUES
        (1,'TEST','Client','client@example.invalid','unused','client','actif',NOW()),
        (2,'TEST','Autre','autre@example.invalid','unused','client','actif',NOW()),
        (3,'TEST','Gérant','manager@example.invalid','unused','admin','actif',NOW())");
    $db->exec("INSERT INTO categorie(id_categorie,nom,slug,statut) VALUES(1,'TEST','test','actif');
        INSERT INTO produit(id_produit,id_categorie,nom,slug,description,statut) VALUES(1,1,'Montre test','montre-test','Test','actif');
        INSERT INTO variante_produit(id_variante,id_produit,sku,prix_reference,devise_reference,stock,statut) VALUES(1,1,'CANCEL-A',10,'USD',40,'actif'),(2,1,'CANCEL-B',10,'USD',40,'actif');
        INSERT INTO zone_livraison(id_zone_livraison,nom,frais_reference,statut,devise_reference) VALUES(1,'Zone test',5,'actif','USD')");
    $method=(int)$db->query("SELECT id_mode_paiement FROM mode_paiement WHERE nom='Espèces à la livraison'")->fetchColumn();
    $sender=new class implements App\Contracts\OrderNotificationEmailSender{public array $calls=[];public bool $result=true;public ?Closure $duringSend=null;public function sendOrderNotification(string $email,string $name,string $subject,string $body):bool{$this->calls[]=$email;if($this->duringSend!==null)($this->duringSend)();return $this->result;}};
    $outbox=new App\Services\OrderNotificationOutbox($db,$sender,'manager@example.invalid');
    $customer=new App\Services\CustomerCancellationService($db,$outbox);
    $create=static function(string $status='confirmee',string $deliveryStatus='en_attente',array $lines=[[1,2]],string $paid='a_encaisser')use($db,$method):int{
        $number='TYE-'.str_pad((string)((int)$db->query('SELECT COUNT(*)+1 FROM commande')->fetchColumn()),3,'0',STR_PAD_LEFT);
        $q=$db->prepare('INSERT INTO commande(id_utilisateur,numero_commande,statut,sous_total,frais_livraison,total,devise_reference,devise_paiement,taux_usd_cdf,total_paiement) VALUES(1,?,?,20,5,25,\'USD\',\'USD\',2450,25)');$q->execute([$number,$status]);$id=(int)$db->lastInsertId();
        foreach($lines as [$variant,$quantity]){$q=$db->prepare('INSERT INTO ligne_commande(id_commande,id_produit,id_variante,nom_produit_snapshot,sku_snapshot,description_variante_snapshot,quantite,prix_unitaire_applique,total_ligne) VALUES(?,1,?,?,?,\'Version test\',?,10,?)');$q->execute([$id,$variant,'Montre test','CANCEL-'.($variant===1?'A':'B'),$quantity,10*$quantity]);}
        $q=$db->prepare('INSERT INTO paiement(id_commande,id_mode_paiement,montant,statut,taux_usd_cdf,date_paiement) VALUES(?,?,25,?,2450,?)');$q->execute([$id,$method,$paid,$paid==='paye'?date('Y-m-d H:i:s'):null]);
        $preparation=in_array($deliveryStatus,['en_preparation','en_livraison','livree'],true)?'NOW()':'NULL';$expedition=in_array($deliveryStatus,['en_livraison','livree'],true)?'NOW()':'NULL';$livree=$deliveryStatus==='livree'?'NOW()':'NULL';
        $q=$db->prepare("INSERT INTO livraison(id_commande,id_zone_livraison,nom_destinataire_snapshot,prenom_destinataire_snapshot,telephone_snapshot,commune_snapshot,adresse_snapshot,nom_zone_snapshot,frais_snapshot,statut,date_preparation,date_expedition,date_livraison) VALUES(?,1,'TEST','Client','+243800000000','Test','Adresse test','Zone test',5,?,$preparation,$expedition,$livree)");$q->execute([$id,$deliveryStatus]);return $id;
    };
    $state=static function(int $id)use($db):array{$q=$db->prepare('SELECT c.statut, c.stock_restitue_at, p.statut AS paiement, p.date_paiement, l.statut AS livraison, l.date_expedition, l.date_livraison FROM commande c JOIN paiement p USING(id_commande) JOIN livraison l USING(id_commande) WHERE c.id_commande=?');$q->execute([$id]);return $q->fetch(PDO::FETCH_ASSOC);};
    $stock=static fn(int $variant):int=>(int)$db->query('SELECT stock FROM variante_produit WHERE id_variante='.$variant)->fetchColumn();
    $countEvents=static fn(int $id,string $event):int=>(int)$db->query("SELECT COUNT(*) FROM notification_outbox WHERE id_commande=$id AND evenement=".$db->quote($event))->fetchColumn();

    // Contrôleur client : CSRF/confirmation requis, puis annulation atomique et motif historique.
    App\Core\Session::set('user',['id'=>1]);$_SERVER['REQUEST_METHOD']='POST';
    $direct=$create();$before=$stock(1);$controller=new App\Controllers\CustomerCancellationController($customer,new App\Core\Request());
    $_POST=['commande'=>$direct,'motif'=>'Motif direct','confirmation'=>'yes','_token'=>'invalide'];ob_start();$controller->cancel();ob_end_clean();
    $assert(http_response_code()===419&&$state($direct)['statut']==='confirmee'&&$stock(1)===$before,'CSRF client bloque toute mutation');
    $_POST=['commande'=>$direct,'motif'=>'Motif direct','confirmation'=>'no','_token'=>App\Middleware\CsrfMiddleware::token()];ob_start();$controller->cancel();ob_end_clean();
    $assert(http_response_code()===422&&$state($direct)['statut']==='confirmee','Confirmation explicite obligatoire');
    $reject(fn()=>$customer->cancel(2,$direct,'Motif direct'),404);$reject(fn()=>$customer->cancel(1,$direct,''),422);
    $db->beginTransaction();$outbox->enqueueOrderConfirmed($direct);$outbox->enqueueDeliveryStarted($direct);$db->commit();
    $db->exec("UPDATE notification_outbox SET statut='sent',envoye_at=NOW() WHERE id_commande=$direct AND evenement='order_confirmed' AND destinataire_role='client'");
    $customer->cancel(1,$direct,'Motif direct');
    $s=$state($direct);$assert($s['statut']==='annulee'&&$s['paiement']==='annule'&&$s['date_paiement']===null&&$s['livraison']==='annulee'&&$s['stock_restitue_at']!==null&&$stock(1)===$before+2,'Confirmation client : stock/paiement/livraison transactionnels');
    $journal=(new App\Models\AdminOrderJournal($db))->findAction($direct,'cancel');$assert($journal['type_acteur']==='client'&&(int)$journal['id_acteur']===1&&json_decode($journal['donnees_complementaires'],true)['motif']==='Motif direct','Acteur client et motif historisés');
    $detail=(new App\Services\CustomerOrderService(new App\Models\Order($db),new App\Models\OrderItem($db),new App\Models\Delivery($db),new App\Services\MoneyService(),null,null,new App\Models\AdminOrderJournal($db)))->detail(1,$direct);
    $assert($detail['order']['status']==='Annulée'&&$detail['order']['cancellationReason']==='Motif direct','Statut annulé et motif visibles dans le détail client');
    $assert($countEvents($direct,'order_cancelled')===2&&$sender->calls===[],'Deux intentions Outbox transactionnelles, aucun SMTP');
    $eventRows=$db->prepare('SELECT evenement,destinataire_role,statut FROM notification_outbox WHERE id_commande=?');$eventRows->execute([$direct]);$eventStates=[];foreach($eventRows->fetchAll(PDO::FETCH_ASSOC) as $row)$eventStates[$row['evenement'].':'.$row['destinataire_role']]=$row['statut'];
    $assert(($eventStates['order_confirmed:client']??null)==='sent'&&($eventStates['order_confirmed:gerant']??null)==='cancelled'&&($eventStates['delivery_started:client']??null)==='cancelled'&&($eventStates['order_cancelled:client']??null)==='pending'&&($eventStates['order_cancelled:gerant']??null)==='pending','Annulation conserve les messages envoyes, neutralise les confirmations/departs en attente et conserve les notifications order_cancelled');
    // Simulate legacy pending rows left behind by an earlier cancellation implementation.
    $db->exec("UPDATE notification_outbox SET statut='sent',envoye_at=NOW() WHERE id_commande=$direct AND evenement='order_cancelled'");
    $db->exec("UPDATE notification_outbox SET statut='pending' WHERE id_commande=$direct AND evenement IN ('order_confirmed','delivery_started') AND statut='cancelled'");
    $processed=$outbox->processBatch(1);
    $assert($processed===['sent'=>0,'retry'=>0,'failed'=>0]&&$sender->calls===[]&&$countEvents($direct,'order_confirmed')===2
        &&(int)$db->query("SELECT COUNT(*) FROM notification_outbox WHERE id_commande=$direct AND evenement IN ('order_confirmed','delivery_started') AND statut='cancelled'")->fetchColumn()===2,
        'Le worker neutralise les notifications obsolètes historiques sans les supprimer ni les envoyer');
    $reject(fn()=>$customer->cancel(1,$direct,'Motif direct'),409);$assert($stock(1)===$before+2&&$countEvents($direct,'order_cancelled')===2,'Retry ne restitue ni ne notifie deux fois');
    $racing=$create();$db->beginTransaction();$outbox->enqueueOrderConfirmed($racing);$outbox->enqueueDeliveryStarted($racing);$db->commit();
    $sender->calls=[];$sender->result=false;$sender->duringSend=static fn()=>$customer->cancel(1,$racing,'Annulation concurrente');
    $processed=$outbox->processBatch(1);$sender->duringSend=null;$sender->result=true;
    $racingRows=$db->prepare('SELECT evenement,destinataire_role,statut FROM notification_outbox WHERE id_commande=?');$racingRows->execute([$racing]);$racingStates=[];foreach($racingRows->fetchAll(PDO::FETCH_ASSOC) as $row)$racingStates[$row['evenement'].':'.$row['destinataire_role']]=$row['statut'];
    $assert($processed===['sent'=>0,'retry'=>0,'failed'=>0]&&$racingStates['order_confirmed:client']==='cancelled'&&$racingStates['order_confirmed:gerant']==='cancelled'
        &&$racingStates['delivery_started:client']==='cancelled'&&$racingStates['order_cancelled:client']==='pending'&&$racingStates['order_cancelled:gerant']==='pending',
        'Une annulation pendant un envoi en échec neutralise le bail sans reprise et conserve les deux notifications d’annulation');
    $prepared=$create('en_preparation','en_preparation');$before=$stock(1);$customer->cancel(1,$prepared,'Changement avant départ');
    $assert($state($prepared)['statut']==='annulee'&&$stock(1)===$before+2,'Annulation client possible en préparation avant expédition');
    $inTransit=$create('en_livraison','en_livraison');$before=$stock(1);$reject(fn()=>$customer->cancel(1,$inTransit,'Refus'),409);
    $assert($state($inTransit)['statut']==='en_livraison'&&$stock(1)===$before&&$countEvents($inTransit,'order_cancelled')===0,'Commande en livraison : annulation client interdite, aucune mutation');

    // Clôture Admin après retour physique : décision obligatoire pour chaque ligne.
    $admin=new App\Services\AdminOrderService($db,new App\Services\AdminAccessService(new App\Models\User($db)),new App\Services\MoneyService(new App\Models\Setting($db)),new App\Services\DeliveryWorkflowMode(App\Services\DeliveryWorkflowMode::MANUAL),$outbox);
    App\Core\Session::set('user',['id'=>3,'role'=>'admin']);
    $adminCancel=$create();$admin->cancel($adminCancel,'Annulation communiquée par WhatsApp');
    $assert($state($adminCancel)['statut']==='annulee'&&$countEvents($adminCancel,'order_cancelled')===2,'Annulation Admin existante notifie aussi client et gérant');
    $returned=$create('en_livraison','en_livraison',[[1,2],[2,3]]);$items=(new App\Models\OrderItem($db))->forOrder($returned);$ids=array_map(static fn(array $line):int=>(int)$line['id_ligne_commande'],$items);$one=$stock(1);$two=$stock(2);
    $actions=$admin->availableActions((new App\Models\Order($db))->find($returned),(new App\Models\Payment($db))->forOrder($returned),(new App\Models\Delivery($db))->forOrder($returned));
    $assert(isset($actions['closeUndelivered'])&&!isset($actions['cancel']),'Après départ, seule la clôture non livrée est proposée');
    $adminController=new App\Controllers\Admin\OrderController($admin,new App\Core\Request());$_SERVER['HTTP_ACCEPT']='application/json';
    $_POST=['commande'=>$returned,'motif'=>'Refus','dispositions'=>[$ids[0]=>'restock',$ids[1]=>'not_restock'],'_token'=>'invalide'];ob_start();$adminController->closeUndelivered();ob_end_clean();
    $assert(http_response_code()===419&&$state($returned)['statut']==='en_livraison','CSRF Admin protÃ¨ge la clÃ´ture');
    App\Core\Session::set('user',['id'=>1,'role'=>'client']);$_POST=['commande'=>$returned,'motif'=>'Refus','dispositions'=>[$ids[0]=>'restock',$ids[1]=>'not_restock'],'_token'=>App\Middleware\CsrfMiddleware::token()];ob_start();$adminController->closeUndelivered();ob_end_clean();
    $assert(http_response_code()===403&&$state($returned)['statut']==='en_livraison','Compte non Admin refusÃ© pour la clÃ´ture');
    App\Core\Session::set('user',['id'=>3,'role'=>'admin']);
    $reject(fn()=>$admin->closeUndelivered($returned,'Retour incomplet',[$ids[0]=>'restock']),422);
    $assert($state($returned)['statut']==='en_livraison'&&$stock(1)===$one&&$stock(2)===$two,'Décisions incomplètes rejetées sans mutation partielle');
    $admin->closeUndelivered($returned,'Refus du client',[$ids[0]=>'restock',$ids[1]=>'not_restock']);$s=$state($returned);
    $assert($s['statut']==='annulee'&&$s['livraison']==='annulee'&&$s['paiement']==='annule'&&$s['date_paiement']===null&&$stock(1)===$one+2&&$stock(2)===$two,'Seule la ligne vendable est restituée, cash non encaissé reste distinct');
    $event=(new App\Models\AdminOrderJournal($db))->findAction($returned,'cancel');$data=json_decode($event['donnees_complementaires'],true);
    $assert($data['cloture']==='retour_non_livre'&&count($data['articles_remis_en_vente'])===1&&count($data['articles_non_revendables'])===1,'Décision par ligne conservée au journal');
    $assert($countEvents($returned,'order_cancelled')===2,'Clôture effective notifie client et gérant via Outbox');
    $reject(fn()=>$admin->closeUndelivered($returned,'Retry',[$ids[0]=>'restock',$ids[1]=>'not_restock']),409);
    $assert($stock(1)===$one+2&&$stock(2)===$two,'Retry de clôture sans double restitution');

    $paid=$create('en_livraison','en_livraison',[[1,1]],'paye');$before=$stock(1);$assert(!isset($admin->availableActions((new App\Models\Order($db))->find($paid),(new App\Models\Payment($db))->forOrder($paid),(new App\Models\Delivery($db))->forOrder($paid))['closeUndelivered']),'Commande encaissée sans action de clôture');
    $reject(fn()=>$admin->closeUndelivered($paid,'Déjà encaissée',[((int)(new App\Models\OrderItem($db))->forOrder($paid)[0]['id_ligne_commande'])=>'restock']),409);
    $delivered=$create('livree','livree');$reject(fn()=>$admin->closeUndelivered($delivered,'Déjà livrée',[((int)(new App\Models\OrderItem($db))->forOrder($delivered)[0]['id_ligne_commande'])=>'restock']),409);
    $assert($stock(1)===$before&&$state($paid)['statut']==='en_livraison'&&$state($delivered)['statut']==='livree','Clôture interdite si encaissée ou livrée');
    echo "ORDER_CANCELLATION_OK (client confirmée/préparation, CSRF, propriété, motif, départ, clôture par article, stock, paiement, journal, Outbox, retry, migration isolée).\n";
}finally{
    if(isset($db)&&$db->inTransaction())$db->rollBack();
    if(!preg_match('/^tout_y_est_cancel_v1_test_[a-f0-9]{16}$/D',$name))throw new RuntimeException('Nettoyage refusé.');
    $server->exec('DROP DATABASE IF EXISTS `'.$name.'`');
}
