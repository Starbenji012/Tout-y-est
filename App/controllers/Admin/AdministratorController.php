<?php
declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Controller;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Middleware\CsrfMiddleware;
use App\Services\AdminAccountService;
use DomainException;
use Throwable;

final class AdministratorController extends Controller
{
    public function __construct(private readonly AdminAccountService $accounts, private readonly Request $request) {}

    public function index(): void
    {
        header('Cache-Control: no-store');
        try {
            if($this->request->method()!=='GET')throw new DomainException('Méthode non autorisée.',405);
            $data=$this->accounts->listing($this->request->queryParameters());
            $flash=Session::get('_admin_accounts_flash');$flashType=Session::get('_admin_accounts_flash_type','success');Session::remove('_admin_accounts_flash');Session::remove('_admin_accounts_flash_type');
            $this->render('admin/administrators',$data+['title'=>'Administrateurs | Tout y est','adminPage'=>'administrators','flash'=>is_string($flash)?$flash:null,'flashType'=>is_string($flashType)?$flashType:'success','csrfToken'=>CsrfMiddleware::token(),'pageScripts'=>['/assets/js/admin-account-invitations.js']],'admin');
        }catch(Throwable $error){$this->failure($error);}
    }

    public function invite(): void
    {
        $input=$this->request->postParameters();
        try {
            $this->postOnly($input,['nom','prenom','email']);
            $result=$this->accounts->invite($input);
            Session::set('_admin_accounts_flash',$result['message']);Session::set('_admin_accounts_flash_type',$result['sent']?'success':'warning');Response::redirect('/admin/administrateurs');
        }catch(Throwable $error){
            $this->accounts->recordAdministrativeAttempt('admin_invitation_created', null, $error);
            $status=$error instanceof DomainException?$error->getCode():503;http_response_code($status);
            if(in_array($status,[401,403,405,419,428,503],true)){$this->failure($error);return;}
            try{$data=$this->accounts->listing();$this->render('admin/administrators',$data+['title'=>'Administrateurs | Tout y est','adminPage'=>'administrators','formError'=>$error->getMessage(),'old'=>$input,'csrfToken'=>CsrfMiddleware::token(),'pageScripts'=>['/assets/js/admin-account-invitations.js']],'admin');}catch(Throwable $nested){$this->failure($nested);}
        }
    }

    public function status(): void
    {
        $input=$this->request->postParameters();$id=filter_var($input['id_utilisateur']??null,FILTER_VALIDATE_INT);$status=$input['statut']??null;try{$this->postOnly($input,['id_utilisateur','statut','confirm_deactivation']);$id=filter_var($input['id_utilisateur']??null,FILTER_VALIDATE_INT);$status=$input['statut']??'';if($id===false||$id<1||!is_string($status))throw new DomainException('Compte invalide.',422);if($status==='inactif'&&($input['confirm_deactivation']??null)!=='1')throw new DomainException('Confirmez la désactivation avant de poursuivre.',422);if($status==='actif'&&array_key_exists('confirm_deactivation',$input))throw new DomainException('Formulaire invalide.',422);$this->accounts->setStatus((int)$id,$status);Session::set('_admin_accounts_flash','Statut du compte mis à jour.');Session::set('_admin_accounts_flash_type','success');Response::redirect('/admin/administrateurs');}catch(Throwable $error){if($status==='actif'||$status==='inactif')$this->accounts->recordAdministrativeAttempt($status==='actif'?'admin_activated':'admin_deactivated',is_int($id)?$id:null,$error);$this->failure($error);}
    }

    public function deactivate():void
    {
        try{if($this->request->method()!=='GET')throw new DomainException('Méthode non autorisée.',405);$data=$this->accounts->deactivationForm($this->request->queryInteger('id'));$this->render('admin/administrator-deactivate',$data+['title'=>'Désactiver un compte | Tout y est','adminPage'=>'administrators','csrfToken'=>CsrfMiddleware::token()],'admin');}catch(Throwable $error){$this->failure($error);}
    }

