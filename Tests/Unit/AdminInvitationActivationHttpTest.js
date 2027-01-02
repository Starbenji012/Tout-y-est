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
const temp = fs.mkdtempSync(path.join(os.tmpdir(), 'tye-invitation-http-'));
const runFixture = (...args) => JSON.parse(execFileSync(php, [fixture, ...args], {cwd: root, encoding: 'utf8'}));
let server;
let browser;
let created = false;
let serverLogs = '';
const testPasswords = ['InvitationTestSuper1234', 'AdminInviteTest1234', 'AdminInviteTest5678', 'AdminInviteTest9012', 'SuspendedAdminTest1234', 'ClientAccessTest1234'];

async function waitForServer() {
  for (let attempt = 0; attempt < 50; attempt++) {
    try { const response = await fetch(`${origin}/invitation-administrateur`); if (response.status) return; } catch {}
    await new Promise(resolve => setTimeout(resolve, 100));
  }
  throw new Error('Serveur HTTP isolé indisponible.');
}

async function acceptInvitation({token, password, javaScriptEnabled = true}) {
  const context = await browser.newContext({javaScriptEnabled, viewport: {width: 768, height: 900}});
  const page = await context.newPage();
  const consoleErrors = [];
  const pageErrors = [];
  const requests = [];
  const externalResourceFailures = [];
  page.on('console', message => { if (message.type() === 'error') consoleErrors.push(message.text()); });
  page.on('pageerror', error => pageErrors.push(error.message));
  page.on('requestfailed', request => {
    if (new URL(request.url()).origin !== origin) externalResourceFailures.push(new URL(request.url()).hostname);
  });
  page.on('request', request => {
    if (request.url().endsWith('/invitation-administrateur/accepter') && request.method() === 'POST') {
      const keys = [...new URLSearchParams(request.postData() || '').keys()].sort();
      requests.push(keys);
    }
  });
  const response = await page.goto(`${origin}/invitation-administrateur?token=${token}`);
  assert.equal(response.status(), 200, 'GET invitation accessible sans connexion');
  assert.equal(await page.locator('form[data-admin-invitation-submit]').count(), 1, 'Formulaire présent');
  assert.equal(await page.locator('form[data-admin-invitation-submit]').evaluate(form => form.checkValidity()), false, 'Validation HTML active avant saisie');
  await page.locator('#admin-invite-password').fill(password);
  await page.locator('#admin-invite-confirm').fill(password);
  assert.equal(await page.locator('form[data-admin-invitation-submit]').evaluate(form => form.checkValidity()), true, 'Formulaire valide avant soumission');
  const postResponsePromise = page.waitForResponse(item => item.url().endsWith('/invitation-administrateur/accepter') && item.request().method() === 'POST');
  await page.getByRole('button', {name: 'Activer mon compte'}).click();
  const postResponse = await postResponsePromise;
  if (postResponse.status() === 303) await page.waitForURL('**/invitation-administrateur/confirmation', {timeout: 5000});
  else {
    const alert = await page.locator('[role="alert"]').innerText().catch(() => 'aucune alerte visible');
    throw new Error(`POST invitation: HTTP ${postResponse.status()}, URL ${page.url()}, message visible: ${alert.slice(0, 300)}`);
  }
  const confirmation = await page.locator('#admin-invitation-title').textContent();
  assert.deepEqual(requests, [['_token', 'password', 'password_confirmation', 'token']], 'Le navigateur envoie les champs attendus par le contrôleur HTTP');
  assert.equal(postResponse.status(), 303, 'Le POST d’activation redirige après transaction');
  assert.match(confirmation || '', /Votre compte est activé/, 'Confirmation claire après redirection');
  const blockedNetworkMessages = consoleErrors.filter(message => message.includes('ERR_NETWORK_ACCESS_DENIED'));
  const applicationConsoleErrors = consoleErrors.filter(message => !message.includes('ERR_NETWORK_ACCESS_DENIED'));
  assert.deepEqual(applicationConsoleErrors, [], 'Aucune erreur console applicative sur le parcours d’activation');
  assert.deepEqual(pageErrors, [], 'Aucune exception JavaScript après la redirection');
  await context.close();
  return {status: postResponse.status(), confirmation, externalResourceFailures: externalResourceFailures.length, blockedNetworkMessages: blockedNetworkMessages.length};
}

