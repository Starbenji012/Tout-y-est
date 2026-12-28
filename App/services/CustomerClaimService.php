<?php
declare(strict_types=1);

namespace App\Services;

use App\Models\CustomerClaim;
use DomainException;
use PDO;
use PDOException;
use Throwable;

/** Réclamations V1 : aucune transition n'écrit dans les commandes, paiements ou stocks. */
final class CustomerClaimService
{
    private const REASONS = ['produit_endommage','produit_non_conforme','article_manquant','autre'];

    public function __construct(
        private readonly PDO $database,
        private readonly CustomerClaim $claims,
        private readonly ?OrderNotificationOutbox $outbox = null,
    ) {}

    public function forOrder(int $userId, int $orderId): array
    {
        $query = $this->database->prepare('SELECT statut FROM commande WHERE id_commande=? AND id_utilisateur=?');
        $query->execute([$orderId,$userId]);
        $status = $query->fetchColumn();
        if ($userId < 1 || $orderId < 1 || $status === false) throw new DomainException('Commande introuvable pour ce compte.',404);
        $rows = $this->claims->forOrderAndUser($orderId,$userId);
        $hasOpen = false;
        foreach ($rows as $row) if (in_array($row['statut'],['recue','en_traitement'],true)) { $hasOpen=true; break; }
        return ['claims'=>array_map(self::present(...),$rows),'canCreate'=>$status==='livree'&&!$hasOpen,'hasOpen'=>$hasOpen];
    }

    public function create(int $userId, int $orderId, mixed $reason, mixed $description): int
    {
        if ($userId < 1 || $orderId < 1) throw new DomainException('Commande invalide.',422);
        if (!is_string($reason) || !in_array($reason,self::REASONS,true)) throw new DomainException('Choisissez un motif de réclamation valide.',422);
        $description=self::text($description,'Décrivez le problème en 1 à 2 000 caractères.',1,2000);
        $this->database->beginTransaction();
        try {
            $order=$this->claims->lockDeliveredOrderForUser($orderId,$userId);
            if (!$order) throw new DomainException('Commande introuvable pour ce compte.',404);
            if ($order['statut']!=='livree') throw new DomainException('Une réclamation est possible uniquement après la livraison.',409);
            if ($this->claims->openForOrder($orderId)!==null) throw new DomainException('Une réclamation est déjà en cours pour cette commande.',409);
            $claimId=$this->claims->create($orderId,$userId,$reason,$description);
            $this->outbox?->enqueueClaimReceived($claimId);
            $this->database->commit();
            return $claimId;
        } catch (Throwable $error) {
            if ($this->database->inTransaction()) $this->database->rollBack();
            if ($error instanceof PDOException && (int)($error->errorInfo[1]??0)===1062) throw new DomainException('Une réclamation est déjà en cours pour cette commande.',409);
            throw $error;
        }
    }

    public static function statusLabel(string $status): string
    {
        return match($status){'recue'=>'Reçue','en_traitement'=>'En traitement','cloturee'=>'Clôturée',default=>'Statut indisponible'};
    }

    public static function reasonLabel(string $reason): string
    {
        return match($reason){'produit_endommage'=>'Produit endommagé','produit_non_conforme'=>'Produit non conforme','article_manquant'=>'Article manquant','autre'=>'Autre problème',default=>'Motif indisponible'};
    }

    private static function present(array $row): array
    {
        return $row+['statusLabel'=>self::statusLabel((string)$row['statut']),'reasonLabel'=>self::reasonLabel((string)$row['motif']),
            'dateLabel'=>(new \DateTimeImmutable((string)$row['date_creation']))->format('d/m/Y à H:i')];
    }

    private static function text(mixed $value,string $message,int $minimum,int $maximum): string
    {
        if (!is_string($value)||preg_match('//u',$value)!==1) throw new DomainException($message,422);
        $value=trim($value);$length=function_exists('mb_strlen')?mb_strlen($value,'UTF-8'):strlen($value);
        if($length<$minimum||$length>$maximum||preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/',$value))throw new DomainException($message,422);
        return $value;
    }
}
