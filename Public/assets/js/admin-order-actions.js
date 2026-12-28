// Un seul POST à la fois ; l'état affiché est toujours relu après succès serveur.
(() => {
  const forms = [...document.querySelectorAll('[data-order-action]')];
  const message = document.querySelector('[data-order-action-message]');
  if (!message) return;
  const labels = {prepare:'Commande prête.', deliver:'La commande a été marquée comme livrée.', collectCash:'Paiement encaissé avec succès.', cancel:'La commande a été annulée.', closeUndelivered:'La commande non livrée a été clôturée.'};
  const storageKey = 'tout-y-est:admin-order-action';
  try {
    const flash = JSON.parse(sessionStorage.getItem(storageKey) || 'null');
    const reference = new URL(location.href).searchParams.get('reference');
    if (flash?.reference === reference && Date.now()-flash.time < 60000) message.textContent = flash.text;
    sessionStorage.removeItem(storageKey);
  } catch (_) { /* Un stockage bloqué ne doit pas empêcher l'action. */ }
  let busy = false;
  forms.forEach(form => {
    const select = form.querySelector('[name="id_livreur"]');
    if (select?.hidden) {
      // Le select enrichi est caché : son trigger reçoit le focus en cas de choix manquant.
      select.required = false;
      document.getElementById?.(select.id + '-trigger')?.setAttribute('aria-required','true');
    }
  });
  forms.forEach(form => form.querySelectorAll('button[type="submit"]').forEach(button => { button.disabled = false; }));
  forms.forEach(form => form.addEventListener('submit', async event => {
    event.preventDefault();
    if (busy) return;
    const action = form.dataset.orderAction;
    const select = form.querySelector('[name="id_livreur"]');
    const requiresCourier = action === 'assign' || (action === 'ship' && select !== null);
    if (requiresCourier && !select?.value) {
      message.textContent = 'Sélectionnez un livreur actif disponible.';
      const trigger = document.getElementById?.(select?.id + '-trigger');
      if (trigger) trigger.focus(); else select?.focus?.();
      return;
    }
    if (!form.reportValidity()) return;
    const data = new FormData(form);
    const courier = select?.selectedOptions?.[0]?.textContent.trim() || '';
    const confirmations = {prepare:'Commencer la préparation de cette commande ?',ship:`Confier la commande à ${courier} et la mettre en livraison ?`,deliver:'Confirmer que cette commande a réellement été livrée ?',collectCash:'Confirmer que le paiement a réellement été reçu ?',cancel:'Annuler cette commande ? Le stock sera restitué. Cette action est définitive.',closeUndelivered:'Confirmer le retour physique de la commande et les décisions de remise en stock indiquées pour chaque article ? Le paiement reste non encaissé.'};
    confirmations.assign = 'Confirmer cette affectation avant le départ ?';
    confirmations.ship = 'Confirmer le départ réel avec le livreur déjà affecté ?';
    if (action !== 'prepare' && !window.confirm(confirmations[action])) return;
    busy = true;
    const buttons = forms.flatMap(item => [...item.querySelectorAll('button[type="submit"]')]);
    buttons.forEach(button => { button.disabled = true; });
    form.setAttribute('aria-busy','true'); message.textContent = 'Enregistrement en cours…';
    try {
      const response = await fetch(form.action,{method:'POST',credentials:'same-origin',headers:{Accept:'application/json'},body:data});
      let result;
      try { result = await response.json(); } catch (_) { throw new Error('Réponse illisible. Rechargez la commande avant de réessayer.'); }
      if (!response.ok || result?.success !== true) throw new Error(result?.error || 'Action impossible. Rechargez la commande pour vérifier son état.');
      const text = typeof result.message === 'string' ? result.message : (action === 'ship' ? `La commande a été confiée à ${courier} et mise en livraison.` : labels[action]);
      try { sessionStorage.setItem(storageKey,JSON.stringify({reference:form.dataset.orderReference,text,time:Date.now()})); } catch (_) {}
      message.textContent = text;
      if (typeof result.redirect === 'string' && result.redirect.startsWith('/admin/commande?reference=')) window.location.assign(result.redirect);
      else window.location.reload();
    } catch (error) {
      message.textContent = error?.message || 'Connexion interrompue. Rechargez la commande avant de réessayer.';
      busy = false; buttons.forEach(button => { button.disabled = false; }); form.removeAttribute('aria-busy');
    }
  }));
})();