(async () => {
  try {
    const setup = runFixture('setup', database);
    created = true;
    server = spawn(php, ['-S', `127.0.0.1:${port}`, '-t', 'Public', 'Tests/Fixtures/AdminInvitationHttpRouter.php'], {
      cwd: root,
      env: {...process.env, DB_DATABASE: database, TYE_INVITATION_TEST_SESSION: temp},
      windowsHide: true,
      stdio: ['ignore', 'ignore', 'pipe'],
    });
    server.stderr.on('data', chunk => { serverLogs = (serverLogs + chunk.toString()).slice(-4000); });
    await waitForServer();
    browser = await chromium.launch({channel: process.env.PLAYWRIGHT_CHANNEL || 'chrome', headless: true});

    const dimensions = [];
    for (const width of [375, 768, 1440]) {
      const context = await browser.newContext({viewport: {width, height: 900}});
      const page = await context.newPage();
      await page.goto(`${origin}/invitation-administrateur?token=${setup.tokens[2]}`);
      const metrics = await page.evaluate(() => {
        const card = document.querySelector('.account-panel--invitation');
        const form = document.querySelector('.account-form--invitation');
        const cardRect = card?.getBoundingClientRect();
        const formRect = form?.getBoundingClientRect();
        return {viewport: innerWidth, documentWidth: document.documentElement.scrollWidth, cardLeft: cardRect?.left, cardRight: cardRect?.right, cardWidth: cardRect?.width, formWidth: formRect?.width};
      });
      assert.ok(metrics.cardLeft >= 0 && metrics.cardRight <= width, `La carte d’invitation reste dans la fenêtre à ${width}px: ${JSON.stringify(metrics)}`);
      assert.ok(metrics.cardWidth <= 512, `La carte reste compacte à ${width}px: ${JSON.stringify(metrics)}`);
      dimensions.push(metrics);
      await context.close();
    }

    const guest = await acceptInvitation({token: setup.tokens[0], password: 'AdminInviteTest1234'});
    const guestState = runFixture('status', database, '2');
    assert.deepEqual(guestState, {role: 'admin', statut: 'actif', auth_session_version: 2, invitation_used: 1}, 'La base confirme l’activation et la consommation unique de l’invitation');
    const usedResponse = await browser.newPage().then(async page => { const result = await page.goto(`${origin}/invitation-administrateur?token=${setup.tokens[0]}`); await page.close(); return result.status(); });
    assert.equal(usedResponse, 410, 'Une invitation acceptée une fois ne peut plus être réutilisée');

    const noJs = await acceptInvitation({token: setup.tokens[1], password: 'AdminInviteTest5678', javaScriptEnabled: false});
    const noJsState = runFixture('status', database, '3');
    assert.deepEqual(noJsState, {role: 'admin', statut: 'actif', auth_session_version: 2, invitation_used: 1}, 'Le formulaire natif fonctionne sans JavaScript');

    const adminContext = await browser.newContext({viewport: {width: 768, height: 900}});
    const adminPage = await adminContext.newPage();
    await adminPage.goto(`${origin}/connexion`);
    await adminPage.locator('#login-email').fill(setup.superEmail);
    await adminPage.locator('#login-password').fill(setup.superPassword);
    const loginResponsePromise = adminPage.waitForResponse(item => item.url() === `${origin}/connexion` && item.request().method() === 'POST');
    await Promise.all([adminPage.waitForURL('**/compte'), adminPage.locator('[data-auth-panel="login"] button[type="submit"]').click()]);
    const loginResponse = await loginResponsePromise;
    assert.equal(loginResponse.status(), 303, 'Session Super Admin de test ouverte via le formulaire réel');
    await adminPage.goto(`${origin}/invitation-administrateur?token=${setup.tokens[2]}`);
    assert.equal(await adminPage.locator('#admin-invite-password').count(), 1, 'L’invitation reste publique avec une session Super Admin déjà ouverte');
    await adminPage.locator('#admin-invite-password').fill('AdminInviteTest9012');
    await adminPage.locator('#admin-invite-confirm').fill('AdminInviteTest9012');
    const adminPostPromise = adminPage.waitForResponse(item => item.url().endsWith('/invitation-administrateur/accepter') && item.request().method() === 'POST');
    await adminPage.getByRole('button', {name: 'Activer mon compte'}).click();
    const adminPost = await adminPostPromise;
    if (adminPost.status() === 303) await adminPage.waitForURL('**/invitation-administrateur/confirmation', {timeout: 5000});
    else throw new Error(`POST avec session Super Admin: HTTP ${adminPost.status()}`);
    assert.equal(adminPost.status(), 303, 'Le POST fonctionne aussi avec la session Super Admin préexistante');
    assert.match(await adminPage.locator('#admin-invitation-title').textContent(), /Votre compte est activé/);
    assert.ok(await adminPage.getByText('Votre session actuelle n’a pas changé.', {exact: true}).isVisible(), 'La page confirme que la session Super Admin n’a pas été remplacée');
    const adminState = runFixture('status', database, '4');
    assert.deepEqual(adminState, {role: 'admin', statut: 'actif', auth_session_version: 2, invitation_used: 1}, 'L’invité garde le rôle Admin et n’hérite pas du Super Admin');
    const invitedAdminContext = await browser.newContext();
    const invitedAdminPage = await invitedAdminContext.newPage();
    await invitedAdminPage.goto(`${origin}/connexion`);
    await invitedAdminPage.locator('#login-email').fill('admin-test-3@example.invalid');
    await invitedAdminPage.locator('#login-password').fill('AdminInviteTest9012');
    const invitedLoginResponsePromise = invitedAdminPage.waitForResponse(item => item.url() === `${origin}/connexion` && item.request().method() === 'POST');
    await Promise.all([invitedAdminPage.waitForURL('**/compte'), invitedAdminPage.locator('[data-auth-panel="login"] button[type="submit"]').click()]);
    assert.equal((await invitedLoginResponsePromise).status(), 303, 'Le nouvel Admin peut se connecter avec le mot de passe défini');
    await invitedAdminPage.goto(`${origin}/admin/administrateurs`);
    assert.match(invitedAdminPage.url(), /\/administration\/acces\?/, 'L’accès Admin direct exige la réauthentification prévue');
    await invitedAdminPage.locator('#admin-reauth-password').fill('AdminInviteTest9012');
    const reauthPostPromise = invitedAdminPage.waitForResponse(item => item.url() === `${origin}/administration/acces` && item.request().method() === 'POST');
    const finalNavigationPromise = invitedAdminPage.waitForNavigation();
    await invitedAdminPage.getByRole('button', {name: 'Continuer vers l’administration'}).click();
    const [reauthResponse, superAdminRoute] = await Promise.all([reauthPostPromise, finalNavigationPromise]);
    assert.equal(reauthResponse.status(), 303, 'La réauthentification de l’Admin de test réussit');
    assert.equal(superAdminRoute.status(), 403, 'La route réservée au Super Admin reste refusée au nouvel Admin après réauthentification');
    await invitedAdminContext.close();

    const targetAdminContext=await browser.newContext({viewport:{width:768,height:900}});
    const targetAdminPage=await targetAdminContext.newPage();
    await targetAdminPage.goto(`${origin}/connexion`);
    await targetAdminPage.locator('#login-email').fill(setup.adminEmail);
    await targetAdminPage.locator('#login-password').fill(setup.adminPassword);
    const targetLoginResponse=targetAdminPage.waitForResponse(item=>item.url()===`${origin}/connexion`&&item.request().method()==='POST');
    await Promise.all([targetAdminPage.waitForURL('**/compte'),targetAdminPage.locator('[data-auth-panel="login"] button[type="submit"]').click()]);
    assert.equal((await targetLoginResponse).status(),303,'Le compte Admin cible ouvre une session boutique normale.');
    await targetAdminPage.goto(`${origin}/admin/commandes`);
    assert.match(targetAdminPage.url(),/\/administration\/acces\?/,'Le compte Admin doit confirmer son mot de passe avant le premier accès Admin.');
    await targetAdminPage.locator('#admin-reauth-password').fill(setup.adminPassword);
    const targetReauth=targetAdminPage.waitForResponse(item=>item.url()===`${origin}/administration/acces`&&item.request().method()==='POST');
    await Promise.all([targetAdminPage.waitForURL('**/admin/commandes'),targetAdminPage.getByRole('button',{name:/Continuer vers l’administration/}).click()]);
    assert.equal((await targetReauth).status(),303,'La session Admin cible possède une autorisation fraîche avant suspension.');

    await adminPage.goto(`${origin}/admin/administrateurs`);
    if(new URL(adminPage.url()).pathname==='/administration/acces'){
      await adminPage.locator('#admin-reauth-password').fill(setup.superPassword);
      await Promise.all([adminPage.waitForURL('**/admin/administrateurs'),adminPage.getByRole('button',{name:/Continuer vers l’administration/}).click()]);
    }
    const targetRow=adminPage.locator('tbody tr').filter({hasText:setup.adminEmail});
    assert.equal(await targetRow.count(),1,'Le compte Admin cible est listé séparément dans la base jetable.');
    await targetRow.getByRole('link',{name:'Suspendre les accès Admin'}).click();
    assert.match(adminPage.url(),/\/admin\/administrateurs\/acces\/suspendre\?id=5/);
    const suspendPost=adminPage.waitForResponse(item=>item.url().endsWith('/admin/administrateurs/acces/modifier')&&item.request().method()==='POST');
    await adminPage.getByRole('button',{name:'Confirmer la suspension'}).click();
    assert.equal((await suspendPost).status(),303,'La suspension est traitée par le POST protégé du véritable point d’entrée HTTP.');
    const suspendedState=runFixture('access-state',database,'5');
    assert.deepEqual(suspendedState,{role:'admin',statut:'actif',auth_session_version:1,admin_suspended:true,admin_access_version:2});
    const blockedAdminResponse=await targetAdminPage.goto(`${origin}/admin/commandes`);
    assert.equal(blockedAdminResponse.status(),403,'Une ancienne autorisation Admin est refusée sur une route directe après suspension.');
    const storefrontResponse=await targetAdminPage.goto(`${origin}/compte`);
    assert.equal(storefrontResponse.status(),200,'Le compte suspendu continue d’accéder à sa boutique.');
    assert.equal(await targetAdminPage.locator('a.header-action--admin').count(),0,'Le pont Administration est masqué pendant la suspension.');

    const restoredRow=adminPage.locator('tbody tr').filter({hasText:setup.adminEmail});
    const restorePost=adminPage.waitForResponse(item=>item.url().endsWith('/admin/administrateurs/acces/modifier')&&item.request().method()==='POST');
    await restoredRow.getByRole('button',{name:'Rétablir les accès Admin'}).click();
    assert.equal((await restorePost).status(),303,'Le Super Admin rétablit les accès via un POST protégé.');
    const restoredState=runFixture('access-state',database,'5');
    assert.deepEqual(restoredState,{role:'admin',statut:'actif',auth_session_version:1,admin_suspended:false,admin_access_version:3});
    await targetAdminPage.goto(`${origin}/admin/commandes`);
    assert.equal(new URL(targetAdminPage.url()).pathname,'/administration/acces','Le rétablissement ne restaure pas l’autorisation préexistante.');
    await targetAdminPage.locator('#admin-reauth-password').fill(setup.adminPassword);
    const restoredReauth=targetAdminPage.waitForResponse(item=>item.url()===`${origin}/administration/acces`&&item.request().method()==='POST');
    await Promise.all([targetAdminPage.waitForURL('**/admin/commandes'),targetAdminPage.getByRole('button',{name:/Continuer vers l’administration/}).click()]);
    assert.equal((await restoredReauth).status(),303,'Une nouvelle authentification réactive les routes Admin.');
    await targetAdminContext.close();

    const clientContext=await browser.newContext();const clientPage=await clientContext.newPage();
    await clientPage.goto(`${origin}/connexion`);await clientPage.locator('#login-email').fill(setup.clientEmail);await clientPage.locator('#login-password').fill(setup.clientPassword);
    const clientLogin=clientPage.waitForResponse(item=>item.url()===`${origin}/connexion`&&item.request().method()==='POST');
    await Promise.all([clientPage.waitForURL('**/compte',{waitUntil:'domcontentloaded'}),clientPage.locator('[data-auth-panel="login"] button[type="submit"]').click()]);
    assert.equal((await clientLogin).status(),303,'Le compte Client indépendant se connecte sans rôle Admin.');
    assert.equal(await clientPage.locator('a.header-action--admin').count(),0,'Le Client ne voit jamais le lien Administration.');
    const clientAdminResponse=await clientPage.goto(`${origin}/admin/commandes`);
    assert.equal(clientAdminResponse.status(),403,'Le Client reçoit un refus serveur sur une URL Admin directe.');
    await clientContext.close();
    await adminContext.close();

    console.log(JSON.stringify({result: 'OK', guest, noJs, superAdminSession: {status: adminPost.status(), account: adminState}, invitedAdminLogin: {status: 303, superAdminRouteStatus: superAdminRoute.status()}, adminSuspension: {suspendedState,restoredState,blockedRouteStatus:blockedAdminResponse.status(),storefrontStatus:storefrontResponse.status()}, clientRouteDenied:true, dimensions, httpPostSeen: true}, null, 2));
  } catch (error) {
    const safeLogs = testPasswords.reduce((text, secret) => text.split(secret).join('[donnée de test masquée]'), serverLogs).replace(/[a-f0-9]{64}/gi, '[token masqué]').replace(/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/gi, '[adresse masquée]');
    console.error(`${error.stack || error}\n${safeLogs}`);
    process.exitCode = 1;
  } finally {
    await browser?.close();
    server?.kill();
    if (created) {
      try { execFileSync(php, [fixture, 'cleanup', database], {cwd: root, stdio: 'ignore'}); }
      catch { console.error('Nettoyage de la base temporaire non confirmé.'); process.exitCode = 1; }
    }
    try { if (path.resolve(temp).startsWith(path.resolve(os.tmpdir()) + path.sep)) fs.rmSync(temp, {recursive: true, force: true}); }
    catch { console.error('Nettoyage du répertoire de session temporaire non confirmé.'); process.exitCode = 1; }
  }
})();
