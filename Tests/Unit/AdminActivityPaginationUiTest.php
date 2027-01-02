<?php
declare(strict_types=1);

$root=dirname(__DIR__,2);
$assert=static function(bool $condition,string $message):void{if(!$condition)throw new RuntimeException($message);};
$render=static function()use($root):string{
    $rows=[['id_activite'=>101,'id_auteur'=>1,'role_auteur'=>'super_admin','action'=>'admin_invitation_accepted','type_cible'=>'user','id_cible'=>17,'resume'=>'Invitation acceptée.','resultat'=>'success','date_display'=>'31/12/2026 à 10:00','date_iso'=>'2026-12-31T10:00:00+01:00','author_label'=>'Test · Super Admin','action_label'=>'Invitation acceptée','target_label'=>'Compte administrateur']];
    $filters=['q'=>'admin','action'=>'admin_invitation_accepted','du'=>'2026-12-30','au'=>'2026-12-31'];$actions=[];$page=1;$pages=3;$pageSize=5;$pageSizeKey='5';$total=31;$displayTimezone='Africa/Kinshasa';ob_start();require $root.'/App/views/admin/activity-log.php';return (string)ob_get_clean();
};
$html=$render();
$assert(str_contains($html,'data-activity-id="101"')&&str_contains($html,'data-activity-more')&&str_contains($html,'Voir plus'),'Le journal expose les identifiants de ligne et le bouton de chargement progressif.');
$assert(str_contains($html,'data-activity-pagination')&&str_contains($html,'action=admin_invitation_accepted')&&str_contains($html,'q=admin'),'La navigation sans JavaScript conserve les filtres et propose une pagination serveur.');
$assert(str_contains($html,'aria-controls="activity-log-rows"')&&str_contains($html,'aria-live="polite"'),'Le contrôle de chargement reste relié au tableau et annoncé aux technologies d’assistance.');
$assert(str_contains($html,'Historique complet, paginé')&&str_contains($html,'taille=15')&&str_contains($html,'taille=30')&&str_contains($html,'taille=all'),'Le menu de tailles conserve la navigation sans JavaScript et les filtres courants.');
$script=(string)file_get_contents($root.'/Public/assets/js/admin-activity-log.js');
$assert(str_contains($script,'seen.has(id)')&&str_contains($script,"searchParams.set('format', 'json')")&&str_contains($script,"event.key === 'Escape'")&&str_contains($script,'menu.contains(event.target)'),'Le menu se ferme avec Échap et hors clic; le chargement reste paginé et dédupliqué.');
$assert(str_contains($html,'id="activity-action"')&&str_contains($html,'data-select-control'),'Le filtre Action expose le select natif au composant personnalisÃ© sans JavaScript.');
$controller=(string)file_get_contents($root.'/App/controllers/Admin/ActivityController.php');
$assert(str_contains($controller,'/assets/css/select-control.css')&&str_contains($controller,"'/assets/js/select-control.js'")&&str_contains($controller,"'/assets/js/admin-activity-log.js'"),'Le composant personnalisÃ© est chargÃ© avant le script du journal avec ses styles.');
$assert(str_contains($script,"document.querySelectorAll('[data-select-control]')")&&str_contains($script,'window.SelectControl?.enhance(select)'),'Journal initializes the shared select control.');
echo "AdminActivityPaginationUiTest: OK\n";
