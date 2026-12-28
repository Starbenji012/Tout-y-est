<?php
declare(strict_types=1);

namespace App\Models;

use PDO;

/** Lectures et écritures des réclamations, sans effet sur commande, stock ou paiement. */
final class CustomerClaim
{
    public function __construct(private readonly PDO $database) {}

    public function lockDeliveredOrderForUser(int $orderId, int $userId): ?array
    {
        $query = $this->database->prepare('SELECT id_commande, id_utilisateur, numero_commande, statut
            FROM commande WHERE id_commande=? AND id_utilisateur=? FOR UPDATE');
        $query->execute([$orderId, $userId]);
        return $query->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function openForOrder(int $orderId): ?array
    {
        $query = $this->database->prepare("SELECT id_reclamation, statut FROM reclamation
            WHERE id_commande=? AND statut IN ('recue','en_traitement') LIMIT 1 FOR UPDATE");
        $query->execute([$orderId]);
        return $query->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function create(int $orderId, int $userId, string $reason, string $description): int
    {
        $query = $this->database->prepare("INSERT INTO reclamation (id_commande,id_utilisateur,motif,description,statut)
            VALUES (?,?,?,?,'recue')");
        $query->execute([$orderId, $userId, $reason, $description]);
        return (int) $this->database->lastInsertId();
    }

    public function forOrderAndUser(int $orderId, int $userId): array
    {
        $query = $this->database->prepare('SELECT r.id_reclamation,r.motif,r.description,r.statut,r.reponse_client,
                   r.date_creation,r.date_mise_a_jour,r.date_cloture
            FROM reclamation r JOIN commande c ON c.id_commande=r.id_commande
            WHERE r.id_commande=? AND r.id_utilisateur=? AND c.id_utilisateur=?
            ORDER BY r.date_creation DESC,r.id_reclamation DESC');
        $query->execute([$orderId, $userId, $userId]);
        return $query->fetchAll(PDO::FETCH_ASSOC);
    }

    public function listing(string $status = ''): array
    {
        $sql = 'SELECT r.id_reclamation,r.motif,r.statut,r.date_creation,r.date_mise_a_jour,
                       r.id_commande,c.numero_commande,u.nom,u.prenom
                FROM reclamation r JOIN commande c ON c.id_commande=r.id_commande
                JOIN utilisateur u ON u.id_utilisateur=r.id_utilisateur';
        if ($status !== '') $sql .= ' WHERE r.statut=?';
        $sql .= " ORDER BY CASE r.statut WHEN 'recue' THEN 0 WHEN 'en_traitement' THEN 1 ELSE 2 END,
                  r.date_creation DESC,r.id_reclamation DESC";
        $query = $this->database->prepare($sql);
        $query->execute($status === '' ? [] : [$status]);
        return $query->fetchAll(PDO::FETCH_ASSOC);
    }

    public function find(int $claimId): ?array
    {
        $query = $this->database->prepare('SELECT r.*,c.numero_commande,u.nom,u.prenom,u.email
            FROM reclamation r JOIN commande c ON c.id_commande=r.id_commande
            JOIN utilisateur u ON u.id_utilisateur=r.id_utilisateur WHERE r.id_reclamation=?');
        $query->execute([$claimId]);
        return $query->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function lock(int $claimId): ?array
    {
        $query = $this->database->prepare('SELECT r.*,c.numero_commande,u.nom,u.prenom,u.email
            FROM reclamation r JOIN commande c ON c.id_commande=r.id_commande
            JOIN utilisateur u ON u.id_utilisateur=r.id_utilisateur WHERE r.id_reclamation=? FOR UPDATE');
        $query->execute([$claimId]);
        return $query->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function updateStatus(int $claimId, int $adminId, string $status, ?string $response): void
    {
        $query = $this->database->prepare("UPDATE reclamation SET statut=?,reponse_client=?,
            id_administrateur_maj=?,date_cloture=IF(?='cloturee',NOW(),NULL) WHERE id_reclamation=?");
        $query->execute([$status, $response, $adminId, $status, $claimId]);
    }
}
