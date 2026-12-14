// Rolled-back faculty page fixture; UI requests mocked. Real authorization and
// grant lifecycle are covered by the PHP integration and HTTP suites.
const fs=require('node:fs'),path=require('node:path'),crypto=require('node:crypto'),{spawn}=require('node:child_process');
const root=path.resolve(__dirname,'..'),nonce=crypto.randomBytes(8).toString('hex'),token=crypto.randomBytes(24).toString('hex');
const route=path.join(root,'tmp',`officers-browser-${nonce}.php`),profile=path.join(root,'.tmp',`officers-browser-${nonce}`);
let browser,ws,call,checks=0;const errors=[],requests=[],delay=ms=>new Promise(r=>setTimeout(r,ms));const check=(ok,message)=>{if(!ok)throw Error(message);checks++;};
async function main(){
 fs.writeFileSync(route,`<?php if(!in_array($_SERVER['REMOTE_ADDR']??'', ['127.0.0.1','::1'],true)||!hash_equals('${token}',(string)($_GET['qa']??''))){http_response_code(404);exit;}define('SYNK_MANAGEMENT_QA',true);define('SYNK_MANAGEMENT_QA_RENDER',true);require '${path.join(root,'tests/fixtures/management-request.php').replaceAll('\\','/')}';`);
 const exe=[process.env.ProgramFiles+'\\Google\\Chrome\\Application\\chrome.exe',process.env['ProgramFiles(x86)']+'\\Microsoft\\Edge\\Application\\msedge.exe'].find(fs.existsSync);
 browser=spawn(exe,['--headless=new','--no-sandbox','--disable-gpu','--disable-extensions','--no-first-run','--no-default-browser-check','--remote-debugging-port=0',`--user-data-dir=${profile}`,'about:blank'],{windowsHide:true,stdio:['ignore','ignore','pipe']});
 const socket=await new Promise((resolve,reject)=>{let log='';const t=setTimeout(()=>reject(Error('Browser startup timeout')),15000);browser.stderr.on('data',data=>{log+=data;const m=log.match(/DevTools listening on (ws:\/\/\S+)/);if(m){clearTimeout(t);resolve(m[1]);}});browser.on('error',reject);});
 ws=new WebSocket(socket);await new Promise((resolve,reject)=>{ws.addEventListener('open',resolve,{once:true});ws.addEventListener('error',reject,{once:true});});
 let sequence=0,failSave=true,attendanceState='NOT_STARTED',attendanceRevision=0;const pending=new Map();
 ws.addEventListener('message',event=>{const m=JSON.parse(event.data);if(m.id&&pending.has(m.id)){const p=pending.get(m.id);pending.delete(m.id);clearTimeout(p.t);m.error?p.reject(Error(m.error.message)):p.resolve(m.result);}
  if(m.method==='Runtime.exceptionThrown')errors.push(m.params.exceptionDetails.exception?.description||m.params.exceptionDetails.text);
  if(m.method==='Page.javascriptDialogOpening')call('Page.handleJavaScriptDialog',{accept:true},m.sessionId).catch(e=>errors.push(e.message));
  if(m.method==='Fetch.requestPaused'){
   const requestUrl=new URL(m.params.request.url);
   if(requestUrl.pathname.endsWith('/management/students.php')){
    (async()=>{
     const {headers}=m.params.request;
     const fragmentHeader=Object.entries(headers).find(([name])=>name.toLowerCase()==='x-management-student-results')?.[1];
     if(fragmentHeader!=='1')throw Error('The officer directory did not request the search fragment.');
     const query=new URLSearchParams(requestUrl.searchParams);
     query.set('qa',token);query.set('scenario','officers_evaluation_search');
     const response=await fetch(`http://localhost/synk/tmp/${path.basename(route)}?${query}`);
     const data=await response.json();
     if(data.fixture_error)throw Error(data.fixture_error);
     await call('Fetch.fulfillRequest',{requestId:m.params.requestId,responseCode:data.status,
      responseHeaders:[{name:'Content-Type',value:'text/html; charset=utf-8'}],body:Buffer.from(data.response).toString('base64')},m.sessionId);
    })().catch(error=>errors.push(error.message));
    return;
   }
   const data=Object.fromEntries(new URLSearchParams(m.params.request.postData||''));requests.push(data);let status=200,payload={status:'ok',message:'Student officer access saved.'};
   if(data.action==='officer_search')payload={status:'ok',students:[{student_id:98765,first_name:'TEST <img src=x>',last_name:'ACCOUNT',student_number:'999990000001',email_address:'ccsi@sksu.edu.ph',assigned_elsewhere:false},{student_id:98766,first_name:'Other',last_name:'Officer',student_number:'999990000002',email_address:'other@sksu.edu.ph',assigned_elsewhere:true}]};
   if(data.action==='attendance_roster')payload={status:'ok',roster:{rows:[],page:1,pages:1,total:0,revision:String(attendanceRevision)}};
   else if(data.action.startsWith('attendance_')){if(data.action==='attendance_open'||data.action==='attendance_reopen')attendanceState='OPEN';if(data.action==='attendance_close')attendanceState='CLOSED';if(data.action!=='attendance_get')attendanceRevision++;payload={status:'ok',attendance:{event_id:Number(data.event_id),title:'QA EVENT',event_date:'2026-10-28',attendance_status:attendanceState,absence_fine:'10.00',revision:String(attendanceRevision),eligible:28,present:0,absent:attendanceState==='CLOSED'?28:0,recent:[]}};}
   if(data.action==='officer_save'&&failSave){status=422;failSave=false;payload={status:'error',message:'Test validation failure. Correct your selection and try again.'};}
   call('Fetch.fulfillRequest',{requestId:m.params.requestId,responseCode:status,responseHeaders:[{name:'Content-Type',value:'application/json'}],body:Buffer.from(JSON.stringify(payload)).toString('base64')},m.sessionId).catch(e=>errors.push(e.message));}
 });
 call=(method,params={},sessionId)=>new Promise((resolve,reject)=>{const id=++sequence,t=setTimeout(()=>{pending.delete(id);reject(Error(method+' timeout'));},20000);pending.set(id,{resolve,reject,t});ws.send(JSON.stringify({id,method,params,...(sessionId?{sessionId}:{})}));});
 const target=await call('Target.createTarget',{url:'about:blank'}),session=(await call('Target.attachToTarget',{targetId:target.targetId,flatten:true})).sessionId;
 await call('Page.enable',{},session);await call('Runtime.enable',{},session);await call('Fetch.enable',{patterns:[{urlPattern:'*query_management.php*'}]},session);
 const evaluate=async expression=>{const r=await call('Runtime.evaluate',{expression,returnByValue:true,awaitPromise:true,userGesture:true},session);if(r.exceptionDetails)throw Error(r.exceptionDetails.exception?.description||r.exceptionDetails.text);return r.result.value;};
 const until=async expression=>{for(let i=0;i<160;i++){if(await evaluate('Boolean('+expression+')'))return;await delay(100);}throw Error('Timed out: '+expression+' '+errors.join('; '));};
 const resize=async width=>{await call('Emulation.setDeviceMetricsOverride',{width,height:960,deviceScaleFactor:1,mobile:false},session);await delay(120);};
 await resize(1440);await call('Page.navigate',{url:`http://localhost/synk/tmp/${path.basename(route)}?qa=${token}&scenario=officers_page`},session);await until('document.getElementById("officer-search-form")&&document.readyState==="complete"');
 check(await evaluate('document.querySelector(".management-nav [aria-current=page]").textContent.includes("Student Officers")&&document.querySelectorAll("[data-officer-edit]").length===1'),'Faculty navigation or existing assignments are missing.');
 check(await evaluate('(()=>{const cards=[...document.querySelectorAll(".management-officer-list article")];const peer=cards.find(card=>card.querySelector("h3").textContent.includes("Peer Officer"));return cards.length===2&&peer.textContent.includes("Supervised by Peer Faculty")&&!peer.querySelector("[data-officer-edit],[data-officer-revoke]")&&JSON.parse(document.getElementById("management-officer-data").textContent).length===1})()'),'The shared assignment is missing or exposes permission controls to the other supervisor.');
 await evaluate('document.querySelector("[data-officer-edit]").click()');
 check(await evaluate('!document.getElementById("officer-permission-form").hidden&&document.querySelector("input[name=can_view]").checked&&document.querySelector("input[name=can_check_evaluations]").checked&&!document.querySelector("input[name=can_attendance]").checked&&document.querySelector("input[name=revision]").value==="1"&&document.querySelector("input[name=can_manage_events]").checked&&!document.querySelector("input[name=can_manage_contributions]").checked&&!document.querySelector("input[name=can_manage_violations]").checked'),'Edit does not load the combined permission flags and revision.');
 await evaluate('document.getElementById("officer-cancel").click();document.getElementById("officer-search").value="ccsi";document.getElementById("officer-search-form").requestSubmit()');await until('document.querySelectorAll(".management-officer-result").length===2');
 check(await evaluate('!document.querySelector("#officer-search-results img")&&document.querySelectorAll(".management-officer-result button")[1].disabled'),'Unsafe search content was rendered or another manager\'s student can be selected.');
 await evaluate('document.querySelector(".management-officer-result button").click()');
 check(await evaluate('document.querySelector("input[name=student_id]").value==="98765"&&document.querySelector("input[name=revision]").value===""&&!document.querySelector("input[name=can_view]").checked&&[...document.querySelectorAll("input[name^=can_manage_]")].every(input=>!input.checked)'),'Selecting a new student reused the previous officer\'s identity or permissions.');
 await evaluate('document.querySelector("input[name=can_attendance]").click();document.querySelector("input[name=can_payments]").click();document.querySelector("input[name=can_manage_contributions]").click();document.querySelector("input[name=can_manage_violations]").click();document.querySelector("input[name=can_manage_permits]").click();document.getElementById("officer-expiry").value=document.getElementById("officer-expiry").max');
 for(const width of[1440,768,390,320]){await resize(width);check(await evaluate('document.documentElement.scrollWidth<=innerWidth&&document.getElementById("officer-permission-form").scrollWidth<=document.getElementById("officer-permission-form").clientWidth+1'),'Officer form overflows '+width+'px');if(width===1440||width===390){await evaluate('document.getElementById("officer-permission-form").scrollIntoView({block:"start",behavior:"instant"})');fs.writeFileSync(path.join(root,'.tmp','management-officers-'+width+'.png'),Buffer.from((await call('Page.captureScreenshot',{format:'png'},session)).data,'base64'));}}
 await evaluate('document.getElementById("officer-permission-form").requestSubmit()');await until('!document.getElementById("officer-error").hidden');
 check(await evaluate('document.getElementById("officer-error").textContent.includes("validation failure")&&!document.querySelector("#officer-permission-form button[type=submit]").disabled&&document.querySelector("input[name=can_payments]").checked'),'Validation failure lost the chosen permissions or disabled retry.');
 const standard=requests.at(-1);
 check(standard?.student_id==='98765'&&standard.can_attendance==='1'&&standard.can_payments==='1'&&standard.can_view==='0'&&standard.can_manage_contributions==='1'&&standard.can_manage_events==='0'&&standard.can_manage_violations==='1'&&standard.can_manage_permits==='1'&&standard.can_check_evaluations==='0'&&standard.csrf_token.length===64,'Faculty save sends incorrect student, permission flags or CSRF token.');
 check(await evaluate(`(() => {
  const inputs=[...document.querySelectorAll('#officer-permission-form input[name^="can_"]')];
  const checkedBefore=inputs.filter(input=>input.checked);
  const evaluation=inputs.find(input=>input.name==='can_check_evaluations');
  evaluation.click();
  return evaluation.checked && evaluation.labels[0].querySelector('strong').textContent==='Check faculty evaluation'
    && checkedBefore.every(input=>input.checked) && inputs.every(input=>!input.disabled);
 })()`),'Selecting evaluation access changed other selections or disabled the permission checkboxes.');
 await evaluate(`[...document.querySelectorAll('#officer-permission-form input[name^="can_"]')]
  .filter(input=>!input.checked).forEach(input=>input.click())`);
 const before=requests.length;await evaluate('document.getElementById("officer-permission-form").requestSubmit()');await until('document.getElementById("officer-notice")&&!document.getElementById("officer-notice").hidden');
 const saved=requests.slice(before).find(r=>r.action==='officer_save');
 const savedPermissions=Object.entries(saved||{}).filter(([key])=>key.startsWith('can_'));
 check(saved?.student_id==='98765'&&savedPermissions.length===9&&savedPermissions.every(([,value])=>value==='1'),
  'Saving every checkbox did not submit the complete set of permissions.');
 await evaluate('document.querySelector("[data-officer-revoke]").click()');await until('document.getElementById("officer-notice")?.textContent.includes("revoked")');
 check(requests.at(-1).action==='officer_revoke'&&requests.at(-1).revision==='1','Revoke did not use the current assignment revision.');
 await call('Page.navigate',{url:`http://localhost/synk/tmp/${path.basename(route)}?qa=${token}&scenario=officers_manage_events`},session);await until('document.getElementById("management-catalog")&&document.readyState==="complete"');
 check(await evaluate('!document.getElementById("management-add").disabled&&document.querySelector("[data-edit]")&&!document.querySelector(".management-nav a[href*=contributions]")&&!document.querySelector(".management-nav a[href*=officers]")'),'Event manager lacks catalog controls or inherited other navigation.');
 await evaluate('document.querySelector("[data-attendance-mode=manage]").click()');await until('document.getElementById("attendance-status").textContent==="Open"');
 check(await evaluate('!document.querySelector(".management-attendance-close").hidden&&document.getElementById("attendance-camera-start").disabled&&document.getElementById("attendance-code-submit").disabled'),'Event manager cannot manage attendance or scanning was implicitly enabled.');
 await evaluate('document.getElementById("attendance-confirm").click();document.getElementById("attendance-state-change").click()');await until('document.getElementById("attendance-status").textContent==="Closed"');
 await evaluate('document.getElementById("attendance-confirm").click();document.getElementById("attendance-state-change").click()');await until('document.getElementById("attendance-status").textContent==="Open"');
 check(requests.some(r=>r.action==='attendance_open')&&requests.some(r=>r.action==='attendance_close'&&r.confirm==='1')&&requests.some(r=>r.action==='attendance_reopen'&&r.confirm==='1'),'Event manager lifecycle controls did not send their permitted operations.');
 await call('Fetch.enable',{patterns:[{urlPattern:'*query_management.php*'},{urlPattern:'*/management/students.php*',resourceType:'Fetch'}]},session);
 await call('Page.navigate',{url:`http://localhost/synk/tmp/${path.basename(route)}?qa=${token}&scenario=officers_evaluation_students`},session);
 await until('document.querySelector(".management-evaluation-table")&&document.readyState==="complete"');
 check(await evaluate(`(() => {
  const links=[...document.querySelectorAll('.management-nav a,#management-mobile-nav a')];
  const table=document.querySelector('.management-evaluation-table');
  return links.length===2 && links.every(a=>a.getAttribute('href').startsWith('students.php?')) &&
   table.querySelectorAll('thead th').length===2 && table.querySelector('[data-evaluation-status="SUBMITTED"]') &&
   table.querySelector('[data-evaluation-status="PENDING"]') &&
   !document.querySelector('#management-more-toggle,#management-term-settings,.management-financial-open,[data-exempt-open]');
 })()`),'The checker must see only Students with identity and submission status on desktop and mobile.');
 for(const width of[1440,390,320]){
  await resize(width);
  check(await evaluate(`document.documentElement.scrollWidth<=innerWidth && (()=>{
   const region=document.querySelector('.management-evaluation-table').parentElement;
   return region.scrollWidth<=region.clientWidth+1;
  })()`),'The evaluation directory overflows '+width+'px.');
 }
 await evaluate(`window.checkerSearch=document.getElementById('student-search');checkerSearch.value='';checkerSearch.focus()`);
 await call('Input.insertText',{text:'-17'},session);
 await until(`new URLSearchParams(location.search).get('search')==='-17'`);
 check(await evaluate(`document.activeElement===window.checkerSearch && document.querySelectorAll('.management-evaluation-table tbody tr').length===1 &&
  document.querySelector('.dean-student-id').textContent.endsWith('-17') && document.querySelector('[data-evaluation-status]').textContent==='Not submitted'`),
  'The limited directory could not search by ID in place or report an unsubmitted evaluation.');
 check(errors.length===0,'Browser errors: '+errors.join('; '));console.log(`Management Student Officers UI: ${checks} browser checks passed.`);
}
main().catch(e=>{console.error(e.stack);process.exitCode=1;}).finally(async()=>{if(call)try{await call('Browser.close');}catch{}if(ws)ws.close();if(browser&&browser.exitCode===null){browser.kill();await new Promise(r=>browser.once('exit',r));}if(fs.existsSync(route))fs.unlinkSync(route);const resolved=path.resolve(profile);if(resolved.startsWith(path.resolve(root,'.tmp')+path.sep)&&/^officers-browser-[a-f0-9]{16}$/.test(path.basename(resolved))&&fs.existsSync(resolved))fs.rmSync(resolved,{recursive:true,force:true,maxRetries:5,retryDelay:200});});