    public function suspendAdminAccessConfirm(): void
    {
        try{
            if($this->request->method()!=='GET')throw new DomainException('Méthode non autorisée.',405);
            $data=$this->accounts->adminAccessForm($this->request->queryInteger('id'));
            $this->render('admin/administrator-access-confirm',$data+['title'=>'Suspendre les accès Admin | Tout y est','adminPage'=>'administrators','csrfToken'=>CsrfMiddleware::token()],'admin');
        }catch(Throwable $error){$this->failure($error);}
    }

    public function changeAdminAccess(): void
    {
        $input=$this->request->postParameters();$id=filter_var($input['id_utilisateur']??null,FILTER_VALIDATE_INT);$action=$input['action']??null;
        try{
            $this->postOnly($input,['id_utilisateur','action','confirmation']);
            $id=filter_var($input['id_utilisateur']??null,FILTER_VALIDATE_INT);$action=$input['action']??null;
            if($id===false||$id<1||!in_array($action,['suspend','restore'],true))throw new DomainException('Action d’accès Admin invalide.',422);
            if($action==='suspend'&&($input['confirmation']??null)!=='1')throw new DomainException('Confirmez la suspension des accès Admin.',422);
            if($action==='restore'&&array_key_exists('confirmation',$input))throw new DomainException('Formulaire invalide.',422);
            $this->accounts->setAdminAccessSuspended((int)$id,$action==='suspend');
            Session::set('_admin_accounts_flash',$action==='suspend'?'Accès Admin suspendus. L’accès boutique et les sessions personnelles restent actifs.':'Accès Admin rétablis. Une nouvelle authentification administrative sera nécessaire.');
            Session::set('_admin_accounts_flash_type','success');Response::redirect('/admin/administrateurs');
        }catch(Throwable $error){if($action==='suspend'||$action==='restore')$this->accounts->recordAdministrativeAttempt($action==='suspend'?'admin_access_suspended':'admin_access_restored',is_int($id)?$id:null,$error);$this->failure($error);}
    }

    public function revokeSessions(): void
    {
        $input=$this->request->postParameters();$id=filter_var($input['id_utilisateur']??null,FILTER_VALIDATE_INT);try{$this->postOnly($input,['id_utilisateur']);$id=filter_var($input['id_utilisateur']??null,FILTER_VALIDATE_INT);if($id===false||$id<1)throw new DomainException('Compte invalide.',422);$this->accounts->revokeSessions((int)$id);Session::set('_admin_accounts_flash','Toutes les sessions du compte ont été révoquées.');Session::set('_admin_accounts_flash_type','success');Response::redirect('/admin/administrateurs');}catch(Throwable $error){$this->accounts->recordAdministrativeAttempt('admin_sessions_revoked',is_int($id)?$id:null,$error);$this->failure($error);}
    }

    public function resend(): void
    {
        $input=$this->request->postParameters();$id=filter_var($input['id_utilisateur']??null,FILTER_VALIDATE_INT);try{$this->postOnly($input,['id_utilisateur']);$id=filter_var($input['id_utilisateur']??null,FILTER_VALIDATE_INT);if($id===false||$id<1)throw new DomainException('Compte invalide.',422);$result=$this->accounts->resend((int)$id);Session::set('_admin_accounts_flash',$result['message']);Session::set('_admin_accounts_flash_type',$result['sent']?'success':'warning');Response::redirect('/admin/administrateurs');}catch(Throwable $error){$this->accounts->recordAdministrativeAttempt('admin_invitation_resent',is_int($id)?$id:null,$error);if($error instanceof DomainException&&$error->getCode()===429){Session::set('_admin_accounts_flash',$error->getMessage());Session::set('_admin_accounts_flash_type','warning');Response::redirect('/admin/administrateurs');return;}$this->failure($error);}
    }

    public function resendConfirm(): void
    {
        try{
            if($this->request->method()!=='GET')throw new DomainException('Méthode non autorisée.',405);
            $data=$this->accounts->resendPreview($this->request->queryInteger('id'));
            $this->render('admin/administrator-invitation-resend',$data+['title'=>'Confirmer le renvoi | Tout y est','adminPage'=>'administrators','csrfToken'=>CsrfMiddleware::token(),'pageScripts'=>['/assets/js/admin-account-invitations.js']],'admin');
        }catch(Throwable $error){$this->failure($error);}
    }

