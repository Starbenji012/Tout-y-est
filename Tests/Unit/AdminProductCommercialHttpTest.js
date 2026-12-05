// Real HTTP and Chrome; copied sources + guarded disposable database/storage only.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const crypto = require('node:crypto');
const {spawn,execFileSync} = require('node:child_process');
const {chromium} = require(process.env.PLAYWRIGHT_MODULE || 'playwright');
const sourceRoot=path.resolve(__dirname,'../..');
const temp=fs.mkdtempSync(path.join(os.tmpdir(),'tye-commercial-http-'));
const root=path.join(temp,'site');
const name='tout_y_est_photo_http_'+crypto.randomBytes(8).toString('hex');
const php=process.env.PHP_BINARY || 'C:/php/php.exe';
const port=19500+crypto.randomInt(400), origin=`http://127.0.0.1:${port}`;
let server,browser,ready=false,logs='';
for(const dir of ['App','Config','Routes','Public','vendor'])if(fs.existsSync(path.join(sourceRoot,dir)))fs.cpSync(path.join(sourceRoot,dir),path.join(root,dir),{recursive:true,filter:file=>!file.startsWith(path.join(sourceRoot,'Public/uploads'))});
for(const dir of ['Database','Tests/Fixtures','Public/uploads/products','Storage'])fs.mkdirSync(path.join(root,dir),{recursive:true});
fs.copyFileSync(path.join(sourceRoot,'Database/schema.sql'),path.join(root,'Database/schema.sql'));
for(const file of ['ProductPhotoHttpFixture.php','ProductPhotoHttpRouter.php'])fs.copyFileSync(path.join(sourceRoot,'Tests/Fixtures',file),path.join(root,'Tests/Fixtures',file));
const fixture=path.join(root,'Tests/Fixtures/ProductPhotoHttpFixture.php');
const query=(sql,params=[])=>JSON.parse(execFileSync(php,['-r',String.raw`
$name=$argv[1];if(!preg_match('/^tout_y_est_photo_http_[a-f0-9]{16}$/D',$name))throw new Exception('Refused');
$c=require 'Config/database.php';$d=new PDO('mysql:host='.$c['host'].';port='.$c['port'].';dbname='.$name,$c['username'],$c['password'],$c['options']);
$q=$d->prepare($argv[2]);$q->execute(json_decode($argv[3],true));echo json_encode($q->columnCount()?$q->fetchAll():$q->rowCount());`,name,sql,JSON.stringify(params)],{cwd:root,encoding:'utf8'}));
const variant=()=>query('SELECT * FROM variante_produit WHERE id_variante=2')[0];
const fields=page=>page.locator('[data-commercial-form]').evaluate(form=>Object.fromEntries(new FormData(form)));
const open=async(page,id=2,v=2)=>{await page.goto(`${origin}/admin/produit?id=${id}&variante=${v}#product-variant-editor`);await page.waitForLoadState('domcontentloaded');};
const submit=async page=>{
  const [response]=await Promise.all([page.waitForResponse(r=>r.url()===origin+'/admin/produits/variante'&&r.request().method()==='POST'),page.locator('[data-commercial-form] button[type=submit]').click()]);
  await page.waitForLoadState('domcontentloaded');return response;
};
(async()=>{
  try{
    execFileSync(php,[fixture,'setup',name,path.join(temp,'source.png')],{cwd:root});ready=true;
    query("INSERT INTO produit(id_produit,id_categorie,nom,slug,description,statut) VALUES(1,1,'TEST Simple','test-simple','','actif'),(2,1,'TEST Versions','test-versions','','actif')");
    query("INSERT INTO variante_produit(id_variante,id_produit,sku,prix_reference,devise_reference,stock,statut,description_variante,cle_combinaison) VALUES(1,1,'TEST-COMMERCIAL-1',20,'USD',20,'actif',NULL,NULL),(2,2,'TEST-COMMERCIAL-2',15,'USD',4,'actif','Noir','1:1'),(3,2,'TEST-COMMERCIAL-3',15,'USD',0,'inactif','Blanc','1:2')");
    query("INSERT INTO option_produit(id_option,id_produit,nom,position) VALUES(1,2,'Couleur',1)");
    query("INSERT INTO valeur_option_produit(id_valeur,id_option,libelle,ordre_affichage) VALUES(1,1,'Noir',0),(2,1,'Blanc',1)");
    query('INSERT INTO variante_valeur_option(id_variante,id_produit,id_option,id_valeur) VALUES(2,2,1,1),(3,2,1,2)');
    const identity=({prix_reference,devise_reference,stock,statut,...rest})=>rest;
    const beforeIdentity=identity(variant()),links=query('SELECT * FROM variante_valeur_option'),counter=query('SELECT * FROM sku_sequence');
    server=spawn(php,['-S',`127.0.0.1:${port}`,'-t','Public','Tests/Fixtures/ProductPhotoHttpRouter.php'],{cwd:root,env:{...process.env,DB_DATABASE:name,TYE_PHOTO_TEST_SESSION:temp},windowsHide:true,stdio:['ignore','ignore','pipe']});
    server.stderr.on('data',data=>logs=(logs+data.toString()).slice(-6000));
    browser=await chromium.launch({channel:'chrome',headless:true});
    let checks=0;
    for(const javaScriptEnabled of [true,false])for(const width of [375,768,1440]){
      const context=await browser.newContext({javaScriptEnabled,viewport:{width,height:900}});
      const page=await context.newPage(), errors=[];page.on('pageerror',e=>errors.push(e.message));
      assert.equal((await context.request.get(origin+'/admin/produits/variante')).status(),405,'Writes require POST');
      await page.goto(origin+'/admin/produit?id=2');
      assert.equal(await page.locator('#product-sales-details').evaluate(el=>el.open),false);
      assert.equal(await page.locator('#product-options').count(),1);
      assert.equal(await page.locator('#product-options details').first().evaluate(el=>el.open),false);
      assert.ok(await page.locator('.admin-product-sales__preview').isVisible());
      assert.equal(await page.locator('[data-commercial-form]').count(),0);
      await page.locator('#product-sales-details > summary').click();
      assert.equal(await page.locator('.admin-product-sales__preview').isVisible(),false,'No duplicated preview when expanded');
      if(javaScriptEnabled){
        await page.locator('#product-name').click();
        assert.equal(await page.locator('#product-sales-details').evaluate(el=>el.open),false,'Outside click closes clean details');
        await page.locator('#product-sales-details > summary').click();
        await page.locator('#product-sales-details > summary').focus();await page.keyboard.press('Escape');
        assert.equal(await page.locator('#product-sales-details').evaluate(el=>el.open),false,'Escape closes clean details');
        await page.locator('#product-sales-details > summary').click();
        const options=page.locator('#product-options details').first();
        await options.locator('summary').click();
        await options.locator('input[name=label]').first().fill('Couleur modifiée');
        await page.locator('#product-name').click();
        assert.equal(await options.evaluate(el=>el.open),true,'Outside click preserves option edits');
        await options.locator('input[name=label]').first().focus();await page.keyboard.press('Escape');
        assert.equal(await options.evaluate(el=>el.open),true,'Escape preserves option edits');
        await page.locator('#product-sales-details > summary').click();
      }
      assert.equal(await page.locator('.admin-product-sales__variants').evaluate(el=>['auto','scroll'].includes(getComputedStyle(el).overflowY)),false);
      await Promise.all([page.waitForEvent('domcontentloaded'),page.locator('.admin-product-sales a').first().click()]);
      const form=page.locator('[data-commercial-form]');
      assert.equal(await form.count(),1);
      assert.equal(await form.evaluate(el=>el.closest('.admin-product-form')!==null),false);
      assert.equal(await form.locator('[name=sku],[name=cle_combinaison],[name=valeurs]').count(),0);
      assert.equal(await page.locator('#product-sales-details').evaluate(el=>el.open),true);
      assert.equal(await page.locator('.admin-product-sales__preview').isVisible(),false);
      assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth>innerWidth),false);
      if(javaScriptEnabled){
        const trigger=page.locator('#commercial-currency-trigger');await trigger.focus();await page.keyboard.press('Enter');await page.keyboard.press('End');await page.keyboard.press('Enter');
        assert.equal(await form.locator('[name=devise]').inputValue(),'CDF');
      }else await form.locator('[name=devise]').selectOption('CDF');
      await form.locator('[name=prix]').fill('24500');await form.locator('[name=stock]').fill('5');
      if(javaScriptEnabled){
        await page.locator('#product-name').click();
        assert.equal(await page.locator('#product-sales-details').evaluate(el=>el.open),true,'Outside click preserves dirty values');
        await form.locator('[name=prix]').focus();await page.keyboard.press('Escape');
        assert.equal(await page.locator('#product-sales-details').evaluate(el=>el.open),true,'Escape preserves dirty values');
      }
      if(javaScriptEnabled){await page.locator('#commercial-status-trigger').focus();await page.keyboard.press('Enter');await page.keyboard.press('End');await page.keyboard.press('Enter');}
      else await form.locator('[name=statut]').selectOption('inactif');
      assert.equal((await submit(page)).status(),303);
      assert.equal(variant().prix_reference,'10.00');assert.equal(variant().devise_reference,'USD');assert.equal(variant().stock,5);assert.equal(variant().statut,'inactif');
      // Invalid fields arrive together and the old inputs survive the 422.
      await open(page);await form.locator('[name=prix]').fill('-10');await form.locator('[name=stock]').fill('-1');await form.evaluate(el=>el.noValidate=true);
      assert.equal((await submit(page)).status(),422);
      assert.equal(await form.locator('[name=prix]').inputValue(),'-10');assert.equal(await form.locator('[name=stock]').inputValue(),'-1');
      assert.ok(await page.locator('#commercial-error-prix').isVisible());assert.ok(await page.locator('#commercial-error-stock').isVisible());
      if(javaScriptEnabled){await page.locator('#product-name').click();assert.equal(await page.locator('#product-sales-details').evaluate(el=>el.open),true,'Errors remain expanded');}
      await open(page);const old=await fields(page);query('UPDATE variante_produit SET stock=stock-1 WHERE id_variante=2');
      await form.locator('[name=stock]').fill('9');await form.locator('[name=prix]').fill('12');
      assert.equal((await submit(page)).status(),409);assert.equal(variant().prix_reference,'10.00');assert.equal(variant().stock,4);
      assert.equal(await form.locator('[name=expected_stock]').inputValue(),old.expected_stock);assert.equal(await form.locator('[name=stock]').inputValue(),'9');
      assert.equal(await form.locator('button[type=submit]').isDisabled(),true);
      assert.ok(await page.getByRole('link',{name:'Recharger les valeurs actuelles'}).isVisible());
      await page.screenshot({path:path.join(temp,`conflict-${width}-${javaScriptEnabled}.png`),fullPage:true});
      await Promise.all([page.waitForEvent('domcontentloaded'),page.getByRole('link',{name:'Recharger les valeurs actuelles'}).click()]);
      assert.equal(await form.locator('[name=expected_stock]').inputValue(),'4');
      // Idempotent HTTP retry after another update must not restore stale stock.
      const payload=await fields(page);payload.stock='6';
      const first=await context.request.post(origin+'/admin/produits/variante',{form:payload,maxRedirects:0});assert.equal(first.status(),303);
      query('UPDATE variante_produit SET stock=7 WHERE id_variante=2');
      assert.equal((await context.request.post(origin+'/admin/produits/variante',{form:payload,maxRedirects:0})).status(),303);assert.equal(variant().stock,7);
      assert.equal((await context.request.post(origin+'/admin/produits/variante',{form:{...payload,stock:'8'},maxRedirects:0})).status(),409);
      assert.equal((await context.request.post(origin+'/admin/produits/variante',{form:{...payload,_token:'invalid'},maxRedirects:0})).status(),419);
      const fresh=await (await context.request.get(origin+'/__fixture')).json();
      assert.equal((await context.request.post(origin+'/admin/produits/variante',{form:{...payload,_token:fresh.csrf,variant_request:crypto.randomBytes(16).toString('hex'),id_produit:'1'},maxRedirects:0})).status(),404);
      await open(page);const beforeCancel=variant();await form.locator('[name=prix]').fill('99');
      await Promise.all([page.waitForEvent('domcontentloaded'),page.getByRole('link',{name:'Annuler',exact:true}).click()]);
      assert.deepEqual(variant(),beforeCancel);assert.equal(await page.locator('[data-commercial-form]').count(),0);
      await open(page,1,1);assert.equal(await page.locator('[data-commercial-form]').count(),1,'Simple also editable');
      assert.deepEqual(errors,[]);checks++;await context.close();
    }
    const context=await browser.newContext();await context.request.get(origin+'/__fixture');const page=await context.newPage();await open(page);const payload=await fields(page);
    assert.equal((await context.request.get(origin+'/api/produit/apercu?id=2')).status(),404,'Options remain publicly blocked before Phase 5');
    query("UPDATE utilisateur SET role='client' WHERE id_utilisateur=1");assert.equal((await context.request.post(origin+'/admin/produits/variante',{form:payload,maxRedirects:0})).status(),403);
    query("UPDATE utilisateur SET role='admin',statut='inactif' WHERE id_utilisateur=1");assert.equal((await context.request.post(origin+'/admin/produits/variante',{form:payload,maxRedirects:0})).status(),403);await context.close();
    assert.deepEqual(identity(variant()),beforeIdentity);assert.deepEqual(query('SELECT * FROM variante_valeur_option'),links);assert.deepEqual(query('SELECT * FROM sku_sequence'),counter);
    console.log('ADMIN_PRODUCT_COMMERCIAL_HTTP_OK '+checks+' JS/native cases (375/768/1440, USD/CDF, errors, 409, reload, retry, CSRF, roles, ownership, identity). Captures: '+temp);
  }catch(e){console.error(e);console.error(logs);process.exitCode=1;}
  finally{if(browser)await browser.close();if(server){server.kill();await new Promise(resolve=>setTimeout(resolve,300));}if(ready)execFileSync(php,[fixture,'cleanup',name],{cwd:root});}
})();
