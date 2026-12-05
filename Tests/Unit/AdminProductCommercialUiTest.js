const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const root = path.resolve(__dirname, '../..');
const handlers = {}, windowHandlers = {}, attrs = {}, pending = {hidden:true};
let enhanced = 0, invalid, focused = false;
const select = {id:'commercial-currency', hidden:true, addEventListener:(name,fn)=>{if(name==='invalid')invalid=fn;}};
const form = {
  querySelectorAll:()=>[select], querySelector:()=>pending,
  addEventListener:(name,fn)=>handlers[name]=fn,
  setAttribute:(key,value)=>attrs[key]=value, removeAttribute:key=>delete attrs[key],
};
vm.runInNewContext(fs.readFileSync(path.join(root,'Public/assets/js/admin-product-form.js'),'utf8'), {
  document:{addEventListener:()=>{},querySelectorAll:selector=>selector==='[data-commercial-form]'?[form]:[],querySelector:()=>null,getElementById:()=>({focus:()=>focused=true})},
  window:{SelectControl:{enhance:()=>{enhanced++;return {}; }},addEventListener:(name,fn)=>windowHandlers[name]=fn},
});
assert.equal(enhanced,1);
let prevented=false;invalid({preventDefault:()=>prevented=true});assert.ok(prevented&&focused);
handlers.submit({preventDefault:()=>{throw Error('First submit blocked');}});assert.equal(attrs['aria-busy'],'true');assert.equal(pending.hidden,false);
prevented=false;handlers.submit({preventDefault:()=>prevented=true});assert.ok(prevented);
windowHandlers.pageshow();assert.equal(attrs['aria-busy'],undefined);assert.equal(pending.hidden,true);
const editor=fs.readFileSync(path.join(root,'App/views/admin/product-variant-editor.php'),'utf8');
assert.ok(editor.includes('method="post"')&&editor.includes('name="_token"')&&editor.includes('name="variant_request"'));
for(const field of ['sku','cle_combinaison','valeurs','description_variante'])assert.ok(!editor.includes('name="'+field+'"'));
assert.ok(editor.includes('Recharger les valeurs actuelles')&&editor.includes("$commercialConflict?' disabled':''"));
const view=fs.readFileSync(path.join(root,'App/views/admin/product-form.php'),'utf8');
assert.ok(view.indexOf("require __DIR__.'/product-sales.php'")>view.indexOf('</form>'),'No nested commercial form');
const css=fs.readFileSync(path.join(root,'Public/assets/css/admin-products.css'),'utf8');
assert.ok(!/\.admin-product-sales__variants\s*\{[^}]*max-height/.test(css));
console.log('ADMIN_PRODUCT_COMMERCIAL_UI_OK (POST, CSRF, busy/retry, select focus, readonly identity, conflict reload, native form, no nested scroll).');
