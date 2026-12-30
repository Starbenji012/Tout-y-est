<section class="account-access account-access--reauthentication" aria-labelledby="admin-reauth-title">
    <div class="container account-access__container">
        <article class="account-panel account-panel--reauthentication">
            <header class="account-panel__heading account-panel__heading--reauthentication">
                <p class="account-dashboard__eyebrow">Espace administration</p>
                <h1 id="admin-reauth-title">Confirmez votre mot de passe</h1>
                <p>Pour protéger l’administration, confirmez le mot de passe de votre compte avant de continuer.</p>
            </header>
            <?php if (is_string($reauthenticationError ?? null) && $reauthenticationError !== ''): ?>
                <p class="account-alert account-alert--error account-reauthentication__alert" role="alert"><span><?= htmlspecialchars($reauthenticationError, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></span></p>
            <?php endif; ?>
            <form method="post" action="/administration/acces" class="account-form account-form--reauthentication">
                <input type="hidden" name="_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="return_to" value="<?= htmlspecialchars($returnTo, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>">
                <label for="admin-reauth-password">Mot de passe</label>
                <input id="admin-reauth-password" name="password" type="password" autocomplete="current-password" required maxlength="4096" autofocus>
                <div class="account-reauthentication__actions">
                    <button class="btn btn-primary" type="submit">Continuer vers l’administration</button>
                    <a class="btn btn-secondary" href="/compte">Annuler</a>
                </div>
            </form>
        </article>
    </div>
</section>
