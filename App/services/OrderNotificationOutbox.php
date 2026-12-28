<?php

declare(strict_types=1);

namespace App\Services;

use App\Contracts\OrderNotificationEmailSender;
use PDO;
use Throwable;

/** Outbox transactionnelle : les intentions sont ajoutées sous transaction métier, SMTP est traité à part. */
final class OrderNotificationOutbox
{
    private const MAX_ATTEMPTS = 5;
    private const RETRY_SECONDS = [60, 300, 900, 3600];
    private const CANCELLATION_OBSOLETE_EVENTS = ['order_confirmed', 'delivery_started'];

    public function __construct(
        private readonly PDO $database,
        private readonly OrderNotificationEmailSender $sender,
        private readonly string $managerEmail = '',
    ) {
    }

    public function enqueueOrderConfirmed(int $orderId): void
    {
        $data = $this->orderData($orderId);
        $total = '$' . $data['total'];
        $clientName = $this->name($data['prenom'], $data['nom']);
        $this->enqueue($orderId, 'order_confirmed', 'client', $data['email'], $clientName,
            'Votre commande ' . $data['reference'] . ' est confirmée',
            "Bonjour {$clientName},\n\nVotre commande {$data['reference']} est confirmée.\nTotal : {$total}.\nLe paiement est prévu en espèces à la livraison ; aucun montant n'a encore été encaissé.\n\nMerci d'avoir choisi Tout y est.");

        $manager = strtolower(trim($this->managerEmail));
        if (filter_var($manager, FILTER_VALIDATE_EMAIL) === false) {
            error_log('ORDER_NOTIFICATION_MANAGER_EMAIL_MISSING event=order_confirmed');
            return;
        }
        $address = trim($data['adresse_snapshot'] . ', ' . $data['commune_snapshot']);
        $this->enqueue($orderId, 'order_confirmed', 'gerant', $manager, 'Gérant',
            'Nouvelle commande confirmée — ' . $data['reference'],
            "Une nouvelle commande est confirmée.\n\nRéférence : {$data['reference']}\nClient : {$clientName}\nE-mail : {$data['email']}\nTéléphone : {$data['telephone_snapshot']}\nAdresse : {$address}\nTotal : {$total}\nPaiement : espèces à la livraison (pas encore encaissé).\n");
    }

    public function enqueueDeliveryStarted(int $orderId): void
    {
        $data = $this->orderData($orderId);
        $name = $this->name($data['prenom'], $data['nom']);
        $this->enqueue($orderId, 'delivery_started', 'client', $data['email'], $name,
            'Votre commande ' . $data['reference'] . ' est en livraison',
            "Bonjour {$name},\n\nVotre commande {$data['reference']} a été confiée au parcours de livraison.\nCette mise en livraison ne constitue pas une confirmation d'encaissement.\n\nTout y est");
    }

    public function enqueueDeliveryCompleted(int $orderId): void
    {
        $data = $this->orderData($orderId);
        $name = $this->name($data['prenom'], $data['nom']);
        $this->enqueue($orderId, 'delivery_completed', 'client', $data['email'], $name,
            'Votre commande ' . $data['reference'] . ' a été livrée',
            "Bonjour {$name},\n\nLa livraison de votre commande {$data['reference']} est marquée comme effectuée.\nCet e-mail confirme uniquement la livraison : l'encaissement et la remise de fonds au gérant restent des opérations distinctes.\n\nMerci d'avoir choisi Tout y est.");
    }

    /** À appeler sous la transaction qui vient de rendre l'annulation effective. */
    public function enqueueOrderCancelled(int $orderId, string $reason = ''): void
    {
        $data = $this->orderData($orderId);
        $this->cancelObsoleteUnsentForOrder($orderId);
        $name = $this->name($data['prenom'], $data['nom']);
        $reason = trim($reason);
        $reasonText = $reason === '' ? '' : "Motif : {$reason}\n\n";
        $this->enqueue($orderId, 'order_cancelled', 'client', $data['email'], $name,
            'Annulation de votre commande ' . $data['reference'],
            "Bonjour {$name},\n\nVotre commande {$data['reference']} a été annulée.\n{$reasonText}Aucun paiement en espèces n'avait été encaissé.\n\nTout y est");
        $this->enqueueManagerCancellation($orderId, 'order_cancelled',
            'Commande annulée — ' . $data['reference'],
            "La commande {$data['reference']} a été annulée.\n{$reasonText}Aucun paiement en espèces n'a été encaissé.");
    }

