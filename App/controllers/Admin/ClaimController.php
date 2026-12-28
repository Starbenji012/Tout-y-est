<?php
declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Controller;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Middleware\CsrfMiddleware;
use App\Services\AdminClaimService;
use DomainException;
use Throwable;

final class ClaimController extends Controller
{
    public function __construct(private readonly ?AdminClaimService $claims,private readonly Request $request){}

    public function index(): void
    {
        try{
            if(!$this->claims)throw new DomainException('Administration temporairement indisponible.',503);
            if($this->request->method()!=='GET')throw new DomainException('Méthode non autorisée.',405);
            $data=$this->claims->listing($this->request->queryParameters()['statut']??'');
            $this->render('admin/claims',$data+['title'=>'Réclamations | Tout y est','adminPage'=>'claims','claimFlash'=>Session::get('_admin_claim_flash'),'pageStyles'=>['/assets/css/admin-claims.css']],'admin');
            Session::remove('_admin_claim_flash');
        }catch(Throwable $error){$this->failure($error);}
    }

    public function detail(): void
    {
        try{
            if(!$this->claims)throw new DomainException('Administration temporairement indisponible.',503);
            if($this->request->method()!=='GET')throw new DomainException('Méthode non autorisée.',405);
            $data=$this->claims->detail($this->request->queryInteger('id'));
            $this->render('admin/claim-detail',$data+['title'=>'Réclamation | Tout y est','adminPage'=>'claims','claimFlash'=>Session::get('_admin_claim_flash'),'csrfToken'=>CsrfMiddleware::token(),'pageStyles'=>['/assets/css/admin-claims.css']],'admin');
            Session::remove('_admin_claim_flash');
        }catch(Throwable $error){$this->failure($error);}
    }

    public function update(): void
    {
        $input=$this->request->postParameters();$claimId=filter_var($input['reclamation']??null,FILTER_VALIDATE_INT);
        $redirect='/admin/reclamation?'.http_build_query(['id'=>$claimId!==false&&$claimId>0?(int)$claimId:0]);
        try{
            if(!$this->claims)throw new DomainException('Administration temporairement indisponible.',503);
            if(!$this->request->isPost())throw new DomainException('Méthode non autorisée.',405);
            if(array_diff(array_keys($input),['reclamation','statut','reponse_client','_token']))throw new DomainException('Paramètres non autorisés.',422);
            if(!CsrfMiddleware::isValid($input['_token']??null))throw new DomainException('Session expirée. Rechargez la page.',419);
            if($claimId===false||$claimId<1)throw new DomainException('Réclamation invalide.',422);
            $result=$this->claims->transition((int)$claimId,$input['statut']??null,$input['reponse_client']??'');
            Session::set('_admin_claim_flash',['success'=>$result['message']]);
        }catch(Throwable $error){
            $status=$error instanceof DomainException?$error->getCode():503;
            Session::set('_admin_claim_flash',['error'=>$error instanceof DomainException&&$status>=400&&$status<500?$error->getMessage():'La réclamation n’a pas pu être mise à jour.']);
            if(in_array($status,[401,403,405,419,422,409,503],true))http_response_code($status);
        }
        Response::redirect($redirect);
    }

    private function failure(Throwable $error): void
    {
        $status=$error instanceof DomainException&&in_array($error->getCode(),[401,403,404,405,422,503],true)?$error->getCode():503;
        if(!$error instanceof DomainException)error_log('Lecture Admin réclamations : '.get_class($error));
        http_response_code($status);
        echo $status===404?'Réclamation introuvable.':'Réclamations temporairement indisponibles.';
    }
}
