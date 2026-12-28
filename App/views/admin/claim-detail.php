<?php $escape=static fn(mixed $value):string=>htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?>
<section class="admin-claims" aria-labelledby="claim-detail-title">
    <p><a class="btn btn-ghost" href="/admin/reclamations">← Retour aux réclamations</a></p>
    <?php if(!empty($claimFlash['success'])): ?><p class="admin-claims__notice admin-claims__notice--success" role="status"><?= $escape($claimFlash['success']) ?></p><?php elseif(!empty($claimFlash['error'])): ?><p class="admin-claims__notice admin-claims__notice--error" role="alert"><?= $escape($claimFlash['error']) ?></p><?php endif; ?>
    <article class="admin-claims__detail">
        <header class="admin-claims__detail-head"><div><p class="admin-claims__eyebrow">Commande <?= $escape($claim['numero_commande']) ?></p><h1 id="claim-detail-title"><?= $escape($claim['reasonLabel']) ?></h1><p><?= $escape($claim['client']) ?> · reçue le <?= $escape($claim['dateLabel']) ?></p></div><span class="admin-claims__status"><?= $escape($claim['statusLabel']) ?></span></header>
        <section><h2>Description du client</h2><p class="admin-claims__body"><?= nl2br($escape($claim['description'])) ?></p></section>
        <?php if($claim['statut']==='cloturee'): ?><section class="admin-claims__resolution"><h2>Réponse envoyée au client</h2><p><?= nl2br($escape($claim['reponse_client']??'')) ?></p></section>
        <?php else: ?><div class="admin-claims__actions">
            <?php if($claim['statut']==='recue'): ?><form method="post" action="/admin/reclamations/traiter"><input type="hidden" name="_token" value="<?= $escape($csrfToken) ?>"><input type="hidden" name="reclamation" value="<?= (int)$claim['id_reclamation'] ?>"><input type="hidden" name="statut" value="en_traitement"><button class="btn btn-secondary" type="submit">Passer en traitement</button></form><?php endif; ?>
            <form method="post" action="/admin/reclamations/traiter" class="admin-claims__close-form"><input type="hidden" name="_token" value="<?= $escape($csrfToken) ?>"><input type="hidden" name="reclamation" value="<?= (int)$claim['id_reclamation'] ?>"><input type="hidden" name="statut" value="cloturee"><label for="claim-resolution">Réponse ou note de résolution à transmettre au client</label><textarea id="claim-resolution" name="reponse_client" maxlength="2000" required rows="5"></textarea><button class="btn btn-primary" type="submit">Clôturer et informer le client</button></form>
        </div><?php endif; ?>
    </article>
</section>
