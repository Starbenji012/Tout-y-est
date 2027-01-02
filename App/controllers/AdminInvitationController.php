<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Controller;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Middleware\CsrfMiddleware;
use App\Services\AdminAccountService;
use DomainException;
use Throwable;

final class AdminInvitationController extends Controller
{
    public function __construct(private readonly AdminAccountService $accounts,private readonly Request $request){}

    public function index():void
    {
        header('Cache-Control: no-store');header('Referrer-Policy: no-referrer');$token=$this->request->queryParameters()['token']??'';
        try{if($this->request->method()!=='GET'||!is_string($token))throw new DomainException('Invitation invalide.',410);$invitation=$this->accounts->invitation($token);if(!$invitation)throw new DomainException('Cette invitation est invalide, expirée ou déjà utilisée.',410);$this->renderInvitation(['invitationToken'=>$token,'invitationUser'=>$invitation,'csrfToken'=>CsrfMiddleware::token()]);}
        catch(Throwable $error){http_response_code($error instanceof DomainException?$error->getCode():503);$this->renderInvitation(['invitationToken'=>'','invitationUser'=>null,'invitationError'=>$error instanceof DomainException?$error->getMessage():'Service temporairement indisponible.','csrfToken'=>CsrfMiddleware::token()]);}
    }

    public function accept():void
    {
        header('Cache-Control: no-store');header('Referrer-Policy: no-referrer');
        $input=$this->request->postParameters();
        try{if($this->request->method()!=='POST')throw new DomainException('Méthode non autorisée.',405);if(array_diff(array_keys($input),['_token','token','password','password_confirmation']))throw new DomainException('Formulaire invalide.',422);if(!CsrfMiddleware::isValid($input['_token']??null))throw new DomainException('Session expirée. Rechargez la page.',419);$token=$input['token']??'';$password=$input['password']??'';$confirmation=$input['password_confirmation']??'';if(!is_string($token)||!is_string($password)||!is_string($confirmation))throw new DomainException('Formulaire invalide.',422);$this->accounts->acceptInvitation($token,$password,$confirmation);Session::set('_admin_invitation_accepted_once',true);Response::redirect('/invitation-administrateur/confirmation');}
        catch(Throwable $error){$status=$error instanceof DomainException&&in_array($error->getCode(),[405,409,410,419,422,503],true)?$error->getCode():503;http_response_code($status);$invitation=is_string($input['token']??null)?$this->accounts->invitation($input['token']):null;$this->renderInvitation(['invitationToken'=>is_string($input['token']??null)?$input['token']:'','invitationUser'=>$invitation,'invitationError'=>$error instanceof DomainException?$error->getMessage():'Service temporairement indisponible.','csrfToken'=>CsrfMiddleware::token()]);}
    }

    public function confirmation():void
    {
        header('Cache-Control: no-store');header('Referrer-Policy: no-referrer');
        $accepted=Session::get('_admin_invitation_accepted_once')===true;
        Session::remove('_admin_invitation_accepted_once');
        if(!$accepted){http_response_code(410);$this->renderInvitation(['invitationError'=>'Cette confirmation n’est plus disponible. Vérifiez le lien reçu ou connectez-vous si votre compte est déjà activé.']);return;}
        $this->renderInvitation(['invitationAccepted'=>true,'sessionAlreadyAuthenticated'=>is_array(Session::get('user'))]);
    }

    private function renderInvitation(array $data):void
    {
        $this->render('auth/admin-invitation',$data+[
            'title'=>'Invitation administrateur | Tout y est',
            'pageStyles'=>['/assets/css/account.css'],
            'pageScripts'=>['/assets/js/account.js','/assets/js/admin-account-invitations.js'],
        ],'main');
    }
}
