<?php
declare(strict_types=1);
namespace App\Services;

use App\Models\{User, Order, OrderItem, Payment, PaymentMethod, Cart, Delivery, ProductVariant};
use DomainException;
use PDO;
use Throwable;

/** Une transaction unique confirme le cash, sans simuler un encaissement. */
final class PaymentService
{
    public function __construct(private readonly PDO $database, private readonly ?OrderNotificationOutbox $notifications = null) {}

    public function cashAvailable(): bool
    {
        return ((new PaymentMethod($this->database))->cash()['statut'] ?? null) === 'actif';
    }

    public function confirmCash(int $userId, int $orderId): array
    {
        $this->database->beginTransaction();
        try {
            // Même ordre de verrouillage que S1.7 : compte, puis commande.
            $user = (new User($this->database))->lockForOrder($userId);
            if (!$user || !in_array($user['statut'], ['actif','active'], true) || $user['email_verified_at'] === null) throw new DomainException('Connectez-vous avec un compte actif et une adresse e-mail vérifiée.');
            $orders = new Order($this->database);
            $order = $orders->find($orderId, true);
            if (!$order || (int) $order['id_utilisateur'] !== $userId) throw new DomainException('Commande introuvable pour ce compte.');
            $payments = new Payment($this->database);
            $existing = $payments->forOrder($orderId);
            if (in_array($order['statut'], ['confirmee','en_preparation','en_livraison','livree'], true) && count($existing) === 1 && $existing[0]['mode'] === PaymentMethod::CASH && ($existing[0]['statut'] === 'a_encaisser' || ($order['statut'] === 'livree' && in_array($existing[0]['statut'],['collecte_livreur','paye'],true)))) {
                $this->database->commit();
                return ['id' => $orderId, 'paymentId' => (int) $existing[0]['id_paiement'], 'reused' => true];
            }
            // Nouvelle requête après le verrou : l'heure ne précède pas son attente.
            $order = $orders->find($orderId);
            if ($order['statut'] !== 'en_attente_paiement' || $order['reservation_expire_at'] === null || $order['reservation_expired'] || $order['stock_restitue_at'] !== null || $existing !== []) throw new DomainException('Cette commande ne peut plus être confirmée. Retrouvez votre panier.');
            $mode = (new PaymentMethod($this->database))->cash(true);
            if (!$mode || $mode['statut'] !== 'actif') throw new DomainException('Le paiement en espèces est momentanément indisponible.');
            $paymentId = $payments->createCash($order, (int) $mode['id_mode_paiement']);
            $orders->confirmCash($orderId);
            if (($order['origine_checkout'] ?? 'cart') === 'cart') {
                (new Cart($this->database))->subtractOrder($userId, (new OrderItem($this->database))->forOrder($orderId));
            }
            $this->notifications?->enqueueOrderConfirmed($orderId);
            $this->database->commit();
            return ['id' => $orderId, 'paymentId' => $paymentId, 'reused' => false];
        } catch (Throwable $error) {
            if ($this->database->inTransaction()) $this->database->rollBack();
            throw $error;
        }
    }

    public function confirmedForUser(int $userId, int $orderId): array
    {
        $order = (new Order($this->database))->find($orderId);
        $payments = (new Payment($this->database))->forOrder($orderId);
        if ($userId < 1 || !$order || (int) $order['id_utilisateur'] !== $userId || !in_array($order['statut'], ['confirmee','en_preparation','en_livraison','livree'],true) || count($payments) !== 1 || $payments[0]['mode'] !== PaymentMethod::CASH || !in_array($payments[0]['statut'], ['a_encaisser','collecte_livreur','paye'],true)) throw new DomainException('Confirmation introuvable pour ce compte.');
        return ['order' => $order, 'lines' => (new OrderItem($this->database))->forOrder($orderId), 'delivery' => (new Delivery($this->database))->forOrder($orderId),'payment'=>$payments[0]];
    }

    /** Entrée existante : conserve la gestion transactionnelle pour les appels internes. */
    public function cancelCash(int $orderId): bool
    {
        $this->database->beginTransaction();
        try {
            $result = $this->cancelCashInTransaction($orderId);
            $this->database->commit();
            return $result;
        } catch (Throwable $error) {
            if ($this->database->inTransaction()) $this->database->rollBack();
            throw $error;
        }
    }

    /** Noyau unique de restitution, partagé avec la transaction Admin + journal. */
    public function cancelCashInTransaction(int $orderId): bool
    {
        return $this->cancelCashWithDispositionInTransaction($orderId,null)===true;
    }

