const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const {URL} = require('node:url');
(async () => {
  const source=fs.readFileSync(path.resolve(__dirname,'../../Public/assets/js/admin-order-actions.js'),'utf8');
  function setup(action='prepare', transport, manualShip=false) {
    let reloads=0, confirmations=0, confirmationText='', approved=true;
    const message={textContent:''}, storage=new Map(), buttons=[{disabled:true},{disabled:true}];
    const forms=[action,'cancel'].map((name,i)=>({dataset:{orderAction:name,orderReference:'TYE-001'},action:'/api/admin/commandes/'+name,data:{commande:'1',_token:'csrf',...((name==='ship'||name==='assign')&&!(name==='ship'&&manualShip)?{id_livreur:'1'}:{})},reportValidity:()=>true,querySelector:()=>(name==='ship'||name==='assign')&&!(name==='ship'&&manualShip)?{id:'order-courier',hidden:true,value:'1',selectedOptions:[{textContent:'TEST Livreur'}]}:null,querySelectorAll:()=>[buttons[i]],setAttribute(){},removeAttribute(){},addEventListener(type,handler){this.submit=handler;}}));
    const context={URL,location:{href:'http://localhost/admin/commande?reference=TYE-001'},sessionStorage:{getItem:k=>storage.get(k)||null,setItem:(k,v)=>storage.set(k,v),removeItem:k=>storage.delete(k)},FormData:class{constructor(form){this.values=form.data;}get(k){return this.values[k];}},fetch:transport,document:{querySelectorAll:()=>forms,querySelector:()=>message},window:{confirm:text=>{confirmations++;confirmationText=text;return approved;},location:{reload:()=>reloads++,assign:url=>{assert.equal(url,'/admin/commande?reference=TYE-001');reloads++;}}}};
    vm.runInNewContext(source,context);
    return {forms,buttons,message,storage,setApproved:v=>approved=v,reloads:()=>reloads,confirmations:()=>confirmations,confirmationText:()=>confirmationText};
  }
  let calls=0, finish;
  const ui=setup('prepare',async(url,request)=>{calls++;assert.equal(request.method,'POST');assert.equal(request.credentials,'same-origin');assert.equal(request.body.get('_token'),'csrf');assert.equal(request.body.get('montant'),undefined);return await new Promise(resolve=>finish=resolve);});
  const event=()=>({preventDefault(){}});
  const pending=ui.forms[0].submit(event());assert.equal(ui.confirmations(),0,'Commande prête en un seul clic');await ui.forms[0].submit(event());await ui.forms[1].submit(event());
  assert.equal(calls,1,'Double clic et action concurrente bloqués');assert.ok(ui.buttons.every(b=>b.disabled));
  finish({ok:true,json:async()=>({success:true,message:'Préparation commencée'})});await pending;
  assert.equal(ui.reloads(),1);assert.equal(ui.message.textContent,'Préparation commencée');
  assert.equal(JSON.parse([...ui.storage.values()][0]).reference,'TYE-001');
  const denied=setup('cancel',async()=>({ok:false,json:async()=>({error:'Session expirée.'})}));await denied.forms[0].submit(event());assert.equal(denied.reloads(),0);assert.equal(denied.message.textContent,'Session expirée.');assert.ok(denied.buttons.every(b=>!b.disabled));
  const aborted=setup('cancel',async()=>{throw new Error('Pas de POST après refus');});aborted.setApproved(false);await aborted.forms[0].submit(event());assert.equal(aborted.reloads(),0);assert.equal(aborted.confirmations(),1);
  const invalid=setup('collectCash',async()=>({ok:false,json:async()=>{throw new Error('HTML');}}));await invalid.forms[0].submit(event());assert.equal(invalid.reloads(),0);assert.match(invalid.message.textContent,/Réponse illisible/);
  const network=setup('deliver',async()=>{throw new Error('Réseau interrompu');});await network.forms[0].submit(event());assert.equal(network.reloads(),0);assert.ok(network.buttons.every(b=>!b.disabled));
  const ship=setup('ship',async(url,request)=>{assert.equal(request.body.get('id_livreur'),'1');assert.equal(request.body.get('livreur'),undefined);return {ok:true,json:async()=>({success:true,redirect:'/admin/commande?reference=TYE-001'})};});await ship.forms[0].submit(event());assert.match(ship.message.textContent,/TEST Livreur/);assert.equal(ship.reloads(),1);
  const manualShip=setup('ship',async(url,request)=>{assert.equal(request.body.get('id_livreur'),undefined);return {ok:true,json:async()=>({success:true,message:'La commande est en livraison. Aucun livreur ne doit être affecté dans le système.',redirect:'/admin/commande?reference=TYE-001'})};},true);await manualShip.forms[0].submit(event());assert.match(manualShip.message.textContent,/Aucun livreur ne doit être affecté/);assert.equal(manualShip.confirmations(),1,'Départ manuel sans champ livreur envoyé au serveur');assert.equal(manualShip.reloads(),1);
  const empty=setup('ship',async()=>{throw new Error('Aucune requête attendue');});empty.forms[0].querySelector=()=>({value:''});await empty.forms[0].submit(event());assert.match(empty.message.textContent,/Sélectionnez un livreur/);assert.equal(empty.reloads(),0);
  const assign=setup('assign',async(url,request)=>{assert.equal(request.body.get('id_livreur'),'1');return {ok:true,json:async()=>({success:true,message:'Affectation enregistrée.',redirect:'/admin/commande?reference=TYE-001'})};});await assign.forms[0].submit(event());assert.equal(assign.reloads(),1);assert.equal(assign.confirmations(),1);
  const close=setup('closeUndelivered',async(url,request)=>{assert.equal(request.method,'POST');assert.equal(request.body.get('motif'),undefined);return {ok:true,json:async()=>({success:true,redirect:'/admin/commande?reference=TYE-001'})};});await close.forms[0].submit(event());assert.equal(close.confirmations(),1);assert.match(close.confirmationText(),/retour physique/);assert.match(close.confirmationText(),/chaque article/);assert.match(close.confirmationText(),/paiement reste non encaissé/);assert.equal(close.reloads(),1);
  const missing=setup('assign',async()=>{throw new Error('Pas de POST sans choix');});missing.forms[0].querySelector=()=>({value:''});await missing.forms[0].submit(event());assert.equal(missing.reloads(),0);
  console.log('ADMIN_ORDER_WORKFLOW_JS_OK (confirmations, CSRF, attente serveur, double clic, erreurs, livreur, relecture).');
})();
