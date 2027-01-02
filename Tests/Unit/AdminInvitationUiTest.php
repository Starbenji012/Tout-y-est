<?php
declare(strict_types=1);

$root=dirname(__DIR__,2);
require_once $root.'/App/core/Session.php';
require_once $root.'/App/services/AdminInvitationPolicy.php';
\App\Core\Session::set('user',['id'=>1]);
$assert=static function(bool $condition,string $message):void{if(!$condition)throw new RuntimeException($message);};
$render=static function(string $relative,array $data)use($root):string{extract($data,EXTR_SKIP);ob_start();require $root.'/App/views/'.$relative.'.php';return (string)ob_get_clean();};
$admin=[
    'rows'=>[[
        'id_utilisateur'=>17,'nom'=>'Test','prenom'=>'Administrateur','email'=>'admin-test@example.invalid','role'=>'admin','statut'=>'inactif',
        'pending_invitation'=>1,'has_invitation'=>1,'invitation_ever_accepted'=>0,'invitation_state'=>'smtp_failed',
        'invitation_expiration_label'=>'30/12/2026 à 14:30','can_change_email'=>true,'can_send_invitation'=>true,'resend_cooldown_remaining'=>0,
        'date_creation_label'=>'30/12/2026 à 13:00',
    ]],
    'query'=>'','total'=>1,'page'=>1,'pages'=>1,'csrfToken'=>'csrf-test-token',
];
$html=$render('admin/administrators',$admin);
$assert(str_contains($html,'Échec d’envoi connu')&&str_contains($html,'30/12/2026 à 14:30'),'L’état d’échec SMTP et l’expiration sont lisibles.');
$assert(str_contains($html,'/admin/administrateurs/email/modifier?id=17')&&str_contains($html,'/admin/administrateurs/invitation/renvoyer/confirmer?id=17'),'Les actions de correction et de renvoi demandent leur page dédiée.');
$assert(!str_contains($html,'statut" value="actif"'),'Un compte invité non activé ne reçoit pas d’action d’activation manuelle.');
$assert(str_contains($html,'name="_token" value="csrf-test-token"'),'Les formulaires administratifs conservent le CSRF.');

$resend=$render('admin/administrator-invitation-resend',['target'=>['id_utilisateur'=>17,'prenom'=>'Administrateur','nom'=>'Test','email'=>'admin-test@example.invalid'],'cooldownRemaining'=>0,'csrfToken'=>'csrf-test-token']);
$assert(str_contains($resend,'le précédent')&&str_contains($resend,'24 heures')&&str_contains($resend,'Confirmer le renvoi'),'Le renvoi annonce la validité centralisée de 24 heures et exige une confirmation POST.');
$email=$render('admin/administrator-email-change',['target'=>['id_utilisateur'=>17,'prenom'=>'Administrateur','nom'=>'Test','email'=>'admin-test@example.invalid'],'csrfToken'=>'csrf-test-token']);
$assert(str_contains($email,'Adresse actuelle')&&str_contains($email,'name="email_confirmation"')&&str_contains($email,'confirm_email_change')&&str_contains($email,'/admin/administrateurs/email/enregistrer'),'La correction montre l’adresse actuelle, confirme la nouvelle et conserve son endpoint protégé.');

