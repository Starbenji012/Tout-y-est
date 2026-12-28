<?php
declare(strict_types=1);
namespace App\Services;

use App\Models\{AdminOrderJournal,Delivery,Order,Payment,PaymentMethod};
use DomainException;
use PDO;
use Throwable;

/** Annulation directe côté client avant départ ; la restitution est centralisée dans PaymentService. */
final class CustomerCancellationService
{
    public function __construct(private readonly PDO $db,private readonly ?OrderNotificationOutbox $outbox=null){}

    public function cancel(int $userId,int $orderId,string $reason): array
    {
        $reason=self::reason($reason);
        $this->db->beginTransaction();
        try{
            $tours=new CourierTourService($this->db);
            if($tours->installed())$tours->lock();
            $order=(new Order($this->db))->find($orderId,true);
            if(!$order||(int)$order['id_utilisateur']!==$userId)throw new DomainException('Commande introuvable pour ce compte.',404);
            if(!in_array($order['statut'],['confirmee','en_preparation'],true))throw new DomainException('Cette commande ne peut plus être annulée directement.',409);
            $payments=(new Payment($this->db))->forOrder($orderId,true);
            $delivery=(new Delivery($this->db))->lockForOrder($orderId);
            $expectedDelivery=$order['statut']==='confirmee'?'en_attente':'en_preparation';
            if(count($payments)!==1||$payments[0]['mode']!==PaymentMethod::CASH||$payments[0]['statut']!=='a_encaisser'||$payments[0]['date_paiement']!==null
                ||!$delivery||$delivery['statut']!==$expectedDelivery||$delivery['date_expedition']!==null||$delivery['date_livraison']!==null
                ||$order['stock_restitue_at']!==null||$order['reservation_expire_at']!==null)throw new DomainException('Cette commande ne peut pas être annulée dans son état actuel.',409);
            $before=['commande'=>$order['statut'],'livraison'=>$delivery['statut'],'paiement'=>$payments[0]['statut']];
            if(!(new PaymentService($this->db))->cancelCashInTransaction($orderId))throw new DomainException('Cette commande a déjà été annulée.',409);
            $afterOrder=(new Order($this->db))->find($orderId);
            $afterPayment=(new Payment($this->db))->forOrder($orderId)[0];
            $afterDelivery=(new Delivery($this->db))->forOrder($orderId);
            (new AdminOrderJournal($this->db))->appendClient($orderId,$userId,(int)$payments[0]['id_paiement'],'cancel',$before,
                ['commande'=>$afterOrder['statut'],'livraison'=>$afterDelivery['statut'],'paiement'=>$afterPayment['statut']],['motif'=>$reason,'cloture'=>'avant_depart']);
            $this->outbox?->enqueueOrderCancelled($orderId,$reason);
            $this->db->commit();
            return ['status'=>'annulee','reference'=>$order['numero_commande']];
        }catch(Throwable $error){if($this->db->inTransaction())$this->db->rollBack();throw $error;}
    }

    public static function reason(string $value): string
    {
        $value=trim($value);$length=function_exists('mb_strlen')?mb_strlen($value):strlen($value);
        if($length<1||$length>500||preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/',$value))throw new DomainException('Indiquez un motif d’annulation de 1 à 500 caractères.',422);
        return $value;
    }
}
