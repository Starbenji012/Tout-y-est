<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Middleware\CsrfMiddleware;
use App\Services\CustomerClaimService;
use DomainException;
use Throwable;

final class CustomerClaimController
{
    public function __construct(private readonly ?CustomerClaimService $claims,private readonly Request $request){}

    public function create(): void
    {
        $user=Session::get('user');$userId=is_array($user)?(int)($user['id']??0):0;
        if($userId<1){Response::redirect('/connexion?return=%2Fcompte%2Fcommandes');return;}
        $input=$this->request->postParameters();$orderId=filter_var($input['commande']??null,FILTER_VALIDATE_INT);
        $redirect=$orderId!==false&&$orderId>0?'/compte/commande?'.http_build_query(['commande'=>(int)$orderId]):'/compte/commandes';
        if(!$this->request->isPost()){http_response_code(405);echo 'Méthode non autorisée.';return;}
        if(!$this->claims){http_response_code(503);echo 'Les réclamations sont momentanément indisponibles.';return;}
        if(array_diff(array_keys($input),['commande','motif','description','_token'])){http_response_code(422);echo 'Demande de réclamation invalide.';return;}
        if(!CsrfMiddleware::isValid($input['_token']??null)){http_response_code(419);echo 'Session expirée. Rechargez la page.';return;}
        try{
            if($orderId===false||$orderId<1)throw new DomainException('Commande invalide.',422);
            $this->claims->create($userId,(int)$orderId,$input['motif']??null,$input['description']??null);
            Session::set('_customer_claim_flash',['orderId'=>(int)$orderId,'success'=>'Votre réclamation a été envoyée. Vous pourrez suivre son traitement ici.']);
        }catch(DomainException $error){
            Session::set('_customer_claim_flash',['orderId'=>$orderId!==false&&$orderId>0?(int)$orderId:0,'error'=>$error->getMessage(),'old'=>['motif'=>is_string($input['motif']??null)?$input['motif']:'','description'=>is_string($input['description']??null)?$input['description']:'']]);
            if(in_array($error->getCode(),[401,403,405,419,422,503],true))http_response_code($error->getCode());
        }catch(Throwable $error){
            error_log('Création réclamation client : '.get_class($error));
            Session::set('_customer_claim_flash',['orderId'=>$orderId!==false&&$orderId>0?(int)$orderId:0,'error'=>'La réclamation n’a pas pu être enregistrée. Réessayez.','old'=>['motif'=>is_string($input['motif']??null)?$input['motif']:'','description'=>is_string($input['description']??null)?$input['description']:'']]);
            http_response_code(503);
        }
        Response::redirect($redirect);
    }
}
