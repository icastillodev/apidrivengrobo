// Playwright, Bootstrap 5.3 y SweetAlert2 11. Las peticiones se interceptan sin contactar con producción.
const {chromium} = require('playwright');
const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const assets = process.env.GROBO_TEST_ASSETS;
const front = path.resolve(__dirname, '../front');
const fixture = {IdUsrA: 9, Usuario:'usuario', UsrA:'usuario', NombreA:'Usuario', ApellidoA:'Prueba', IdTipousrA:3, IdTipoUsrA:3, Correo:'prueba@example.test',EmailA:'prueba@example.test',IdInstitucion:10,confirmado:0};
(async () => {
 const browser = await chromium.launch({headless:true});
 try {
 for(const master of [false,true]){
  const page = await browser.newPage({viewport: master ? {width:390,height:844} : {width:1280,height:800}});
  page.setDefaultTimeout(4000);
  const errors=[];
  page.on('pageerror', err=>errors.push(err.message));
  page.on('dialog', async d=>{ errors.push('alert nativo'); await d.dismiss() });
  let mode='skipped', calls=0;
  await page.route('**/*', async route=>{
   const uri = new URL(route.request().url());
   const pathname = uri.pathname;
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
     assert.equal(body.email,fixture.EmailA);
     assert.equal(body.username,fixture.Usuario);
     assert.equal(body.sendEmail,mode!=='skipped');
     if(mode==='network') return route.abort();
     if(mode==='forbidden') return route.fulfill({status:403,json:{status:'error',reset:false,code:mode}});
     return route.fulfill({json:{status:'success',userId:9,reset:true,temporaryPassword:'12345678',oneTimeCode:mode==='sent'?undefined:'ABCDE0123456',emailSent:mode==='sent',delivery:mode,expiresAt:Math.floor(Date.now()/1000)+1800}});
    }
    if(pathname==='/api/login'){
     const b=route.request().postDataJSON();
     if(!b.temporaryChange) return route.fulfill({json:{status:'reset_required'}});
     return route.fulfill({json:b.temporaryChange.code==='ABCDE0123456'?{status:'reset_complete'}:{status:'error',code:'reset_invalid'}});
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
  for (const [scenario,message] of [['skipped','Correo no enviado por elección'],['sent','Correo enviado a'],['failed','Falló el envío'],['forbidden','No se cambió'],['network','No se pudo confirmar']]){
   mode=scenario;
   await btn.click();
   if(mode!=='skipped') await popup.locator('input.form-check-input').check();
   await confirm.click();
   await popup.getByText(message,{exact:false}).first().waitFor();
   const body=await popup.innerText();
   assert.equal(body.includes('El correo incluye el usuario, la contraseña y el código'), mode==='sent');
   assert.equal(body.includes('12345678'), !['network','forbidden'].includes(mode));
   assert.equal(body.includes('ABCDE0123456'), ['failed','skipped'].includes(mode));
   assert(await popup.evaluate(el=>el.scrollWidth<=el.clientWidth+1),'desborde horizontal');
   await confirm.click();
   await popup.waitFor({state:'hidden'});
  }
  assert.equal(calls,5);
  assert.deepEqual(errors,[]);
  console.log('PASS',master?'global móvil':'sede escritorio','cancelación, aviso enviado, omitido, fallido, permisos y red');
  if(!master){
   await page.reload();
   await page.evaluate(async ()=>{
    window.txt=(await import('/dist/js/utils/i18n/es.js')).es;
    const {Auth}=await import('/dist/js/auth.js');
    Auth.slug='qa';
    document.body.classList.add('gecko-loaded'); document.body.innerHTML='<input id="username" value="usuario"><input type="password" id="password" value="12345678">';
    void Auth.handleLogin({preventDefault(){}});
   });
   const inputs=popup.locator('input.grobo-reset-input');
   await inputs.nth(0).fill('000000000000');
   await inputs.nth(1).fill('test-password-only');
   await inputs.nth(2).fill('test-password-only');
   await confirm.click();
   await page.getByText('Código inválido.',{exact:false}).waitFor();
   await inputs.nth(0).fill('abcde0123456');
   await confirm.click();
   await page.getByText('Contraseña guardada').waitFor();
   await confirm.click();
   assert.equal(await page.locator('#password').inputValue(),'');
   assert.deepEqual(errors,[]);
   console.log('PASS cambio obligatorio con código, validación y nueva contraseña');
  }
  await page.close();
 }
 } finally {await browser.close()}
})().catch(e=>{console.error(e);process.exitCode=1});
