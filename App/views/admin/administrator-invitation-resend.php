<?php $e=static fn(mixed $v):string=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?>
<section class="container admin-security-page" aria-labelledby="admin-resend-title">
    <article class="admin-security-card admin-security-confirm-card">
        <p class="admin-page-heading__eyebrow">Sécurité des accès</p>
        <h1 id="admin-resend-title">Confirmer le renvoi de l’invitation</h1>
        <p>Le nouveau lien remplacera immédiatement le précédent. Le destinataire disposera de <?= $e(\App\Services\AdminInvitationPolicy::validityLabel()) ?> pour choisir lui-même son mot de passe.</p>
        <p class="admin-security-confirm-target"><strong><?= $e(trim($target['prenom'].' '.$target['nom'])) ?></strong><br><span><?= $e($target['email']) ?></span></p>
        <?php if((int)$cooldownRemaining>0): ?>
            <p class="admin-alert admin-alert--warning" role="status">Une protection anti-renvoi est active. Réessayez dans <?= (int)$cooldownRemaining ?> seconde(s).</p>
        <?php endif; ?>
        <div class="admin-security-confirm-actions">
            <?php if((int)$cooldownRemaining===0): ?>
                <form method="post" action="/admin/administrateurs/invitation/renvoyer" data-admin-invitation-submit>
                    <input type="hidden" name="_token" value="<?= $e($csrfToken) ?>">
                    <input type="hidden" name="id_utilisateur" value="<?= (int)$target['id_utilisateur'] ?>">
                    <button class="btn btn-primary" type="submit" data-loading-text="Envoi en cours…">Confirmer le renvoi</button>
                </form>
            <?php else: ?><button class="btn btn-primary" type="button" disabled>Confirmer le renvoi</button><?php endif; ?>
            <a class="btn btn-secondary" href="/admin/administrateurs">Annuler</a>
        </div>
    </article>
</section>