    /** Clôture une livraison non aboutie après décision explicite, sans réinjecter les articles non revendables. */
    public function closeUndeliveredCashInTransaction(int $orderId,array $dispositions): array
    {
        $result=$this->cancelCashWithDispositionInTransaction($orderId,$dispositions);
        if(!is_array($result))throw new DomainException('Cette livraison ne peut pas être clôturée.',409);
        return $result;
    }

    /** Noyau transactionnel commun : annulation avant départ ou clôture avec disposition explicite des lignes. */
    private function cancelCashWithDispositionInTransaction(int $orderId,?array $dispositions): bool|array
    {
        if (!$this->database->inTransaction()) throw new \LogicException('Transaction requise pour annuler.');
        $tours=new CourierTourService($this->database);
        if($tours->installed())$tours->lock();
        $orders = new Order($this->database);
        $order = $orders->find($orderId, true);
        if ($dispositions===null && $order && $order['statut'] === 'annulee' && $order['stock_restitue_at'] !== null) {
            return false;
        }
        $payments = new Payment($this->database);
        $rows = $payments->forOrder($orderId, true);
        $deliveryModel = new Delivery($this->database);
        $delivery = $deliveryModel->lockForOrder($orderId);
        if (!$order || $order['stock_restitue_at'] !== null || $order['reservation_expire_at'] !== null || count($rows) !== 1 || $rows[0]['mode'] !== PaymentMethod::CASH || $rows[0]['statut'] !== 'a_encaisser' || $rows[0]['date_paiement'] !== null || !$delivery || $delivery['date_livraison'] !== null) throw new DomainException('Cette commande ne peut pas être annulée dans son état actuel.');
        if($dispositions===null){
            $valid=in_array($order['statut'],['confirmee','en_preparation'],true)
                &&$delivery['statut']===($order['statut']==='confirmee'?'en_attente':'en_preparation')&&$delivery['date_expedition']===null;
        }else{
            $valid=$order['statut']==='en_livraison'&&$delivery['statut']==='en_livraison'&&$delivery['date_expedition']!==null;
        }
        if(!$valid)throw new DomainException('Cette commande ne peut pas être annulée dans son état actuel.',409);
        if($dispositions!==null&&$tours->hasOpenAttemptForOrder($orderId))throw new DomainException('Attendez le retour du colis avant de clôturer cette livraison.',409);

        $lines=(new OrderItem($this->database))->lockForOrder($orderId);
        if(!$lines)throw new DomainException('Aucun article ne peut être clôturé.',409);
        $normalized=[];
        if($dispositions!==null){
            foreach($dispositions as $lineId=>$decision){
                if((!is_int($lineId)&&(!is_string($lineId)||!preg_match('/^[1-9][0-9]*$/D',$lineId)))||!in_array($decision,['restock','not_restock'],true))throw new DomainException('Choisissez la suite à donner à chaque article.',422);
                $normalized[(int)$lineId]=$decision;
            }
            $expected=array_map(static fn(array $line):int=>(int)$line['id_ligne_commande'],$lines);sort($expected,SORT_NUMERIC);
            $received=array_keys($normalized);sort($received,SORT_NUMERIC);
            if($expected!==$received)throw new DomainException('La décision doit être renseignée pour chaque article.',422);
        }else{
            foreach($lines as $line)$normalized[(int)$line['id_ligne_commande']]='restock';
        }
        $restore=[];$restocked=[];$notRestocked=[];
        foreach($lines as $line){
            $lineId=(int)$line['id_ligne_commande'];
            $summary=['id'=>$lineId,'produit'=>(string)$line['nom_produit_snapshot'],'sku'=>(string)$line['sku_snapshot'],'quantite'=>(int)$line['quantite']];
            if($normalized[$lineId]==='restock'){$restore[(int)$line['id_variante']]=($restore[(int)$line['id_variante']]??0)+(int)$line['quantite'];$restocked[]=$summary;}
            else $notRestocked[]=$summary;
        }
        ksort($restore,SORT_NUMERIC);$variants=new ProductVariant($this->database);
        foreach($restore as $variantId=>$quantity){$variants->lock($variantId);$variants->restore($variantId,$quantity);}
        $orders->release($orderId, 'annulee');
        $payments->cancel((int) $rows[0]['id_paiement']);
        $deliveryModel->cancel($orderId);
        if($tours->installed())$tours->cancelledAssignment($orderId);
        return $dispositions===null?true:['restockedLineIds'=>$restocked,'notRestockedLineIds'=>$notRestocked];
    }
}
