<?php
declare(strict_types=1);
// All business writes, triggers and concurrent workers use this guarded disposable DB.
$root=dirname(__DIR__,2);ini_set('session.save_path',sys_get_temp_dir());
spl_autoload_register(static function(string $class)use($root):void{if(!str_starts_with($class,'App\\'))return;$p=explode('\\',substr($class,4));$p[0]=strtolower($p[0]);$f=$root.'/App/'.implode('/',$p).'.php';if(is_file($f))require_once $f;});
$config=require $root.'/Config/database.php';
if(!in_array($config['host'],['localhost','127.0.0.1','::1'],true))throw new RuntimeException('Local only');
$connect=static fn(string $name):PDO=>new PDO('mysql:host='.$config['host'].';port='.$config['port'].';dbname='.$name.';charset=utf8mb4',$config['username'],$config['password'],$config['options']);
$build=static fn(PDO $db):App\Services\AdminProductVariantService=>new App\Services\AdminProductVariantService($db,new App\Services\AdminAccessService(new App\Models\User($db)),new App\Services\MoneyService(new App\Models\Setting($db)),new App\Services\AdminActivityLogger($db));
$buildOrders=static function(PDO $db):App\Services\OrderService {
    $users=new App\Models\User($db);$cart=new App\Models\Cart($db);$zones=new App\Models\DeliveryZone($db);$addresses=new App\Models\UserAddress($db);$money=new App\Services\MoneyService(new App\Models\Setting($db));
    $checkout=new App\Services\CheckoutService(new App\Services\CartService(new App\Services\ProductService(new App\Models\Product($db)),$cart,$money),new App\Services\AuthService($users),$users,$addresses,$zones,$money);
    return new App\Services\OrderService($db,$users,$cart,new App\Models\ProductVariant($db),$zones,$addresses,new App\Models\Order($db),new App\Models\OrderItem($db),new App\Models\Delivery($db),$checkout,$money);
};
App\Core\Session::start();App\Core\Session::set('user',['id'=>1,'role'=>'admin','authSessionVersion'=>1]);session_write_close();
if(($argv[1]??'')==='worker'){
    $name=$argv[2]??'';if(!preg_match('/^tout_y_est_commercial_test_[a-f0-9]{16}$/D',$name))throw new RuntimeException('Worker target refused');
    $db=$connect($name);$payload=json_decode(base64_decode($argv[3]),true,512,JSON_THROW_ON_ERROR);
    \App\Core\Session::set('user',['id'=>1,'role'=>'admin','authSessionVersion'=>1]);(new App\Services\AdminAccessService(new App\Models\User($db)))->authorizeCurrentAdmin(1,1);
    try{
        if($payload['action']==='reserve'){$db->beginTransaction();$v=new App\Models\ProductVariant($db);$v->lock(1);if(!$v->reserve(1,2))throw new RuntimeException('reserve');echo "LOCKED\n";flush();usleep(400000);$db->commit();$result=[];}
        elseif(in_array($payload['action'],['expire','cancel'],true)){
            $db->exec('SET @commercial_pause=1');echo 'CONNECTION='.$db->query('SELECT CONNECTION_ID()')->fetchColumn()."\n";flush();
            $result=$payload['action']==='expire'?$buildOrders($db)->releaseReservation($payload['order']):(new App\Services\PaymentService($db))->cancelCash($payload['order']);
        }else $result=$build($db)->updateCommercial(1,1,$payload['input'],$payload['request']);
        echo json_encode(['ok'=>true,'result'=>$result]);
    }catch(DomainException $e){echo json_encode(['ok'=>false,'code'=>$e->getCode()]);}exit;
}
$name='tout_y_est_commercial_test_'.bin2hex(random_bytes(8));$db=$connect($config['database']);
$assert=static function(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);};
$reject=static function(callable $action,int $code=422)use($assert):void{try{$action();}catch(DomainException $e){$assert($e->getCode()===$code,$e->getMessage());return;}throw new RuntimeException('Expected refusal '.$code);};
$start=static function(array $payload)use($name):array{$p=proc_open([PHP_BINARY,__FILE__,'worker',$name,base64_encode(json_encode($payload))],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);if(!is_resource($p))throw new RuntimeException('Worker');fclose($pipes[0]);return [$p,$pipes];};
$finish=static function(array $w)use($assert):array{[$p,$pipes]=$w;$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$assert(proc_close($p)===0,$err);return json_decode($out,true,512,JSON_THROW_ON_ERROR);};
try{
    $db->exec(str_replace('tout_y_est',$name,file_get_contents($root.'/Database/schema.sql')));
    $db->exec("INSERT INTO utilisateur(id_utilisateur,nom,prenom,email,mot_de_passe,role,statut,email_verified_at) VALUES(1,'TEST','Admin','admin@example.invalid','unused','admin','actif',NOW()),(2,'TEST','Client','client@example.invalid','unused','client','actif',NOW()),(3,'TEST','Inactive','inactive@example.invalid','unused','admin','inactif',NOW())");
    App\Core\Session::set('user',['id'=>1,'role'=>'admin','authSessionVersion'=>1]);(new App\Services\AdminAccessService(new App\Models\User($db)))->authorizeCurrentAdmin(1,1);
    $db->exec("INSERT INTO categorie(id_categorie,nom,slug,statut) VALUES(1,'TEST','test','actif');INSERT INTO produit(id_produit,id_categorie,nom,slug,description,statut) VALUES(1,1,'TEST simple','test-simple','','actif'),(2,1,'TEST options','test-options','','actif')");
    $service=$build($db);$simple=$service->saveVariants(1,[['prix'=>'20','devise'=>'USD','stock'=>20]])[0];
    $option=$service->initialize(2,[['nom'=>'Couleur','valeurs'=>['Noir','Blanc']]],[['selection'=>[1=>1],'prix'=>'15','devise'=>'USD','stock'=>4],['selection'=>[1=>2],'prix'=>'15','devise'=>'USD','stock'=>0,'statut'=>'inactif']]);
    $optionId=$option['variantes'][0];$read=static function(int $id)use($db):array{$q=$db->prepare('SELECT * FROM variante_produit WHERE id_variante=?');$q->execute([$id]);return $q->fetch();};
    $input=static function(int $id)use($read):array{$r=$read($id);return ['prix'=>$r['prix_reference'],'devise'=>'USD','stock'=>(string)$r['stock'],'statut'=>$r['statut'],'expected_price'=>$r['prix_reference'],'expected_currency'=>$r['devise_reference']??'','expected_stock'=>(string)$r['stock'],'expected_status'=>$r['statut']];};
    $save=static fn(int $id,array $p,?string $key=null):array=>$service->updateCommercial($id===$simple?1:2,$id,$p,$key??bin2hex(random_bytes(16)));
    $identity=static fn(array $r):array=>array_diff_key($r,array_flip(['prix_reference','devise_reference','stock','statut']));
    $identities=[$simple=>$identity($read($simple)),$optionId=>$identity($read($optionId))];$links=$db->query('SELECT * FROM variante_valeur_option')->fetchAll();
    $registry=$db->query('SELECT * FROM sku_attribution WHERE sku IS NOT NULL ORDER BY cle')->fetchAll();$counter=$db->query('SELECT * FROM sku_sequence')->fetchAll();
    $db->exec('SET @commercial_updates=0');
    $db->exec('CREATE TRIGGER commercial_updates BEFORE UPDATE ON variante_produit FOR EACH ROW SET @commercial_updates=COALESCE(@commercial_updates,0)+1');
    $unchanged=$save($simple,$input($simple));
    $assert(!$unchanged['changed']&&(int)$db->query('SELECT @commercial_updates')->fetchColumn()===0,'Unchanged form emits no variant UPDATE');
    // Fail even an unchanged identity assignment: the dedicated UPDATE must not touch it.
    $db->exec("CREATE TRIGGER commercial_identity BEFORE UPDATE ON variante_produit FOR EACH ROW BEGIN IF NOT(NEW.sku<=>OLD.sku) OR NOT(NEW.cle_combinaison<=>OLD.cle_combinaison) OR NOT(NEW.description_variante<=>OLD.description_variante) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Identity changed'; END IF; END");
    $p=$input($simple);$p['prix']='25,50';$p['stock']='18';$save($simple,$p);$assert($read($simple)['prix_reference']==='25.50'&&$read($simple)['stock']===18,'USD and available stock');$assert((int)$db->query("SELECT COUNT(*) FROM journal_activite_admin WHERE action='product_price_stock_updated' AND id_cible=1")->fetchColumn()>0,'Prix et stock journalisés dans la transaction variante.');
    $p=$input($optionId);$p['prix']='49 000';$p['devise']='CDF';$save($optionId,$p);$assert($read($optionId)['prix_reference']==='20.00'&&$read($optionId)['devise_reference']==='USD','Server CDF normalization');
    foreach(['sku'=>'FORGED','valeurs'=>[],'cle_combinaison'=>'simple','taux'=>'1','variants'=>[]] as $key=>$value){$p=$input($simple);$p[$key]=$value;$reject(fn()=>$save($simple,$p));}
    foreach(['-1','1.5','4294967296'] as $stock){$p=$input($simple);$p['stock']=$stock;$reject(fn()=>$save($simple,$p));}
    foreach([['prix'=>'-1'],['devise'=>'EUR'],['statut'=>'archive']] as $bad){$reject(fn()=>$save($simple,array_replace($input($simple),$bad)));}
    $rate=$db->query("SELECT valeur FROM parametre WHERE cle='monetary_config'")->fetchColumn();
    foreach(['{}',json_encode(['reference'=>'USD','alternative'=>'CDF','usd_cdf_rate'=>'0'])] as $bad){$q=$db->prepare("UPDATE parametre SET valeur=? WHERE cle='monetary_config'");$q->execute([$bad]);$fresh=$build($db);$p=$input($simple);$p['devise']='CDF';$p['prix']='2450';$reject(fn()=>$fresh->updateCommercial(1,$simple,$p,bin2hex(random_bytes(16))));}
    $q=$db->prepare("UPDATE parametre SET valeur=? WHERE cle='monetary_config'");$q->execute([$rate]);$service=$build($db);
    $reject(fn()=>$service->updateCommercial(2,$simple,$input($simple),bin2hex(random_bytes(16))),404);
    App\Core\Session::set('user',[]);$reject(fn()=>$save($simple,$input($simple)),401);
    foreach([2,3] as $actor){$role=$actor===2?'client':'admin';App\Core\Session::set('user',['id'=>$actor,'role'=>$role,'authSessionVersion'=>1]);$reject(fn()=>$save($simple,$input($simple)),403);}App\Core\Session::set('user',['id'=>1,'role'=>'admin','authSessionVersion'=>1]);(new App\Services\AdminAccessService(new App\Models\User($db)))->authorizeCurrentAdmin(1,1);
    // Unchanged fields cannot overwrite a concurrent change to another field.
    $stale=$input($simple);$p=$input($simple);$p['stock']='16';$save($simple,$p);$stale['prix']='27';$save($simple,$stale);$assert($read($simple)['stock']===16,'Price-only preserves newer stock');
    foreach(['prix'=>'29','stock'=>'12','statut'=>'inactif'] as $field=>$wanted){$stale=$input($simple);$new=$stale;$new[$field]=$wanted;$save($simple,$new);$stale[$field]=$field==='statut'?'inactif':($field==='stock'?'11':'30');$stale['devise']='USD';$before=$read($simple);$reject(fn()=>$save($simple,$stale),409);$assert($read($simple)===$before,'No partial write on '.$field.' conflict');}
    $p=$input($simple);$p['statut']='actif';$p['stock']='20';$save($simple,$p);
    $payload=$input($simple);$payload['stock']='19';$key=bin2hex(random_bytes(16));$save($simple,$payload,$key);$p=$input($simple);$p['stock']='17';$save($simple,$p);$save($simple,$payload,$key);$assert($read($simple)['stock']===17,'Retry never reapplies an old absolute stock');
    $payload['stock']='18';$reject(fn()=>$save($simple,$payload,$key),409);
    $p=$input($simple);$p['stock']='20';$save($simple,$p);$p=$input($simple);
    $a=$p;$a['stock']='19';$b=$p;$b['stock']='18';$w1=$start(['action'=>'update','input'=>$a,'request'=>bin2hex(random_bytes(16))]);$w2=$start(['action'=>'update','input'=>$b,'request'=>bin2hex(random_bytes(16))]);$r1=$finish($w1);$r2=$finish($w2);$assert((int)$r1['ok']+(int)$r2['ok']===1&&($r1['ok']?$r2:$r1)['code']===409,'Two admins: one winner');
    foreach(['prix'=>['41','42'],'statut'=>['inactif','inactif']] as $field=>$wanted){
        $original=$read($simple);$a=$input($simple);$b=$a;$a[$field]=$wanted[0];$b[$field]=$wanted[1];
        $w1=$start(['action'=>'update','input'=>$a,'request'=>bin2hex(random_bytes(16))]);
        $w2=$start(['action'=>'update','input'=>$b,'request'=>bin2hex(random_bytes(16))]);
        $r1=$finish($w1);$r2=$finish($w2);
        $assert((int)$r1['ok']+(int)$r2['ok']===1&&($r1['ok']?$r2:$r1)['code']===409,'Concurrent '.$field.': one winner, stale request refused');
        $assert($read($simple)['stock']===$original['stock'],'Concurrent '.$field.' never changes stock');
    }
    $p=$input($simple);$p['statut']='actif';$save($simple,$p);
    $p=$input($simple);$p['stock']='20';$save($simple,$p);$stale=$input($simple);$w=$start(['action'=>'reserve']);$assert(trim(fgets($w[1][1]))==='LOCKED','Reservation lock');$stale['stock']='25';$reject(fn()=>$save($simple,$stale),409);$finish($w);$assert($read($simple)['stock']===18,'Reservation cannot be overwritten');
    // Real S1.7 order snapshots and expiry, followed by cash confirmation/cancellation.
    $db->exec("INSERT INTO panier(id_panier,id_utilisateur) VALUES(1,2);INSERT INTO ligne_panier(id_panier,id_variante,quantite) VALUES(1,$simple,2);INSERT INTO zone_livraison(id_zone_livraison,nom,frais_reference,devise_reference,statut) VALUES(1,'TEST',5,'USD','actif')");
    $users=new App\Models\User($db);$cart=new App\Models\Cart($db);$zones=new App\Models\DeliveryZone($db);$addresses=new App\Models\UserAddress($db);$money=new App\Services\MoneyService(new App\Models\Setting($db));
    $checkout=new App\Services\CheckoutService(new App\Services\CartService(new App\Services\ProductService(new App\Models\Product($db)),$cart,$money),new App\Services\AuthService($users),$users,$addresses,$zones,$money);
    $orders=new App\Services\OrderService($db,$users,$cart,new App\Models\ProductVariant($db),$zones,$addresses,new App\Models\Order($db),new App\Models\OrderItem($db),new App\Models\Delivery($db),$checkout,$money);
    $draft=['address'=>['nom_destinataire'=>'TEST','prenom_destinataire'=>'Client','telephone'=>'+243812345678','commune'=>'TEST','adresse'=>'TEST','id_zone_livraison'=>1]];
    $order=$orders->create(2,$draft,bin2hex(random_bytes(32)));$stock=$read($simple)['stock'];$snapshots=$db->query('SELECT * FROM ligne_commande')->fetchAll();
    $p=$input($simple);$p['prix']='35';$p['statut']='inactif';$save($simple,$p);$assert($read($simple)['stock']===$stock,'Price/status never deduct stock');
    $reject(fn()=>$orders->create(2,$draft,bin2hex(random_bytes(32))),0);
    $p=$input($simple);$p['stock']='4294967295';$reject(fn()=>$save($simple,$p));
    $db->exec('UPDATE commande SET reservation_expire_at=DATE_SUB(NOW(),INTERVAL 1 SECOND) WHERE id_commande='.(int)$order['id']);
    // Pause the real restitution UPDATE under its row lock, then submit the
    // admin request in another process. No mock replaces either business path.
    $gate='commercial-return-'.bin2hex(random_bytes(8));
    $db->exec("CREATE TRIGGER commercial_return AFTER UPDATE ON variante_produit FOR EACH ROW BEGIN IF COALESCE(@commercial_pause,0)=1 AND NEW.stock>OLD.stock THEN SET @commercial_gate=GET_LOCK('$gate',10); SET @commercial_gate=RELEASE_LOCK('$gate'); END IF; END");
    $raceReturn=static function(string $action,int $order,array $stale)use($db,$gate,$start,$finish,$assert):void {
        $assert((int)$db->query("SELECT GET_LOCK('$gate',2)")->fetchColumn()===1,'Return barrier');
        try {
            $release=$start(['action'=>$action,'order'=>$order]);$line=trim(fgets($release[1][1]));$assert(str_starts_with($line,'CONNECTION='),'Worker identity');$connection=(int)substr($line,11);
            $deadline=microtime(true)+8;$locked=false;
            do{$q=$db->query("SELECT STATE FROM information_schema.PROCESSLIST WHERE ID=$connection");$locked=$q->fetchColumn()==='User lock';if(!$locked)usleep(10000);}while(!$locked&&microtime(true)<$deadline);
            $assert($locked,'Actual restitution reached its row lock');
            $stale['stock']='25';$admin=$start(['action'=>'update','input'=>$stale,'request'=>bin2hex(random_bytes(16))]);
            $db->query("SELECT RELEASE_LOCK('$gate')");
            $released=$finish($release);$edited=$finish($admin);$assert($released['ok']&&$released['result']===true&&!$edited['ok']&&$edited['code']===409,'Restitution wins; stale admin gets 409');
        }finally{$db->query("SELECT RELEASE_LOCK('$gate')");}
    };
    $raceReturn('expire',$order['id'],$input($simple));$assert($read($simple)['stock']===$stock+2,'Inactive expiry restores once');$assert($orders->expireReservations()===0,'Second expiry neutral');
    $p=$input($simple);$p['statut']='actif';$save($simple,$p);$order=$orders->create(2,$draft,bin2hex(random_bytes(32)));$stock=$read($simple)['stock'];(new App\Services\PaymentService($db))->confirmCash(2,$order['id']);$assert($read($simple)['stock']===$stock,'Cash has no second deduction');
    $p=$input($simple);$p['statut']='inactif';$save($simple,$p);$payments=new App\Services\PaymentService($db);$raceReturn('cancel',$order['id'],$input($simple));$assert($read($simple)['stock']===$stock+2,'Inactive cash cancellation restores');$assert(!$payments->cancelCash($order['id']),'Cancellation retry');
    $assert(array_slice($db->query('SELECT * FROM ligne_commande ORDER BY id_ligne_commande')->fetchAll(),0,count($snapshots))===$snapshots,'Historical snapshots unchanged');
    foreach($identities as $id=>$identityBefore)$assert($identity($read($id))===$identityBefore,'Identity incl. NULL key unchanged');
    $assert($db->query('SELECT * FROM variante_valeur_option')->fetchAll()===$links,'All associations unchanged');
    $assert($db->query('SELECT * FROM sku_attribution WHERE sku IS NOT NULL ORDER BY cle')->fetchAll()===$registry&&$db->query('SELECT * FROM sku_sequence')->fetchAll()===$counter,'SKU references and counter unchanged (only operation replay receipts added)');
    echo "ADMIN_PRODUCT_COMMERCIAL_OK (USD/CDF, fields, identity, rights, conflicts, workers, reservation/expiry/cash cancellation, retry, snapshots, SKU).\n";
}finally{if($db->inTransaction())$db->rollBack();$db->exec('USE `'.$config['database'].'`');if(preg_match('/^tout_y_est_commercial_test_[a-f0-9]{16}$/D',$name))$db->exec('DROP DATABASE IF EXISTS `'.$name.'`');}
