<?php
declare(strict_types=1);

$root=dirname(__DIR__,2);
ini_set('session.save_path',sys_get_temp_dir());
spl_autoload_register(static function(string $class)use($root):void {
    if(!str_starts_with($class,'App\\'))return;
    $parts=explode('\\',substr($class,4));$parts[0]=strtolower($parts[0]);
    $file=$root.'/App/'.implode('/',$parts).'.php';if(is_file($file))require_once $file;
});
$config=require $root.'/Config/database.php';
if($config['database']!=='tout_y_est'||!in_array($config['host'],['localhost','127.0.0.1','::1'],true))throw new RuntimeException('Serveur local requis.');
$connect=static fn(string $name):PDO=>new PDO('mysql:host='.$config['host'].';port='.$config['port'].';dbname='.$name.';charset=utf8mb4',$config['username'],$config['password'],$config['options']);
$source=$connect($config['database']);$name='tout_y_est_admin_categories_test_'.bin2hex(random_bytes(8));
$assert=static function(bool $condition,string $message):void{if(!$condition)throw new RuntimeException($message);};
$reject=static function(callable $call,int $status)use($assert):void{try{$call();}catch(DomainException $error){$assert($error->getCode()===$status,'Code de refus inattendu.');return;}throw new RuntimeException('Action invalide acceptée.');};
try {
    $source->exec(str_replace('tout_y_est',$name,file_get_contents($root.'/Database/schema.sql')));
    $db=$connect($name);
    $assert($db->query('SELECT DATABASE()')->fetchColumn()===$name,'Base jetable active.');
    $db->exec("INSERT INTO utilisateur(id_utilisateur,nom,prenom,email,mot_de_passe,role,statut) VALUES(1,'Admin','TEST','admin@example.invalid','unused','admin','actif'),(2,'Désactivé','TEST','disabled@example.invalid','unused','admin','inactif'),(3,'Client','TEST','client@example.invalid','unused','client','actif')");
    App\Core\Session::start();App\Core\Session::set('user',['id'=>1,'role'=>'admin','authSessionVersion'=>1]);
    $access=new App\Services\AdminAccessService(new App\Models\User($db));
    $access->authorizeCurrentAdmin(1,1);
    $model=new App\Models\AdminCategory($db);
    $service=new App\Services\AdminCategoryService($access,$model,$db,new App\Services\AdminActivityLogger($db));
    $first=$service->save(['nom'=>'Mode femme','description'=>'Accessoires']);
    $assert((int)$db->query("SELECT COUNT(*) FROM journal_activite_admin WHERE action='category_created' AND id_cible=".(int)$first['id'])->fetchColumn()===1,'Création de catégorie et journal atomiques.');
    $row=$model->find($first['id']);
    $assert($row['slug']==='mode-femme'&&$row['statut']==='actif'&&$row['description']==='Accessoires','Création et slug automatique.');
    $second=$service->save(['nom'=>'Mode femme','description'=>'Autre']);
    $assert($model->find($second['id'])['slug']!==$row['slug'],'Collision de slug résolue sans doublon.');
    $assert(count($service->listing('féminine')['categories'])===0&&count($service->listing('femme')['categories'])===2,'Recherche par nom.');
    $service->save(['id_categorie'=>(string)$first['id'],'nom'=>'Mode féminine','description'=>'Nouvelle description']);
    $updated=$model->find($first['id']);
    $assert($updated['slug']===$row['slug']&&$updated['nom']==='Mode féminine','Modification conserve le slug.');
    $reject(static fn()=>$service->save(['nom'=>'  ','description'=>'']),422);
    $reject(static fn()=>$service->save(['nom'=>str_repeat('x',101),'description'=>'']),422);
    $reject(static fn()=>$service->save(['nom'=>'Valide','description'=>str_repeat('x',5001)]),422);
    $db->prepare("INSERT INTO produit(id_produit,id_categorie,nom,slug,description,statut) VALUES(1,?,'Produit test','produit-test','','actif'),(2,?,'Brouillon','brouillon-test','','brouillon')")->execute([$first['id'],$first['id']]);
    $db->exec("INSERT INTO variante_produit(id_variante,id_produit,sku,prix_reference,stock,statut) VALUES(1,1,'TEST-CATEGORY-VARIANT',5,1,'actif')");
    $listed=$service->listing();
    $associated=array_values(array_filter($listed['categories'],static fn(array $item):bool=>(int)$item['id_categorie']===$first['id']))[0];
    $assert((int)$associated['product_count']===2&&(int)$associated['visible_product_count']===1,'Comptages groupés des produits associés et publics.');
    $service->status($first['id'],'inactif');
    $assert((int)$db->query("SELECT COUNT(*) FROM journal_activite_admin WHERE action='category_deactivated' AND id_cible=".(int)$first['id'])->fetchColumn()===1,'Désactivation journalisée.');
    $assert($model->find($first['id'])['statut']==='inactif','Désactivation.');
    $visible=(int)$db->query("SELECT COUNT(*) FROM produit p JOIN categorie c ON c.id_categorie=p.id_categorie WHERE p.id_produit=1 AND LOWER(p.statut) IN ('actif','active') AND LOWER(c.statut) IN ('actif','active')")->fetchColumn();
    $assert($visible===0,'Catégorie inactive masque le produit public.');
    $service->status($first['id'],'actif');
    $assert($model->find($first['id'])['statut']==='actif'&&$model->productCounts($first['id'])['associated']===2,'Réactivation conserve les produits.');

    App\Core\Session::set('user',['id'=>2,'role'=>'admin','authSessionVersion'=>1]);
    $reject(static fn()=>$service->listing(),403);
    App\Core\Session::set('user',['id'=>3,'role'=>'client','authSessionVersion'=>1]);
    $reject(static fn()=>$service->listing(),403);
    App\Core\Session::set('user',['id'=>1,'role'=>'admin','authSessionVersion'=>1]);$access->authorizeCurrentAdmin(1,1);

    App\Core\Controller::configureAdminAccess($access);
    $_SERVER['REQUEST_METHOD']='POST';$_GET=[];$_POST=['_token'=>'invalid','nom'=>'Ne doit pas exister','description'=>''];
    $controller=new App\Controllers\Admin\CategoryController($service,new App\Core\Request());
    ob_start();$controller->save();$html=(string)ob_get_clean();
    $assert(http_response_code()===419&&str_contains($html,'Session expirée')&&str_contains($html,'Ne doit pas exister'),'CSRF invalide refusé sans perdre la saisie.');
    $assert(count($model->listing())===2,'Le POST sans CSRF ne crée rien.');
    echo "AdminCategoriesTest: OK\n";
} finally {
    if(isset($db))$db=null;
    $source->exec('DROP DATABASE IF EXISTS `'.$name.'`');
}
