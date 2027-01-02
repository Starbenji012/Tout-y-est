const assert = require('node:assert/strict');
const crypto = require('node:crypto');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const {spawn, execFileSync} = require('node:child_process');
const {chromium} = require(process.env.PLAYWRIGHT_MODULE || 'playwright');

const root = path.resolve(__dirname, '../..');
const fixture = path.join(root, 'Tests/Fixtures/AdminInvitationHttpFixture.php');
const php = process.env.PHP_BINARY || 'C:/php/php.exe';
const database = `tout_y_est_invite_http_${crypto.randomBytes(8).toString('hex')}`;
const port = 19600 + crypto.randomInt(300);
const origin = `http://127.0.0.1:${port}`;
const sessionPath = fs.mkdtempSync(path.join(os.tmpdir(), 'tye-admin-access-ui-'));
const runFixture = (...args) => JSON.parse(execFileSync(php, [fixture, ...args], {cwd: root, encoding: 'utf8'}));
let server;
let browser;
let created = false;
let serverLogs = '';

async function waitForServer() {
  for (let attempt = 0; attempt < 50; attempt++) {
    try { const response = await fetch(`${origin}/connexion`); if (response.status) return; } catch {}
    await new Promise(resolve => setTimeout(resolve, 100));
  }
  throw new Error('Serveur HTTP isolé indisponible.');
}

async function loginAsSuperAdmin(context, password) {
  await context.route('**/*', route => new URL(route.request().url()).origin === origin ? route.continue() : route.abort());
  const page = await context.newPage();
  await page.goto(`${origin}/connexion`);
  await page.locator('#login-email').fill('super@example.invalid');
  await page.locator('#login-password').fill(password);
  const loginResponse = page.waitForResponse(item => item.url() === `${origin}/connexion` && item.request().method() === 'POST');
  await Promise.all([page.waitForURL('**/compte'), page.locator('[data-auth-panel="login"] button[type="submit"]').click()]);
  assert.equal((await loginResponse).status(), 303, 'Le Super Admin de test se connecte via le vrai formulaire HTTP.');
  await page.goto(`${origin}/admin/administrateurs`);
  if (new URL(page.url()).pathname === '/administration/acces') {
    await page.locator('#admin-reauth-password').fill(password);
    const reauthResponse = page.waitForResponse(item => item.url() === `${origin}/administration/acces` && item.request().method() === 'POST');
    await Promise.all([page.waitForURL('**/admin/administrateurs'), page.getByRole('button', {name: /Continuer vers/}).click()]);
    assert.equal((await reauthResponse).status(), 303, 'La réauthentification admin de test réussit.');
  }
  return page;
}

function expireRecentAdministrativeReauthentication(context) {
  const cookie = context.cookies().then(items => items.find(item => item.name === 'PHPSESSID'));
  return cookie.then(sessionCookie => {
    assert.ok(sessionCookie?.value, 'La session de test du Super Admin est présente.');
    const script = "session_name($argv[3]); session_save_path($argv[1]); session_id($argv[2]); session_start(); if (isset($_SESSION['_admin_authorization']) && is_array($_SESSION['_admin_authorization'])) { $_SESSION['_admin_authorization']['reauthenticated_at'] = time() - 301; } session_write_close();";
    const outcome = execFileSync(php, ['-r', script + " echo isset($_SESSION['_admin_authorization']['reauthenticated_at']) && time() - (int) $_SESSION['_admin_authorization']['reauthenticated_at'] >= 300 ? 'aged' : 'missing';", sessionPath, sessionCookie.value, sessionCookie.name], {cwd: root, encoding: 'utf8'}).trim();
    assert.equal(outcome, 'aged', 'La session du Super Admin de test reflète bien une confirmation sensible expirée.');
  });
}

