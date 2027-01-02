(() => {
  document.querySelectorAll('[data-select-control]').forEach(select => window.SelectControl?.enhance(select));
  const menu = document.querySelector('[data-activity-menu]');
  if (menu) {
    document.addEventListener('pointerdown', event => { if (menu.open && !menu.contains(event.target)) menu.open = false; });
    document.addEventListener('keydown', event => { if (event.key === 'Escape' && menu.open) { menu.open = false; menu.querySelector('summary')?.focus(); } });
    menu.querySelectorAll('a').forEach(link => link.addEventListener('click', () => { menu.open = false; }));
  }
  const table = document.querySelector('[data-activity-table]');
  const body = table?.querySelector('[data-activity-rows]');
  const button = document.querySelector('[data-activity-more]');
  const pagination = document.querySelector('[data-activity-pagination]');
  const status = document.querySelector('[data-activity-load-status]');
  if (!table || !body || !button || !status) return;

  let page = Number(button.dataset.page) || 1;
  let pages = Number(button.dataset.pages) || 1;
  const seen = new Set([...body.querySelectorAll('[data-activity-id]')].map(row => row.dataset.activityId));
  if (page < pages) {
    button.hidden = false;
    if (pagination) pagination.hidden = true;
  }

  const cell = (label, value) => {
    const td = document.createElement('td');
    td.dataset.label = label;
    td.textContent = value;
    return td;
  };

  const makeRow = (item) => {
    const tr = document.createElement('tr');
    tr.dataset.activityId = String(item.id_activite);
    const date = document.createElement('td');
    date.dataset.label = 'Date (Kinshasa)';
    const time = document.createElement('time');
    time.dateTime = item.date_iso || '';
    time.textContent = item.date_display || 'Date non disponible';
    date.append(time);
    tr.append(
      date,
      cell('Auteur', item.author_label || ''),
      cell('Action', item.action_label || ''),
      cell('Élément', `${item.target_label || ''}${item.id_cible === null ? '' : ` · n°${Number(item.id_cible)}`}`),
      cell('Résumé', item.resume || ''),
    );
    const result = document.createElement('td');
    result.dataset.label = 'Résultat';
    const badge = document.createElement('span');
    badge.className = `admin-security-status${item.resultat === 'success' ? ' is-active' : ''}`;
    badge.textContent = item.resultat === 'success' ? 'Réussi' : 'Échec';
    result.append(badge);
    tr.append(result);
    return tr;
  };

  button.addEventListener('click', async () => {
    if (button.disabled || page >= pages) return;
    const nextPage = page + 1;
    const url = new URL(window.location.href);
    url.searchParams.set('page', String(nextPage));
    url.searchParams.set('format', 'json');
    button.disabled = true;
    button.setAttribute('aria-busy', 'true');
    button.textContent = 'Chargement…';
    status.setAttribute('role', 'status');
    status.textContent = 'Chargement des événements suivants.';

    try {
      const response = await fetch(url, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
      const payload = await response.json();
      if (!response.ok || !Array.isArray(payload.rows)) throw new Error(payload.error || 'Le journal ne peut pas être chargé pour le moment.');
      payload.rows.forEach(item => {
        const id = String(item.id_activite);
        if (!id || seen.has(id)) return;
        seen.add(id);
        body.append(makeRow(item));
      });
      page = Number(payload.page) || nextPage;
      pages = Number(payload.pages) || pages;
      button.dataset.page = String(page);
      button.dataset.pages = String(pages);
      button.hidden = payload.hasMore !== true;
      status.textContent = payload.hasMore === true ? 'Événements ajoutés.' : 'Tous les événements correspondants sont affichés.';
      button.textContent = 'Afficher les suivants';
    } catch (error) {
      status.setAttribute('role', 'alert');
      status.textContent = error instanceof Error ? error.message : 'Le journal ne peut pas être chargé pour le moment.';
      button.textContent = 'Réessayer';
    } finally {
      button.disabled = false;
      button.removeAttribute('aria-busy');
    }
  });
})();
