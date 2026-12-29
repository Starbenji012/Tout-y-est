<?php
declare(strict_types=1);
namespace App\Services;
use App\Models\{AdminOrderRead,AdminOrderJournal,OrderItem,Delivery,Payment};
use DomainException;

/** Présentation seule : ne dépend jamais du service de réservation. */
final class AdminOrderReadService
{
    public const STATES = [''=>'Toutes','confirmee'=>'À préparer','en_preparation'=>'En préparation','en_livraison'=>'En livraison','livree'=>'Livrées','annulee'=>'Annulées'];
    /** Format de lecture seulement : aucun arrondi n'est réinjecté dans les montants. */
    public static function rateLabel(mixed $value): string
    {
        if (!is_scalar($value) || !preg_match('/^\d+(?:\.\d+)?$/D',(string)$value)) return 'Taux non renseigné';
        $number=rtrim(rtrim(number_format((float)$value,4,',',' '),'0'),',');
        return '1 USD = '.$number.' FC';
    }

    public static function dateLabel(?string $value): string
    {
        if (!$value) return 'Date non renseignée';
        try {return (new \DateTimeImmutable($value))->format('d/m/Y à H:i');}
        catch (\Exception) {return 'Date non renseignée';}
    }
    public function __construct(private readonly AdminAccessService $access,private readonly AdminOrderRead $orders,private readonly OrderItem $items,private readonly Delivery $deliveries,private readonly Payment $payments,private readonly AdminOrderJournal $journal,private readonly MoneyService $money,private readonly ?ProductService $products=null,private readonly ?AdminOrderService $actions=null) {}

    public function listing(array $input): array
    {
        $this->access->requireCurrentAdmin();
        $state=is_string($input['etat']??null)&&array_key_exists($input['etat'],self::STATES)?$input['etat']:'';
        $cash=($input['encaisser']??null)==='1';
        $page=filter_var($input['page']??1,FILTER_VALIDATE_INT); $page=max(1,min(100000,$page?:1));
        $rows=$this->orders->listing($state,$cash,($page-1)*20);
        $visible=array_slice($rows,0,20);
        $related=$this->orders->relatedForPage(array_column($visible,'id_commande'));
        $cards=array_map(function(array $row)use($related):array{$id=(int)$row['id_commande'];return $this->present($row,$related['payments'][$id]??[],$related['deliveries'][$id]??null,true);},$visible);
        return ['orders'=>$cards,'page'=>$page,'hasNext'=>count($rows)>20,'state'=>$state,'cash'=>$cash,'states'=>self::STATES,'filters'=>array_filter(['etat'=>$state,'encaisser'=>$cash?'1':'']),'pendingCourierRemittances'=>$this->actions?->hasPendingCourierRemittances()??false];
    }

