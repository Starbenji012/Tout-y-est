<?php
declare(strict_types=1);

// Appelé uniquement par CheckoutIsolatedSuite, aucune émission d'e-mail.
$root = dirname(__DIR__, 2);
require_once $root.'/vendor/autoload.php';
spl_autoload_register(static function (string $class) use ($root): void {
    if (!str_starts_with($class, 'App\\')) return;
    $parts=explode('\\',substr($class,4)); $parts[0]=strtolower($parts[0]);
    $file=$root.'/App/'.implode('/',$parts).'.php'; if(is_file($file))require_once $file;
});
$config=require $root.'/Config/database.php';
if (!preg_match('/^tout_y_est_checkout_suite_[a-f0-9]{16}$/D',$config['database']) || !in_array($config['host'],['localhost','127.0.0.1','::1'],true)) throw new RuntimeException('Base isolée requise.');
$db=new PDO('mysql:host='.$config['host'].';port='.$config['port'].';dbname='.$config['database'].';charset=utf8mb4',$config['username'],$config['password'],$config['options']);
$mode=($argv[1]??'')==='register'?'register':'login';
$assert=static function(bool $ok,string $why):void{if(!$ok)throw new RuntimeException($why);};
$password=bin2hex(random_bytes(16)).'Aa1!';
if($mode==='login'){$q=$db->prepare('UPDATE utilisateur SET mot_de_passe=? WHERE id_utilisateur=1');$q->execute([password_hash($password,PASSWORD_DEFAULT)]);}
$cart=new App\Models\Cart($db);$cartId=$cart->findOrCreateForUser(1);$cart->saveLine($cartId,1,5,20,false);
$before=$db->query('SELECT * FROM ligne_panier')->fetchAll();
App\Core\Session::start();
$selection=['productId'=>1,'variantId'=>1,'quantity'=>2];
$id=App\Services\CheckoutContext::create(0,$selection);$key=App\Services\CheckoutContext::get($id,0)['key'];
$token=App\Middleware\CsrfMiddleware::token();$oldSession=session_id();
$products=new App\Services\ProductService(new App\Models\Product($db));
$sender=new class implements App\Contracts\EmailSender {
    public string $token='';
    public function isConfigured():bool{return true;}
    public function sendVerification(string $email,string $name,string $token):bool{$this->token=$token;return true;}
};
$verification=new App\Services\EmailVerificationService(new App\Models\User($db),$sender);
$controller=new App\Controllers\AuthController(new App\Services\AuthService(new App\Models\User($db),$verification),new App\Core\Request(),new App\Services\LoginThrottleService(new App\Services\AuthRateLimiter($db)),new App\Services\CartService($products,$cart),new App\Services\FavoriteService($products));
$_SERVER['REQUEST_METHOD']='POST';
$_POST=['mode'=>$mode,'email'=>$mode==='login'?'test@example.invalid':'register@example.invalid','password'=>$password,'password_confirmation'=>$password,'nom'=>'TEST','prenom'=>'Alice','telephone'=>'+243812345678','_token'=>$token,'return_to'=>'/checkout?context='.$id,'cart_items'=>'1:9'];
register_shutdown_function(static function()use($db,$before,$assert,$id,$key,$selection,$token,$oldSession,$mode,$sender,$verification):void{
    $user=App\Core\Session::get('user');
    $assert(is_array($user)&&$user['id']>0,'Authentification réussie');
    $assert(session_id()!==$oldSession&&App\Middleware\CsrfMiddleware::token()!==$token,'Rotation session et CSRF');
    $flow=App\Services\CheckoutContext::get($id,(int)$user['id'],true);
    $assert($flow['selection']===$selection&&$flow['key']===$key,'Sélection et clé conservées');
    $assert($db->query('SELECT * FROM ligne_panier')->fetchAll()===$before,'Aucune fusion du panier');
    $assert(!App\Core\Session::get('_cart_fusion_done',false)&&!App\Core\Session::get('_cart_fusion_completed',false),'Aucun drapeau de fusion');
    $assert(App\Services\CheckoutContext::returnPath('/checkout?context='.$id,(int)$user['id'])!==null,'Retour après authentification');
    if($mode==='register'){
        $assert($sender->token!==''&&!$user['emailVerified'],'Inscription non vérifiée, transport mémoire');
        $_GET=['token'=>$sender->token];
        $verifyController=new App\Controllers\EmailVerificationController($verification,new App\Core\Request());
        ob_start();$verifyController->verify();$verificationHtml=ob_get_clean();
        $assert(App\Core\Session::get('user')['emailVerified']===true&&str_contains($verificationHtml,'context='.$id),'Vérification réelle et reprise du parcours');
    }
    ob_start();require dirname(__DIR__,2).'/App/views/components/checkout-resume.php';$html=ob_get_clean();
    $assert(str_contains($html,'context='.$id),'Lien de reprise disponible après vérification e-mail');
    echo 'BUY_NOW_AUTH_'.strtoupper($mode)."_OK\n";
});
$controller->index();
throw new RuntimeException('Redirection authentification attendue.');