    /** À appeler dans la transaction qui vient d'enregistrer la réclamation. */
    public function enqueueClaimReceived(int $claimId): void
    {
        $data = $this->claimData($claimId);
        $name = $this->name($data['prenom'], $data['nom']);
        $key = 'reclamation:' . (int) $data['id_reclamation'];
        $reason = self::claimReason((string) $data['motif']);
        $this->enqueue((int) $data['id_commande'], 'claim_received', 'client', $data['email'], $name,
            'Votre réclamation pour la commande ' . $data['reference'],
            "Bonjour {$name},\n\nNous avons reçu votre réclamation concernant la commande {$data['reference']}.\nMotif : {$reason}\nNous vous informerons de sa clôture par e-mail.\n\nTout y est",
            $key);

        $manager = strtolower(trim($this->managerEmail));
        if (filter_var($manager, FILTER_VALIDATE_EMAIL) === false) {
            error_log('ORDER_NOTIFICATION_MANAGER_EMAIL_MISSING event=claim_received');
            return;
        }
        $this->enqueue((int) $data['id_commande'], 'claim_received', 'gerant', $manager, 'Gérant',
            'Nouvelle réclamation — ' . $data['reference'],
            "Une réclamation a été reçue pour la commande {$data['reference']}.\nMotif : {$reason}\nDescription :\n{$data['description']}\n",
            $key);
    }

    /** À appeler dans la transaction qui clôt la réclamation. */
    public function enqueueClaimClosed(int $claimId): void
    {
        $data = $this->claimData($claimId);
        $name = $this->name($data['prenom'], $data['nom']);
        $this->enqueue((int) $data['id_commande'], 'claim_closed', 'client', $data['email'], $name,
            'Réponse à votre réclamation — ' . $data['reference'],
            "Bonjour {$name},\n\nVotre réclamation concernant la commande {$data['reference']} est clôturée.\nRéponse du gérant :\n{$data['reponse_client']}\n\nTout y est",
            'reclamation:' . (int) $data['id_reclamation']);
    }

    private function enqueueManagerCancellation(int $orderId, string $event, string $subject, string $body): void
    {
        $manager = strtolower(trim($this->managerEmail));
        if (filter_var($manager, FILTER_VALIDATE_EMAIL) === false) {
            error_log('ORDER_NOTIFICATION_MANAGER_EMAIL_MISSING event=order_cancelled');
            return;
        }
        $this->enqueue($orderId, $event, 'gerant', $manager, 'Gérant', $subject, $body);
    }

    /** Traite un lot borné. Aucun appel SMTP n'est effectué pendant une transaction PDO. */
    public function processBatch(int $limit = 50): array
    {
        $limit = max(1, min(500, $limit));
        $counts = ['sent' => 0, 'retry' => 0, 'failed' => 0];
        for ($i = 0; $i < $limit; $i++) {
            $job = $this->claim();
            if ($job === null) break;

            // Best-effort guard for a cancellation committed just after the worker claimed the row.
            if ($this->isObsoleteForCancelledOrder($job)) {
                $this->markCancelled((int) $job['id_notification'], (string) $job['verrou_token'], true);
                continue;
            }

            try {
                $sent = $this->sender->sendOrderNotification(
                    (string) $job['destinataire_email'], (string) $job['destinataire_nom'],
                    (string) $job['sujet'], (string) $job['corps'],
                );
            } catch (Throwable) {
                $sent = false;
            }

            if ($sent) {
                $this->markSent((int) $job['id_notification'], (string) $job['verrou_token']);
                $counts['sent']++;
            } else {
                $outcome = $this->markFailure($job);
                if ($outcome !== 'cancelled') $counts[$outcome]++;
            }
        }
        return $counts;
    }

