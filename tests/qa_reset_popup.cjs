// Playwright, Bootstrap 5.3 y SweetAlert2 11. Las peticiones se interceptan sin contactar con producción.
const {chromium} = require('playwright');
const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const assets = process.env.GROBO_TEST_ASSETS;
const front = path.resolve(__dirname, '../front');
const secret = 'af'.repeat(32);
const privateUrl = 'https://qa.test/urbe#restablecer=' + secret + '&usuario=usuario';
const fixture = {IdUsrA: 9, Usuario:'usuario', UsrA:'usuario', NombreA:'Usuario', ApellidoA:'Prueba', IdTipousrA:3, IdTipoUsrA:3, Correo:'prueba@example.test',EmailA:'prueba@example.test',IdInstitucion:10,confirmado:0};
(async () => {
 const browser = await chromium.launch({headless:true});
 try {
 for(const master of [false,true]){
  const page = await browser.newPage({serviceWorkers:'block',viewport: master ? {width:390,height:844} : {width:1280,height:800}});
  page.setDefaultTimeout(4000);
  const errors=[];
  page.on('pageerror', err=>errors.push(err.message));
  page.on('dialog', async d=>{ errors.push('alert nativo'); await d.dismiss() });
  await page.addInitScript(() => {
   Object.defineProperty(navigator,'clipboard',{value:{writeText:async text=>{window.copied=text;}}});
  });
  let mode='skipped', calls=0;
  await page.route('**/*', async route=>{
   const uri = new URL(route.request().url());
   const pathname = uri.pathname;
   assert(!route.request().url().includes(secret),'El enlace privado no debe filtrarse a la red');
   if(pathname==='/urbe') return route.fulfill({path:path.join(front,'index.html'),contentType:'text/html'});
   if(pathname==='/api/validate-inst/urbe') return route.fulfill({json:{status:'success',data:{nombre:'urbe',id:10}}});
   for(const [key,local] of [['sweetalert2','sweetalert2.js'],['bootstrap.bundle','bootstrap.js'],['bootstrap.min.css','bootstrap.css']]){
    if(pathname.includes(key)) return route.fulfill({path:path.resolve(assets,local)});
   }
   if(uri.host!=='qa.test') return route.fulfill({body:''});
   if(pathname.startsWith('/api/')){
    let data=[];
    if(pathname.endsWith('/users/one')) data=fixture;
    if(pathname.endsWith('/superadmin/usuarios')) data=[fixture];
    if(pathname.endsWith('/superadmin/instituciones')) data=[{IdInstitucion:10,NombreInst:'qa'}];
    if(pathname.endsWith('/reset-pass')){
     const body=route.request().postDataJSON();
     calls++;
     assert.equal(pathname,master?'/api/superadmin/usuarios/reset-pass':'/api/users/reset-pass');
     assert.equal(body.action,'set_password');
     assert.equal(body.email,fixture.EmailA);
     assert.equal(body.username,fixture.Usuario);
     assert.equal(body.sendEmail,mode!=='skipped');
     if(mode==='network') return route.abort();
     if(mode==='forbidden') return route.fulfill({status:403,json:{status:'error',reset:false,code:mode}});
     return route.fulfill({json:{status:'success',userId:9,reset:true,password:'12345678',username:fixture.Usuario,emailSent:mode==='sent',delivery:mode}});
    }
    if(pathname==='/api/login'){
     const b=route.request().postDataJSON();
     assert.equal(b.user,'usuario');
     assert.equal(b.pass,'12345678');
     if(!b.temporaryChange) return route.fulfill({json:{status:'reset_link_required'}});
     assert(!('code' in b.temporaryChange));
     return route.fulfill({json:b.temporaryChange.token===secret?{status:'reset_complete'}:{status:'error',code:'reset_invalid'}});
    }
    return route.fulfill({json:{status:'success',data,total:1}});
   }
   const file=path.join(front,pathname);
   if(!file.startsWith(front)||!fs.existsSync(file)) return route.fulfill({status:404,body:''});
   if(pathname.endsWith('.html')){
    const html=fs.readFileSync(file,'utf8').replace(/<script type="module">[\s\S]*?<\/script>/g,'');
    return route.fulfill({body:html,contentType:'text/html'});
   }
   return route.fulfill({path:file});
  });
  await page.goto('https://qa.test/paginas/'+(master?'superadmin/usuarios_global':'admin/usuarios')+'.html');
  await page.evaluate(async ({master,fixture})=>{
   document.body.classList.add('gecko-loaded');
   localStorage.setItem('userLevel',master?'1':'2');
   localStorage.setItem('instId','10');
   window.txt=(await import('/dist/js/utils/i18n/es.js')).es;
   if(master){
    const mod=await import('/dist/js/pages/superadmin/usuarios.js');
    await mod.initSuperUsuarios();
    window.abrirModalEditar(9);
   }else{
    await import('/dist/js/pages/admin/usuarios.js');
    await window.openUserModal(fixture);
   }
  },{master,fixture});
  const btn=page.locator(master?'#btn-reset':'button[onclick^="resetPassword"]');
  const popup=page.locator('.swal2-popup');
  const confirm=page.locator('.swal2-confirm');
  await btn.click();
  await page.locator('.swal2-cancel').click();
  await popup.waitFor({state:'hidden'});
  assert.equal(calls,0);
  for (const [scenario,message] of [['skipped','Contraseña restablecida'],['sent','Contraseña restablecida'],['failed','La contraseña se cambió'],['forbidden','No se cambió'],['network','No se pudo confirmar']]){
   mode=scenario;
   await btn.click();
   if(mode!=='skipped') await popup.locator('input.form-check-input').check();
   await confirm.click();
   await popup.getByText(message,{exact:false}).first().waitFor();
   const body=await popup.innerText();
   const changed=['skipped','sent','failed'].includes(mode);
   assert.equal(body.includes('12345678'),changed);
   if(changed) assert(body.includes(fixture.Usuario));
   assert(!/código|enlace|vence|temporal/i.test(body));
   assert.equal(body.includes('no se pudo enviar el aviso'),mode==='failed');
   assert(await popup.evaluate(el=>el.scrollWidth<=el.clientWidth+1),'desborde horizontal');
   await confirm.click();
   await popup.waitFor({state:'hidden'});
  }
  assert.equal(calls,5);
  assert.deepEqual(errors,[]);
  console.log('PASS',master?'global móvil':'sede escritorio','cancelación, aviso enviado, omitido, fallido, permisos y red');
  // Los enlaces enviados antes del cambio todavía deben poder usarse hasta su vencimiento.
  await page.goto(privateUrl);
  const submit=page.locator('#login-form button[type="submit"]');
  await page.waitForFunction(()=>document.getElementById('username')?.value==='usuario');
  assert.equal(page.url(),'https://qa.test/urbe');
  assert(await page.evaluate(s=>![JSON.stringify(localStorage),JSON.stringify(sessionStorage),document.cookie].some(v=>v.includes(s)),secret));
  await page.locator('#password').fill('12345678');
  await submit.click();
  const inputs=popup.locator('input.grobo-reset-input');
  await inputs.first().waitFor();
  assert.equal(await inputs.count(),2);
  assert.equal(await popup.locator('input[autocomplete="one-time-code"]').count(),0);
  await inputs.first().fill('test-password-only');
  await inputs.nth(1).fill('different-password');
  await confirm.click();
  await page.getByText('Las contraseñas no coinciden.',{exact:false}).first().waitFor();
  await inputs.nth(1).fill('test-password-only');
  await confirm.click();
  await page.getByText('Contraseña guardada').first().waitFor();
  await confirm.click();
  assert.equal(await page.locator('#password').inputValue(),'');
  await page.reload();
  await page.waitForFunction(()=>document.getElementById('login-form')?.onsubmit);
  await page.locator('#username').fill('usuario');
  await page.locator('#password').fill('12345678');
  await submit.click();
  await popup.getByText('Abrí el enlace privado').waitFor();
  assert.equal(await inputs.count(),0);
  assert.deepEqual(errors,[]);
  console.log('PASS ingreso por enlace, campos, cambio obligatorio, sin código y bloqueo sin enlace');
  for (const folder of (master?['admin']:['panel','usuario'])) {
   const pagePath='/paginas/'+folder+'/dashboard.html';
   const html=fs.readFileSync(path.join(front,pagePath),'utf8');
   const start=html.indexOf('const secRes = await API.request');
   const end=html.indexOf(folder==='admin'?'if (instId) {':'if (window.txt) {',start);
   assert(start>0 && end>start);
   await page.goto('https://qa.test'+pagePath);
   await page.evaluate(()=>{document.body.classList.add('gecko-loaded')});
   await page.addScriptTag({content:'(async()=>{const API={request:async()=>({status:"success",needsPass:true,needsEmail:false})};'+html.slice(start,end)+'})();'});
   const reminder=page.locator('#default-pass-reminder');
   const modal=page.locator('#modal-security-check');
   await reminder.waitFor();
   assert(!await modal.isVisible());
   await page.locator('#change-default-pass').click();
   await modal.waitFor();
   await page.locator('#btn-continue-default-pass').click();
   await modal.waitFor({state:'hidden'});
   assert(await reminder.isVisible());
   assert(!await popup.isVisible());
   await page.locator('#change-default-pass').click();
   await modal.waitFor();
   await page.locator('#sec-new-pass').fill('solo-prueba-nueva');
   await page.locator('#sec-confirm-pass').fill('solo-prueba-nueva');
   await page.locator('#form-security-check button[type=submit]').click();
   await reminder.waitFor({state:'hidden'});
   await modal.waitFor({state:'hidden'});
   assert.deepEqual(errors,[]);
   console.log('PASS',folder,'ingreso sin bloqueo, cambio voluntario y cierre');
  }
  await page.close();
 }
 } finally {await browser.close()}
})().catch(e=>{console.error(e);process.exitCode=1});
