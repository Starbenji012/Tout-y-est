const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const {execFileSync} = require('node:child_process');
const {chromium} = require(process.env.PLAYWRIGHT_MODULE || 'playwright');
const root = path.resolve(__dirname, '../..');
const read = file => fs.readFileSync(path.join(root, file), 'utf8');
const html = execFileSync(process.env.PHP_BINARY || 'php', [path.join(__dirname, 'BuyNowUiFixture.php')], {encoding:'utf8'});
const draftHtml = execFileSync(process.env.PHP_BINARY || 'php', [path.join(__dirname, 'BuyNowUiFixture.php'),'draft'], {encoding:'utf8'});
assert.match(draftHtml,/value="Reprise"/);assert.match(draftHtml,/Adresse conservée/);
(async () => {
  const browser = await chromium.launch({channel:'chrome', headless:true});
  try {
    for (const width of [375,390,768,1440]) {
      const page = await browser.newPage({viewport:{width,height:950}});
      const errors=[];page.on('pageerror',e=>errors.push(e.message));
      let deliveries=0,orders=0;const keys=[];
      await page.route('http://checkout.test/**',async route=>{
        const req=route.request(),url=new URL(req.url());
        if(url.pathname==='/')return route.fulfill({contentType:'text/html',body:html});
        if(url.pathname==='/api/checkout/recapitulatif'){
          assert.equal(url.searchParams.get('context'),'a'.repeat(48));
          return route.fulfill({json:{html:'<p>Total $45.00</p>',quote:'initial'}});
        }
        assert.match(req.postData()||'',/a{48}/);
        if(url.pathname==='/api/checkout/livraison'){
          deliveries++;
          if(deliveries===1)return route.fulfill({status:409,json:{error:'Montants modifiés : confirmez à nouveau.',summary:{html:'<p>Total $47.00</p>',quote:'revised'}}});
          assert.match(req.postData(),/revised|initial/);
          return route.fulfill({json:{success:true,saved:false,summary:{html:'<p>Total $47.00</p>',quote:'revised'}}});
        }
        if(url.pathname==='/api/checkout/commande'){
          orders++;keys.push((req.postData().match(/b{64}/)||[])[0]);
          return route.fulfill({status:orders===1?409:503,json:{error:orders===1?'Prix changé pendant la création.':'Réponse perdue, réessayez.'}});
        }
        return route.abort();
      });
      await page.goto('http://checkout.test/');
      for(const file of ['Public/assets/css/variables.css','Public/assets/css/checkout.css'])await page.addStyleTag({content:read(file)});
      await page.addScriptTag({content:read('Public/assets/js/checkout.js')});
      await page.waitForFunction(()=>document.querySelector('[name="_quote"]').value==='initial');
      const submit=page.locator('[data-order-submit]');
      await submit.click();await page.waitForFunction(()=>document.querySelector('[name="_quote"]').value==='revised');
      assert.equal(orders,0,'Pas de commande sans reconfirmation');
      await submit.click();await page.waitForFunction(()=>document.querySelector('[data-order-message]').textContent.includes('Prix changé'));
      assert.equal(orders,1);
      await submit.click();await page.waitForFunction(()=>document.querySelector('[data-order-message]').textContent.includes('Réponse perdue'));
      assert.equal(orders,2);assert.deepEqual(keys,['b'.repeat(64),'b'.repeat(64)]);
      assert.deepEqual(errors,[]);await page.close();
      for(const view of ['product','quick']){
        const productPage=await browser.newPage({viewport:{width,height:950}});
        const markup=execFileSync(process.env.PHP_BINARY||'php',[path.join(__dirname,'BuyNowUiFixture.php'),view],{encoding:'utf8'});
        assert.doesNotMatch(markup,/Warning:|Fatal error:/);
        await productPage.setContent(markup);
        for(const file of ['Public/assets/css/variables.css','Public/assets/css/global.css','Public/assets/css/product.css'])await productPage.addStyleTag({content:read(file)});
        if(view==='quick'){
          await productPage.addScriptTag({content:read('Public/assets/js/product-section.js')});
          await productPage.locator('dialog').evaluate(dialog=>{
            const field=document.createElement('fieldset');field.className='variant-picker__field';
            field.innerHTML='<legend>Couleur</legend><select aria-label="Couleur"><option>Noir</option></select>';
            dialog.querySelector('.quick-view__information').insertBefore(field,dialog.querySelector('.quick-view__purchase'));
            dialog.showModal();
          });
        }
        const buy=productPage.locator('[data-product-action="buy-now"]');
        assert.equal(await buy.isEnabled(),true);assert.equal(await buy.isVisible(),true);
        assert.equal(await productPage.locator('html').evaluate(el=>el.scrollWidth<=innerWidth),true,view+' sans débordement '+width);
        if(view==='quick'){
          const layout=await productPage.locator('dialog').evaluate(dialog=>{
            const rect=dialog.getBoundingClientRect(),media=dialog.querySelector('.quick-view__media').getBoundingClientRect();
            return {left:rect.left,right:rect.right,top:rect.top,bottom:rect.bottom,width:rect.width,height:rect.height,clientWidth:dialog.clientWidth,scrollWidth:dialog.scrollWidth,bodyOverflow:getComputedStyle(document.body).overflowY,mediaHeight:media.height,viewportHeight:innerHeight};
          });
          assert.ok(layout.left>=0&&layout.right<=width,`Quickview dans le viewport à ${width}px`);
          assert.ok(layout.scrollWidth<=layout.clientWidth+1,`Pas d'overflow horizontal interne à ${width}px`);
          assert.equal(layout.bodyOverflow,'hidden',`Arrière-plan sans second défilement à ${width}px`);
          if(width<=768){
            assert.ok(layout.height<=layout.viewportHeight*0.8+1,`Quickview limité à 80 % de la hauteur à ${width}px`);
            assert.ok(layout.top>=layout.viewportHeight*0.1-1&&layout.bottom<=layout.viewportHeight*0.9+1,`Marges verticales conservées à ${width}px`);
            assert.ok(Math.abs((layout.top+layout.bottom)/2-layout.viewportHeight/2)<=2,`Quickview centré verticalement à ${width}px`);
            assert.ok(Math.abs((layout.left+layout.right)/2-width/2)<=2,`Quickview centré horizontalement à ${width}px`);
            assert.ok(layout.mediaHeight<=176+1,`Image mobile compacte à ${width}px`);
          }
          const dialog=productPage.locator('dialog');
          await dialog.evaluate(element=>element.scrollTop=element.scrollHeight);
          const closeBounds=await productPage.locator('[data-quick-view-close]').evaluate(button=>{const r=button.getBoundingClientRect();return{top:r.top,bottom:r.bottom}});
          const dialogBounds=await dialog.evaluate(element=>{const r=element.getBoundingClientRect();return{top:r.top,bottom:r.bottom}});
          assert.ok(closeBounds.top>=dialogBounds.top-2&&closeBounds.bottom<=dialogBounds.bottom+2,`Fermeture accessible en bas du Quickview à ${width}px`);
          assert.equal(await dialog.locator('.variant-picker__field select').isVisible(),true,`Option accessible à ${width}px`);
          assert.equal(await dialog.locator('[data-product-action="buy-now"]').isVisible(),true,`Action d'achat accessible à ${width}px`);
          await productPage.mouse.click(2,Math.floor(layout.viewportHeight/2));
          assert.equal(await dialog.evaluate(element=>element.open),false,`Clic extérieur ferme le Quickview à ${width}px`);
        }
        await productPage.close();
      }
    }
    // Action produit : transmet seulement la sélection, aucun appel au panier.
    // Cartes : visiteur guidé, achat simple à quantité 1, variantes sélectionnées dans la carte.
    for (const width of [375,390,768,1440]) {
      const guestPage=await browser.newPage({viewport:{width,height:900}});
      const guestMarkup=execFileSync(process.env.PHP_BINARY||'php',[path.join(__dirname,'BuyNowUiFixture.php'),'card-guest'],{encoding:'utf8'});
      await guestPage.setContent(guestMarkup);
      for(const file of ['Public/assets/css/variables.css','Public/assets/css/global.css'])await guestPage.addStyleTag({content:read(file)});
      const guestBuy=guestPage.locator('[data-product-action="buy-now"]');
      assert.equal(await guestBuy.isDisabled(),true);
      assert.match(await guestBuy.getAttribute('aria-label'),/Connectez-vous pour acheter directement/);
      assert.match(await guestPage.locator('.product-card__buy-now-hint').textContent(),/Connectez-vous pour acheter directement/);
      assert.equal(await guestPage.locator('html').evaluate(el=>el.scrollWidth<=innerWidth),true,'carte visiteur sans débordement '+width);
      await guestPage.close();

      const simplePage=await browser.newPage({viewport:{width,height:900}});
      const simpleMarkup=execFileSync(process.env.PHP_BINARY||'php',[path.join(__dirname,'BuyNowUiFixture.php'),'card-simple'],{encoding:'utf8'});
      let simplePost='',simpleContentType='';
      await simplePage.route('http://checkout.test/**',async route=>{
        if(route.request().method()==='GET')return route.fulfill({contentType:'text/html',body:simpleMarkup});
        if(route.request().url().includes('/api/checkout/acheter-maintenant')){simplePost=route.request().postData()||'';simpleContentType=route.request().headers()['content-type']||'';return route.fulfill({status:422,json:{error:'Test indisponible'}});}
        return route.fulfill({status:404});
      });
      await simplePage.goto('http://checkout.test/');
      await simplePage.addScriptTag({content:read('Public/assets/js/product-section.js')});
      await simplePage.locator('[data-product-action="buy-now"]').click();
      await simplePage.waitForFunction(()=>!document.querySelector('[data-product-action="buy-now"]').disabled);
      assert.match(simpleContentType,/^multipart\/form-data;\s*boundary=/i,'Achat direct transmis en multipart comme attendu avec FormData');
      assert.match(simplePost,/Content-Disposition: form-data; name="_token"\r\n\r\ntest-csrf\r\n/);
      assert.match(simplePost,/Content-Disposition: form-data; name="productId"\r\n\r\n31\r\n/);
      assert.match(simplePost,/Content-Disposition: form-data; name="variantId"\r\n\r\n41\r\n/);
      assert.match(simplePost,/Content-Disposition: form-data; name="quantity"\r\n\r\n1\r\n/);
      await simplePage.close();

      const variablePage=await browser.newPage({viewport:{width,height:900}});
      const variableMarkup=execFileSync(process.env.PHP_BINARY||'php',[path.join(__dirname,'BuyNowUiFixture.php'),'card-variable'],{encoding:'utf8'});
      const optionMarkup=execFileSync(process.env.PHP_BINARY||'php',[path.join(__dirname,'BuyNowUiFixture.php'),'variant-options'],{encoding:'utf8'});
      let quickViewRequested=false, optionsRequested=0, cartAdds=[], buyNowPost='';
      await variablePage.route('http://checkout.test/**',async route=>{
        const url=new URL(route.request().url());
        if(route.request().method()==='GET'&&url.pathname==='/')return route.fulfill({contentType:'text/html',body:variableMarkup});
        if(route.request().method()==='GET'&&url.pathname==='/api/produit/options'){optionsRequested++;assert.equal(url.searchParams.get('id'),'31');return route.fulfill({json:{html:optionMarkup}});}
        if(route.request().method()==='GET'&&url.pathname==='/api/produit/apercu'){quickViewRequested=true;return route.fulfill({json:{html:'<dialog data-quick-view-dialog><h2>Aperçu rapide conservé</h2></dialog>'}});}
        if(route.request().method()==='POST'&&url.pathname==='/api/checkout/acheter-maintenant'){buyNowPost=route.request().postData()||'';return route.fulfill({status:422,json:{error:'Achat de test bloqué'}});}
        return route.fulfill({status:404});
      });
      await variablePage.goto('http://checkout.test/');
      for(const file of ['Public/assets/css/variables.css','Public/assets/css/global.css','Public/assets/css/product-section.css','Public/assets/css/variant-picker.css'])await variablePage.addStyleTag({content:read(file)});
      await variablePage.evaluate(()=>{window.CartStore={add:async(variantId,quantity)=>window.__cartAdds.push([variantId,quantity])};window.__cartAdds=[];});
      await variablePage.addScriptTag({content:read('Public/assets/js/variant-picker.js')});
      await variablePage.addScriptTag({content:read('Public/assets/js/product-section.js')});
      const chooseOptions=variablePage.locator('a[data-product-action="variant-picker-toggle"]');
      assert.equal(await chooseOptions.getAttribute('href'),'/produit?id=31','Sans JavaScript, le lien reste une destination valide vers la fiche produit.');
      await chooseOptions.click();
      await variablePage.locator('[data-variant-picker-panel]:not([hidden]) [data-variant-option]').first().waitFor();
      assert.equal(optionsRequested,1,'Les options se chargent une seule fois à la demande.');
      assert.equal(await chooseOptions.isVisible(),false,'Le bouton de choix est masqué pendant l’ouverture du panneau.');
      assert.equal(await variablePage.locator('[data-quick-view-dialog]').count(),0,'Choisir les options n’ouvre pas le Quick View.');
      const selectors=variablePage.locator('[data-variant-picker-panel] [data-variant-option]');
      await selectors.nth(0).selectOption('10');await selectors.nth(1).selectOption('20');
      const card=variablePage.locator('[data-product-card]');
      assert.equal(await card.getAttribute('data-product-variant-id'),'101','La combinaison exacte est sélectionnée.');
      assert.equal(await card.locator('[data-variant-price]').innerText(),'$10.00','Le prix de la variante est synchronisé.');
      assert.match(await card.locator('[data-variant-availability]').innerText(),/disponible|stock/i,'Le stock de la variante est annoncé.');
      await card.locator('[data-quantity-input]').fill('3');
      await card.locator('[data-product-action="cart"]').click();
      await variablePage.waitForFunction(()=>window.__cartAdds.length===1);
      cartAdds=await variablePage.evaluate(()=>window.__cartAdds);
      assert.deepEqual(cartAdds,[[101,3]],'Le panier reçoit la variante exacte et la quantité choisie.');
      await card.locator('[data-product-action="buy-now"]').click();
      await variablePage.waitForFunction(()=>!document.querySelector('[data-product-action="buy-now"]').disabled);
      assert.match(buyNowPost,/name="variantId"\r\n\r\n101\r\n/,'Acheter maintenant transmet la variante sélectionnée.');
      assert.match(buyNowPost,/name="quantity"\r\n\r\n3\r\n/,'Acheter maintenant transmet la quantité sélectionnée.');
      await selectors.nth(0).selectOption('11');await selectors.nth(1).selectOption('20');
      assert.equal(await card.locator('[data-product-action="cart"]').isDisabled(),true,'Une variante en rupture ne peut pas être ajoutée.');
      await selectors.nth(1).selectOption('21');
      assert.match(await card.locator('[data-variant-availability]').innerText(),/n’existe pas/i,'Une combinaison absente est signalée.');
      assert.equal(await card.locator('[data-product-action="cart"]').isDisabled(),true);
      await variablePage.locator('[data-variant-picker-close]').click();
      assert.equal(await variablePage.locator('[data-variant-picker-panel]').isHidden(),true,'Le sélecteur peut être replié.');
      assert.equal(await chooseOptions.isVisible(),true,'Le bouton de choix revient à la fermeture du panneau.');
      assert.equal(await variablePage.locator('html').evaluate(el=>el.scrollWidth<=innerWidth),true,'La carte reste sans débordement horizontal à '+width+' px.');
      await variablePage.locator('[data-product-action="quick-view"]').click();
      await variablePage.waitForFunction(()=>document.querySelector('[data-quick-view-dialog]')?.open===true);
      assert.equal(quickViewRequested,true,'L’icône œil conserve le Quick View '+width);
      assert.equal(new URL(variablePage.url()).pathname,'/','Le Quick View ne remplace pas la navigation vers la fiche.');
      await variablePage.close();

      const variableGuestPage=await browser.newPage({viewport:{width,height:900}});
      const variableGuestMarkup=execFileSync(process.env.PHP_BINARY||'php',[path.join(__dirname,'BuyNowUiFixture.php'),'card-variable-guest'],{encoding:'utf8'});
      await variableGuestPage.route('http://checkout.test/**',async route=>route.fulfill({contentType:'application/json',json:{html:optionMarkup}}));
      await variableGuestPage.route('http://checkout.test/',async route=>route.fulfill({contentType:'text/html',body:variableGuestMarkup}));
      await variableGuestPage.goto('http://checkout.test/');
      await variableGuestPage.addScriptTag({content:read('Public/assets/js/variant-picker.js')});
      await variableGuestPage.addScriptTag({content:read('Public/assets/js/product-section.js')});
      await variableGuestPage.locator('[data-product-action="variant-picker-toggle"]').click();
      await variableGuestPage.locator('[data-variant-picker-panel] [data-variant-option]').nth(0).selectOption('10');
      await variableGuestPage.locator('[data-variant-picker-panel] [data-variant-option]').nth(1).selectOption('20');
      assert.equal(await variableGuestPage.locator('[data-product-action="buy-now"]').isDisabled(),true,'Le visiteur ne peut pas contourner la connexion via les variantes.');
      await variableGuestPage.close();
    }
    const page=await browser.newPage();let adds=0,posts=0;
    await page.route('http://checkout.test/**',async route=>{
      if(route.request().method()==='GET')return route.fulfill({contentType:'text/html',body:'<meta name="csrf-token" content="test-csrf"><div data-product-card data-product-id="1" data-product-variant-id="2"><input data-quantity-input value="3"><button data-product-action="buy-now">Acheter maintenant</button></div>'});
      posts++;const body=route.request().postData();assert.match(body,/variantId/);assert.match(body,/test-csrf/);
      return route.fulfill({status:422,json:{error:'Test indisponible'}});
    });
    await page.goto('http://checkout.test/');
    await page.exposeFunction('cartAddCalled',()=>adds++);
    await page.evaluate(()=>{window.CartStore={add:window.cartAddCalled};localStorage.setItem('cart-test','unchanged');});
    await page.addScriptTag({content:read('Public/assets/js/product-section.js')});
    await page.locator('[data-product-action="buy-now"]').click();
    await page.waitForFunction(()=>!document.querySelector('button').disabled);
    assert.equal(posts,1);assert.equal(adds,0);assert.equal(await page.evaluate(()=>localStorage.getItem('cart-test')),'unchanged');
    await page.close();
    console.log('BUY_NOW_UI_OK (375/768/1440, reconfirmation, clé stable, sélection sans panier).');
  } finally {await browser.close();}
})().catch(error=>{console.error(error);process.exitCode=1;});
