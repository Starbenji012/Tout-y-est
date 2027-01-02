// Verrouillage d'interface uniquement : les quotas, transitions et verrous restent côté serveur.
(() => {
  const forms = [...document.querySelectorAll('[data-admin-invitation-submit]')];
  forms.forEach(form => {
    let submitted = false;
    const button = form.querySelector('button[type="submit"]');
    const initialLabel = button?.textContent || '';
    form.addEventListener('submit', event => {
      if (submitted) { event.preventDefault(); return; }
      submitted = true;
      form.setAttribute('aria-busy', 'true');
      if (button) {
        button.disabled = true;
        button.textContent = button.dataset.loadingText || 'Traitement en cours…';
      }
    });
    window.addEventListener('pageshow', () => {
      submitted = false;
      form.removeAttribute('aria-busy');
      if (button) { button.disabled = false; button.textContent = initialLabel; }
    });
  });
})();
