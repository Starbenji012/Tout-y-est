<?php $e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>
<main class="admin-totp" aria-labelledby="admin-totp-title"><section class="admin-totp__card">
  <p class="admin-totp__eyebrow">À conserver en lieu sûr</p><h1 id="admin-totp-title">Vos codes de récupération</h1>
  <p>Chaque code fonctionne une seule fois. Enregistrez-les maintenant : ils ne seront plus affichés après avoir continué.</p>
  <ul class="admin-totp__codes" aria-label="Codes de récupération">
    <?php foreach (($codes ?? []) as $code): ?><li><code><?= $e((string) $code) ?></code></li><?php endforeach; ?>
  </ul>
  <div class="admin-totp__code-actions"><button class="btn btn-secondary" type="button" data-totp-copy>Copier les codes</button><a class="btn btn-secondary" href="#" download="tout-y-est-codes-recuperation.txt" data-totp-download>Télécharger les codes</a><span class="visually-hidden" role="status" aria-live="polite" data-totp-status></span></div>
  <form method="post" action="/administration/totp/codes-confirmer" class="admin-totp__form">
    <input type="hidden" name="_token" value="<?= $e((string) $csrfToken) ?>"><input type="hidden" name="saved" value="1">
    <button class="btn btn-primary" type="submit">J’ai conservé mes codes</button>
  </form>
</section></main>
