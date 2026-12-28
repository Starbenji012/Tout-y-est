<?php
declare(strict_types=1);

namespace App\Services;

use App\Models\CustomerClaim;
use DomainException;
use PDO;
use Throwable;

/** Consultation et transitions Admin atomiques des réclamations. */
final class AdminClaimService
{
    public function __construct(
        private readonly PDO $database,
        private readonly AdminAccessService $access,
        private readonly CustomerClaim $claims,
        private readonly ?OrderNotificationOutbox $outbox = null,
    ) {}

    public function listing(mixed $status=''): array
    {
        $this->access->requireCurrentAdmin();
        if(!is_string($status)||!in_array($status,['','recue','en_traitement','cloturee'],true))throw new DomainException('Filtre de réclamation invalide.',422);
        $rows=$this->claims->listing($status);
        foreach($rows as &$row){$row['statusLabel']=CustomerClaimService::statusLabel((string)$row['statut']);$row['reasonLabel']=CustomerClaimService::reasonLabel((string)$row['motif']);$row['dateLabel']=(new \DateTimeImmutable((string)$row['date_creation']))->format('d/m/Y à H:i');$row['client']=trim($row['prenom'].' '.$row['nom']);}unset($row);
        return ['claims'=>$rows,'status'=>$status];
    }

    public function detail(int $claimId): array
    {
        $this->access->requireCurrentAdmin();
        $row=$claimId>0?$this->claims->find($claimId):null;
        if(!$row)throw new DomainException('Réclamation introuvable.',404);
        $row['statusLabel']=CustomerClaimService::statusLabel((string)$row['statut']);$row['reasonLabel']=CustomerClaimService::reasonLabel((string)$row['motif']);
        $row['dateLabel']=(new \DateTimeImmutable((string)$row['date_creation']))->format('d/m/Y à H:i');$row['client']=trim($row['prenom'].' '.$row['nom']);
        return ['claim'=>$row];
    }

    public function transition(int $claimId,mixed $status,mixed $response=''): array
    {
        $this->access->requireCurrentAdmin();
        if(!in_array($status,['en_traitement','cloturee'],true))throw new DomainException('Transition de réclamation invalide.',422);
        $response=$status==='cloturee'?self::resolution($response):null;
        $this->database->beginTransaction();
        try{
            $adminId=$this->access->requireCurrentAdmin(true);
            $claim=$claimId>0?$this->claims->lock($claimId):null;
            if(!$claim)throw new DomainException('Réclamation introuvable.',404);
            $allowed=($claim['statut']==='recue'&&in_array($status,['en_traitement','cloturee'],true))||($claim['statut']==='en_traitement'&&$status==='cloturee');
            if(!$allowed)throw new DomainException('Cette réclamation a déjà évolué. Actualisez la page.',409);
            $this->claims->updateStatus($claimId,$adminId,$status,$response);
            if($status==='cloturee')$this->outbox?->enqueueClaimClosed($claimId);
            $this->database->commit();
            return ['id'=>$claimId,'status'=>$status,'message'=>$status==='cloturee'?'Réclamation clôturée. Le client recevra votre réponse.':'Réclamation passée en traitement.'];
        }catch(Throwable $error){if($this->database->inTransaction())$this->database->rollBack();throw $error;}
    }

    private static function resolution(mixed $value): string
    {
        if(!is_string($value)||preg_match('//u',$value)!==1)throw new DomainException('Rédigez une réponse de 1 à 2 000 caractères pour clôturer la réclamation.',422);
        $value=trim($value);$length=function_exists('mb_strlen')?mb_strlen($value,'UTF-8'):strlen($value);
        if($length<1||$length>2000||preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/',$value))throw new DomainException('Rédigez une réponse de 1 à 2 000 caractères pour clôturer la réclamation.',422);
        return $value;
    }
}
