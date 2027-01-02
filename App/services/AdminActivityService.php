<?php
declare(strict_types=1);

namespace App\Services;

use App\Models\AdminActivityLog;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;

final class AdminActivityService
{
    private const DISPLAY_TIMEZONE = 'Africa/Kinshasa';
    private const PAGE_SIZES = ['5'=>5,'15'=>15,'30'=>30,'all'=>50];

    public function __construct(private readonly AdminAccessService $access, private readonly AdminActivityLog $log) {}

    public function listing(array $input): array
    {
        $this->access->requireSuperAdmin();
        foreach (['q','action','du','au','page','taille'] as $key) {
            if (isset($input[$key]) && !is_string($input[$key])) throw new DomainException('Filtre invalide.',422);
        }

        $query=trim($input['q']??'');
        $action=trim($input['action']??'');
        $from=$input['du']??'';
        $to=$input['au']??'';
        if (!mb_check_encoding($query,'UTF-8') || mb_strlen($query)>100 || preg_match('/[\x00-\x1F\x7F]/',$query) || ($action!=='' && preg_match('/^[a-z][a-z0-9_]{1,79}$/D',$action)!==1)) {
            throw new DomainException('Filtre invalide.',422);
        }
        foreach ([$from,$to] as $date) {
            if ($date!=='' && (!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$date) || !checkdate((int)substr($date,5,2),(int)substr($date,8,2),(int)substr($date,0,4)))) {
                throw new DomainException('Période invalide.',422);
            }
        }
        if ($from!=='' && $to!=='' && $from>$to) throw new DomainException('La date de début doit précéder la date de fin.',422);

        $pageRaw=$input['page']??'1';
        if (!ctype_digit($pageRaw) || (int)$pageRaw<1 || (int)$pageRaw>1000000) throw new DomainException('Page invalide.',422);
        $sizeKey=$input['taille']??'5';
        if(!array_key_exists($sizeKey,self::PAGE_SIZES))throw new DomainException('Taille de page invalide.',422);
        $pageSize=self::PAGE_SIZES[$sizeKey];

        $zone=new DateTimeZone(self::DISPLAY_TIMEZONE);
        $utc=new DateTimeZone('UTC');
        $fromUtc=$from===''?'':(new DateTimeImmutable($from.' 00:00:00',$zone))->setTimezone($utc)->format('Y-m-d H:i:s');
        $toExclusiveUtc=$to===''?'':(new DateTimeImmutable($to.' 00:00:00',$zone))->modify('+1 day')->setTimezone($utc)->format('Y-m-d H:i:s');
        $available=$this->log->actions();
        if ($action!=='' && !in_array($action,$available,true)) $available[]=$action;

        $data=$this->log->page($query,$action,$fromUtc,$toExclusiveUtc,(int)$pageRaw,$pageSize);
        foreach ($data['rows'] as &$row) {
            $row['action_label']=self::actionLabel((string)$row['action'],(string)$row['resultat']);
            $row['author_label']=self::authorLabel($row);
            $row['target_label']=self::targetLabel((string)$row['type_cible'],(string)$row['action']);
            try {
                $date=(new DateTimeImmutable((string)$row['date_creation_utc'],new DateTimeZone('UTC')))->setTimezone($zone);
                $row['date_display']=$date->format('d/m/Y à H:i');
                $row['date_iso']=$date->format(DATE_ATOM);
            } catch (\Throwable) {
                $row['date_display']='Date non disponible';
                $row['date_iso']='';
            }
        }
        unset($row);

        $actionOptions=[];
        foreach ($available as $availableAction) {
            $actionOptions[]=['value'=>$availableAction,'label'=>self::actionLabel($availableAction,'success')];
        }