    private function enqueue(int $orderId, string $event, string $recipientRole, string $email, string $name, string $subject, string $body, string $deduplicationKey = 'commande'): void
    {
        if (!$this->database->inTransaction()) throw new \LogicException('L’outbox exige la transaction de la transition métier.');
        $email = strtolower(trim($email));
        if ($orderId < 1 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) return;
        $query = $this->database->prepare(
            "INSERT INTO notification_outbox
                (id_commande, evenement, destinataire_role, destinataire_email, destinataire_nom, sujet, corps, cle_deduplication)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE id_notification = id_notification",
        );
        $query->execute([$orderId, $event, $recipientRole, $email, $name, $subject, $body, $deduplicationKey]);
    }

    private function claimData(int $claimId): array
    {
        if (!$this->database->inTransaction()) throw new \LogicException('La réclamation doit être préparée dans sa transaction métier.');
        $query = $this->database->prepare('SELECT r.id_reclamation,r.id_commande,r.motif,r.description,r.reponse_client,
                c.numero_commande AS reference,u.email,u.nom,u.prenom
            FROM reclamation r JOIN commande c ON c.id_commande=r.id_commande
            JOIN utilisateur u ON u.id_utilisateur=r.id_utilisateur
            WHERE r.id_reclamation=? FOR UPDATE');
        $query->execute([$claimId]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw new \DomainException('Données de notification de réclamation introuvables.');
        return $row;
    }

    private static function claimReason(string $reason): string
    {
        return match ($reason) {
            'produit_endommage' => 'Produit endommagé',
            'produit_non_conforme' => 'Produit non conforme',
            'article_manquant' => 'Article manquant',
            default => 'Autre problème',
        };
    }

    private function orderData(int $orderId): array
    {
        if (!$this->database->inTransaction()) throw new \LogicException('La notification doit être préparée dans la transaction métier.');
        $query = $this->database->prepare(
            'SELECT c.numero_commande AS reference, c.total, u.email, u.nom, u.prenom,
                    d.telephone_snapshot, d.adresse_snapshot, d.commune_snapshot
             FROM commande c JOIN utilisateur u ON u.id_utilisateur = c.id_utilisateur
             JOIN livraison d ON d.id_commande = c.id_commande
             WHERE c.id_commande = ? FOR UPDATE',
        );
        $query->execute([$orderId]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw new \DomainException('Données de notification introuvables.');
        return $row;
    }

    private function claim(): ?array
    {
        $this->database->beginTransaction();
        try {
            $this->cancelObsoleteUnsentForCancelledOrders();
            $this->database->exec("UPDATE notification_outbox SET statut='failed', verrou_token=NULL, verrou_expire_at=NULL, derniere_erreur='attempt_limit'
                WHERE statut='processing' AND verrou_expire_at <= NOW() AND tentatives >= " . self::MAX_ATTEMPTS);
            $query = $this->database->query("SELECT id_notification, id_commande, evenement, destinataire_email, destinataire_nom, sujet, corps, tentatives
                FROM notification_outbox
                WHERE tentatives < " . self::MAX_ATTEMPTS . " AND disponible_at <= NOW()
                  AND (statut='pending' OR (statut='processing' AND verrou_expire_at <= NOW()))
                ORDER BY id_notification LIMIT 1 FOR UPDATE");
            $job = $query->fetch(PDO::FETCH_ASSOC);
            if (!$job) {
                $this->database->commit();
                return null;
            }
            $token = bin2hex(random_bytes(16));
            $update = $this->database->prepare("UPDATE notification_outbox
                SET statut='processing', tentatives=tentatives+1, verrou_token=?, verrou_expire_at=DATE_ADD(NOW(), INTERVAL 5 MINUTE)
                WHERE id_notification=?");
            $update->execute([$token, $job['id_notification']]);
            $this->database->commit();
            $job['verrou_token'] = $token;
            $job['tentatives'] = (int) $job['tentatives'] + 1;
            return $job;
        } catch (Throwable $error) {
            if ($this->database->inTransaction()) $this->database->rollBack();
            throw $error;
        }
    }

    private function markSent(int $id, string $token): void
    {
        $query = $this->database->prepare("UPDATE notification_outbox SET statut='sent', envoye_at=NOW(), verrou_token=NULL, verrou_expire_at=NULL, derniere_erreur=NULL
            WHERE id_notification=? AND statut='processing' AND verrou_token=?");
        $query->execute([$id, $token]);
    }

    private function markFailure(array $job): string
    {
        $attempt = (int) $job['tentatives'];
        if ($this->isObsoleteForCancelledOrder($job)) {
            $this->markCancelled((int) $job['id_notification'], (string) $job['verrou_token']);
            return 'cancelled';
        }
        $terminal = $attempt >= self::MAX_ATTEMPTS;
        $delay = self::RETRY_SECONDS[min(max(0, $attempt - 1), count(self::RETRY_SECONDS) - 1)];
        $query = $this->database->prepare("UPDATE notification_outbox
            SET statut=?, disponible_at=DATE_ADD(NOW(), INTERVAL ? SECOND), verrou_token=NULL, verrou_expire_at=NULL,
                derniere_erreur='smtp_failed'
            WHERE id_notification=? AND statut='processing' AND verrou_token=?");
        $query->execute([$terminal ? 'failed' : 'pending', $delay, $job['id_notification'], $job['verrou_token']]);
        // If cancellation committed between the first status check and the retry write,
        // remove the newly pending retry without touching an independently owned lease.
        if ($this->isObsoleteForCancelledOrder($job)) {
            $this->cancelObsoletePendingNotification((int) $job['id_notification']);
            return 'cancelled';
        }
        error_log('ORDER_NOTIFICATION_SEND_FAILED id=' . (int) $job['id_notification'] . ' attempt=' . $attempt . ' terminal=' . ($terminal ? 'yes' : 'no'));
        return $terminal ? 'failed' : 'retry';
    }

    /** Must be called inside the business cancellation transaction. Existing rows remain as history. */
    private function cancelObsoleteUnsentForOrder(int $orderId): void
    {
        $query = $this->database->prepare("UPDATE notification_outbox
            SET statut='cancelled'
            WHERE id_commande=? AND evenement IN ('order_confirmed','delivery_started') AND statut IN ('pending','failed')");
        $query->execute([$orderId]);
    }

    /** Neutralizes legacy/stale pending notifications without locking order rows from the worker. */
    private function cancelObsoleteUnsentForCancelledOrders(): void
    {
        $ids = $this->database->query("SELECT n.id_notification
            FROM notification_outbox n
            INNER JOIN commande c ON c.id_commande=n.id_commande
            WHERE n.statut IN ('pending','failed') AND n.evenement IN ('order_confirmed','delivery_started') AND c.statut='annulee'
            ORDER BY n.id_notification LIMIT 500")->fetchAll(PDO::FETCH_COLUMN);
        if ($ids === []) return;
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $query = $this->database->prepare("UPDATE notification_outbox SET statut='cancelled'
            WHERE statut IN ('pending','failed') AND id_notification IN ({$placeholders})");
        $query->execute(array_map('intval', $ids));
    }

    private function cancelObsoletePendingNotification(int $notificationId): void
    {
        $query = $this->database->prepare("UPDATE notification_outbox SET statut='cancelled'
            WHERE id_notification=? AND statut IN ('pending','failed') AND evenement IN ('order_confirmed','delivery_started')");
        $query->execute([$notificationId]);
    }

    private function isObsoleteForCancelledOrder(array $job): bool
    {
        if (!in_array((string) ($job['evenement'] ?? ''), self::CANCELLATION_OBSOLETE_EVENTS, true)) return false;
        $query = $this->database->prepare("SELECT statut FROM commande WHERE id_commande=?");
        $query->execute([(int) $job['id_commande']]);
        return $query->fetchColumn() === 'annulee';
    }

    private function markCancelled(int $id, string $token, bool $undoUnsentClaim = false): void
    {
        $query = $this->database->prepare("UPDATE notification_outbox
            SET statut='cancelled', tentatives=IF(?=1 AND tentatives>0,tentatives-1,tentatives),
                verrou_token=NULL, verrou_expire_at=NULL
            WHERE id_notification=? AND statut='processing' AND verrou_token=?");
        $query->execute([$undoUnsentClaim ? 1 : 0, $id, $token]);
    }

    private function name(string $first, string $last): string
    {
        $name = trim($first . ' ' . $last);
        return $name === '' ? 'client' : $name;
    }
}
