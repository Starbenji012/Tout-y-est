<?php $e=static fn(mixed $v):string=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); $old=is_array($old??null)?$old:[]; ?>
<section class="container admin-security-page" aria-labelledby="admin-email-change-title">
    <article class="admin-security-card admin-security-email-card">
        <p class="admin-page-heading__eyebrow">Sécurité des accès</p>
        <h1 id="admin-email-change-title">Corriger l’adresse e-mail</h1>
        <p>Cette action est réservée à un compte Admin inactif qui n’a jamais accepté son invitation. Son identifiant est conservé et l’ancien lien sera invalidé.</p>
        <?php if(is_string($formError??null)): ?><p class="admin-alert admin-alert--error" role="alert"><?= $e($formError) ?></p><?php endif; ?>
        <dl class="admin-security-current-email"><dt>Administrateur</dt><dd><?= $e(trim($target['prenom'].' '.$target['nom'])) ?></dd><dt>Adresse actuelle</dt><dd><?= $e($target['email']) ?></dd><dt>Statut</dt><dd>Inactif — aucune connexion ne sera activée par cette modification.</dd></dl>
        <form method="post" action="/admin/administrateurs/email/enregistrer" class="admin-security-form admin-security-email-form" data-admin-invitation-submit>
            <input type="hidden" name="_token" value="<?= $e($csrfToken) ?>">
            <input type="hidden" name="id_utilisateur" value="<?= (int)$target['id_utilisateur'] ?>">
            <label for="admin-new-email">Nouvelle adresse e-mail<input id="admin-new-email" type="email" name="email" autocomplete="email" maxlength="254" required value="<?= $e($old['email']??'') ?>" placeholder="nom@exemple.com"></label>
            <label for="admin-new-email-confirm">Confirmer la nouvelle adresse<input id="admin-new-email-confirm" type="email" name="email_confirmation" autocomplete="off" maxlength="254" required value="<?= $e($old['email_confirmation']??'') ?>" placeholder="Répétez l’adresse e-mail"></label>
            <label class="admin-security-confirm-check"><input type="checkbox" name="confirm_email_change" value="1"<?= ($old['confirm_email_change']??null)==='1'?' checked':'' ?> required><span>Je confirme le remplacement de l’adresse et l’invalidation de l’ancien lien.</span></label>
            <div class="admin-security-confirm-actions">
                <button class="btn btn-primary" type="submit" data-loading-text="Modification en cours…">Confirmer la nouvelle adresse</button>
                <a class="btn btn-secondary" href="/admin/administrateurs">Annuler</a>
            </div>
        </form>
    </article>
</section>