(async () => {
  try {
    const setup = runFixture('setup', database);
    created = true;
    server = spawn(php, ['-S', `127.0.0.1:${port}`, '-t', 'Public', 'Tests/Fixtures/AdminInvitationHttpRouter.php'], {
      cwd: root,
      env: {...process.env, DB_DATABASE: database, TYE_INVITATION_TEST_SESSION: sessionPath},
      windowsHide: true,
      stdio: ['ignore', 'ignore', 'pipe'],
    });
    server.stderr.on('data', chunk => { serverLogs = (serverLogs + chunk.toString()).slice(-4000); });
    await waitForServer();
    browser = await chromium.launch({channel: process.env.PLAYWRIGHT_CHANNEL || 'chrome', headless: true});
    const errors = [];
    const adminContext = await browser.newContext({viewport: {width: 1366, height: 768}});
    const adminPage = await loginAsSuperAdmin(adminContext, setup.superPassword);
    adminPage.on('pageerror', error => errors.push(error.message));

    const targetRow = adminPage.locator('tbody tr').filter({hasText: setup.adminEmail});
    assert.equal(await targetRow.count(), 1, 'Le compte cible existe uniquement dans la base jetable.');
    const beforeSuspend = runFixture('access-state', database, '5');
    await targetRow.getByRole('link', {name: 'Suspendre les accès Admin'}).click();
    assert.match(adminPage.url(), /\/admin\/administrateurs\/acces\/suspendre\?id=5$/, 'Le premier clic ouvre la confirmation, sans exécuter la mutation.');
    assert.deepEqual(runFixture('access-state', database, '5'), beforeSuspend, 'Le GET de confirmation ne suspend pas le compte.');
    const form = adminPage.locator('form[action="/admin/administrateurs/acces/modifier"]');
    assert.equal(await form.getAttribute('method'), 'post', 'La confirmation utilise POST.');
    assert.ok(await form.locator('input[name="_token"]').inputValue(), 'Le formulaire transporte un jeton CSRF.');
    await form.locator('input[name="_token"]').evaluate(input => { input.value = 'invalid-test-csrf-token'; });
    const deniedCsrf = adminPage.waitForResponse(item => item.url() === `${origin}/admin/administrateurs/acces/modifier` && item.request().method() === 'POST');
    await adminPage.getByRole('button', {name: 'Confirmer la suspension'}).click();
    assert.equal((await deniedCsrf).status(), 419, 'Le serveur refuse un jeton CSRF invalide.');
    assert.match(await adminPage.locator('body').innerText(), /Session expirée/, 'Le refus renvoie une explication explicite.');
    assert.deepEqual(runFixture('access-state', database, '5'), beforeSuspend, 'Le refus CSRF ne modifie pas le compte cible.');
    await adminPage.goto(`${origin}/admin/administrateurs/acces/suspendre?id=5`);
    const postedFields = [];
    adminPage.on('request', request => {
      if (request.url() === `${origin}/admin/administrateurs/acces/modifier` && request.method() === 'POST') {
        postedFields.push([...new URLSearchParams(request.postData() || '').keys()].sort());
      }
    });
    const suspendResponse = adminPage.waitForResponse(item => item.url() === `${origin}/admin/administrateurs/acces/modifier` && item.request().method() === 'POST');
    await adminPage.getByRole('button', {name: 'Confirmer la suspension'}).click();
    assert.equal((await suspendResponse).status(), 303, 'Le bouton de confirmation envoie le POST protégé.');
    await adminPage.waitForURL('**/admin/administrateurs');
    assert.deepEqual(postedFields, [['_token', 'action', 'confirmation', 'id_utilisateur']], 'Le POST contient les champs attendus, sans données inattendues.');
    assert.match(await adminPage.locator('[role="status"]').innerText(), /Accès Admin suspendus/, 'Le gérant reçoit un message de réussite explicite.');
    const suspended = runFixture('access-state', database, '5');
    assert.deepEqual(suspended, {role: 'admin', statut: 'actif', auth_session_version: 1, admin_suspended: true, admin_access_version: 2});

    const targetContext = await browser.newContext();
    await targetContext.route('**/*', route => new URL(route.request().url()).origin === origin ? route.continue() : route.abort());
    const targetPage = await targetContext.newPage();
    await targetPage.goto(`${origin}/connexion`);
    await targetPage.locator('#login-email').fill(setup.adminEmail);
    await targetPage.locator('#login-password').fill(setup.adminPassword);
    const targetLogin = targetPage.waitForResponse(item => item.url() === `${origin}/connexion` && item.request().method() === 'POST');
    await Promise.all([targetPage.waitForURL('**/compte'), targetPage.locator('[data-auth-panel="login"] button[type="submit"]').click()]);
    assert.equal((await targetLogin).status(), 303);
    const denied = await targetPage.goto(`${origin}/admin/commandes`);
    assert.equal(denied.status(), 403, 'La session administrative antérieure est invalidée côté serveur.');
    await targetPage.goto(`${origin}/admin/commandes`);
    const routeRefusals = runFixture('activity-state', database).filter(item => item.action === 'admin_route_access_refused');
    assert.equal(routeRefusals.length, 1, 'Le refus de la route Admin est journalisé une seule fois, sans répétition excessive.');
    assert.equal(routeRefusals[0].id_auteur, 5, 'Le vrai compte Admin suspendu est identifié comme auteur du refus.');
    assert.equal(routeRefusals[0].resultat, 'refused', 'Le journal distingue un refus d’un échec technique.');
    assert.match(routeRefusals[0].resume, /\/admin\/commandes/);
    const storefront = await targetPage.goto(`${origin}/compte`);
    assert.equal(storefront.status(), 200, 'La suspension conserve l’accès boutique.');
    assert.equal(await targetPage.locator('a.header-action--admin').count(), 0, 'Le lien d’accès Admin est masqué après suspension.');

    const restoredRow = adminPage.locator('tbody tr').filter({hasText: setup.adminEmail});
    await expireRecentAdministrativeReauthentication(adminContext);
    const expiredRecentAuth = adminPage.waitForResponse(item => item.url().startsWith(`${origin}/admin/administrateurs/acces/modifier`) && item.request().method() === 'POST');
    await restoredRow.getByRole('button', {name: 'Rétablir les accès Admin'}).click();
    const expiredResponse = await expiredRecentAuth;
    const stateAfterExpiredAuth = runFixture('access-state', database, '5');
    assert.equal(expiredResponse.status(), 303, 'Une confirmation sensible expirée redirige vers la réauthentification au lieu de modifier le compte.');
    assert.equal(new URL(adminPage.url()).pathname, '/administration/acces', `La confirmation expirée doit demander une réauthentification (HTTP ${expiredResponse.status()}, location ${expiredResponse.headers()['location'] || 'absente'}, suspension ${stateAfterExpiredAuth.admin_suspended}).`);
    assert.equal(stateAfterExpiredAuth.admin_suspended, true, 'Le refus lié à la confirmation expirée ne rétablit pas les accès en silence.');
    await adminPage.locator('#admin-reauth-password').fill(setup.superPassword);
    const superReauth = adminPage.waitForResponse(item => item.url() === `${origin}/administration/acces` && item.request().method() === 'POST');
    await Promise.all([adminPage.waitForURL('**/admin/administrateurs'), adminPage.getByRole('button', {name: /Continuer vers/}).click()]);
    assert.equal((await superReauth).status(), 303);
    assert.match(await adminPage.locator('[role="status"]').innerText(), /Aucune action n’a été effectuée.*relancez l’action/i, 'Le retour indique clairement que l’action doit être relancée après réauthentification.');
    const refreshedRestoreRow = adminPage.locator('tbody tr').filter({hasText: setup.adminEmail});
    const restoreResponse = adminPage.waitForResponse(item => item.url() === `${origin}/admin/administrateurs/acces/modifier` && item.request().method() === 'POST');
    await refreshedRestoreRow.getByRole('button', {name: 'Rétablir les accès Admin'}).click();
    assert.equal((await restoreResponse).status(), 303, 'Le bouton de rétablissement envoie le POST protégé.');
    await adminPage.waitForURL('**/admin/administrateurs');
    assert.match(await adminPage.locator('[role="status"]').innerText(), /Accès Admin rétablis/, 'Le rétablissement affiche un message explicite.');
    assert.deepEqual(runFixture('access-state', database, '5'), {role: 'admin', statut: 'actif', auth_session_version: 1, admin_suspended: false, admin_access_version: 3});
    await targetPage.goto(`${origin}/admin/commandes`);
    assert.equal(new URL(targetPage.url()).pathname, '/administration/acces', 'Le rétablissement exige une nouvelle authentification administrative.');

    await targetPage.locator('#admin-reauth-password').fill(setup.adminPassword);
    const targetReauth = targetPage.waitForResponse(item => item.url() === `${origin}/administration/acces` && item.request().method() === 'POST');
    await Promise.all([targetPage.waitForURL('**/admin/commandes'), targetPage.getByRole('button', {name: /Continuer vers/}).click()]);
    assert.equal((await targetReauth).status(), 303, 'Le compte restauré peut obtenir une nouvelle autorisation Admin avec ses identifiants habituels.');
    assert.equal((await targetPage.goto(`${origin}/admin/commandes`)).status(), 200, 'La nouvelle autorisation permet de reprendre l’administration.');

    const secondTargetContext = await browser.newContext();
    await secondTargetContext.route('**/*', route => new URL(route.request().url()).origin === origin ? route.continue() : route.abort());
    const secondTargetPage = await secondTargetContext.newPage();
    await secondTargetPage.goto(`${origin}/connexion`);
    await secondTargetPage.locator('#login-email').fill(setup.adminEmail);
    await secondTargetPage.locator('#login-password').fill(setup.adminPassword);
    const secondTargetLogin = secondTargetPage.waitForResponse(item => item.url() === `${origin}/connexion` && item.request().method() === 'POST');
    await Promise.all([secondTargetPage.waitForURL('**/compte'), secondTargetPage.locator('[data-auth-panel="login"] button[type="submit"]').click()]);
    assert.equal((await secondTargetLogin).status(), 303, 'Une deuxième session indépendante du compte ciblé est ouverte.');
    await secondTargetPage.goto(`${origin}/admin/commandes`);
    assert.equal(new URL(secondTargetPage.url()).pathname, '/administration/acces');
    await secondTargetPage.locator('#admin-reauth-password').fill(setup.adminPassword);
    const secondTargetReauth = secondTargetPage.waitForResponse(item => item.url() === `${origin}/administration/acces` && item.request().method() === 'POST');
    await Promise.all([secondTargetPage.waitForURL('**/admin/commandes'), secondTargetPage.getByRole('button', {name: /Continuer vers/}).click()]);
    assert.equal((await secondTargetReauth).status(), 303);

    const csrf = await adminPage.locator('form[data-admin-invitation-submit] input[name="_token"]').inputValue();
    const repeatedRestore = await adminPage.request.post(`${origin}/admin/administrateurs/acces/modifier`, {
      form: {_token: csrf, id_utilisateur: '5', action: 'restore'},
    });
    assert.equal(repeatedRestore.status(), 409, 'Un second rétablissement est refusé sans changer les droits.');
    const duplicateInvite = await adminPage.request.post(`${origin}/admin/administrateurs/inviter`, {
      form: {_token: csrf, nom: 'Test', prenom: 'Doublon', email: setup.adminEmail},
    });
    assert.equal(duplicateInvite.status(), 409, 'La création d’une invitation pour une adresse déjà utilisée est refusée côté serveur.');
    const refusedActions = runFixture('activity-state', database).filter(item => item.resultat === 'refused');
    assert.ok(refusedActions.some(item => item.action === 'admin_access_suspended' && item.id_cible === 5), 'Le refus CSRF de suspension est journalisé après le rejet sans mutation.');
    assert.ok(refusedActions.some(item => item.action === 'admin_access_restored' && item.id_cible === 5), 'Le rétablissement redondant est journalisé comme refus.');
    assert.ok(refusedActions.some(item => item.action === 'admin_invitation_created' && item.id_cible === null), 'Le refus de création d’invitation est journalisé sans exposer d’adresse.');
    const selfRevoke = await adminPage.request.post(`${origin}/admin/administrateurs/sessions/revoquer`, {
      form: {_token: csrf, id_utilisateur: '1'},
    });
    assert.equal(selfRevoke.status(), 409, 'Le Super Admin ne peut pas révoquer sa propre session par cette action.');
    assert.ok(runFixture('activity-state', database).some(item => item.action === 'admin_sessions_revoked' && item.resultat === 'refused' && item.id_cible === 1), 'Le refus de révocation propre est journalisé sans invalider la session active.');

    const beforeRevoke = runFixture('access-state', database, '5');
    const targetRowForRevoke = adminPage.locator('tbody tr').filter({hasText: setup.adminEmail});
    const revokeResponse = adminPage.waitForResponse(item => item.url() === `${origin}/admin/administrateurs/sessions/revoquer` && item.request().method() === 'POST');
    await targetRowForRevoke.getByRole('button', {name: 'Révoquer les sessions'}).click();
    assert.equal((await revokeResponse).status(), 303, 'La révocation réussie est confirmée par le serveur.');
    await adminPage.waitForURL('**/admin/administrateurs');
    assert.match(await adminPage.locator('[role="status"]').innerText(), /sessions du compte ont été révoquées/i);
    assert.deepEqual(runFixture('access-state', database, '5'), {...beforeRevoke, auth_session_version: beforeRevoke.auth_session_version + 1}, 'La révocation incrémente uniquement la version de session du compte ciblé.');
    assert.equal((await adminPage.goto(`${origin}/admin/administrateurs`)).status(), 200, 'La session Super Admin ayant déclenché la révocation reste valide.');

    await targetPage.goto(`${origin}/compte`);
    await targetPage.goto(`${origin}/admin/commandes`);
    assert.equal(new URL(targetPage.url()).pathname, '/connexion', 'La prochaine requête invalide effectivement l’ancienne session Admin.');
    await secondTargetPage.goto(`${origin}/admin/commandes`);
    assert.equal(new URL(secondTargetPage.url()).pathname, '/connexion', 'La révocation invalide également la seconde session ouverte du compte ciblé.');
    await targetPage.goto(`${origin}/connexion`);
    await targetPage.locator('#login-email').fill(setup.adminEmail);
    await targetPage.locator('#login-password').fill(setup.adminPassword);
    const relogin = targetPage.waitForResponse(item => item.url() === `${origin}/connexion` && item.request().method() === 'POST');
    await Promise.all([targetPage.waitForURL('**/compte'), targetPage.locator('[data-auth-panel="login"] button[type="submit"]').click()]);
    assert.equal((await relogin).status(), 303, 'Le compte ciblé peut se reconnecter avec son mot de passe habituel.');
    await targetPage.goto(`${origin}/compte`);
    await targetPage.goto(`${origin}/admin/commandes`);
    assert.equal(new URL(targetPage.url()).pathname, '/administration/acces', 'Après reconnexion, une nouvelle authentification Admin est toujours exigée.');
    await secondTargetContext.close();
    await targetContext.close();

    const activityAssetStatuses = [];
    adminPage.on('response', response => {
      if (response.url().includes('/assets/js/select-control.js') || response.url().includes('/assets/css/select-control.css')) {
        activityAssetStatuses.push({path: new URL(response.url()).pathname, status: response.status()});
      }
    });
    await adminPage.goto(`${origin}/admin/journal-activite`);
    const nativeActionVisible = await adminPage.locator('#activity-action').isVisible();
    const customTriggerCount = await adminPage.locator('#activity-action-trigger').count();
    const selectControlErrors = errors.slice();
    assert.deepEqual(activityAssetStatuses.map(item => item.status), [200, 200], 'Le CSS et le JavaScript du composant commun sont servis.');
    assert.equal(nativeActionVisible, false, 'Le select natif est masqué uniquement après initialisation JS.');
    assert.equal(customTriggerCount, 1, 'Le filtre Action affiche le composant personnalisé.');
    const trigger = adminPage.locator('#activity-action-trigger');
    assert.equal(await trigger.getAttribute('role'), 'combobox', 'Le composant conserve son rôle accessible.');
    const triggerAppearance = await trigger.evaluate(element => {
      const style = getComputedStyle(element);
      return {background: style.backgroundColor, color: style.color, borderRadius: style.borderRadius, minHeight: style.minHeight};
    });
    assert.notEqual(triggerAppearance.background, 'rgba(0, 0, 0, 0)', 'Le contrôle reçoit bien le fond de la palette commune.');
    assert.ok(Number.parseFloat(triggerAppearance.borderRadius) > 0 && Number.parseFloat(triggerAppearance.minHeight) >= 40, 'Le contrôle reçoit ses dimensions et ses arrondis du Design System.');
    await trigger.focus();
    await trigger.press('Enter');
    assert.equal(await trigger.getAttribute('aria-expanded'), 'true', 'Le menu personnalisé s’ouvre au clavier.');
    await trigger.press('ArrowDown');
    await trigger.press('Enter');
    const selectedAction = await adminPage.locator('#activity-action').inputValue();
    assert.ok(selectedAction, 'Le clavier sélectionne une action réelle du filtre.');
    await adminPage.getByRole('button', {name: 'Filtrer'}).click();
    await adminPage.waitForURL(url => url.searchParams.get('action') === selectedAction);
    assert.equal(await adminPage.locator('#activity-action').inputValue(), selectedAction, 'Le filtre sélectionné est conservé après soumission.');
    assert.deepEqual(selectControlErrors, [], 'Aucune exception JavaScript ne bloque le composant.');

    const noJsContext = await browser.newContext({javaScriptEnabled: false, viewport: {width: 1366, height: 768}});
    const noJsPage = await loginAsSuperAdmin(noJsContext, setup.superPassword);
    await noJsPage.goto(`${origin}/admin/journal-activite`);
    assert.equal(await noJsPage.locator('#activity-action').isVisible(), true, 'Sans JavaScript, le select natif reste visible et utilisable.');
    assert.equal(await noJsPage.locator('#activity-action-trigger').count(), 0, 'Sans JavaScript, aucun faux contrôle n’est affiché.');
    await noJsPage.locator('#activity-action').selectOption(selectedAction);
    await noJsPage.getByRole('button', {name: 'Filtrer'}).click();
    await noJsPage.waitForURL(url => url.searchParams.get('action') === selectedAction);
    await noJsContext.close();

    await adminPage.goto(`${origin}/admin/administrateurs`);
    const failureCsrf = await adminPage.locator('form[data-admin-invitation-submit] input[name="_token"]').inputValue();
    runFixture('fail-invitation-write', database);
    const controlledWriteFailure = await adminPage.request.post(`${origin}/admin/administrateurs/inviter`, {
      form: {_token: failureCsrf, nom: 'Test', prenom: 'Échec', email: 'failed-invitation@example.invalid'},
    });
    assert.equal(controlledWriteFailure.status(), 503, 'Une panne contrôlée d’écriture est rendue sans révéler ses détails.');
    assert.equal(runFixture('fixture-user-exists', database, 'failed-invitation@example.invalid'), false, 'La création partielle du compte est annulée avec la transaction.');
    const failedInvite = runFixture('activity-state', database).find(item => item.action === 'admin_invitation_created' && item.resultat === 'failure');
    assert.ok(failedInvite, 'L’échec d’invitation reste journalisé après rollback.');
    assert.equal(failedInvite.id_auteur, 1, 'Le Super Admin réel de test est conservé comme auteur.');
    assert.doesNotMatch(failedInvite.resume, /failed-invitation|@example/i, 'Le journal ne contient aucune adresse e-mail.');
    await adminContext.close();

    console.log(JSON.stringify({result: 'OK', adminAccess: {suspended, restored: beforeRevoke, revoked: runFixture('access-state', database, '5'), suspendStatus: 303, restoreStatus: 303, revokeStatus: 303, storefrontStatus: storefront.status, directAdminStatus: denied.status, superAdminSessionPreserved: true}, activity: {routeRefusals: routeRefusals.length, refusalOutcomes: refusedActions.length}, activitySelect: {assets: activityAssetStatuses, custom: customTriggerCount === 1, appearance: triggerAppearance, keyboardSelection: selectedAction, noJavaScriptFallback: true, errors: selectControlErrors}}, null, 2));
  } catch (error) {
    const safeLogs = serverLogs.replace(/[a-f0-9]{64}/gi, '[token masqué]').replace(/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/gi, '[adresse masquée]');
    console.error(`${error.stack || error}\n${safeLogs}`);
    process.exitCode = 1;
  } finally {
    await browser?.close();
    server?.kill();
    if (created) {
      try { execFileSync(php, [fixture, 'cleanup', database], {cwd: root, stdio: 'ignore'}); }
      catch { console.error('Nettoyage de la base temporaire non confirmé.'); process.exitCode = 1; }
    }
    try { fs.rmSync(sessionPath, {recursive: true, force: true}); }
    catch { console.error('Nettoyage du répertoire temporaire de session non confirmé.'); process.exitCode = 1; }
  }
})();
