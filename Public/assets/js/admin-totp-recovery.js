(() => {
  const list = document.querySelector('.admin-totp__codes');
  const copyButton = document.querySelector('[data-totp-copy]');
  const downloadLink = document.querySelector('[data-totp-download]');
  const status = document.querySelector('[data-totp-status]');
  if (!list || !copyButton || !downloadLink || !status) return;
  const codes = [...list.querySelectorAll('code')].map(node => node.textContent.trim()).filter(Boolean);
  const content = codes.join('\n') + '\n';
  const blobUrl = URL.createObjectURL(new Blob([content], {type: 'text/plain;charset=utf-8'}));
  downloadLink.href = blobUrl;
  copyButton.addEventListener('click', async () => {
    try {
      await navigator.clipboard.writeText(content);
      status.textContent = 'Codes copiés. Conservez-les dans un endroit sûr.';
    } catch {
      status.textContent = 'Copie automatique indisponible. Sélectionnez les codes affichés.';
    }
  });
  window.addEventListener('pagehide', () => URL.revokeObjectURL(blobUrl), {once: true});
})();
