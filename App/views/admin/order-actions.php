<?php
// Les actions proviennent du serveur ; aucune liste de statuts modifiables côté client.
$actions=$actions??[];
$actionLabels=['prepare'=>'Commande prête','assign'=>'Confirmer l’affectation','ship'=>'Démarrer la livraison','deliver'=>'Marquer comme livrée','collectCash'=>'Confirmer l’encaissement','cancel'=>'Annuler la commande','closeUndelivered'=>'Clôturer la commande non livrée'];
$actionPaths=['prepare'=>'preparer','assign'=>'affecter','ship'=>'mettre-en-livraison','deliver'=>'livrer','collectCash'=>'encaisser-cash','cancel'=>'annuler','closeUndelivered'=>'cloturer-non-livree'];
$flash=\App\Core\Session::get('_admin_order_flash');
$flashText=is_array($flash)&&($flash['reference']??null)===$order['number']?($flash['message']??''):'';
if($flashText!=='')\App\Core\Session::remove('_admin_order_flash');
?>
<p role="status" aria-live="polite" data-order-action-message><?= $escape($flashText) ?></p>
<?php if($courierNotice??null): ?><p><?= $escape($courierNotice) ?></p><?php endif; ?>
<?php if($actions): ?><section class="admin-order-card admin-order-actions" aria-labelledby="order-actions-title">
  <h2 id="order-actions-title">Actions sur la commande</h2>
  <div class="admin-order-actions__layout">
  <?php foreach($actionLabels as $action=>$label): ?><?php if(isset($actions[$action])): ?>
  <form method="post" action="/api/admin/commandes/<?= $actionPaths[$action] ?>" data-order-action="<?= $action ?>" data-order-reference="<?= $escape($order['number']) ?>">
    <?php if($action==='cancel'): ?><h3>Annulation</h3><p class="admin-orders__muted">Cette action annule la commande. Un motif est obligatoire.</p><?php elseif($action==='closeUndelivered'): ?><h3>Retour après départ</h3><p class="admin-orders__muted">Confirmez uniquement après le retour physique du colis. Choisissez pour chaque article s’il peut être remis en vente.</p><?php endif; ?>
    <input type="hidden" name="_token" value="<?= $escape(\App\Middleware\CsrfMiddleware::token()) ?>">
    <input type="hidden" name="commande" value="<?= (int)$row['id_commande'] ?>">
    <?php if($action==='assign'): ?><input type="hidden" name="ancien_id_livreur" value="<?= (int)($order['delivery']['id_livreur']??0) ?>"><label for="order-courier"><span id="order-courier-label" data-select-label>Affecter / changer le livreur avant départ</span><select id="order-courier" name="id_livreur" required data-select-control><option value="">Choisir un livreur</option><?php foreach($couriers??[] as $courier): ?><option value="<?= (int)$courier['id_livreur'] ?>"<?= (int)$courier['id_livreur']===(int)($order['delivery']['id_livreur']??0)?' selected':'' ?>><?= $escape($courier['nom']) ?></option><?php endforeach; ?></select></label><?php endif; ?>
    <?php if($action==='ship'&&!($manualDelivery??false)): ?><input type="hidden" name="id_livreur" value="<?= (int)$order['delivery']['id_livreur'] ?>"><p>Livreur : <strong><?= $escape($order['delivery']['nom_livreur_snapshot']) ?></strong></p><?php endif; ?>
    <?php if($action==='cancel'): ?><label for="order-cancel-reason">Motif de l’annulation</label><textarea id="order-cancel-reason" name="motif" required minlength="1" maxlength="500" rows="2"></textarea><?php endif; ?>
    <?php if($action==='closeUndelivered'): ?><label for="order-close-reason">Motif (refus ou livraison non aboutie)</label><textarea id="order-close-reason" name="motif" required minlength="1" maxlength="500" rows="2"></textarea><fieldset class="admin-order-dispositions"><legend>État des articles après retour</legend><?php foreach($items as $item): $lineId=(int)$item['id_ligne_commande']; ?><div class="admin-order-disposition"><strong><?= $escape($item['nom_produit_snapshot']) ?> · <?= (int)$item['quantite'] ?> unité(s)</strong><label><input type="radio" name="dispositions[<?= $lineId ?>]" value="restock" required> Remettre en stock — article vendable</label><label><input type="radio" name="dispositions[<?= $lineId ?>]" value="not_restock" required> Ne pas remettre en stock — article non vendable</label></div><?php endforeach; ?></fieldset><?php endif; ?>
    <?php if($action==='collectCash'): ?><p>Montant à encaisser : <strong><?= $escape($actions[$action]['montant'].' '.$actions[$action]['devise']) ?></strong></p><?php endif; ?>
    <?php $button=['label'=>$label,'type'=>'submit','variant'=>in_array($action,['cancel','closeUndelivered'],true)?'ghost':'primary','attributes'=>['disabled'=>true]];require dirname(__DIR__).'/components/button.php'; ?>
  </form>
  <?php endif; ?><?php endforeach; ?>
  </div>
  <noscript><p>Activez JavaScript pour utiliser les actions avec confirmation et suivi du résultat.</p></noscript>
</section><?php endif; ?>
