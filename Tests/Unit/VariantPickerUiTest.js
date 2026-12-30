const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const {chromium} = require(process.env.PLAYWRIGHT_MODULE || 'playwright');
const root = path.resolve(__dirname, '../..');
const script = fs.readFileSync(path.join(root, 'Public/assets/js/variant-picker.js'), 'utf8');
const stylesheet = fs.readFileSync(path.join(root, 'Public/assets/css/variant-picker.css'), 'utf8');

(async () => {
  const browser = await chromium.launch({channel: 'chrome', headless: true});
  try {
    for (const width of [375, 768, 1440]) {
      const page = await browser.newPage({viewport: {width, height: 900}});
      const errors = [];
      page.on('pageerror', error => errors.push(error.message));
      await page.setContent('<!doctype html><html lang="fr"><head><meta name="viewport" content="width=device-width, initial-scale=1"></head><body><main data-quick-view-host></main></body></html>');
      await page.addStyleTag({content: stylesheet});
      await page.addScriptTag({content: script});
      await page.locator('[data-quick-view-host]').evaluate(host => {
        host.innerHTML = `<article data-product-card data-product-id="7" data-product-variant-id="" data-variant-picker>
          <strong data-variant-price>À partir de $10.00</strong><del data-variant-old-price>$12.00</del>
          <script type="application/json" data-variant-payload>{"options":[{"id":1,"name":"Couleur","values":[{"id":10,"label":"Noir"},{"id":11,"label":"Blanc"}]},{"id":2,"name":"Taille","values":[{"id":20,"label":"S"},{"id":21,"label":"M"}]}],"variants":[{"id":101,"selection":{"1":10,"2":20},"sku":"SKU-NOIR-S","price":"$10.00","oldPrice":"$12.00","stock":7,"status":"available"},{"id":102,"selection":{"1":11,"2":20},"sku":"SKU-BLANC-S","price":"$14.00","oldPrice":"$16.00","stock":0,"status":"out-of-stock"},{"id":103,"selection":{"1":11,"2":21},"sku":"SKU-BLANC-M","price":"$13.00","oldPrice":"$15.00","stock":4,"status":"inactive"}]}</script>
          <fieldset><legend>Couleur</legend><select data-variant-option data-option-id="1" aria-label="Couleur"><option value="">Choisir Couleur</option><option value="10">Noir</option><option value="11">Blanc</option></select></fieldset>
          <fieldset><legend>Taille</legend><select data-variant-option data-option-id="2" aria-label="Taille"><option value="">Choisir Taille</option><option value="20">S</option><option value="21">M</option></select></fieldset>
          <p data-variant-availability role="status" aria-live="polite"><i data-lucide="circle-check"></i>Sélectionnez les options.</p>
          <p data-variant-sku hidden></p><input data-quantity-input value="1" max="99"><button data-product-action="cart" disabled>Ajouter</button><button data-product-action="buy-now" data-buy-now-authorized="true" disabled>Acheter maintenant</button>
        </article>`;
        window.VariantPicker.initialize(host);
      });

      const button = page.locator('[data-product-action="cart"]');
      const buyButton = page.locator('[data-product-action="buy-now"]');
      const status = page.locator('[data-variant-availability]');
      const sku = page.locator('[data-variant-sku]');
      const select = (color, size) => page.locator('[data-variant-option]').evaluateAll((fields, values) => {
        fields[0].value = values[0];
        fields[0].dispatchEvent(new Event('change', {bubbles: true}));
        fields[1].value = values[1];
        fields[1].dispatchEvent(new Event('change', {bubbles: true}));
      }, [color, size]);

      await select('10', '20');
      assert.equal(await button.isEnabled(), true);
      assert.equal(await buyButton.isEnabled(), true);
      assert.equal(await page.locator('[data-product-card]').getAttribute('data-product-variant-id'), '101');
      assert.equal(await page.locator('[data-variant-price]').innerText(), '$10.00');
      assert.equal(await sku.innerText(), 'SKU : SKU-NOIR-S');
      assert.match(await status.innerText(), /En stock/);

      await select('10', '21');
      assert.equal(await buyButton.isDisabled(), true);
      assert.equal(await button.isDisabled(), true);
      assert.match(await status.innerText(), /n’existe pas/);

      await select('11', '21');
      assert.equal(await buyButton.isDisabled(), true);
      assert.equal(await button.isDisabled(), true);
      assert.match(await status.innerText(), /inactive/);

      await select('11', '20');
      assert.equal(await buyButton.isDisabled(), true);
      assert.equal(await button.isDisabled(), true);
      assert.match(await status.innerText(), /Rupture de stock/);
      assert.equal(await page.locator('[data-product-card]').getAttribute('data-product-variant-id'), '');
      assert.equal(await page.locator('html').evaluate(element => element.scrollWidth <= window.innerWidth), true, `No horizontal overflow at ${width}px`);
      assert.deepEqual(errors, []);
      await page.close();
    }
    console.log('VARIANT_PICKER_UI_OK (quick-view injection, sparse combinations, status, exact SKU/price/ID, 375/768/1440 px).');
  } finally {
    await browser.close();
  }
})();
