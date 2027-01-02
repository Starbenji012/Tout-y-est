(() => {
  const secret = document.querySelector('[data-totp-secret]');
  const copyButton = document.querySelector('[data-totp-copy-secret]');
  const status = document.querySelector('[data-totp-secret-status]');
  if (!secret || !copyButton || !status) return;

  copyButton.addEventListener('click', async () => {
    const value = secret.textContent.trim();
    try {
      if (navigator.clipboard?.writeText) {
        await navigator.clipboard.writeText(value);
      } else {
        const selection = document.createRange();
        selection.selectNodeContents(secret);
        const current = window.getSelection();
        current.removeAllRanges();
        current.addRange(selection);
        status.textContent = 'Clé sélectionnée. Copiez-la avec le raccourci clavier de votre appareil.';
        return;
      }
      status.textContent = 'Clé copiée. Gardez-la confidentielle.';
    } catch {
      status.textContent = 'Copie indisponible. Sélectionnez la clé puis copiez-la manuellement.';
    }
  });
})();
