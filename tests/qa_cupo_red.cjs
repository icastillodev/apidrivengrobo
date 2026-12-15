// Ejecutar desde la raíz con Node 24.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const { DatabaseSync } = require('node:sqlite');
const db = new DatabaseSync(':memory:');
const model = fs.readFileSync('api/src/Models/Protocol/ProtocolModel.php','utf8');
const sql = model.match(/SELECT f\.IdInstitucion,\s+SUM\(CASE WHEN f\.estado = 'Entregado'[\s\S]*?GROUP BY f\.IdInstitucion/)[0];
db.exec(`CREATE TABLE protformr(idprotA,idformA);
CREATE TABLE formularioe(idformA,IdInstitucion,estado);
CREATE TABLE sexoe(idformA,totalA);`);
function add(id,sede,n,estado='Entregado',prot=1) {
    db.prepare('INSERT INTO protformr VALUES(?,?)').run(prot,id);
    db.prepare('INSERT INTO formularioe VALUES(?,?,?)').run(id,sede,estado);
    db.prepare('INSERT INTO sexoe VALUES(?,?)').run(id,n);
}
[4,10,10,10,20].forEach((n,id)=>add(id,1,n));
add(5,2,10);
add(6,2,7,'Suspendido');
add(7,1,30,'Entregado',2);
const rows = () => db.prepare(sql).all(1).map(r => ({
    NombreInst:r.IdInstitucion===1?'cupae':'urbe',
    cupoSede:{entregados:r.entregados,tramite:r.comprometidos-r.entregados}
}));
assert.deepEqual(rows().map(r=>r.cupoSede.entregados),[54,10]);
const js = fs.readFileSync('front/dist/js/pages/admin/protocolos.js','utf8');
const render = require('node:vm').runInNewContext(js.slice(js.indexOf('function escapeHtml('),js.indexOf('function validateProtocolAttachmentInput('))+'\nrenderCupoPorSede');
const html=render(rows(),64,0,true);
for(const term of ['CUPAE','URBE','>54<','>10<','>64<']) assert(html.includes(term));
assert.match(render(rows(),54,0,true),/no coincide/);
assert.equal(render([],0,0,false),'');
assert(!render([{NombreInst:'<img>',cupoSede:{entregados:4,tramite:1}}],4,1,true).includes('<img>'));
add(8,1,3,null);
assert.equal(rows()[0].cupoSede.tramite,3);
assert.match(render(rows(),64,3,true),/>3</);
console.log('OK: sedes, estados, aislamiento, aviso y escape HTML');