    public function detail(string $reference): array
    {
        $this->access->requireCurrentAdmin();
        $row=strlen($reference)<=100?$this->orders->byReference($reference):null;
        if (!$row) throw new DomainException('Commande introuvable.',404);
        $order=$this->present($row); $items=$this->items->forOrder((int)$row['id_commande']);
        $images=$this->products?->productImages(array_column($items,'id_produit'))??[];
        $prices = new OrderPricePresentation($this->money);
        foreach($items as &$item){$item['image']=$images[(int)$item['id_produit']][0]??null;$item['unit']=$this->amount($item['prix_unitaire_applique'],$row['devise_reference']);$item['lineTotal']=$this->amount($item['total_ligne'],$row['devise_reference']);$item += $prices->line($item, (string) ($row['devise_reference'] ?? ''));} unset($item);
        $order['pricing'] = $prices->totals($row, $items, (string) ($row['devise_reference'] ?? ''));
        $events=$this->journal->forOrder((int)$row['id_commande']);
        foreach($events as &$event){$extra=json_decode($event['donnees_complementaires'],true);$event['label']=match($event['action']){'depart'=>'Départ de la tournée','incident'=>is_array($extra)&&($extra['type']??null)==='ecart_cash'?'Écart de caisse signalé — remise non validée':'Problème de livraison','return'=>'Retour du livreur','cash-collected'=>'Cash collecté par le livreur','cash-remitted'=>'Cash remis au gérant','assign'=>'Affectation du livreur','prepare'=>'Commande prête','ship'=>'Mise en livraison','deliver'=>'Livraison confirmée','collect-cash'=>'Encaissement confirmé','cancel'=>'Commande annulée',default=>'Événement de commande'};$event['details']=is_array($extra)?array_intersect_key($extra,array_flip(['motif','devise','montant','taux_usd_cdf','livreur','ancien_livreur','origine','cloture','articles_remis_en_vente','articles_non_revendables'])):[];} unset($event);
        $actions=$this->actions?->availableActions($row,$order['payments'],$order['delivery'])??[];
        foreach($events as $event) unset($actions[$event['action']==='collect-cash'?'collectCash':$event['action']]);
        $couriers=isset($actions['ship'])?$this->actions->couriersForAssignment((int)$row['id_commande']):[];
        $courierNotice=null;
        $manualDelivery=$this->actions?->isManualDelivery()??false;
        if (isset($actions['ship'])&&$manualDelivery) {
            $courierNotice='Livraison organisée par le gérant. Aucune affectation à un livreur n’est requise.';
        } elseif (isset($actions['ship'])) {
            if ($couriers) $actions['assign']=true;
            $assigned=(int)($order['delivery']['id_livreur']??0);
            $canDepart=false;foreach($couriers as $courier)if((int)$courier['id_livreur']===$assigned)$canDepart=true;
            $courierNotice=$assigned?'Affecté — départ en attente : '.$order['delivery']['nom_livreur_snapshot']:'Aucun livreur disponible. La commande reste en attente d’affectation.';
            if(!$assigned&&$couriers)$courierNotice='Commande en attente d’affectation. Choisissez un livreur libre et confirmez.';
            if (!$canDepart) {
                unset($actions['ship']);
                if($assigned)$courierNotice.=' Ce livreur est indisponible : confirmez une autre affectation avant le départ.';
            }
        }
        elseif ($manualDelivery&&$this->actions?->hasOpenCourierAttempt((int)$row['id_commande'])) $courierNotice='Cette commande reste liée à une tournée déjà commencée. Le parcours existant doit être terminé.';
        elseif (!$manualDelivery&&$row['statut']==='en_preparation'&&!array_key_exists('id_livreur',$order['delivery']??[])) $courierNotice='L’affectation des livreurs n’est pas encore disponible.';
        if($order['delivery']&&(!$manualDelivery||$this->actions?->hasOpenCourierAttempt((int)$row['id_commande'])))$courierNotice=$this->actions?->tourNotice($order['delivery'])??$courierNotice;
        return ['order'=>$order,'items'=>$items,'events'=>$events,'actions'=>$actions,'couriers'=>$couriers,'courierNotice'=>$courierNotice,'manualDelivery'=>$manualDelivery,'pendingCourierRemittances'=>$this->actions?->hasPendingCourierRemittances()??false];
    }

    public static function deliveryStatus(?string $status): string
    {
        return match($status){'en_attente'=>'En attente de préparation','en_preparation'=>'En préparation','en_livraison'=>'En livraison','livree'=>'Livrée','annulee','annule'=>'Annulée',null=>'Non renseignée',default=>'État à vérifier'};
    }

    private function present(array $row,?array $payments=null,?array $delivery=null,bool $loaded=false): array
    {
        $id=(int)$row['id_commande'];
        if (!$loaded) {$payments=$this->payments->forOrder($id);$delivery=$this->deliveries->forOrder($id);}
        foreach($payments as &$p){$p['label']=$p['statut']==='a_encaisser'?'À encaisser':CustomerOrderService::paymentStatus($p['statut'],$p['mode']);$p['amount']=$this->amount($p['montant'],$row['devise_reference']);} unset($p);
        $selected=null;foreach($payments as $p){if($selected===null||!in_array($selected['statut'],['paye','payee'],true))$selected=$p;}
        $cdf=null;
        // Un ancien taux invalide n'empêche pas de consulter la commande.
        if($row['devise_reference']==='USD'&&$row['taux_usd_cdf']!==null){try{$cdf=$this->money->format($this->money->usdToCdfAtRate($this->money->minor($row['total']),$row['taux_usd_cdf']),'CDF');}catch(\InvalidArgumentException|\DomainException){}}
        return ['row'=>$row,'number'=>$row['numero_commande'],'date'=>self::dateLabel($row['date_commande']),'status'=>CustomerOrderService::orderStatus($row['statut']),'total'=>$this->amount($row['total'],$row['devise_reference']),'subtotal'=>$this->amount($row['sous_total'],$row['devise_reference']),'shipping'=>$this->amount($row['frais_livraison'],$row['devise_reference']),'cdf'=>$cdf,'payments'=>$payments,'mode'=>$selected['mode']??'Non choisi','paymentStatus'=>$selected['label']??'Aucun paiement enregistré','delivery'=>$delivery,'deliveryStatus'=>self::deliveryStatus($delivery['statut']??null)];
    }

    private function amount(string $value,?string $currency): string
    {
        return $currency==='USD'?$this->money->format($this->money->minor($value),'USD'):$value.' '.($currency?:'— devise non renseignée');
    }
}
