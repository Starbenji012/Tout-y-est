const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

const source = fs.readFileSync('Public/assets/js/admin-activity-log.js', 'utf8');

function setup(fetchImpl) {
  const rows = [{ dataset: { activityId: '1' } }];
  const body = {
    rows,
    querySelectorAll: () => rows,
    append: row => rows.push(row),
  };
  const table = { querySelector: () => body };
  const button = {
    hidden: true,
    disabled: false,
    dataset: { page: '1', pages: '2' },
    textContent: 'Voir plus',
    listeners: {},
    addEventListener: (event, callback) => { button.listeners[event] = callback; },
    setAttribute(name, value) { this[name] = value; },
    removeAttribute(name) { delete this[name]; },
  };
  const pagination = { hidden: false };
  const status = { textContent: '', setAttribute(name, value) { this[name] = value; } };
  const summary = { focused:false, focus(){this.focused=true;} };
  const links = [{ listeners:{}, addEventListener(event,callback){this.listeners[event]=callback;} }];
  const menu = { open:false, contains(target){return target===menu;}, querySelector(){return summary;}, querySelectorAll(){return links;} };
  const documentListeners = {};
  const document = {
    querySelector(selector) {
      return ({ '[data-activity-menu]': menu, '[data-activity-table]': table, '[data-activity-more]': button, '[data-activity-pagination]': pagination, '[data-activity-load-status]': status })[selector] || null;
    },
    addEventListener(event,callback){documentListeners[event]=callback;},
    createElement(tag) {
      return { tag, dataset: {}, children: [], append(...children) { this.children.push(...children); }, setAttribute(name, value) { this[name] = value; } };
    },
  };
  vm.runInNewContext(source, {
    document,
    window: { location: { href: 'http://localhost/admin/journal-activite?q=1&action=security_test&taille=15&page=1' } },
    fetch: fetchImpl,
    URL,
    Set,
    Number,
    String,
    Array,
    Error,
  });
  return { body, button, pagination, status, menu, links, summary, documentListeners };
}

(async () => {
  let requestedUrl;
  const ui = setup(async url => {
    requestedUrl = new URL(url);
    return { ok: true, json: async () => ({ page: 2, pages: 2, hasMore: false, rows: [
      { id_activite: 1, date_iso: '', date_display: 'Date', author_label: 'Admin', action_label: 'Test', target_label: 'Compte', id_cible: 1, resume: 'Doublon', resultat: 'success' },
      { id_activite: 2, date_iso: '', date_display: 'Date', author_label: 'Admin', action_label: 'Test', target_label: 'Compte', id_cible: 2, resume: 'Suite', resultat: 'success' },
    ] }) };
  });
  assert.equal(ui.button.hidden, false);
  assert.equal(ui.pagination.hidden, true);
  await ui.button.listeners.click();
  assert.equal(requestedUrl.searchParams.get('q'), '1');
  assert.equal(requestedUrl.searchParams.get('action'), 'security_test');
  assert.equal(requestedUrl.searchParams.get('taille'), '15');
  assert.equal(requestedUrl.searchParams.get('format'), 'json');
  assert.equal(ui.body.rows.length, 2, 'A row already visible is not appended a second time.');
  assert.equal(ui.button.hidden, true, 'The button is hidden when the server reports no more rows.');
  assert.match(ui.status.textContent, /Tous les événements/);
  ui.menu.open = true;
  ui.documentListeners.keydown({key:'Escape'});
  assert.equal(ui.menu.open, false, 'Escape closes the size menu.');
  assert.equal(ui.summary.focused, true, 'Focus returns to the menu trigger.');
  ui.menu.open = true;
  ui.documentListeners.pointerdown({target:{}});
  assert.equal(ui.menu.open, false, 'An outside pointer closes the size menu.');
  ui.menu.open = true;
  ui.links[0].listeners.click();
  assert.equal(ui.menu.open, false, 'Selecting a page size closes the menu before navigation.');

  const failed = setup(async () => { throw new Error('Réseau indisponible'); });
  await failed.button.listeners.click();
  assert.equal(failed.button.disabled, false);
  assert.equal(failed.button.textContent, 'Réessayer');
  assert.equal(failed.status.role, 'alert');
  assert.match(failed.status.textContent, /Réseau indisponible/);
  process.stdout.write('AdminActivityPaginationUiTest.js: OK\n');
})().catch(error => { process.stderr.write(`${error.stack || error}\n`); process.exitCode = 1; });
