<?php $e=static fn(mixed $v):string=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?>
<section class="container admin-security-page" aria-labelledby="administrator-access-title">
    <article class="admin-security-card admin-security-confirm">
        <p class="admin-page-heading__eyebrow">Sécurité des accès</p>
        <h1 id="administrator-access-title">Suspendre les accès Admin ?</h1>
        <p>La personne gardera son compte boutique, ses commandes personnelles, son panier et ses favoris. Ses autorisations administratives en cours seront immédiatement invalidées.</p>
        <p><strong><?= $e(trim($target['prenom'].' '.$target['nom'])) ?></strong> · <?= $target['role']==='super_admin'?'Super Admin':'Admin' ?></p>
        <form method="post" action="/admin/administrateurs/acces/modifier" class="admin-security-actions">
            <input type="hidden" name="_token" value="<?= $e($csrfToken) ?>">
            <input type="hidden" name="id_utilisateur" value="<?= (int)$target['id_utilisateur'] ?>">
            <input type="hidden" name="action" value="suspend">
            <input type="hidden" name="confirmation" value="1">
            <button class="btn btn-danger" type="submit">Confirmer la suspension</button>
            <a class="btn btn-secondary" href="/admin/administrateurs">Annuler</a>
        </form>
    </article>
</section>
