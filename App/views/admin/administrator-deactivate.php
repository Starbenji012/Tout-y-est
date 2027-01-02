<?php $e=static fn(mixed $v):string=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?>
<section class="container admin-security-page" aria-labelledby="administrator-deactivate-title">
    <article class="admin-security-card">
        <p class="admin-page-heading__eyebrow">Sécurité des accès</p>
        <h1 id="administrator-deactivate-title">Désactiver le compte utilisateur ?</h1>
        <p>Cette action désactive le compte dans toute la boutique et révoque toutes ses sessions. Pour retirer uniquement les droits administratifs tout en conservant l’accès boutique, utilisez « Suspendre les accès Admin ».</p>
        <p><strong><?= $e(trim($target['prenom'].' '.$target['nom'])) ?></strong> · <?= $target['role']==='super_admin'?'Super Admin':'Admin' ?></p>
        <form method="post" action="/admin/administrateurs/statut" class="admin-security-actions">
            <input type="hidden" name="_token" value="<?= $e($csrfToken) ?>"><input type="hidden" name="id_utilisateur" value="<?= (int)$target['id_utilisateur'] ?>"><input type="hidden" name="statut" value="inactif"><input type="hidden" name="confirm_deactivation" value="1">
            <button class="btn btn-danger" type="submit">Confirmer la désactivation du compte</button><a class="btn btn-secondary" href="/admin/administrateurs">Annuler</a>
        </form>
    </article>
</section>