$acceptance=$render('auth/admin-invitation',['invitationUser'=>['prenom'=>'Administrateur','nom'=>'Test'],'invitationToken'=>str_repeat('a',64),'csrfToken'=>'csrf-test-token']);
$assert(str_contains($acceptance,'account-access--invitation')&&str_contains($acceptance,'account-panel--invitation')&&str_contains($acceptance,'account-form--invitation'),'Le formulaire réutilise la structure compacte des écrans de compte.');
$assert(str_contains($acceptance,'ne peut être utilisé qu’une seule fois')&&str_contains($acceptance,'24 heures')&&str_contains($acceptance,'mot de passe personnel'),'Le destinataire choisit lui-même un mot de passe sur un lien unique valable 24 heures.');
$senderSource=(string)file_get_contents($root.'/App/services/SmtpEmailSender.php');
$assert(\App\Services\AdminInvitationPolicy::VALIDITY_HOURS===24&&str_contains($senderSource,'AdminInvitationPolicy::validityLabel()')&&!str_contains($senderSource,'48 heures'),'Les courriels et l’interface partagent la durée d’invitation centralisée de 24 heures.');
$httpBootstrap=(string)file_get_contents($root.'/Public/index.php');
$policyRequire=strpos($httpBootstrap,"App/services/AdminInvitationPolicy.php");
$accountServiceRequire=strpos($httpBootstrap,"App/services/AdminAccountService.php");
$assert($policyRequire!==false&&$accountServiceRequire!==false&&$policyRequire<$accountServiceRequire,'Le point d’entrée HTTP charge la politique avant le service et les vues Admin qui l’utilisent.');
$assert(substr_count($acceptance,'data-password-toggle')===2&&str_contains($acceptance,'Nouveau mot de passe')&&str_contains($acceptance,'Confirmer le mot de passe')&&str_contains($acceptance,'Activer mon compte'),'Les deux mots de passe ont leurs libellés et commandes accessibles, avec le bouton de soumission.');
$assert(str_contains($acceptance,'placeholder="Votre mot de passe personnel"')&&str_contains($acceptance,'Au moins 8 caractères, avec une lettre et un chiffre.'),'Le placeholder reste court et les règles sont expliquées une seule fois.');
$invalid=$render('auth/admin-invitation',['invitationUser'=>null,'invitationToken'=>'','invitationError'=>'Cette invitation est invalide, expirée ou déjà utilisée.']);
$assert(str_contains($invalid,'account-panel--invalid-link')&&str_contains($invalid,'role="alert"')&&str_contains($invalid,'invalide, expirée ou déjà utilisée')&&!str_contains($invalid,str_repeat('a',64)),'Les états invalides utilisent la même composition et ne réaffichent aucun jeton.');
$success=$render('auth/admin-invitation',['invitationAccepted'=>true,'sessionAlreadyAuthenticated'=>true]);
$assert(str_contains($success,'Votre compte est activé')&&str_contains($success,'Votre session actuelle n’a pas changé')&&str_contains($success,'fenêtre de navigation distincte'),'L’activation avec une autre session explique clairement que celle-ci reste inchangée.');
$accountCss=(string)file_get_contents($root.'/Public/assets/css/account.css');
$assert(preg_match('/\.account-invitation__alert\s*\{[^}]*margin:\s*var\(--spacing-md\) var\(--spacing-xl\)/',$accountCss)===1,'Le message de confirmation conserve une marge intérieure verticale et latérale dans la carte.');
$controller=(string)file_get_contents($root.'/App/controllers/AdminInvitationController.php');
$assert(str_contains($controller,"'/assets/css/account.css'")&&str_contains($controller,"'/assets/js/account.js'")&&str_contains($controller,"/invitation-administrateur/confirmation"),'La page charge les styles et commandes partagés, puis évite la route de connexion réservée aux invités après activation.');
$accountScript=(string)file_get_contents($root.'/Public/assets/js/account.js');
$assert(strpos($accountScript,'document.addEventListener("click"')<strpos($accountScript,'if (!view) return;'),'Les commandes afficher/masquer fonctionnent aussi sur l’invitation sans initialiser le formulaire Connexion/Inscription.');
$routes=(string)file_get_contents($root.'/Routes/web.php');
$assert(str_contains($routes,"'/invitation-administrateur/confirmation'"),'L’écran de confirmation reste accessible sans passer par le middleware Guest.');
$script=(string)file_get_contents($root.'/Public/assets/js/admin-account-invitations.js');
$assert(str_contains($script,'event.preventDefault()')&&str_contains($script,'button.disabled = true')&&str_contains($script,'aria-busy'),'Le garde-fou d’interface empêche une double soumission et annonce le traitement.');

echo "AdminInvitationUiTest: OK\n";
