<?php
declare(strict_types=1);
namespace App\Models;
use PDO;

/** Journal append-only côté application : aucun UPDATE/DELETE proposé. */
final class AdminOrderJournal
{
    public function __construct(private readonly PDO $database) {}

    public function findAction(int $orderId, string $action): ?array
    {
        $query = $this->database->prepare('SELECT * FROM journal_commande WHERE id_commande=? AND action=?');
        $query->execute([$orderId,$action]);
        return $query->fetch() ?: null;
    }

    /** Les noms actuels identifient les acteurs ; les événements restent historiques. */
    public function forOrder(int $orderId): array
    {
        $modern=(int)$this->database->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='journal_commande' AND COLUMN_NAME='id_acteur'")->fetchColumn()===1;
        $actor=$modern?'COALESCE(j.id_acteur,j.id_administrateur)':'j.id_administrateur';
        $query = $this->database->prepare('SELECT j.*,u.nom AS admin_nom,u.prenom AS admin_prenom FROM journal_commande j LEFT JOIN utilisateur u ON u.id_utilisateur='.$actor.' WHERE j.id_commande=? ORDER BY j.date_action,j.id_journal');
        $query->execute([$orderId]); return $query->fetchAll();
    }

    public function append(int $orderId, int $adminId, int $paymentId, string $action, array $before, array $after, array $data): void
    {
        if (!$this->database->inTransaction()) throw new \LogicException('Le journal exige la transaction métier.');
        $query = $this->database->prepare('INSERT INTO journal_commande(id_commande,id_administrateur,id_paiement,action,ancien_etat,nouvel_etat,donnees_complementaires) VALUES(?,?,?,?,?,?,?)');
        $encode = static fn(array $value): string => json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $query->execute([$orderId,$adminId,$paymentId,$action,$encode($before),$encode($after),$encode($data)]);
    }

    public function appendClient(int $orderId,int $userId,int $paymentId,string $action,array $before,array $after,array $data): void
    {
        if(!$this->database->inTransaction())throw new \LogicException('Le journal exige la transaction métier.');
        $modern=(int)$this->database->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='journal_commande' AND COLUMN_NAME='id_acteur'")->fetchColumn()===1;
        if(!$modern)throw new \LogicException('Le journal des acteurs doit être migré avant une annulation client.');
        $encode=static fn(array $value):string=>json_encode($value,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        $query=$this->database->prepare("INSERT INTO journal_commande(id_commande,id_administrateur,id_paiement,type_acteur,id_acteur,action,ancien_etat,nouvel_etat,donnees_complementaires) VALUES(?,NULL,?,'client',?,?,?,?,?)");
        $query->execute([$orderId,$paymentId,$userId,$action,$encode($before),$encode($after),$encode($data)]);
    }

    public function latestCancellationReason(int $orderId): ?string
    {
        $query=$this->database->prepare("SELECT donnees_complementaires FROM journal_commande WHERE id_commande=? AND action='cancel' ORDER BY id_journal DESC LIMIT 1");
        $query->execute([$orderId]);$encoded=$query->fetchColumn();
        if(!is_string($encoded)||$encoded==='')return null;
        $data=json_decode($encoded,true);
        return is_array($data)&&is_string($data['motif']??null)?$data['motif']:null;
    }
}
