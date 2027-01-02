<?php $e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>
<main class="admin-totp" aria-labelledby="admin-totp-title">
  <section class="admin-totp__card">
    <p class="admin-totp__eyebrow">Protection de l’administration</p>
    <h1 id="admin-totp-title"><?= ($setup['reason'] ?? 'initial') === 'rotation' ? 'Remplacer votre authentificateur' : 'Configurer la double authentification' ?></h1>
    <ol class="admin-totp__steps">
      <li>Ouvrez votre application d’authentification et choisissez d’ajouter un compte.</li>
      <li>Scannez le QR code affiché ici. Il est généré localement, sans service tiers.</li>
      <li>Saisissez le code à six chiffres de l’application pour vérifier la configuration.</li>
    </ol>
    <?php if (($setup['reason'] ?? 'initial') === 'initial'): ?>
      <p class="admin-totp__hint">Si vous venez de réinitialiser la double authentification, supprimez d’abord l’ancienne entrée « Tout y est » de votre application, puis ajoutez ce nouveau QR code.</p>
    <?php endif; ?>
    <?php if (is_string($formError ?? null) && $formError !== ''): ?><p class="admin-totp__alert" role="alert"><?= $e($formError) ?></p><?php endif; ?>
    <?php if (is_array($setup ?? null)): ?>
      <div class="admin-totp__provisioning">
        <img class="admin-totp__qr" alt="QR code local de configuration TOTP" src="data:image/svg+xml;base64,<?= base64_encode((string) $setup['qr_svg']) ?>">
        <div class="admin-totp__manual-key">
          <details>
            <summary>Afficher la clé manuelle</summary>
            <div class="admin-totp__secret-row">
              <code class="admin-totp__secret" data-totp-secret><?= $e((string) $setup['secret']) ?></code>
              <button class="btn btn-secondary" type="button" data-totp-copy-secret>Copier</button>
            </div>
            <span class="visually-hidden" role="status" aria-live="polite" data-totp-secret-status></span>
          </details>
        </div>
      </div>
      <form method="post" action="/administration/totp/configurer" class="admin-totp__form">
        <input type="hidden" name="_token" value="<?= $e((string) $csrfToken) ?>">
        <input type="hidden" name="setup_fingerprint" value="<?= $e((string) $setup['fingerprint']) ?>">
        <label for="totp-code">Code de vérification</label><input id="totp-code" name="code" type="text" inputmode="numeric" autocomplete="one-time-code" placeholder="000000" pattern="[0-9]{6}" minlength="6" maxlength="6" aria-describedby="totp-code-hint" required autofocus>
        <p id="totp-code-hint" class="admin-totp__hint">Entrez les six chiffres affichés dans votre application.</p>
        <button class="btn btn-primary" type="submit">Vérifier et activer</button>
      </form>
    <?php else: ?><p class="admin-totp__alert" role="alert">La configuration est indisponible. Reconfirmez votre mot de passe pour recommencer.</p><?php endif; ?>
    <?php if (!empty($canRestartSetup)): ?>
      <section class="admin-totp__restart" aria-labelledby="totp-restart-title">
        <h2 id="totp-restart-title">La configuration ne fonctionne pas ?</h2>
        <p class="admin-totp__hint">Cette action invalide le QR provisoire actuel et en crée un nouveau. Elle ne change pas un facteur déjà activé.</p>
        <form method="post" action="/administration/totp/recommencer" class="admin-totp__restart-form">
          <input type="hidden" name="_token" value="<?= $e((string) $csrfToken) ?>">
          <button class="btn btn-secondary" type="submit">Recommencer la configuration</button>
        </form>
      </section>
    <?php endif; ?>
    <a class="admin-totp__back" href="/boutique">Retour à la boutique</a>
  </section>
</main>