        return $data+[
            'filters'=>['q'=>$query,'action'=>$action,'du'=>$from,'au'=>$to],
            'pageSizeKey'=>$sizeKey,
            'actions'=>$actionOptions,
            'displayTimezone'=>self::DISPLAY_TIMEZONE,
        ];
    }

    private static function actionLabel(string $action,string $result):string
    {
        if ($result==='refused') {
            return match($action) {
                'admin_access_suspended'=>'Suspension des accès Admin refusée',
                'admin_access_restored'=>'Rétablissement des accès Admin refusé',
                'admin_sessions_revoked'=>'Révocation des sessions refusée',
                'admin_invitation_created'=>'Création d’invitation refusée',
                'admin_invitation_resent'=>'Renvoi d’invitation refusé',
                'admin_invitation_email_changed'=>'Correction d’adresse d’invitation refusée',
                'admin_activated'=>'Réactivation de compte refusée',
                'admin_deactivated'=>'Désactivation de compte refusée',
                'admin_route_access_refused'=>'Accès à une route Admin refusé',
                default=>'Action administrative refusée',
            };
        }
        if ($action==='admin_invitation_sent' && $result==='failure') return 'Transmission SMTP échouée';
        if ($result==='failure') {
            $failureLabel=match($action){
            'admin_access_suspended'=>'Échec de suspension des accès Admin',
            'admin_access_restored'=>'Échec du rétablissement des accès Admin',
            'admin_sessions_revoked'=>'Échec de révocation des sessions',
            default=>null,
            };
            if($failureLabel!==null)return $failureLabel;
        }

        return match($action){
            'admin_created'=>'Administrateur créé',
            'admin_activated'=>'Administrateur activé',
            'admin_deactivated'=>'Administrateur désactivé',
            'admin_route_access_refused'=>'Accès à une route Admin refusé',
            'admin_sessions_revoked'=>'Sessions administrateur révoquées',
            'admin_access_suspended'=>'Accès Admin suspendus',
            'admin_access_restored'=>'Accès Admin rétablis',
            'admin_invitation_created'=>'Invitation créée',
            'admin_invitation_resent'=>'Invitation renouvelée',
            'admin_invitation_invalidated'=>'Ancien lien d’invitation invalidé',
            'admin_invitation_email_changed'=>'Adresse e-mail d’invitation corrigée',
            'admin_invitation_sent'=>'Message accepté par SMTP',
            'admin_invitation_delivery_failed'=>'Transmission SMTP échouée',
            'admin_invitation_accepted'=>'Invitation acceptée',
            'super_admin_bootstrap_invited'=>'Invitation Super Admin initiale',
            'super_admin_recovery_invited'=>'Invitation de récupération Super Admin',
            'super_admin_bootstrap_promoted_cli'=>'Promotion en Super Admin',
            'product_created'=>'Produit créé',
            'product_updated'=>'Produit modifié',
            'product_variant_updated'=>'Options ou versions modifiées',
            'product_price_stock_updated'=>'Prix, stock ou statut modifié',
            'product_image_added'=>'Photo ajoutée',
            'product_image_primary'=>'Photo principale modifiée',
            'product_image_reordered'=>'Ordre des photos modifié',
            'product_image_deleted'=>'Photo retirée',
            'category_created'=>'Catégorie créée',
            'category_updated'=>'Catégorie modifiée',
            'category_activated'=>'Catégorie activée',
            'category_deactivated'=>'Catégorie désactivée',
            'promotion_created'=>'Promotion créée',
            'promotion_updated'=>'Promotion modifiée',
            'promotion_reactivated'=>'Promotion réactivée',
            'promotion_deactivated'=>'Promotion désactivée',
            'delivery_zone_created'=>'Zone de livraison créée',
            'delivery_zone_updated'=>'Zone ou tarif modifié',
            default=>'Autre action administrative',
        };
    }

    private static function authorLabel(array $row):string
    {
        if ($row['action']==='super_admin_bootstrap_promoted_cli') return 'Commande d’administration (CLI)';
        if ($row['id_auteur']===null) {
            if ($row['role_auteur']==='system') return 'Système';
            return 'Compte supprimé · '.self::roleLabel((string)$row['role_auteur']);
        }

        return trim((string)($row['prenom']??'').' '.(string)($row['nom']??'')).' · '.self::roleLabel((string)$row['role_auteur']);
    }

    private static function roleLabel(string $role):string
    {
        return match($role){'super_admin'=>'Super Admin','admin'=>'Admin','client'=>'Client','system'=>'Système',default=>'Utilisateur'};
    }

    private static function targetLabel(string $type,string $action):string
    {
        return match($type){
            'user'=>str_starts_with($action,'admin_')||str_starts_with($action,'super_admin_')?'Compte administrateur':'Utilisateur',
            'invitation'=>'Invitation administrateur',
            'product'=>'Produit',
            'variant'=>'Variante de produit',
            'category'=>'Catégorie',
            'promotion'=>'Promotion',
            'delivery_zone'=>'Zone de livraison',
            default=>'Élément administratif',
        };
    }
}