    public function emailChangeForm(): void
    {
        try{
            if($this->request->method()!=='GET')throw new DomainException('Méthode non autorisée.',405);
            $data=$this->accounts->emailChangeForm($this->request->queryInteger('id'));
            $this->render('admin/administrator-email-change',$data+['title'=>'Corriger une adresse e-mail | Tout y est','adminPage'=>'administrators','csrfToken'=>CsrfMiddleware::token(),'pageScripts'=>['/assets/js/admin-account-invitations.js']],'admin');
        }catch(Throwable $error){$this->failure($error);}
    }

    public function changeEmail(): void
    {
        $input=$this->request->postParameters();
        try{
            $this->postOnly($input,['id_utilisateur','email','email_confirmation','confirm_email_change']);
            $id=filter_var($input['id_utilisateur']??null,FILTER_VALIDATE_INT);
            if($id===false||$id<1||!is_string($input['email']??null)||!is_string($input['email_confirmation']??null))throw new DomainException('Formulaire invalide.',422);
            $this->accounts->changeEmail((int)$id,$input['email'],$input['email_confirmation'],($input['confirm_email_change']??null)==='1');
            Session::set('_admin_accounts_flash','Adresse e-mail corrigée. L’ancien lien a été invalidé; vous pouvez envoyer une nouvelle invitation à la nouvelle adresse.');Session::set('_admin_accounts_flash_type','success');
            Response::redirect('/admin/administrateurs');
        }catch(Throwable $error){
            $auditId=filter_var($input['id_utilisateur']??null,FILTER_VALIDATE_INT);
            $this->accounts->recordAdministrativeAttempt('admin_invitation_email_changed',$auditId===false||$auditId<1?null:(int)$auditId,$error);
            $status=$error instanceof DomainException?$error->getCode():503;http_response_code($status);
            try{$id=filter_var($input['id_utilisateur']??null,FILTER_VALIDATE_INT);$data=$id===false?null:$this->accounts->emailChangeForm((int)$id);if($data!==null){$this->render('admin/administrator-email-change',$data+['title'=>'Corriger une adresse e-mail | Tout y est','adminPage'=>'administrators','csrfToken'=>CsrfMiddleware::token(),'formError'=>$error->getMessage(),'old'=>$input,'pageScripts'=>['/assets/js/admin-account-invitations.js']],'admin');return;}}
            catch(Throwable $nested){$error=$nested;}
            $this->failure($error);
        }
    }

    private function postOnly(array $input,array $fields):void
    {
        if($this->request->method()!=='POST')throw new DomainException('Méthode non autorisée.',405);
        if(array_diff(array_keys($input),array_merge(['_token'],$fields)))throw new DomainException('Paramètres non autorisés.',422);
        if(!CsrfMiddleware::isValid($input['_token']??null))throw new DomainException('Session expirée. Rechargez la page.',419);
    }

    private function failure(Throwable $error):void
    {
        $status=$error instanceof DomainException&&in_array($error->getCode(),[401,403,404,405,409,410,419,422,428,429],true)?$error->getCode():503;
        if($status===429&&preg_match('/(\d+) seconde/',$error->getMessage(),$matches))header('Retry-After',(string)max(1,(int)$matches[1]));
        if(!$error instanceof DomainException)error_log('Admin account controller: '.get_class($error));
        $recentReauthentication=$status===428&&str_starts_with($error->getMessage(),'Confirmez à nouveau votre mot de passe');
        if($status===428){Session::set('_admin_accounts_flash','Votre confirmation récente a expiré. Aucune action n’a été effectuée. Confirmez votre mot de passe, puis relancez l’action.');Session::set('_admin_accounts_flash_type','warning');}
        if(in_array($status,[401,403,405,428],true)){(new AccessController())->failure($status,'/admin/administrateurs',false,$recentReauthentication);return;}
        http_response_code($status);echo htmlspecialchars($error instanceof DomainException?$error->getMessage():'Administration temporairement indisponible.',ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    }
}
