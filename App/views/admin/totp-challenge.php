<?php $e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>
<main class="admin-totp" aria-labelledby="admin-totp-title"><section class="admin-totp__card">
  <p class="admin-totp__eyebrow">Vérification en deux étapes</p><h1 id="admin-totp-title">Confirmez votre identité</h1>
  <p>Entrez le code à six chiffres de votre application. Vous pouvez aussi saisir un code de récupération à usage unique.</p>
  <?php if (is_string($formError ?? null) && $formError !== ''): ?><p class="admin-totp__alert" role="alert"><?= $e($formError) ?></p><?php endif; ?>
  <form method="post" action="/administration/totp/verifier" class="admin-totp__form">
    <input type="hidden" name="_token" value="<?= $e((string) $csrfToken) ?>">
    <label for="totp-code">Code d’authentification ou de récupération</label><input id="totp-code" name="code" autocomplete="one-time-code" inputmode="text" maxlength="32" required autofocus>
    <button class="btn btn-primary" type="submit">Vérifier et continuer</button>
  </form>
</section></main>
