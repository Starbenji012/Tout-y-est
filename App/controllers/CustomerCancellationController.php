<?php
declare(strict_types=1);
namespace App\Controllers;

use App\Core\{Request,Response,Session};
use App\Middleware\CsrfMiddleware;
use App\Services\CustomerCancellationService;
use DomainException;
use Throwable;

final class CustomerCancellationController
{
    public function __construct(private readonly ?CustomerCancellationService $cancellations,private readonly Request $request){}
    public function cancel(): void
    {
        if(!$this->request->isPost()){http_response_code(405);echo 'Méthode non autorisée.';return;}
        $user=Session::get('user');$userId=is_array($user)?(int)($user['id']??0):0;
        if($userId<1){Response::redirect('/connexion');return;}
        $input=$this->request->postParameters();
        if(array_diff(array_keys($input),['commande','motif','confirmation','_token'])!==[]){http_response_code(422);echo 'Demande invalide.';return;}
        if(!CsrfMiddleware::isValid($input['_token']??null)){http_response_code(419);echo 'Session expirée. Rechargez la page.';return;}
        $id=filter_var($input['commande']??null,FILTER_VALIDATE_INT);
        if(!$id||$id<1){http_response_code(422);echo 'Commande invalide.';return;}
        if(($input['confirmation']??null)!=='yes'){http_response_code(422);echo 'Confirmez explicitement l’annulation.';return;}
        if(!$this->cancellations){http_response_code(503);echo 'Service indisponible.';return;}
        try{
            $this->cancellations->cancel($userId,$id,is_string($input['motif']??null)?$input['motif']:'');
            Response::redirect('/compte/commande?commande='.$id);
        }catch(DomainException $error){http_response_code(in_array($error->getCode(),[403,404,409,422],true)?$error->getCode():422);echo htmlspecialchars($error->getMessage(),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
        catch(Throwable $error){error_log('Demande annulation client : '.get_class($error).' ['.$error->getCode().']');http_response_code(503);echo 'Votre demande n’a pas pu être traitée. Réessayez.';}
    }
}
