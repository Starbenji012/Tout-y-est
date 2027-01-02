<?php
declare(strict_types=1);

namespace App\Services;

use App\Contracts\AdminInvitationSender;
use DomainException;
use PDO;
use Throwable;

/** Account lifecycle and invitation service. Invitation email is always sent after its transaction commits. */
final class AdminAccountService
{
    public function __construct(
        private readonly PDO $database,
        private readonly AdminAccessService $access,
        private readonly AdminActivityLogger $activity,
        private readonly ?AdminInvitationSender $sender = null,
    ) {}

    /** Persist a failed/declined HTTP attempt after its business transaction has ended. */
    public function recordAdministrativeAttempt(string $action, ?int $targetId, Throwable $error): void
    {
        if (!in_array($action, [
            'admin_invitation_created','admin_invitation_resent','admin_invitation_email_changed','admin_access_suspended',
            'admin_access_restored','admin_sessions_revoked','admin_activated','admin_deactivated',
        ], true)) return;

        try {
            $identity = $this->access->currentIdentityForAudit();
            if ($identity === null) return;
            if ($error instanceof DomainException && in_array($error->getCode(), [405,422], true)) return;
            $refused = $error instanceof DomainException
                && in_array($error->getCode(), [401,403,404,409,410,419,428,429], true);
            $result = $refused ? 'refused' : 'failure';
            $summary = $refused
                ? 'Action refusée : ' . $error->getMessage()
                : ($error instanceof \PDOException
                    ? 'Échec d’accès aux données; aucune modification n’a été confirmée.'
                    : 'Échec technique; aucune modification n’a été confirmée.');
            $this->activity->record($identity['id'], $identity['role'], $action, 'user', $targetId, $summary, $result);
        } catch (Throwable) {
            // A journal outage must not replace the original response or expose database details.
            error_log('Administrative action audit failed.');
        }
    }

