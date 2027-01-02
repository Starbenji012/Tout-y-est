<?php
$e=static fn(mixed $value):string=>htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$invitationAccepted=(bool)($invitationAccepted??false);
$sessionAlreadyAuthenticated=(bool)($sessionAlreadyAuthenticated??false);
?>
<section class="account-access account-access--invitation" aria-labelledby="admin-invitation-title">
    <div class="container account-access__container">
        <?php if($invitationAccepted): ?>
            <article class="account-panel account-panel--invitation" aria-live="polite">
                <header class="account-panel__heading account-panel__heading--invitation">
                    <span class="account-dashboard__icon"><i data-lucide="badge-check" aria-hidden="true"></i></span>
                    <p class="account-dashboard__eyebrow">Invitation administrateur</p>
                    <h1 id="admin-invitation-title">Votre compte est activé</h1>
                    <p>Vous pouvez maintenant utiliser l’adresse e-mail qui a reçu l’invitation et le mot de passe que vous venez de choisir.</p>
                </header>
                <?php if($sessionAlreadyAuthenticated): ?>
                    <div class="account-alert account-alert--success" role="status"><i data-lucide="shield-check" aria-hidden="true"></i><div><strong>Votre session actuelle n’a pas changé.</strong><p>Pour ouvrir le nouveau compte administrateur dans ce navigateur, déconnectez d’abord l’autre compte ou utilisez une fenêtre de navigation distincte.</p></div></div>
                    <p class="account-invitation__actions"><a class="btn btn-secondary" href="/admin">Continuer avec la session actuelle</a></p>
                <?php else: ?>
                    <p class="account-invitation__actions"><a class="btn btn-primary" href="/connexion">Se connecter</a></p>
                <?php endif; ?>
            </article>
        <?php elseif(is_array($invitationUser??null)): ?>
            <article class="account-panel account-panel--invitation">
                <header class="account-panel__heading account-panel__heading--invitation">
                    <span class="account-dashboard__icon"><i data-lucide="key-round" aria-hidden="true"></i></span>
                    <p class="account-dashboard__eyebrow">Invitation administrateur</p>
                    <h1 id="admin-invitation-title">Définir votre mot de passe</h1>
                    <p>Bonjour <?= $e(trim($invitationUser['prenom'].' '.$invitationUser['nom'])) ?>. Choisissez un mot de passe personnel pour activer votre compte.</p>
                </header>
                <?php if(is_string($invitationError??null)): ?>
                    <div class="account-alert account-alert--error account-invitation__alert" role="alert"><i data-lucide="circle-alert" aria-hidden="true"></i><div><strong>Activation non terminée</strong><p><?= $e($invitationError) ?></p></div></div>
                <?php endif; ?>
                <form method="post" action="/invitation-administrateur/accepter" class="account-form account-form--invitation" data-admin-invitation-submit>
                    <input type="hidden" name="_token" value="<?= $e($csrfToken??'') ?>">
                    <input type="hidden" name="token" value="<?= $e($invitationToken??'') ?>">
                    <div class="account-field">
                        <label for="admin-invite-password">Nouveau mot de passe</label>
                        <div class="account-password">
                            <input id="admin-invite-password" type="password" name="password" minlength="8" maxlength="4096" autocomplete="new-password" placeholder="Votre mot de passe personnel" aria-describedby="admin-invite-password-hint" required data-password-input>
                            <button type="button" aria-label="Afficher le mot de passe" aria-pressed="false" data-password-toggle><i data-lucide="eye" aria-hidden="true"></i></button>
                        </div>
                        <small class="account-form__hint" id="admin-invite-password-hint">Au moins 8 caractères, avec une lettre et un chiffre.</small>
                    </div>
                    <div class="account-field">
                        <label for="admin-invite-confirm">Confirmer le mot de passe</label>
                        <div class="account-password">
                            <input id="admin-invite-confirm" type="password" name="password_confirmation" minlength="8" maxlength="4096" autocomplete="new-password" placeholder="Saisissez le même mot de passe" aria-describedby="admin-invite-confirm-hint" required data-password-input>
                            <button type="button" aria-label="Afficher la confirmation du mot de passe" aria-pressed="false" data-password-toggle><i data-lucide="eye" aria-hidden="true"></i></button>
                        </div>
                        <small class="account-form__hint" id="admin-invite-confirm-hint">Les deux saisies doivent être identiques.</small>
                    </div>
                    <p class="account-form__hint">Ce lien est valable <?= $e(\App\Services\AdminInvitationPolicy::validityLabel()) ?> et ne peut être utilisé qu’une seule fois. Le Super Admin ne voit pas le mot de passe choisi.</p>
                    <button class="btn btn-primary" type="submit" data-loading-text="Activation en cours…">Activer mon compte</button>
                </form>
            </article>
        <?php else: ?>
            <article class="account-panel account-panel--invalid-link" aria-labelledby="admin-invitation-title">
                <header class="account-panel__heading">
                    <span class="account-dashboard__icon"><i data-lucide="circle-alert" aria-hidden="true"></i></span>
                    <h1 id="admin-invitation-title">Invitation indisponible</h1>
                    <p>Vérifiez le lien reçu ou demandez au Super Admin de vous renvoyer une invitation.</p>
                </header>
                <div class="account-alert account-alert--error account-invitation__alert" role="alert"><i data-lucide="circle-alert" aria-hidden="true"></i><div><p><?= $e(is_string($invitationError??null)?$invitationError:'Cette invitation est invalide, expirée ou déjà utilisée.') ?></p></div></div>
                <div class="account-invalid-link__actions"><a class="btn btn-secondary" href="/">Retour à la boutique</a><a class="btn btn-primary" href="/connexion">Connexion</a></div>
            </article>
        <?php endif; ?>
    </div>
</section>
