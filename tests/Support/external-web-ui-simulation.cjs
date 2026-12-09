/* Standalone JavaScript flow checks; no browser, Laravel or database required. */
'use strict';
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const assert = require('node:assert/strict');
const root = path.join(__dirname, '../..');
const view = fs.readFileSync(path.join(root, 'resources/views/filament/pages/database-backups.blade.php'), 'utf8');
const upload = view.match(/x-data="(\{\s*busy: false,[\s\S]*?\})" x-on:submit\.prevent/)[1];
let requests = [], navigation = [];
class XHR {
    constructor() { this.upload = {}; requests.push(this); }
    open(method, url) { this.method = method; this.url = url; }
    setRequestHeader() {}
    send(payload) { this.payload = payload; }
}
const origin = 'https://asovec.test';
const location = {href: origin + '/admin', origin, assign: u => navigation.push(u)};
const password = {value: 'fake-password'};
const form = {action: origin+'/asovec/sql/verificar', reportValidity: () => true, querySelectorAll: () => [password]};
const state = vm.runInNewContext('('+upload+')', {XMLHttpRequest:XHR, FormData:class {constructor(f){this.form=f;}}, URL, location});
function check(condition,label) { assert.ok(condition,label); console.log('OK '+label); }
state.send({target:form}); state.send({target:form});
check(state.busy && requests.length===1 && requests[0].method==='POST','one upload request and blocked duplicate click');
requests[0].upload.onprogress({lengthComputable:true,loaded:50,total:100});
check(state.progress===50 && state.phase==='upload','real upload bytes drive percentage');
requests[0].upload.onload();
check(state.progress===100 && state.phase==='verify' && state.busy,'upload completion is not verification or import completion');
requests[0].status=422; requests[0].response={message:'Contraseña incorrecta.'}; requests[0].onload();
check(!state.busy && state.error==='Contraseña incorrecta.' && password.value==='','upload error remains in form and clears password');
state.send({target:form}); requests[1].status=200; requests[1].response={url:'https://other.invalid/resumen'}; requests[1].onload();
check(!state.busy && navigation.length===0,'rejects off-origin summary URL');
state.send({target:form}); requests[2].status=200; requests[2].response={url:origin+'/asovec/sql/resumen/stage'}; requests[2].onload();
check(navigation[0]===origin+'/asovec/sql/resumen/stage','successful verification navigates to same-origin summary');
const result = fs.readFileSync(path.join(root,'resources/views/filament/pages/external-sql-result.blade.php'),'utf8').match(/<script>([\s\S]*?)<\/script>/)[1];
const statusUrl=origin+'/asovec/restauracion/estado#'+'a'.repeat(32)+'.'+'b'.repeat(64);
function mockSummary() {
    const nodes = {}, calls=[], timers=new Map(); let seq=0, destination=null;
    for (const id of ['confirm-import','confirm-fields','discard-import','import-progress','import-phase','import-activity','import-prior','import-note','import-error']) nodes[id]={hidden:false,textContent:'',disabled:false};
    const p={value:'fake-password'}, b={disabled:false};
    Object.assign(nodes['confirm-import'],{action:origin+'/asovec/sql/restaurar',dataset:{statusUrl},reportValidity:()=>true,querySelector:()=>p,addEventListener:(type,fn)=>{nodes.submit=fn;}});
    nodes['discard-import'].querySelector=()=>b;
    vm.runInNewContext(result,{document:{getElementById:id=>nodes[id]},URL,location:{href:origin+'/resumen',replace:u=>destination=u},window:{addEventListener(){}},FormData:class{},fetch:(url,opts)=>new Promise((resolve,reject)=>calls.push({url,opts,resolve,reject})),setTimeout:fn=>{timers.set(++seq,fn);return seq;},clearTimeout:id=>timers.delete(id)});
    return {nodes,calls,timers,password:p,button:b,destination:()=>destination,submit:()=>nodes.submit({preventDefault(){}})};
}
async function testSummary(){
    let t=mockSummary();
    let first=t.submit(); await t.submit();
    check(t.calls.length===1&&t.nodes['confirm-fields'].disabled&&t.button.disabled,'confirm disables fields and cancellation; duplicate click suppressed');
    t.calls[0].resolve({ok:false,status:422,json:async()=>({not_started:true,message:'Contraseña incorrecta.'})});await first;
    check(!t.nodes['confirm-fields'].disabled&&t.nodes['import-error'].textContent==='Contraseña incorrecta.'&&t.password.value==='','confirmed preflight rejection allows correction in summary');
    first=t.submit();t.calls[1].resolve({ok:true,status:200,json:async()=>({status_url:statusUrl})});await first;
    check(t.destination()===statusUrl,'completed server request opens private status');
    t=mockSummary();first=t.submit();t.calls[0].reject(new Error('network'));await first;
    check(t.nodes['confirm-fields'].disabled&&t.nodes['import-error'].textContent.includes('No repita'),'uncertain network failure never enables a duplicate import');
    const poll=[...t.timers.values()][0]();
    // Poll callback awaits the controlled response; let it resume afterwards.
    t.calls[1].resolve({ok:true,json:async()=>({phase:'restored',prior:'asovec-preventive.sql'})});
    await new Promise(resolve=>setImmediate(resolve));
    check(t.destination()===statusUrl,'confirmed terminal status resolves a lost HTTP response');
}
testSummary().catch(e=>{console.error(e);process.exitCode=1;});