    public function listing(array $input = []): array
    {
        $this->access->requireSuperAdmin();
        $query = $input['q'] ?? ''; $pageRaw = $input['page'] ?? '1';
        if (!is_string($query) || !mb_check_encoding($query,'UTF-8') || !is_string($pageRaw) || mb_strlen($query)>100 || preg_match('/[\x00-\x1F\x7F]/',$query) || !ctype_digit($pageRaw) || (int)$pageRaw<1 || (int)$pageRaw>1000000) throw new DomainException('Recherche invalide.',422);
        $query=trim($query);$where="u.role IN ('admin','super_admin')";$params=[];
        if($query!==''){$where.=" AND (u.nom LIKE :q_name OR u.prenom LIKE :q_first OR u.email LIKE :q_email)";$params=['q_name'=>'%'.$query.'%','q_first'=>'%'.$query.'%','q_email'=>'%'.$query.'%'];}
        $count=$this->database->prepare('SELECT COUNT(*) FROM utilisateur u WHERE '.$where);$count->execute($params);$total=(int)$count->fetchColumn();
        $statement=$this->database->prepare("SELECT u.id_utilisateur,u.nom,u.prenom,u.email,u.role,u.statut,u.admin_access_suspended_at,u.date_creation,
            CASE WHEN invitation.id_invitation IS NOT NULL AND invitation.date_acceptation_utc IS NULL AND invitation.date_revocation_utc IS NULL THEN 1 ELSE 0 END AS pending_invitation,
            invitation.date_expiration_utc AS invitation_expiration_utc,
            invitation.date_envoi_utc AS invitation_smtp_accepted_at,
            invitation.date_creation_utc AS latest_invitation_created_at,
            CASE WHEN invitation.id_invitation IS NULL THEN 0 ELSE 1 END AS has_invitation,
            CASE WHEN accepted.id_utilisateur IS NULL THEN 0 ELSE 1 END AS invitation_ever_accepted,
            CASE WHEN failed.id_cible IS NULL THEN 0 ELSE 1 END AS latest_invitation_failed
            FROM utilisateur u
            LEFT JOIN (
                SELECT i.id_invitation,i.id_utilisateur,i.date_expiration_utc,i.date_envoi_utc,i.date_creation_utc,i.date_acceptation_utc,i.date_revocation_utc
                FROM admin_invitation i
                JOIN (
                    SELECT id_utilisateur,MAX(id_invitation) AS id_invitation
                    FROM admin_invitation
                    GROUP BY id_utilisateur
                ) latest ON latest.id_invitation=i.id_invitation
            ) invitation ON invitation.id_utilisateur=u.id_utilisateur
            LEFT JOIN (SELECT DISTINCT id_utilisateur FROM admin_invitation WHERE date_acceptation_utc IS NOT NULL) accepted ON accepted.id_utilisateur=u.id_utilisateur
            LEFT JOIN (
                SELECT j.id_cible,MAX(j.date_creation_utc) AS failed_at
                FROM journal_activite_admin j
                WHERE j.type_cible='user' AND j.action='admin_invitation_sent' AND j.resultat='failure'
                GROUP BY j.id_cible
            ) failed ON failed.id_cible=u.id_utilisateur AND failed.failed_at>=invitation.date_creation_utc
            WHERE ".$where." ORDER BY CASE WHEN u.role='super_admin' THEN 0 ELSE 1 END,u.nom,u.prenom,u.id_utilisateur LIMIT 20 OFFSET :offset");
        foreach($params as $key=>$value)$statement->bindValue(':'.$key,$value);$statement->bindValue(':offset',((int)$pageRaw-1)*20,PDO::PARAM_INT);$statement->execute();
        $rows=$statement->fetchAll();$kinshasa=new \DateTimeZone('Africa/Kinshasa');
        foreach($rows as &$row){
            try{$row['date_creation_label']=(new \DateTimeImmutable((string)$row['date_creation'],$kinshasa))->format('d/m/Y à H:i');}
            catch(\Throwable){$row['date_creation_label']='Date non disponible';}
            $row['invitation_state']='';
            if((int)$row['pending_invitation']===1){
                if($row['invitation_expiration_utc']!==null&&strtotime((string)$row['invitation_expiration_utc'].' UTC')<=time())$row['invitation_state']='expired';
                elseif($row['invitation_smtp_accepted_at']===null)$row['invitation_state']=(int)$row['latest_invitation_failed']===1?'smtp_failed':'prepared';
                else $row['invitation_state']='smtp_accepted';
            }
            $row['can_change_email']=$row['role']==='admin'&&strtolower((string)$row['statut'])==='inactif'&&(int)$row['invitation_ever_accepted']===0;
            $row['can_send_invitation']=$row['role']==='admin'&&strtolower((string)$row['statut'])==='inactif'&&(int)$row['invitation_ever_accepted']===0;
            $row['admin_access_suspended']=$row['admin_access_suspended_at']!==null;
            $row['can_suspend_admin_access']=in_array(strtolower((string)$row['statut']),['actif','active'],true)&&!$row['admin_access_suspended'];
            $row['can_restore_admin_access']=in_array(strtolower((string)$row['statut']),['actif','active'],true)&&$row['admin_access_suspended'];
            $row['resend_cooldown_remaining']=$row['latest_invitation_created_at']===null?0:$this->cooldownRemaining((string)$row['latest_invitation_created_at']);
            $row['invitation_expiration_label']=$row['invitation_expiration_utc']===null?null:$this->kinshasaDate((string)$row['invitation_expiration_utc']);
        }
        unset($row);
        return ['rows'=>$rows,'total'=>$total,'page'=>(int)$pageRaw,'pages'=>max(1,(int)ceil($total/20)),'query'=>$query];
    }

    public function invite(array $input): array
    {
        $actor=$this->access->requireSuperAdmin(true);
        $last=is_string($input['nom']??null)?trim($input['nom']):'';$first=is_string($input['prenom']??null)?trim($input['prenom']):'';$email=is_string($input['email']??null)?strtolower(trim($input['email'])):'';
        if(!mb_check_encoding($last,'UTF-8')||!mb_check_encoding($first,'UTF-8')||mb_strlen($last)<2||mb_strlen($last)>100||preg_match('/[\x00-\x1F\x7F]/',$last)||mb_strlen($first)<2||mb_strlen($first)>100||preg_match('/[\x00-\x1F\x7F]/',$first)||filter_var($email,FILTER_VALIDATE_EMAIL)===false||strlen($email)>254)throw new DomainException('Vérifiez le nom, le prénom et l’adresse e-mail.',422);
        $token=bin2hex(random_bytes(32));$created=null;
        $this->database->beginTransaction();
        try{
            $actor=$this->access->requireSuperAdmin(true,true);
            $existing=$this->database->prepare('SELECT id_utilisateur,role,statut FROM utilisateur WHERE email=? FOR UPDATE');$existing->execute([$email]);$existingAccount=$existing->fetch();
            if($existingAccount){
                $pending=$this->database->prepare('SELECT 1 FROM admin_invitation WHERE id_utilisateur=? AND date_acceptation_utc IS NULL AND date_revocation_utc IS NULL AND date_expiration_utc>UTC_TIMESTAMP() LIMIT 1');$pending->execute([$existingAccount['id_utilisateur']]);
                if($existingAccount['role']==='admin'&&$existingAccount['statut']==='inactif'&&$pending->fetchColumn())throw new DomainException('Une invitation valide existe déjà pour cette adresse. Utilisez les actions du compte existant.',409);
                throw new DomainException('Cette adresse e-mail est déjà associée à un compte.',409);
            }
            $user=$this->database->prepare('INSERT INTO utilisateur(nom,prenom,email,telephone,mot_de_passe,role,statut,date_creation) VALUES(?,?,?,NULL,?,\'admin\',\'inactif\',NOW())');
            $user->execute([$last,$first,$email,password_hash(bin2hex(random_bytes(48)),PASSWORD_DEFAULT)]);$created=(int)$this->database->lastInsertId();
            $this->insertInvitation($created,$actor,hash('sha256',$token));
            $this->activity->record($actor,'super_admin','admin_created','user',$created,'Compte Admin créé et invitation préparée.');
            $this->activity->record($actor,'super_admin','admin_invitation_created','invitation',$created,'Invitation Admin créée, à usage unique.');
            $this->database->commit();
        }catch(Throwable $error){if($this->database->inTransaction())$this->database->rollBack();if($error instanceof \PDOException&&($error->errorInfo[1]??0)===1062)$error=new DomainException('Cette adresse e-mail est déjà associée à un compte.',409,$error);throw $error;}
        $sent=$this->deliver($created,$email,trim($first.' '.$last),$token,$actor,'admin_invitation_sent');
        return ['id'=>$created,'sent'=>$sent,'message'=>$sent?'Invitation envoyée. Le destinataire dispose de '.AdminInvitationPolicy::validityLabel().' pour définir lui-même son mot de passe et activer son compte. Le serveur de messagerie a accepté le message, sans garantie de réception.':'Le compte et l’invitation sont enregistrés, mais le serveur de messagerie n’a pas accepté le message. Une nouvelle tentative sera possible après le délai de sécurité de 60 secondes.'];
    }

    public function setStatus(int $targetId,string $status): void
    {
        $actor=$this->access->requireSuperAdmin(true);
        if($targetId<1||!in_array($status,['actif','inactif'],true))throw new DomainException('Action de compte invalide.',422);
        $this->database->beginTransaction();
        try{
            $actor=$this->access->requireSuperAdmin(true,true);
            $lock=$this->database->prepare('SELECT id_utilisateur,role,statut FROM utilisateur WHERE id_utilisateur=? FOR UPDATE');$lock->execute([$targetId]);$target=$lock->fetch();
            if(!$target||!in_array($target['role'],['admin','super_admin'],true))throw new DomainException('Compte administrateur introuvable.',404);
            if($targetId===$actor)throw new DomainException('Un Super Admin ne peut pas modifier son propre accès ici.',409);
            if($target['statut']===$status){$this->database->commit();return;}
            if($status==='actif'&&$target['statut']==='inactif'){
                $unaccepted=$this->database->prepare('SELECT 1 FROM admin_invitation pending WHERE pending.id_utilisateur=? AND pending.date_acceptation_utc IS NULL AND NOT EXISTS (SELECT 1 FROM admin_invitation accepted WHERE accepted.id_utilisateur=pending.id_utilisateur AND accepted.date_acceptation_utc IS NOT NULL) LIMIT 1');$unaccepted->execute([$targetId]);
                if($unaccepted->fetchColumn())throw new DomainException('Ce compte doit d’abord accepter son invitation et définir son mot de passe.',409);
            }
            if($target['role']==='super_admin'&&$status==='inactif'){
                $active=$this->database->query("SELECT id_utilisateur FROM utilisateur WHERE role='super_admin' AND statut IN ('actif','active') AND admin_access_suspended_at IS NULL FOR UPDATE")->fetchAll();
                if(count($active)<=1)throw new DomainException('Le dernier Super Admin actif ne peut pas être désactivé.',409);
            }
            $update=$this->database->prepare('UPDATE utilisateur SET statut=?,auth_session_version=auth_session_version+1 WHERE id_utilisateur=?');$update->execute([$status,$targetId]);
            $verb=$status==='actif'?'admin_activated':'admin_deactivated';
            $this->activity->record($actor,'super_admin',$verb,'user',$targetId,$status==='actif'?'Compte administrateur activé; anciennes sessions révoquées.':'Compte administrateur désactivé; sessions révoquées.');
            $this->database->commit();
        }catch(Throwable $error){if($this->database->inTransaction())$this->database->rollBack();throw $error;}
    }

    /** Change only administrative authorization; the storefront account and its sessions remain intact. */
    public function setAdminAccessSuspended(int $targetId, bool $suspended): void
    {
        $actor=$this->access->requireSuperAdmin(true);
        $actorRole=$this->access->currentAdminIdentity()['role'];
        if($targetId<1)throw new DomainException('Compte administrateur introuvable.',404);
        $this->database->beginTransaction();
        try{
            $actor=$this->access->requireSuperAdmin(true,true);
            $actorRole=$this->access->currentAdminIdentity(true)['role'];
            $query=$this->database->prepare("SELECT id_utilisateur,role,statut,admin_access_suspended_at FROM utilisateur WHERE id_utilisateur=? AND role IN ('admin','super_admin') FOR UPDATE");
            $query->execute([$targetId]);$target=$query->fetch();
            if(!$target)throw new DomainException('Compte administrateur introuvable.',404);
            if($targetId===$actor)throw new DomainException('Vous ne pouvez pas suspendre ou rétablir votre propre accès Admin.',409);
            if(!in_array(strtolower((string)$target['statut']),['actif','active'],true))throw new DomainException('Le compte utilisateur est désactivé; son accès Admin ne peut pas être modifié.',409);
            $currentlySuspended=$target['admin_access_suspended_at']!==null;
            if($currentlySuspended===$suspended)throw new DomainException($suspended?'Les accès Admin sont déjà suspendus.':'Les accès Admin sont déjà rétablis.',409);
            if($suspended&&$target['role']==='super_admin'){
                $available=$this->database->query("SELECT id_utilisateur FROM utilisateur WHERE role='super_admin' AND statut IN ('actif','active') AND admin_access_suspended_at IS NULL FOR UPDATE")->fetchAll();
                if(count($available)<=1)throw new DomainException('Le dernier Super Admin disposant d’un accès ne peut pas être suspendu.',409);
            }
            $update=$this->database->prepare('UPDATE utilisateur SET admin_access_suspended_at = '.($suspended?'UTC_TIMESTAMP()':'NULL').', admin_access_version=admin_access_version+1 WHERE id_utilisateur=?');
            $update->execute([$targetId]);
            $this->activity->record($actor,(string)$actorRole,$suspended?'admin_access_suspended':'admin_access_restored','user',$targetId,$suspended?'Accès Admin suspendu; session boutique conservée, autorisations Admin invalidées.':'Accès Admin rétabli; une nouvelle authentification administrative est requise.');
            $this->database->commit();
        }catch(Throwable $error){
            if($this->database->inTransaction())$this->database->rollBack();
            throw $error;
        }
    }

    public function deactivationForm(int $targetId): array
    {
        $actor=$this->access->requireSuperAdmin(true);
        if($targetId<1)throw new DomainException('Compte administrateur introuvable.',404);
        $query=$this->database->prepare("SELECT id_utilisateur,nom,prenom,email,role,statut FROM utilisateur WHERE id_utilisateur=? AND role IN ('admin','super_admin')");$query->execute([$targetId]);$target=$query->fetch();
        if(!$target)throw new DomainException('Compte administrateur introuvable.',404);
        if($targetId===$actor)throw new DomainException('Un Super Admin ne peut pas désactiver son propre accès ici.',409);
        if($target['statut']!=='actif'&&$target['statut']!=='active')throw new DomainException('Ce compte est déjà inactif.',409);
        return ['target'=>$target];
    }

    public function adminAccessForm(int $targetId): array
    {
        $actor=$this->access->requireSuperAdmin(true);
        if($targetId<1)throw new DomainException('Compte administrateur introuvable.',404);
        $query=$this->database->prepare("SELECT id_utilisateur,nom,prenom,role,statut FROM utilisateur WHERE id_utilisateur=? AND role IN ('admin','super_admin') AND admin_access_suspended_at IS NULL");
        $query->execute([$targetId]);$target=$query->fetch();
        if(!$target)throw new DomainException('Ce compte ne possède pas actuellement d’accès Admin rétablissable.',409);
        if($targetId===$actor)throw new DomainException('Vous ne pouvez pas suspendre votre propre accès Admin.',409);
        if(!in_array(strtolower((string)$target['statut']),['actif','active'],true))throw new DomainException('Le compte utilisateur est désactivé.',409);
        return ['target'=>$target];
    }

    public function emailChangeForm(int $targetId): array
    {
        $this->access->requireSuperAdmin(true);
        if($targetId<1)throw new DomainException('Compte Admin introuvable.',404);
        $query=$this->database->prepare("SELECT id_utilisateur,nom,prenom,email,statut FROM utilisateur WHERE id_utilisateur=? AND role='admin'");$query->execute([$targetId]);$target=$query->fetch();
        if(!$target)throw new DomainException('Compte Admin introuvable.',404);
        if($target['statut']!=='inactif')throw new DomainException('L’adresse ne peut être corrigée que pour un compte encore inactif.',409);
        $accepted=$this->database->prepare('SELECT 1 FROM admin_invitation WHERE id_utilisateur=? AND date_acceptation_utc IS NOT NULL LIMIT 1');$accepted->execute([$targetId]);
        if($accepted->fetchColumn())throw new DomainException('Ce compte a déjà accepté une invitation. Son adresse ne peut plus être modifiée ici.',409);
        return ['target'=>$target];
    }

    public function changeEmail(int $targetId,string $email,string $confirmation,bool $confirmed): void
    {
        $actor=$this->access->requireSuperAdmin(true);
        $email=strtolower(trim($email));$confirmation=strtolower(trim($confirmation));
        if(!$confirmed)throw new DomainException('Confirmez explicitement la modification avant de poursuivre.',422);
        if(filter_var($email,FILTER_VALIDATE_EMAIL)===false||strlen($email)>254||!hash_equals($email,$confirmation))throw new DomainException('Vérifiez l’adresse e-mail et sa confirmation.',422);

        $this->database->beginTransaction();
        try{
            $actor=$this->access->requireSuperAdmin(true,true);
            $user=$this->database->prepare("SELECT id_utilisateur,nom,prenom,email,statut FROM utilisateur WHERE id_utilisateur=? AND role='admin' FOR UPDATE");$user->execute([$targetId]);$target=$user->fetch();
            if(!$target)throw new DomainException('Compte Admin introuvable.',404);
            if($target['statut']!=='inactif')throw new DomainException('L’adresse ne peut être corrigée que pour un compte encore inactif.',409);
            if(hash_equals(strtolower((string)$target['email']),$email))throw new DomainException('Choisissez une adresse différente de l’adresse actuelle.',422);
            $accepted=$this->database->prepare('SELECT 1 FROM admin_invitation WHERE id_utilisateur=? AND date_acceptation_utc IS NOT NULL LIMIT 1');$accepted->execute([$targetId]);
            if($accepted->fetchColumn())throw new DomainException('Ce compte a déjà accepté une invitation. Son adresse ne peut plus être modifiée ici.',409);

            $invalidate=$this->database->prepare('UPDATE admin_invitation SET date_revocation_utc=UTC_TIMESTAMP() WHERE id_utilisateur=? AND date_acceptation_utc IS NULL AND date_revocation_utc IS NULL');$invalidate->execute([$targetId]);
            if($invalidate->rowCount()>0)$this->activity->record($actor,'super_admin','admin_invitation_invalidated','invitation',$targetId,'Ancien lien invalidé lors de la correction de l’adresse.');
            $update=$this->database->prepare('UPDATE utilisateur SET email=? WHERE id_utilisateur=?');$update->execute([$email,$targetId]);
            $this->activity->record($actor,'super_admin','admin_invitation_email_changed','user',$targetId,'Adresse d’un compte Admin invité corrigée; le compte reste inactif.');
            $this->database->commit();
        }catch(Throwable $error){
            if($this->database->inTransaction())$this->database->rollBack();
            if($error instanceof \PDOException&&($error->errorInfo[1]??0)===1062)throw new DomainException('Cette adresse e-mail est déjà utilisée par un autre compte.',409,$error);
            throw $error;
        }
    }

    public function revokeSessions(int $targetId): void
    {
        $actor=$this->access->requireSuperAdmin(true);
        $actorRole=$this->access->currentAdminIdentity()['role'];
        $this->database->beginTransaction();
        try{
            $actor=$this->access->requireSuperAdmin(true,true);
            $actorRole=$this->access->currentAdminIdentity(true)['role'];
            $query=$this->database->prepare("SELECT role FROM utilisateur WHERE id_utilisateur=? AND role IN ('admin','super_admin') FOR UPDATE");$query->execute([$targetId]);
            if(!$query->fetchColumn())throw new DomainException('Compte administrateur introuvable.',404);
            if($targetId===$actor)throw new DomainException('Pour révoquer votre propre session, utilisez Se déconnecter.',409);
            $update=$this->database->prepare('UPDATE utilisateur SET auth_session_version=auth_session_version+1 WHERE id_utilisateur=?');$update->execute([$targetId]);
            $this->activity->record($actor,'super_admin','admin_sessions_revoked','user',$targetId,'Toutes les sessions du compte ont été révoquées.');
            $this->database->commit();
        }catch(Throwable $error){if($this->database->inTransaction())$this->database->rollBack();throw $error;}
    }

    public function resend(int $targetId): array
    {
        $this->access->requireSuperAdmin(true);$token=bin2hex(random_bytes(32));
        $this->database->beginTransaction();
        try{
            $actor=$this->access->requireSuperAdmin(true,true);$query=$this->database->prepare("SELECT id_utilisateur,nom,prenom,email,statut FROM utilisateur WHERE id_utilisateur=? AND role='admin' FOR UPDATE");$query->execute([$targetId]);$user=$query->fetch();
            if(!$user)throw new DomainException('Compte Admin introuvable.',404);
            if($user['statut']!=='inactif')throw new DomainException('Une invitation ne peut être renvoyée qu’à un compte encore inactif.',409);
            $accepted=$this->database->prepare('SELECT 1 FROM admin_invitation WHERE id_utilisateur=? AND date_acceptation_utc IS NOT NULL LIMIT 1');$accepted->execute([$targetId]);
            if($accepted->fetchColumn())throw new DomainException('Ce compte a déjà accepté une invitation. Réactivez-le directement si cela est autorisé.',409);
            $remaining=$this->cooldownRemainingForUser($targetId);
            if($remaining>0)throw new DomainException('Patientez encore '.$remaining.' seconde(s) avant de renvoyer l’invitation.',429);
            $invalidate=$this->database->prepare('UPDATE admin_invitation SET date_revocation_utc=UTC_TIMESTAMP() WHERE id_utilisateur=? AND date_acceptation_utc IS NULL AND date_revocation_utc IS NULL');$invalidate->execute([$targetId]);
            if($invalidate->rowCount()>0)$this->activity->record($actor,'super_admin','admin_invitation_invalidated','invitation',$targetId,'Ancien lien invalidé lors du renvoi de l’invitation.');
            $this->insertInvitation($targetId,$actor,hash('sha256',$token));
            $this->activity->record($actor,'super_admin','admin_invitation_resent','invitation',$targetId,'Invitation Admin renouvelée; l’ancienne invitation est révoquée.');
            $this->database->commit();
        }catch(Throwable $error){if($this->database->inTransaction())$this->database->rollBack();throw $error;}
        $sent=$this->deliver($targetId,$user['email'],trim($user['prenom'].' '.$user['nom']),$token,$actor,'admin_invitation_sent');
        return ['sent'=>$sent,'message'=>$sent?'Invitation renvoyée. Le lien précédent est maintenant invalide; le destinataire dispose de '.AdminInvitationPolicy::validityLabel().' pour définir son mot de passe. Le serveur de messagerie a accepté le message, sans garantie de réception.':'Le nouveau lien est enregistré et l’ancien est invalidé, mais le serveur de messagerie n’a pas accepté le message. Une autre tentative sera possible après 60 secondes.'];
    }

    public function resendPreview(int $targetId): array
    {
        $this->access->requireSuperAdmin(true);
        if($targetId<1)throw new DomainException('Compte Admin introuvable.',404);
        $query=$this->database->prepare("SELECT id_utilisateur,nom,prenom,email,statut FROM utilisateur WHERE id_utilisateur=? AND role='admin'");$query->execute([$targetId]);$target=$query->fetch();
        if(!$target)throw new DomainException('Compte Admin introuvable.',404);
        if($target['statut']!=='inactif')throw new DomainException('Une invitation ne peut être renvoyée qu’à un compte encore inactif.',409);
        $accepted=$this->database->prepare('SELECT 1 FROM admin_invitation WHERE id_utilisateur=? AND date_acceptation_utc IS NOT NULL LIMIT 1');$accepted->execute([$targetId]);
        if($accepted->fetchColumn())throw new DomainException('Ce compte a déjà accepté son invitation.',409);
        return ['target'=>$target,'cooldownRemaining'=>$this->cooldownRemainingForUser($targetId)];
    }

    public function invitation(string $token): ?array
    {
        if(preg_match('/^[a-f0-9]{64}$/D',$token)!==1)return null;
        $statement=$this->database->prepare("SELECT i.id_invitation,i.id_utilisateur,u.nom,u.prenom,u.email FROM admin_invitation i JOIN utilisateur u ON u.id_utilisateur=i.id_utilisateur WHERE i.token_hash=? AND i.date_acceptation_utc IS NULL AND i.date_revocation_utc IS NULL AND i.date_expiration_utc>UTC_TIMESTAMP() AND u.role IN ('admin','super_admin') AND u.statut='inactif' LIMIT 1");$statement->execute([hash('sha256',$token)]);return $statement->fetch()?:null;
    }

    public function acceptInvitation(string $token,string $password,string $confirmation): void
    {
        if(preg_match('/^[a-f0-9]{64}$/D',$token)!==1||strlen($password)<8||strlen($password)>4096||!preg_match('/[A-Za-z]/',$password)||!preg_match('/\d/',$password)||!hash_equals($password,$confirmation))throw new DomainException('Choisissez un mot de passe d’au moins 8 caractères, avec une lettre et un chiffre, puis confirmez-le.',422);
        $this->database->beginTransaction();
        try{
            // Lock account first, like resend/email correction, then revalidate and lock the invitation.
            $lookup=$this->database->prepare('SELECT id_utilisateur FROM admin_invitation WHERE token_hash=?');$lookup->execute([hash('sha256',$token)]);$userId=$lookup->fetchColumn();
            if(!$userId)throw new DomainException('Cette invitation est invalide, expirée ou déjà utilisée.',410);
            $userLock=$this->database->prepare('SELECT id_utilisateur,role,statut FROM utilisateur WHERE id_utilisateur=? FOR UPDATE');$userLock->execute([(int)$userId]);$target=$userLock->fetch();
            $statement=$this->database->prepare("SELECT i.id_invitation,i.id_utilisateur FROM admin_invitation i WHERE i.token_hash=? AND i.id_utilisateur=? AND i.date_acceptation_utc IS NULL AND i.date_revocation_utc IS NULL AND i.date_expiration_utc>UTC_TIMESTAMP() FOR UPDATE");$statement->execute([hash('sha256',$token),(int)$userId]);$invitation=$statement->fetch();
            if(!$invitation)throw new DomainException('Cette invitation est invalide, expirée ou déjà utilisée.',410);
            if(!$target||!in_array($target['role'],['admin','super_admin'],true)||$target['statut']!=='inactif')throw new DomainException('Ce compte ne peut plus accepter cette invitation.',409);
            $update=$this->database->prepare("UPDATE utilisateur SET mot_de_passe=?,statut='actif',email_verified_at=COALESCE(email_verified_at,UTC_TIMESTAMP()),auth_session_version=auth_session_version+1 WHERE id_utilisateur=?");$update->execute([password_hash($password,PASSWORD_DEFAULT),$invitation['id_utilisateur']]);
            $this->database->prepare('UPDATE admin_invitation SET date_acceptation_utc=UTC_TIMESTAMP() WHERE id_invitation=?')->execute([$invitation['id_invitation']]);
            $this->activity->record(null,'system','admin_invitation_accepted','user',(int)$invitation['id_utilisateur'],'Invitation acceptée et compte activé.');
            $this->activity->record(null,'system','admin_activated','user',(int)$invitation['id_utilisateur'],'Compte activé après acceptation de l’invitation.');
            $this->database->commit();
        }catch(Throwable $error){if($this->database->inTransaction())$this->database->rollBack();throw $error;}
    }

    private function insertInvitation(int $userId,int $creator,string $hash): void
    {
        $statement=$this->database->prepare('INSERT INTO admin_invitation(id_utilisateur,id_createur,token_hash,date_creation_utc,date_expiration_utc) VALUES(?,?,?,UTC_TIMESTAMP(),DATE_ADD(UTC_TIMESTAMP(),INTERVAL '.AdminInvitationPolicy::VALIDITY_HOURS.' HOUR))');$statement->execute([$userId,$creator,$hash]);
    }

    private function deliver(int $targetId,string $email,string $name,string $token,int $actor,string $action): bool
    {
        $sent=$this->sender?->sendAdminInvitation($email,$name,$token)??false;
        if($sent){$this->database->prepare('UPDATE admin_invitation SET date_envoi_utc=UTC_TIMESTAMP() WHERE id_utilisateur=? AND token_hash=?')->execute([$targetId,hash('sha256',$token)]);}
        $this->activity->record($actor,'super_admin',$action,'user',$targetId,$sent?'Invitation transmise par e-mail.':'Échec de transmission de l’invitation par e-mail.',$sent?'success':'failure');
        return $sent;
    }

    private function cooldownRemainingForUser(int $userId): int
    {
        $query=$this->database->prepare('SELECT date_creation_utc FROM admin_invitation WHERE id_utilisateur=? ORDER BY id_invitation DESC LIMIT 1');$query->execute([$userId]);$created=$query->fetchColumn();
        return $created===false?0:$this->cooldownRemaining((string)$created);
    }

    private function cooldownRemaining(string $createdAt): int
    {
        try{$created=(new \DateTimeImmutable($createdAt,new \DateTimeZone('UTC')))->getTimestamp();}
        catch(\Throwable){return 60;}
        return max(0,60-(time()-$created));
    }

    private function kinshasaDate(string $utcDate): string
    {
        try{return (new \DateTimeImmutable($utcDate,new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone('Africa/Kinshasa'))->format('d/m/Y à H:i');}
        catch(\Throwable){return 'Date non disponible';}
    }
}
