(() => {
  document.querySelectorAll('.admin-promotions__filters [data-select-control]').forEach(select => window.SelectControl?.enhance(select));
  const form = document.getElementById('admin-promotion-form');
  if (!form) return;
  const list = form.querySelector('[data-promotion-products]');
  const search = form.querySelector('#promotion-product-search');
  const button = form.querySelector('[data-promotion-search]');
  const status = form.querySelector('[data-promotion-search-status]');
  if (list && search && button && status) {
    button.addEventListener('click', async () => {
      button.disabled = true;
      status.textContent = 'Recherche en cours…';
      try {
        const url = new URL('/admin/promotions/produits', window.location.origin);
        url.searchParams.set('q', search.value.trim());
        const response = await fetch(url, {headers:{Accept:'application/json'},credentials:'same-origin'});
        if (!response.ok) throw new Error('search_failed');
        const data = await response.json();
        const matches = new Set(data.products.map(product => Number(product.id_produit)));
        list.querySelectorAll('[data-product-option]').forEach(item => {
          item.hidden = !matches.has(Number(item.dataset.productId));
        });
        for (const product of data.products) {
          const id = Number(product.id_produit);
          if (list.querySelector(`[data-product-option][data-product-id="${id}"]`)) continue;
          const label = document.createElement('label');
          label.className = 'admin-promotions__product';
          label.dataset.productOption = '';
          label.dataset.productId = String(id);
          const checkbox = document.createElement('input');
          checkbox.type = 'checkbox';
          checkbox.name = 'id_produits[]';
          checkbox.value = String(id);
          const text = document.createElement('span');
          const title = document.createElement('strong');
          title.textContent = product.nom;
          const details = document.createElement('small');
          details.textContent = `${product.category_name || 'Sans catégorie'} · #${id} · ${product.statut}`;
          text.append(title, details);
          label.append(checkbox, text);
          label.hidden = !matches.has(id);
          list.append(label);
        }
        status.textContent = data.products.length ? `${data.products.length} résultat(s). Les produits déjà cochés restent sélectionnés.` : 'Aucun produit trouvé.';
      } catch {
        status.textContent = 'La recherche n’a pas abouti. Réessayez.';
      } finally {
        button.disabled = false;
      }
    });
  }
  const radios = [...form.querySelectorAll('input[name="type_cible"]')];
  const panels = [...form.querySelectorAll('[data-promotion-target]')];
  const updateTarget = () => {
    const selected = radios.find(radio => radio.checked)?.value;
    panels.forEach(panel => { panel.hidden = panel.dataset.promotionTarget !== selected; });
  };
  radios.forEach(radio => radio.addEventListener('change', updateTarget));
  updateTarget();
})();
