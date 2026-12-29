<?php $escape=static fn(mixed $value):string=>htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?>
<section class="admin-promotions container" aria-labelledby="promotion-deactivate-title">
    <div class="admin-promotions__confirm">
        <p class="admin-promotions__eyebrow">Cycle de campagne</p>
        <h1 id="promotion-deactivate-title">Désactiver « <?= $escape($campaign['nom']) ?> » ?</h1>
        <div class="admin-promotions__warning" role="note"><strong>La campagne ne sera plus appliquée aux prix à partir de cette désactivation.</strong><p>Elle restera dans l’historique. Les prix déjà enregistrés dans les commandes ne seront pas modifiés.</p></div>
        <div class="admin-promotions__confirm-actions"><form method="post" action="/admin/promotions/desactiver"><input type="hidden" name="_token" value="<?= $escape($csrfToken) ?>"><input type="hidden" name="id_promotion" value="<?= (int)$campaign['id_promotion'] ?>"><button class="btn btn-danger" type="submit">Confirmer la désactivation</button></form><a class="btn btn-secondary" href="/admin/promotions">Annuler</a></div>
    </div>
</section>
