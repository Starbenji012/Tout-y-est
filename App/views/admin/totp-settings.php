<?php $e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>
<main class="admin-totp admin-totp--settings" aria-labelledby="admin-totp-title">
  <section class="admin-totp__card">
    <p class="admin-totp__eyebrow">Sécurité de votre compte</p>
    <h1 id="admin-totp-title">Double authentification</h1>

    <?php if (is_string($formError ?? null) && $formError !== ''): ?>
      <p class="admin-totp__alert" role="alert"><?= $e($formError) ?></p>
    <?php endif; ?>
    <?php if (is_string($settingsNotice ?? null) && $settingsNotice !== ''): ?>
      <p class="admin-totp__notice" role="status"><?= $e($settingsNotice) ?></p>
    <?php endif; ?>

    <?php if (empty($settingsAuthorized)): ?>
      <section class="admin-totp__step-up" aria-labelledby="totp-settings-check-title">
        <h2 id="totp-settings-check-title">Vérification requise</h2>
        <p>Confirmez votre identité avec un code de votre application ou un code de récupération. Cette autorisation permet de consulter ces réglages pendant cinq minutes au maximum.</p>
        <form method="post" action="/admin/securite/totp/autoriser" class="admin-totp__form">
          <input type="hidden" name="_token" value="<?= $e((string) $csrfToken) ?>">
          <label for="totp-settings-code">Code de vérification</label>
          <input id="totp-settings-code" name="code" type="text" inputmode="text" autocomplete="one-time-code" placeholder="Code à 6 chiffres ou de récupération" maxlength="32" aria-describedby="totp-settings-code-hint" required autofocus>
          <p id="totp-settings-code-hint" class="admin-totp__hint">Vous pouvez coller le code. Un code déjà utilisé ne sera pas accepté; vérifiez aussi l’heure de votre téléphone.</p>
          <button class="btn btn-primary" type="submit">Confirmer et ouvrir les réglages</button>
        </form>
      </section>
    <?php elseif (!empty($state['enabled'])): ?>
      <p class="admin-totp__status">État : <strong>Activée</strong></p>

      <section class="admin-totp__settings-section" aria-labelledby="totp-recovery-title">
        <h2 id="totp-recovery-title">Codes de récupération</h2>
        <p>Il reste <strong><?= (int) ($state['recovery_count'] ?? 0) ?></strong> code(s). Chaque code ne peut servir qu’une fois. Renouvelez-les si vous les avez utilisés ou ne les avez plus en sécurité.</p>
        <form method="post" action="/admin/securite/totp/codes" class="admin-totp__form">
          <input type="hidden" name="_token" value="<?= $e((string) $csrfToken) ?>">
          <label for="totp-regenerate-code">Nouveau code de vérification (application ou récupération)</label>
          <input id="totp-regenerate-code" name="code" type="text" autocomplete="one-time-code" placeholder="Saisissez votre code" maxlength="32" required>
          <p class="admin-totp__hint">Les codes encore disponibles seront remplacés. Conservez les nouveaux codes affichés après confirmation.</p>
          <button class="btn btn-secondary" type="submit">Régénérer les codes</button>
        </form>
      </section>

      <section class="admin-totp__settings-section" aria-labelledby="totp-authenticator-title">
        <h2 id="totp-authenticator-title">Application d’authentification</h2>
        <p>Utilisez cette action après un changement de téléphone ou si vous souhaitez associer une nouvelle application. L’ancien authentificateur cessera de fonctionner après la validation du nouveau.</p>
        <form method="post" action="/admin/securite/totp/changer" class="admin-totp__form">
          <input type="hidden" name="_token" value="<?= $e((string) $csrfToken) ?>">
          <label for="totp-rotate-code">Code actuel (application ou récupération)</label>
          <input id="totp-rotate-code" name="code" type="text" autocomplete="one-time-code" placeholder="Saisissez votre code" maxlength="32" required>
          <p class="admin-totp__hint">Après confirmation, scannez le nouveau QR code et validez un code de six chiffres.</p>
          <button class="btn btn-secondary" type="submit">Remplacer l’authentificateur</button>
        </form>
      </section>

      <p class="admin-totp__hint">Chaque opération sensible demande encore une vérification distincte. Une confirmation n’est jamais rejouée automatiquement après une réauthentification.</p>
    <?php else: ?>
      <p class="admin-totp__alert" role="status">La double authentification n’est pas disponible pour ce compte. Aucune configuration n’a été modifiée.</p>
    <?php endif; ?>
  </section>
</main>
