// Actual student PHP page/assets, controlled delivery responses for UI scenarios.
const fs=require('node:fs'),path=require('node:path'),crypto=require('node:crypto'),{spawn}=require('node:child_process');
const root=path.resolve(__dirname,'..'),tag=crypto.randomBytes(10).toString('hex'),token=crypto.randomBytes(24).toString('hex');
const route=path.join(root,'tmp',`student-assessments-${tag}_lms.php`),profile=path.join(root,'.tmp',`student-assessments-${tag}_lms`),pending=new Map(),errors=[],requests=[];
let browser,ws,call,session,config,deadlineConfig,checks=0,conflict=false,deadlineFailure=false;const delay=ms=>new Promise(resolve=>setTimeout(resolve,ms)),clone=value=>JSON.parse(JSON.stringify(value));
let attendanceConfig, attendanceHistoryConfig, attendanceCheckInGate, attendanceCardsGate;
const attendanceWindows=[],attendanceRequests=[];
const attendanceNow=()=>Date.now()+75*60000;
const iso=milliseconds=>new Date(milliseconds).toISOString();
const check=(ok,message)=>{if(!ok)throw Error(message);checks++;};
let serverOffset=0;
const stamp=()=>new Date(Date.now()+serverOffset).toLocaleString('sv-SE',{timeZone:'Asia/Manila'});
const questions=[{question_id:1,question_type:'multiple_choice',prompt:'What is `2 + 2`?',points:2,options:['3','4 <img src=x onerror=alert(1)>']},{question_id:2,question_type:'true_false',prompt:'2 > 3',points:1,options:[]},{question_id:3,question_type:'short_answer',prompt:'Name a language.',points:1,options:[]},{question_id:4,question_type:'essay',prompt:'Explain this code:\n```php\n    echo "<script>test</script>";\n```',points:5,options:[]}];
const records=[{assessment_id:1,grading_period:'midterm',assessment_type:'quiz',title:'Programming quiz',instructions:'Read the code carefully.',topic:'Programming',status:'published',total_points:9,opens_at:null,due_at:null,time_limit_minutes:15,subject_label:'CS 111: Fundamentals of Programming',questions},{assessment_id:2,grading_period:'final',assessment_type:'assignment',title:'Programming project',instructions:'Describe your solution.',topic:'Project',status:'published',total_points:100,opens_at:null,due_at:null,time_limit_minutes:null,subject_label:'CS 111: Fundamentals of Programming',questions:[]}];
const attempts={};
async function evaluate(expression){const r=await call('Runtime.evaluate',{expression,returnByValue:true,awaitPromise:true},session);if(r.exceptionDetails)throw Error(r.exceptionDetails.exception?.description||r.exceptionDetails.text);return r.result.value;}
async function until(expression, attempts=150){for(let i=0;i<attempts;i++){try{if(await evaluate(expression))return;}catch{}await delay(100);}const debug=await evaluate('({ready:document.readyState,list:document.querySelector("#studentAssessmentList")?.textContent,alert:document.querySelector("#swal2-html-container")?.textContent})');throw Error('Browser condition timed out: '+expression+' / '+errors.join(' / ')+' / actions: '+requests.map(r=>r.action).join(',')+' / '+JSON.stringify(debug));}
async function click(selector){await evaluate(`document.querySelector(${JSON.stringify(selector)}).click()`);}
async function fill(selector,value){await evaluate(`(()=>{const n=document.querySelector(${JSON.stringify(selector)});n.value=${JSON.stringify(value)};n.dispatchEvent(new Event('input',{bubbles:true}));})()`);}
async function answer(confirmed=true,nextTitle=null){await until('!!document.querySelector(".swal2-popup:not(.swal2-toast)")');await click(confirmed?'.swal2-confirm':'.swal2-cancel');await until(nextTitle?`document.querySelector(".swal2-popup:not(.swal2-toast) .swal2-title")?.textContent===${JSON.stringify(nextTitle)}`:'!document.querySelector(".swal2-popup:not(.swal2-toast)") && !synkLmsFeedback.isPending()');}
function resultFor(record,attempt){return ['submitted','expired'].includes(attempt?.status)?(record.assessment_type==='assignment'?{correct_count:0,mistake_count:0,pending_review_count:1,checked_count:0}:{correct_count:2,mistake_count:1,pending_review_count:1,checked_count:3}):null;}
function api(request){
 requests.push(request);check(request.csrf_token===(request.action==='deadlines'?deadlineConfig.csrf_token:config.csrf_token),'Student requests include the session CSRF token.');
 if(request.action==='deadlines'){
  if(deadlineFailure)return {ok:false,status:503,message:'Temporarily unavailable.'};
  return {ok:true,deadlines:[1,5,6,2,7].map(id=>{
   const row=records.find(item=>item.assessment_id===id),done=attempts[id]?.status==='submitted',today=[1,6,7].includes(id);
   return {assessment_id:id,title:id===1?'Programming quiz <img src=x onerror=alert(1)>':row.title,subject_label:row.subject_label,deadline_at:stamp().slice(0,10)+' 23:59:59',deadline_label:'Nov 17, 2026 at 11:59 PM PHT',is_complete:done,is_today:today,status_label:done?'Submitted':id===6?'Time ended':id===5?'Overdue':'Not submitted',notice_label:done?'Completed':today?'Due today':id===5?'Deadline passed':'Due'};
  })};
 }
 const payload=request.payload||{},record=records.find(row=>row.assessment_id===payload.assessment_id);
 if(request.action==='list')return {ok:true,server_time:stamp(),assessments:records.map(({questions,...row})=>({...row,attempt_status:attempts[row.assessment_id]?.status||null,result:resultFor(row,attempts[row.assessment_id])}))};
 if(request.action==='start'&&!attempts[record.assessment_id])attempts[record.assessment_id]={attempt_id:record.assessment_id,version:1,status:'in_progress',started_at:stamp(),deadline_at:record.time_limit_minutes?new Date(Date.now()+15*60000).toLocaleString('sv-SE',{timeZone:'Asia/Manila'}):null,submitted_at:null,answers:{}};
 const attempt=attempts[record.assessment_id]||null;
 if(request.action==='save'||request.action==='submit'){
  if(conflict){conflict=false;return {ok:false,status:409,message:'Your responses changed in another tab. Reload the assessment to continue.'};}
  check(payload.version===attempt.version,'The student sends the latest attempt revision.');attempt.answers=clone(payload.answers);attempt.version++;
  if(request.action==='submit'){attempt.status='submitted';attempt.submitted_at=stamp();}
 }
 const result=resultFor(record,attempt);
 return {ok:true,server_time:stamp(),assessment:{...clone(record),questions:attempt?clone(record.questions):[]},attempt:clone(attempt),result};
}
function attendanceApi(request){
 attendanceRequests.push(request);
 const history=request.csrf_token===attendanceHistoryConfig.csrf_token;
 check(history||request.csrf_token===attendanceConfig.csrf_token,'Attendance uses its authenticated page token.');
 const now=attendanceNow();
 if(request.action==='check_in'){
  check(Object.keys(request).sort().join(',')==='action,csrf_token,session_id','Check-in sends the session ID without student or term selectors.');
  const session=attendanceWindows.find(row=>row.session_id===request.session_id);
  if(!session||now<session.opens||now>=session.closes)return {ok:false,status:409,message:'The check-in window has closed.'};
  session.checked_in_at??=iso(now);
  return {ok:true,session_id:session.session_id,state:'open',result:'present',checked_in_at:session.checked_in_at,server_time:iso(now)};
 }
 check(request.action===(history?'list':'cards'),'The review and subject cards request the appropriate attendance feed.');
 const sessions=attendanceWindows.map(row=>{
  const state=row.state??(now<row.opens?'scheduled':now<row.closes?'open':'closed');
  return {session_id:row.session_id,title:row.title,state,opens_at:iso(row.opens),closes_at:iso(row.closes),grading_period:'final',
   result:row.result??(row.checked_in_at?'present':state==='closed'?'absent':'pending'),checked_in_at:row.checked_in_at??null};
 });
 const subjects=config.subjects.slice(0,history?2:1).map((subject,index)=>({
  ...subject,title:subject.descriptive_title,instructor:subject.faculty_name,section:'QA-'+(index+1),sessions:index===0?sessions:[]
 }));
 return {ok:true,server_time:iso(now),subjects};
}
async function checkAttendanceReview(){
 const now=attendanceNow();
 const released=Date.parse('2026-11-25T16:05:00Z'), due=Date.parse('2026-11-25T16:35:00Z');
 attendanceWindows.splice(0,attendanceWindows.length,
  {session_id:206,title:'Live check-in',opens:now-60000,closes:now+120000},
  {session_id:201,title:'Recorded attendance',opens:released,closes:due,state:'closed',checked_in_at:iso(released+300000)},
  {session_id:202,title:'Missed attendance',opens:now-3600000,closes:now-80000},
  {session_id:203,title:'Next class',opens:now+300000,closes:now+600000},
  {session_id:204,title:'Cancelled class',opens:now-3600000,closes:now-80000,state:'cancelled',result:'cancelled',checked_in_at:iso(now-180000)},
  {session_id:205,title:'Before enrollment',opens:now-3600000,closes:now-80000,result:'not_eligible'}
 );
 const subjectKey=config.subjects[0].subject_key;
 const subjectValue=`document.querySelector('#studentOaSubject').value`;
 const totals=`[...document.querySelectorAll('.student-oa-subject:first-child [data-attendance-count]')].map(node=>Number(node.textContent)).join(',')`;
 await call('Page.navigate',{url:'http://localhost/synk/student/online_attendance_lms.php#'+encodeURIComponent(subjectKey)+','},session);
 await until('!!document.querySelector("[data-student-oa-checkin]")');
 check(await evaluate(`${subjectValue}===${JSON.stringify(subjectKey)} && document.querySelectorAll('.student-oa-subject').length===1`),
  'The subject link opens the matching attendance review even with a trailing comma.');
 check(await evaluate(`${totals}==='1,1,2'`),
  'Attendance totals reflect only the student’s present and absent results.');
 check(await evaluate(`(() => {
   const row = document.querySelector('.student-oa-pill[data-state=present]').closest('li');
   const fields = [...row.querySelectorAll('.student-oa-window div')];
   return fields.map(field => field.querySelector('dt').textContent).join('|') === 'Attendance Released|Due Date'
     && fields[0].querySelector('time').dateTime === ${JSON.stringify(iso(released))}
     && fields[1].querySelector('time').dateTime === ${JSON.stringify(iso(due))}
     && fields[0].textContent.includes('Nov 26, 2026') && fields[0].textContent.includes('12:05 AM PHT')
     && fields[1].textContent.includes('12:35 AM PHT') && row.textContent.includes('Checked in');
  })()`),'The date labels match the opening and closing timestamps, including across Philippine midnight.');
 for(const width of [1440,390,320]){
  await call('Emulation.setDeviceMetricsOverride',{width,height:1000,deviceScaleFactor:1,mobile:width<600},session);
  check(await evaluate(`(() => {
    const card = document.querySelector('.student-oa-subject');
    const header = card.querySelector('header');
    const title = header.querySelector('h2').getBoundingClientRect();
    const totals = header.querySelector('dl').getBoundingClientRect();
    const button = card.querySelector('[data-student-oa-checkin]');
    const style = getComputedStyle(button);
    const dueDates = [...card.querySelectorAll('.student-oa-window div:nth-child(2) dt')]
      .map(label => label.getBoundingClientRect().left);
    return getComputedStyle(card).borderRadius === '0px'
      && getComputedStyle(header).backgroundColor !== getComputedStyle(card).backgroundColor
      && (innerWidth > 575 ? totals.left >= title.right : totals.top >= title.bottom)
      && dueDates.every(left => Math.abs(left - dueDates[0]) < 1)
      && document.documentElement.scrollWidth <= innerWidth && button.getBoundingClientRect().height >= 44
      && style.animationName === 'student-attendance-pulse' && style.animationIterationCount === 'infinite'
      && style.textDecorationLine === 'none' && !button.querySelector('i');
   })()`), 'Review cards fit '+width+'px with visible totals and a continuous, unadorned check-in button.');
  if(width!==320){
   const shot=await call('Page.captureScreenshot',{format:'png',captureBeyondViewport:false},session);
   fs.writeFileSync(path.join(root,'.tmp',`student-online-attendance-review-${width}_lms.png`),Buffer.from(shot.data,'base64'));
  }
 }
 await call('Emulation.setEmulatedMedia',{features:[{name:'prefers-reduced-motion',value:'reduce'}]},session);
 check(await evaluate('getComputedStyle(document.querySelector("[data-student-oa-checkin]")).animationName==="none"'),
  'Attendance review also respects reduced motion.');
 await call('Emulation.setEmulatedMedia',{features:[]},session);
 await evaluate(`${subjectValue}='';document.querySelector('#studentOaSubject').dispatchEvent(new Event('change'))`);
 check(await evaluate(`document.querySelectorAll('.student-oa-subject').length===2
   && [...document.querySelectorAll('.student-oa-subject:nth-child(2) [data-attendance-count]')].every(node=>node.textContent==='0')`),
  'Each subject has its own totals, including zero for an empty record.');
 await click('[data-student-oa-checkin="206"]');
 await until(`${totals}==='2,1,3' && !document.querySelector('[data-student-oa-checkin="206"]')`);
 check(await evaluate(`document.querySelector('#studentOaNotice').textContent.includes('Check-in recorded')`)
   && attendanceRequests.some(row=>row.action==='check_in'&&row.session_id===206&&row.csrf_token===attendanceHistoryConfig.csrf_token),
  'A confirmed check-in updates the review totals, shows its receipt, and removes the live button.');
}
async function main(){
 const phpPath=path.join(root,'tests/fixtures/student-assessment-request_lms.php').replaceAll('\\','/');fs.writeFileSync(route,`<?php define('SYNK_PROFESSOR_LMS_QA','${token}');require '${phpPath}';`);
 const response=await fetch(`http://localhost/synk/tmp/${path.basename(route)}?qa=${token}`),html=await response.text();
 check(response.status===200&&!/Fatal error|Parse error|xdebug-error/.test(html),'The actual student assessments page renders without PHP errors: '+response.status+' / '+html.replace(/<[^>]*>/g,' ').slice(-2200));
 check(response.headers.get('x-qa-core-unchanged')==='yes','Rendering the actual page must roll back all student and core fixtures.');
 const match=html.match(/<script id="studentAssessmentConfig" type="application\/json">(.*?)<\/script>/s);if(!match)throw Error('Missing student assessment configuration.');config=JSON.parse(match[1]);
 const attendanceMatch=html.match(/<script id="studentAttendanceCardConfig" type="application\/json">(.*?)<\/script>/s);
 if(!attendanceMatch)throw Error('Missing student attendance configuration.');
 attendanceConfig=JSON.parse(attendanceMatch[1]);
 check(config.subjects.length===2,'Both enrolled subjects appear even before any assessments are published.');
 records[0].subject_key=config.subjects[0].subject_key;records[1].subject_key=config.subjects[0].subject_key;
 records.push({...clone(records[0]),assessment_id:3,title:'Other subject quiz',subject_key:config.subjects[1].subject_key});
 records.push({...clone(records[0]),assessment_id:4,title:'Closed quiz',status:'closed'},{...clone(records[0]),assessment_id:5,title:'Overdue quiz',due_at:'2000-01-01 00:00:00'},{...clone(records[0]),assessment_id:6,title:'Expired quiz'},{...clone(records[0]),assessment_id:7,title:'Completed quiz'});
 records.push({...clone(records[0]),assessment_id:8,title:'Upcoming quiz',opens_at:'2099-01-01 08:00:00'});
 attempts[6]={status:'expired'};attempts[7]={status:'submitted'};
 const dashboardResponse=await fetch(`http://localhost/synk/tmp/${path.basename(route)}?qa=${token}&view=dashboard`),dashboardHtml=await dashboardResponse.text();
 deadlineConfig=JSON.parse(dashboardHtml.match(/id="studentDeadlineConfig" type="application\/json">(.*?)<\/script>/s)[1]);
 check(dashboardResponse.status===200&&dashboardResponse.headers.get('x-qa-core-unchanged')==='yes','The announcement dashboard renders without changing core data.');
 const attendanceResponse=await fetch(`http://localhost/synk/tmp/${path.basename(route)}?qa=${token}&view=attendance`);
 const attendanceHtml=await attendanceResponse.text();
 check(attendanceResponse.status===200&&attendanceResponse.headers.get('x-qa-core-unchanged')==='yes',
  'The attendance review renders with transaction-scoped student fixtures.');
 attendanceHistoryConfig=JSON.parse(attendanceHtml.match(/id="studentOnlineAttendanceConfig" type="application\/json">(.*?)<\/script>/s)[1]);
 const tampered=await fetch(`http://localhost/synk/tmp/${path.basename(route)}?qa=${token}&view=tampered`,{redirect:'manual'});
 check(tampered.status===303&&tampered.headers.get('location')==='assessments_lms.php'&&!(await tampered.text()).includes('studentAssessmentConfig'),'Forged student, assessment and term URL selectors redirect to the clean assessment URL before showing any workspace data.');
 const executable=[process.env['ProgramFiles(x86)']+'\\Microsoft\\Edge\\Application\\msedge.exe',process.env.ProgramFiles+'\\Google\\Chrome\\Application\\chrome.exe'].find(fs.existsSync);
 browser=spawn(executable,['--headless=new','--disable-gpu','--disable-extensions','--no-first-run','--no-default-browser-check','--remote-debugging-port=0',`--user-data-dir=${profile}`,'about:blank'],{windowsHide:true,stdio:['ignore','ignore','pipe']});
 const portFile=path.join(profile,'DevToolsActivePort');
 let socket,startupError;
 browser.stderr.resume();
 browser.on('error',error=>{startupError=error;});
 for(let attempt=0;attempt<200&&!socket&&!startupError;attempt++){
  if(fs.existsSync(portFile)){
   const [port,socketPath]=fs.readFileSync(portFile,'utf8').trim().split(/\r?\n/);
   if(Number(port)>0&&socketPath?.startsWith('/devtools/browser/'))socket=`ws://127.0.0.1:${port}${socketPath}`;
  }
  if(!socket)await delay(100);
 }
 if(!socket)throw startupError||Error('Browser startup timed out.');
 ws=new WebSocket(socket);await new Promise((resolve,reject)=>{ws.addEventListener('open',resolve,{once:true});ws.addEventListener('error',reject,{once:true});});
 let sequence=0;call=(method,params={},sessionId)=>new Promise((resolve,reject)=>{const id=++sequence,timer=setTimeout(()=>{pending.delete(id);reject(Error('Browser timeout: '+method));},15000);pending.set(id,{resolve,reject,timer});ws.send(JSON.stringify({id,method,params,...(sessionId?{sessionId}:{})}));});
 ws.addEventListener('message',event=>{
  const m=JSON.parse(event.data);if(pending.has(m.id)){const item=pending.get(m.id);pending.delete(m.id);clearTimeout(item.timer);m.error?item.reject(Error(m.error.message)):item.resolve(m.result);}
  if(m.method==='Runtime.exceptionThrown')errors.push(m.params.exceptionDetails.exception?.description||m.params.exceptionDetails.text);
  if(m.method==='Page.javascriptDialogOpening'){errors.push('Unexpected native dialog: '+m.params.type);call('Page.handleJavaScriptDialog',{accept:true},session).catch(e=>errors.push(e.message));}
  if(m.method==='Fetch.requestPaused')(async()=>{
   const {requestId,request}=m.params;
   const isApi=request.url.includes('assessments_api_lms.php'),isAttendance=request.url.includes('online_attendance_api_lms.php'),isPresence=request.url.includes('student_presence.php');
   const isJson=isApi||isAttendance||isPresence;
   const attendanceRequest=isAttendance?JSON.parse(request.postData):null;
   const data=isApi?api(JSON.parse(request.postData)):isAttendance?attendanceApi(attendanceRequest)
    :isPresence?{status:'ok',seconds_remaining:900}:request.url.includes('/student/index.php')?dashboardHtml
    :request.url.includes('/student/online_attendance_lms.php')?attendanceHtml:html;
   if(attendanceRequest?.action==='check_in' && attendanceCheckInGate) await attendanceCheckInGate;
   if(attendanceRequest?.action==='cards' && attendanceCardsGate && attendanceNow()>=attendanceCardsGate.from) {
    await attendanceCardsGate.response;
   }
   const status=(isApi||isAttendance)?data.status||200:200;
   if(isApi||isAttendance)delete data.status;
   await call('Fetch.fulfillRequest',{requestId,responseCode:status,responseHeaders:[{name:'Content-Type',value:isJson?'application/json':'text/html; charset=utf-8'}],body:Buffer.from(isJson?JSON.stringify(data):data).toString('base64')},session);
  })().catch(e=>errors.push(e.stack));
 });
 const target=await call('Target.createTarget',{url:'about:blank'});session=(await call('Target.attachToTarget',{targetId:target.targetId,flatten:true})).sessionId;
 for(const method of ['Page.enable','Runtime.enable','Network.enable'])await call(method,{},session);
 await call('Emulation.setDeviceMetricsOverride',{width:1440,height:1100,deviceScaleFactor:1,mobile:false},session);
 await call('Fetch.enable',{patterns:[{urlPattern:'http://localhost/synk/student/index.php',resourceType:'Document'},{urlPattern:'http://localhost/synk/student/assessments_lms.php',resourceType:'Document'},{urlPattern:'http://localhost/synk/student/online_attendance_lms.php',resourceType:'Document'},{urlPattern:'http://localhost/synk/student/assessments_api_lms.php'},{urlPattern:'http://localhost/synk/student/online_attendance_api_lms.php'},{urlPattern:'http://localhost/synk/backend/student_presence.php'}]},session);
 await call('Page.navigate',{url:'http://localhost/synk/student/index.php'},session);await until('document.readyState==="complete" && !!document.querySelector("#announcements-title")');
 check(await evaluate('!document.querySelector("[data-subject-card]") && document.querySelector(".student-announcement-panel").textContent.includes("No announcements yet") && document.querySelector(".student-announcement-panel a").getAttribute("href")==="assessments_lms.php"'),'The dashboard uses the former subject area for announcements and links to the moved subjects.');
 await click('#studentDeadlineRefresh');await until('document.querySelectorAll("[data-deadline-assessment]").length===5 && !document.querySelector("#studentDeadlineRefresh").disabled');
 check(await evaluate('(()=>{const pending=document.querySelector("[data-deadline-assessment=\\"1\\"]"),done=document.querySelector("[data-deadline-assessment=\\"7\\"]"),expired=document.querySelector("[data-deadline-assessment=\\"6\\"]");return pending.textContent.includes("Due today")&&getComputedStyle(pending.querySelector(".student-deadline-notice")).color==="rgb(180, 35, 24)"&&done.classList.contains("is-complete")&&getComputedStyle(done.querySelector(".student-deadline-notice")).color==="rgb(20, 115, 62)"&&!expired.classList.contains("is-complete")&&expired.textContent.includes("Time ended")&&!pending.querySelector("img")&&document.querySelector("#studentDeadlinePanel").compareDocumentPosition(document.querySelector(".student-announcement-panel"))===Node.DOCUMENT_POSITION_FOLLOWING;})()'),'Dashboard deadlines appear above announcements, with red due-today notices, green submissions, red expiry and escaped titles.');
 for(const width of[1440,390]){await call('Emulation.setDeviceMetricsOverride',{width,height:1000,deviceScaleFactor:1,mobile:width<600},session);check(await evaluate('document.documentElement.scrollWidth<=innerWidth'),'The announcement dashboard fits '+width+'px.');const shot=await call('Page.captureScreenshot',{format:'png',captureBeyondViewport:false},session);fs.writeFileSync(path.join(root,'.tmp',`student-announcements-${width}_lms.png`),Buffer.from(shot.data,'base64'));}
 await call('Page.navigate',{url:'http://localhost/synk/student/assessments_lms.php'},session);await until('!!document.querySelector("[data-open-subject]") && !document.querySelector("#studentAssessmentRefresh").disabled && [...document.querySelectorAll("[data-subject-count]")].every(node=>!node.textContent.includes("Loading"))');
 for(let attempt=0;attempt<50&&!attendanceRequests.length;attempt++) await delay(100);
 check(attendanceRequests.some(row=>row.action==='cards') && await evaluate(
  'document.querySelectorAll("[data-attendance-history]:not([hidden])").length === 2 && !document.querySelector("[data-attendance-check-in]")'),
 'Both history links are available before the professor schedules attendance.');
 await evaluate('window.qaAttendancePage = document.querySelector("#studentAssessments")');
 attendanceWindows.push({session_id:101,title:'Week 12 <Programming> attendance',opens:attendanceNow()-60000,closes:attendanceNow()+120000});
 await until('!!document.querySelector("[data-attendance-check-in]")',360);
 check(await evaluate('window.qaAttendancePage === document.querySelector("#studentAssessments")'),
 'The background poll finds a session opened after the page loaded without a manual refresh.');
 check(await evaluate(`(() => {
  const button = document.querySelector('[data-attendance-check-in="101"]');
  const history = button.closest('[data-subject-card]').querySelector('a[href^="online_attendance_lms.php#"]');
  return history.getClientRects().length === 0;
 })()`), 'The live check-in replaces Attendance history on its own subject card.');
 check(await evaluate(`(() => {
  const button = document.querySelector('[data-attendance-check-in="101"]');
  const style = getComputedStyle(button);
  const slot = button.closest('.student-attendance-slot');
  return slot.previousElementSibling.matches('[data-open-subject]')
   && slot.querySelector('[data-attendance-history]').hidden
   && button.textContent.includes('Week 12 <Programming> attendance') && !button.querySelector('programming')
   && button.textContent.includes('Attendance open') && button.textContent.includes('PHT')
   && !button.querySelector('i')
   && style.color === 'rgb(23, 99, 62)' && style.animationName === 'student-attendance-pulse'
   && style.animationIterationCount === 'infinite'
   && getComputedStyle(button.querySelector('.student-attendance-action')).textDecorationLine === 'none'
   && document.querySelectorAll('[data-attendance-check-in]').length === 1
   && document.querySelectorAll('[data-subject-card] [data-attendance-history]:not([hidden])').length === 1;
 })()`), 'The green pulse appears in the history slot under View activities, scoped to the correct subject.');
 await call('Emulation.setEmulatedMedia',{features:[{name:'prefers-reduced-motion',value:'reduce'}]},session);
 check(await evaluate('getComputedStyle(document.querySelector("[data-attendance-check-in]")).animationName==="none"'),'The green check-in respects reduced motion.');
 await call('Emulation.setEmulatedMedia',{features:[]},session);
 check(await evaluate('!document.querySelector("#studentSubjectLibrary").hidden && document.querySelector("#studentAssessmentLibrary").hidden && document.querySelectorAll("[data-subject-card]").length===2'),'The assessment workspace opens with one card per enrolled faculty subject.');
 check(await evaluate('(()=>{const card=document.querySelector("[data-subject-card]"),rows=[...card.querySelectorAll(".student-class-summary-row")];return rows.length===3&&card.querySelector("[data-subject-active]").textContent==="2"&&card.querySelector("[data-subject-completed]").textContent==="1"&&card.querySelector("[data-subject-total]").textContent==="7"&&rows[0].getBoundingClientRect().right<=rows[1].getBoundingClientRect().left+1&&rows[1].getBoundingClientRect().right<=rows[2].getBoundingClientRect().left+1&&card.classList.contains("has-pending")&&!card.querySelector(".student-class-details").open;})()'),'Each subject has a compact count strip, highlights active work and keeps class details collapsed.');
 for(const width of[1440,768,390,320]){
  await call('Emulation.setDeviceMetricsOverride',{width,height:1000,deviceScaleFactor:1,mobile:width<600},session);
  check(await evaluate('document.documentElement.scrollWidth<=innerWidth && [...document.querySelectorAll("[data-open-subject]")].every(button=>button.getBoundingClientRect().height>=44)'),'Subject cards and their actions fit '+width+'px.');
  check(await evaluate('document.querySelector("[data-attendance-check-in]").getBoundingClientRect().height>=44'),'The attendance button is large enough to tap at '+width+'px.');
  check(await evaluate('(()=>{const nav=document.querySelector("#layout-navbar").getBoundingClientRect(),page=document.querySelector("#studentAssessments").getBoundingClientRect();return Math.abs(nav.left-page.left)<1&&Math.abs(nav.right-page.right)<1;})()'),'The header aligns with both content edges at '+width+'px.');
  check(await evaluate('(()=>{const title=document.querySelector(".student-subject-title"),code=title.querySelector(".student-class-code"),description=title.querySelector(".student-class-description");return getComputedStyle(code).fontSize===getComputedStyle(description).fontSize&&Math.abs(code.getBoundingClientRect().top-description.getBoundingClientRect().top)<1&&getComputedStyle(document.querySelector(".student-professor-name")).color==="rgb(240, 100, 0)";})()'),'Subject codes and descriptions share one line and size, with vivid orange faculty names at '+width+'px.');
  if(width===1440||width===390){const shot=await call('Page.captureScreenshot',{format:'png',captureBeyondViewport:false},session);fs.writeFileSync(path.join(root,'.tmp',`student-subject-cards-${width}_lms.png`),Buffer.from(shot.data,'base64'));}
 }
 const historySelector=`[data-subject-key="${config.subjects[0].subject_key}"] [data-attendance-history]`;
 const historyLink=`document.querySelector(${JSON.stringify(historySelector)})`;
 const historyVisible=`${historyLink}.getClientRects().length > 0`;
 let confirmCheckIn;
 attendanceCheckInGate = new Promise(resolve => { confirmCheckIn = resolve; });
 await evaluate(`(() => {
  const selector = '[data-attendance-check-in="101"]';
  document.querySelector(selector).focus();
  document.querySelector(selector).click();
  document.querySelector(selector).click();
 })()`);
 await until(`document.querySelector('[data-attendance-check-in="101"]')?.textContent.includes('Submitting')`);
 check(await evaluate(`!(${historyVisible})`), 'Attendance history stays hidden while check-in is being confirmed.');
 attendanceCheckInGate = null;
 confirmCheckIn();
 await until(`${historyVisible} && document.querySelector('.swal2-toast')?.textContent.includes('Attendance check-in recorded.')`);
 check(await evaluate(`document.activeElement === ${historyLink} && !document.querySelector('[data-attendance-check-in="101"]')`)
  && attendanceRequests.filter(row=>row.action==='check_in').length===1,
 'A confirmed check-in restores and focuses Attendance history, with confirmation and a single write despite repeated clicks.');
 const next=attendanceNow();
 attendanceWindows[0].closes=next-1000;
 attendanceWindows.push({session_id:102,title:'Second check-in',opens:next+2300,closes:next+6100},
  {session_id:103,title:'Third check-in',opens:next+9500,closes:next+120000});
 let resumeCards;
 attendanceCardsGate = {from:next+1800,response:new Promise(resolve => { resumeCards = resolve; })};
 await click('#studentAssessmentRefresh');
 await until('!document.querySelector("#studentAssessmentRefresh").disabled');
 check(await evaluate(`${historyVisible} && !document.querySelector('[data-attendance-check-in]')`),
 'Attendance history remains available while the next window is scheduled.');
 await evaluate(`${historyLink}.focus()`);
 await until(`!!document.querySelector('[data-attendance-check-in="102"].student-attendance-live')`);
 check(await evaluate(`!(${historyVisible}) && document.activeElement.dataset.attendanceCheckIn === '102'`),
 'At the cached opening time, the check-in automatically takes the history slot and keeps keyboard focus even while a refresh is pending.');
 await until(`${historyVisible} && !document.querySelector('[data-attendance-check-in]')`);
 check(await evaluate(`window.qaAttendancePage === document.querySelector('#studentAssessments') && document.activeElement === ${historyLink}`)
  && attendanceRequests.every(row=>row.action!=='check_in'||row.session_id!==102),
 'At expiry, a missed session restores the focused history link without reloading or sending a check-in.');
 attendanceCardsGate = null;
 resumeCards();
 await delay(250);
 check(await evaluate(`${historyVisible} && !document.querySelector('[data-attendance-check-in="102"]')`),
 'A delayed feed describing the previous open window cannot bring back an expired check-in.');
 await call('Emulation.setDeviceMetricsOverride',{width:390,height:1000,deviceScaleFactor:1,mobile:true},session);
 const expiredShot = await call('Page.captureScreenshot',{format:'png',captureBeyondViewport:false},session);
 fs.writeFileSync(path.join(root,'.tmp','student-attendance-history-restored_lms.png'),Buffer.from(expiredShot.data,'base64'));
 await until(`!!document.querySelector('[data-attendance-check-in="103"].student-attendance-live')`);
 check(await evaluate(`window.qaAttendancePage === document.querySelector('#studentAssessments') && !(${historyVisible})`),
 'The next window replaces Attendance history automatically on the same page.');
 await click('[data-open-subject="'+config.subjects[0].subject_key+'"]');
 await until(`!!document.querySelector('#studentAttendanceSubject [data-attendance-check-in="103"]')`);
 await click('#studentAttendanceSubject [data-attendance-check-in="103"]');
 await until(`document.querySelector('#studentAttendanceSubject .is-submitted')?.textContent.includes('Submitted')`);
 await click('#studentSubjectBack');
 check(await evaluate(`${historyVisible} && !document.querySelector('[data-attendance-card] [data-attendance-check-in="103"]')`),
 'Check-in from inside the subject also restores Attendance history on the overview card.');
 await fill('#subject-search','no matching subject');check(await evaluate('!document.querySelector("#subject-search-empty").hidden && !document.querySelector("[data-subject-card]:not([hidden])")'),'Subject search explains an empty result.');await click('#subject-search-clear');
 await click('[data-open-subject="'+config.subjects[1].subject_key+'"]');
 check(await evaluate('document.querySelector("[data-student-period-count=midterm]").textContent==="1" && document.querySelector("[data-student-period-unit=midterm]").textContent==="activity" && document.querySelector("[data-student-period-count=final]").textContent==="0"'),'Period counts include only the selected subject and use singular labels for one activity.');
 await click('[data-student-period=final]');
 check(await evaluate('document.querySelector("[data-student-period=final]").getAttribute("aria-pressed")==="true" && document.querySelector("#studentAssessmentList").textContent.includes("No Final activities yet") && document.querySelector("[data-student-period-count=midterm]").textContent==="1"'),'An empty period remains selectable, explains the empty list and preserves the other period count.');
 await click('[data-student-period=midterm]');
 check(await evaluate('document.querySelector("#studentAssessmentList").textContent.includes("Other subject quiz") && !document.querySelector("#studentAssessmentList").textContent.includes("Programming quiz")'),'Each subject card opens only that subject and professor\'s assessments.');
 await click('#studentSubjectBack');await click('[data-open-subject="'+config.subjects[0].subject_key+'"]');
 await call('Emulation.setDeviceMetricsOverride',{width:1440,height:1100,deviceScaleFactor:1,mobile:false},session);
 check(await evaluate('document.querySelector("[data-student-period-count=midterm]").textContent==="6" && document.querySelector("[data-student-period-count=final]").textContent==="1"'),'Period totals include all visible activities in each period, including submitted, upcoming and closed work.');
 for(const width of [1920,1440,768,390,320]){
  await call('Emulation.setDeviceMetricsOverride',{width,height:1000,deviceScaleFactor:1,mobile:width<600},session);
  check(await evaluate('document.documentElement.scrollWidth<=innerWidth && [...document.querySelectorAll("[data-student-period]")].every(button=>button.getBoundingClientRect().height>=(innerWidth<768?44:40) && button.scrollWidth<=button.clientWidth)'),'Period buttons and activity counts fit '+width+'px without overflow.');
 }
 await call('Emulation.setDeviceMetricsOverride',{width:1440,height:1100,deviceScaleFactor:1,mobile:false},session);
 check(await evaluate('document.querySelector("#studentAssessmentList").textContent.includes("Programming quiz") && !document.querySelector("#studentAssessmentList").textContent.includes("Programming project")'),'Student assessments are separated by grading period.');
 check(await evaluate('(()=>{const active=document.querySelector("[data-assessment-card=\\"1\\"]"),submitted=document.querySelector("[data-assessment-card=\\"7\\"]"),expired=document.querySelector("[data-assessment-card=\\"6\\"]");return !active.querySelector(".student-list-result")&&submitted.classList.contains("is-submitted")&&expired.classList.contains("is-expired")&&getComputedStyle(submitted).borderColor!==getComputedStyle(active).borderColor&&getComputedStyle(expired).borderColor!==getComputedStyle(submitted).borderColor&&submitted.querySelector(".student-result-correct strong").textContent==="2"&&submitted.querySelector(".student-result-mistakes strong").textContent==="1";})()'),'Assessment cards show aggregate results with distinct submitted and time-ended borders while active cards have no results.');
 await click('[data-open="1"]');await until('!document.querySelector("#studentAssessmentEditor").hidden');
 check(await evaluate('document.querySelector("#studentAssessmentForm").hidden && document.querySelector("#studentAssessmentStatus").textContent.includes("One attempt")'),'The student sees instructions and the one-attempt rule before starting.');
 check(await evaluate('document.querySelector("#studentAssessmentResult").hidden'),'Correct and mistake totals stay hidden before submission.');
 await click('#studentAssessmentStart');await answer(false);check(!attempts[1],'Canceling Start does not create an attempt.');
 await click('#studentAssessmentStart');await answer();await until('!document.querySelector("#studentAssessmentForm").hidden');
 check(await evaluate('document.querySelectorAll(".assessment-preview-question").length===4 && document.querySelector("#studentAssessmentTimer").textContent.includes("Time remaining")'),'Starting opens all question types and the countdown.');
 check(await evaluate('document.querySelector("pre code").textContent.includes("    echo") && !document.querySelector(".assessment-preview-question img,.assessment-preview-question script")'),'Code formatting and option text are escaped in the student form.');
 await click('[data-answer="1"][value="1"]');await click('[data-answer="2"][value="false"]');await fill('#answer3','PHP');await fill('#answer4','My explanation.');
 await click('#studentAssessmentSave');await until('document.querySelector("#studentAssessmentStatus").textContent==="Answers saved."');
 check(attempts[1].answers['1']===1&&attempts[1].answers['2']===false&&attempts[1].answers['3']==='PHP','Answer saving preserves numeric choices, False, and text.');
 const deadline=attempts[1].deadline_at;await click('#studentAssessmentBack');await until('!document.querySelector("#studentAssessmentLibrary").hidden && !document.querySelector("#studentAssessmentRefresh").disabled && !!document.querySelector("[data-open=\\"1\\"]")');await click('[data-open="1"]');await until('!document.querySelector("#studentAssessmentEditor").hidden && !document.querySelector("#studentAssessmentForm").hidden && !document.querySelector("#studentAssessmentRefresh").disabled');
 check(attempts[1].deadline_at===deadline&&await evaluate('document.querySelector("#answer4").value==="My explanation."'),'Reopening restores saved answers and keeps the original deadline.');
 await fill('#answer4','Changed explanation');conflict=true;await click('#studentAssessmentSave');await until('document.querySelector("#swal2-html-container")?.textContent.includes("another tab")');
 check(await evaluate('document.querySelector("#answer4").value==="Changed explanation"'),'A save conflict keeps the locally typed response.');await answer();
 await click('#studentAssessmentSubmit');await answer(false);check(attempts[1].status==='in_progress','Canceling submission keeps the attempt open.');
 await click('#studentAssessmentSubmit');await answer(true,'Submitted');await until('document.querySelector("#studentAssessmentStatus").textContent.includes("Submitted.")');await answer();
 check(attempts[1].status==='submitted'&&await evaluate('[...document.querySelectorAll("#studentAssessmentQuestions input,#studentAssessmentQuestions textarea")].every(n=>n.disabled) && document.querySelector("#studentAssessmentSave").hidden'),'Submitted responses are locked and cannot be edited.');
 check(await evaluate('!document.querySelector("#studentAssessmentResult").hidden && document.querySelector("#studentAssessmentResult .student-result-correct strong").textContent==="2" && document.querySelector("#studentAssessmentResult .student-result-mistakes strong").textContent==="1" && document.querySelector("#studentAssessmentResult .student-result-pending").textContent.includes("Awaiting professor review")'),'Submitted assessments show the server-provided correct, mistake and pending-review totals.');
 check(await evaluate('document.querySelector("[data-subject-active]").textContent==="1"&&document.querySelector("[data-subject-completed]").textContent==="2"&&document.querySelector("[data-subject-total]").textContent==="7"'),'Submitting immediately moves one assessment from needs attention to completed without changing the total.');
 for(const width of[1440,390,320]){await call('Emulation.setDeviceMetricsOverride',{width,height:1000,deviceScaleFactor:1,mobile:width<600},session);await evaluate('document.querySelector("#studentAssessmentResult").scrollIntoView({block:"center",behavior:"instant"})');check(await evaluate('document.documentElement.scrollWidth<=innerWidth && [...document.querySelectorAll("#studentAssessmentResult .student-result-totals>div")].every(node=>node.getBoundingClientRect().width>70)'),'Submitted result totals fit '+width+'px.');if(width!==320){const shot=await call('Page.captureScreenshot',{format:'png',captureBeyondViewport:false},session);fs.writeFileSync(path.join(root,'.tmp',`student-assessment-result-${width}_lms.png`),Buffer.from(shot.data,'base64'));}}
 await click('#studentAssessmentBack');await until('!document.querySelector("#studentAssessmentLibrary").hidden && !document.querySelector("#studentAssessmentRefresh").disabled');
 check(await evaluate('(()=>{const card=document.querySelector("[data-assessment-card=\\"1\\"]");return card.classList.contains("is-submitted")&&card.querySelector(".student-result-correct strong").textContent==="2"&&card.querySelector(".student-result-mistakes strong").textContent==="1"&&card.querySelector("button").textContent==="View results";})()'),'Returning from a submitted assessment shows its totals directly on its list card.');
 for(const width of[1440,390,320]){await call('Emulation.setDeviceMetricsOverride',{width,height:1000,deviceScaleFactor:1,mobile:width<600},session);await evaluate('document.querySelector("[data-assessment-card=\\"1\\"]").scrollIntoView({block:"start",behavior:"instant"})');check(await evaluate('document.documentElement.scrollWidth<=innerWidth && [...document.querySelectorAll(".student-list-result .student-result-totals>div")].every(node=>node.getBoundingClientRect().width>70)'),'Assessment card results fit '+width+'px.');if(width!==320){const shot=await call('Page.captureScreenshot',{format:'png',captureBeyondViewport:false},session);fs.writeFileSync(path.join(root,'.tmp',`student-assessment-list-results-${width}_lms.png`),Buffer.from(shot.data,'base64'));}}
 await click('[data-student-period=final]');await click('[data-open="2"]');await until('!document.querySelector("#studentAssessmentEditor").hidden && !document.querySelector("#studentAssessmentRefresh").disabled');await click('#studentAssessmentStart');await answer();await until('!!document.querySelector("#assignmentResponse")');
 await fill('#assignmentResponse','Written programming project.');
 await call('Emulation.setDeviceMetricsOverride',{width:390,height:844,deviceScaleFactor:1,mobile:true},session);await delay(100);
 check(await evaluate('document.documentElement.scrollWidth<=innerWidth && document.querySelector("#assignmentResponse").getBoundingClientRect().width>240'),'The student assignment response fits mobile.');
 const shot=await call('Page.captureScreenshot',{format:'png',captureBeyondViewport:false},session);fs.writeFileSync(path.join(root,'.tmp','student-assessment-mobile_lms.png'),Buffer.from(shot.data,'base64'));
 await click('#studentAssessmentSubmit');await answer(true,'Submitted');await until('document.querySelector("#studentAssessmentStatus").textContent.includes("Submitted.")');await answer();
 check(attempts[2].answers.assignment_response==='Written programming project.','Assignments submit a written response.');
 check(await evaluate('document.querySelector("#studentAssessmentResult").textContent.includes("professor review") && document.querySelector("#studentAssessmentResult .student-result-mistakes strong").textContent==="0"'),'Written assignments show awaiting review instead of invented mistakes.');
 await click('#studentAssessmentBack');await until('!document.querySelector("#studentAssessmentLibrary").hidden && !document.querySelector("#studentAssessmentRefresh").disabled');await click('#studentSubjectBack');
 check(await evaluate('(()=>{const cards=[...document.querySelectorAll("[data-subject-card]")];return cards[0].querySelector("[data-subject-active]").textContent==="0"&&cards[0].querySelector("[data-subject-completed]").textContent==="3"&&cards[0].querySelector("[data-subject-total]").textContent==="7"&&!cards[0].classList.contains("has-pending")&&cards[1].querySelector("[data-subject-active]").textContent==="1";})()'),'Completing all active work preserves completed and total counters independently for each subject.');
 await click('[data-open-subject="'+config.subjects[0].subject_key+'"]');await click('[data-student-period=midterm]');await click('[data-open="1"]');await until('!document.querySelector("#studentAssessmentEditor").hidden && !document.querySelector("#studentAssessmentRefresh").disabled');
 check(await evaluate('!document.querySelector("#studentAssessmentResult").hidden && document.querySelector("#studentAssessmentResult .student-result-correct strong").textContent==="2"'),'Submitted assessments remain available for reviewing results after the pending badge clears.');
 // Make the server five minutes ahead of the device; opening must follow server time.
 serverOffset=5*60000;
 records.find(row=>row.assessment_id===8).opens_at=new Date(Date.now()+serverOffset+6000).toLocaleString('sv-SE',{timeZone:'Asia/Manila'});
 await click('#studentAssessmentBack');await until('!document.querySelector("#studentAssessmentRefresh").disabled && document.querySelector("[data-assessment-status=\\\"8\\\"]")?.textContent.startsWith("Starts in 00:00:")');
 const countdownBefore=await evaluate('document.querySelector("[data-assessment-status=\\\"8\\\"]").textContent');
 await evaluate('window.qaOpeningCard=document.querySelector("[data-assessment-card=\\\"8\\\"]");document.querySelector("[data-open=\\\"8\\\"]").focus()');
 const requestsBeforeCountdown=requests.length;
 await until('document.querySelector("[data-assessment-status=\\\"8\\\"]").textContent!=='+JSON.stringify(countdownBefore));
 check(await evaluate('document.querySelector("[data-assessment-card=\\\"8\\\"]")===window.qaOpeningCard && document.activeElement.dataset.open==="8"')&&requests.length===requestsBeforeCountdown,'The server-synchronized countdown ticks in place without extra requests or losing keyboard focus.');
 await click('[data-open="8"]');await until('!document.querySelector("#studentAssessmentRefresh").disabled && document.querySelector("#studentAssessmentTitle").textContent==="Upcoming quiz"');
 check(await evaluate('document.querySelector("#studentAssessmentStart").disabled && document.querySelector("#studentAssessmentTimer").textContent.startsWith("Starts in 00:00:")'),'A scheduled assessment shows its opening countdown and keeps Start disabled.');
 const requestsBeforeOpening=requests.length;
 await until('document.querySelector("[data-assessment-status=\\\"8\\\"]").textContent==="Available" && !document.querySelector("#studentAssessmentStart").disabled');
 check(await evaluate('document.querySelector("#studentAssessmentTimer").textContent==="" && document.querySelector("#studentAssessmentStatus").textContent.includes("One attempt") && document.querySelector("[data-subject-active]").textContent==="1"')&&requests.length===requestsBeforeOpening,'At opening time, Available replaces the countdown, Start unlocks and the subject To do count updates automatically.');
 check(await evaluate('document.querySelector("[data-assessment-status=\\\"1\\\"]").textContent==="Submitted" && document.querySelector("[data-assessment-status=\\\"4\\\"]").textContent==="Closed" && document.querySelector("[data-assessment-status=\\\"5\\\"]").textContent==="Deadline passed" && document.querySelector("[data-assessment-status=\\\"6\\\"]").textContent==="Time ended"'),'Opening countdowns preserve submitted, closed, overdue and expired states.');
 await call('Page.navigate',{url:'http://localhost/synk/student/index.php'},session);await until('!!document.querySelector("#studentDeadlineRefresh")');
 await click('#studentDeadlineRefresh');await until('document.querySelector("[data-deadline-assessment=\\\"1\\\"]")?.classList.contains("is-complete")');
 check(await evaluate('document.querySelector("[data-deadline-assessment=\\\"1\\\"]").textContent.includes("Completed")&&document.querySelector("[data-deadline-assessment=\\\"2\\\"]").classList.contains("is-complete")'),'Submitting a quiz or written assignment turns its dashboard deadline green, including work awaiting review.');
 deadlineFailure=true;await click('#studentDeadlineRefresh');await until('document.querySelector("#studentDeadlineError").textContent.includes("could not be refreshed")');
 check(await evaluate('document.querySelectorAll("[data-deadline-assessment]").length===5&&document.querySelector("[data-deadline-assessment=\\\"1\\\"]").classList.contains("is-complete")'),'A refresh failure keeps the last loaded notices and explains the stale data.');
 deadlineFailure=false;await click('#studentDeadlineRefresh');await until('!document.querySelector("#studentDeadlineRefresh").disabled&&!document.querySelector("#studentDeadlineError").textContent');
 await click('[data-deadline-assessment="1"] .student-deadline-title');await until('document.querySelector("#studentAssessmentTitle")?.textContent==="Programming quiz"&&!document.querySelector("#studentAssessmentRefresh").disabled');
 check(await evaluate('location.hash==="#assessment-1"&&!document.querySelector("#studentAssessmentResult").hidden'),'A dashboard deadline opens its authorized assessment directly without starting or resetting an attempt.');
 await checkAttendanceReview();
 check(!errors.length,'No browser errors: '+errors.join('\n'));console.log(`Student LMS assessment browser: ${checks} checks passed.`);
}
main().catch(e=>{console.error(e.stack);process.exitCode=1;}).finally(async()=>{
 if(call&&ws?.readyState===WebSocket.OPEN){try{await call('Browser.close');}catch{}}if(ws)ws.close();if(browser&&browser.exitCode===null){await delay(400);if(browser.exitCode===null)browser.kill();}for(const p of pending.values())clearTimeout(p.timer);if(fs.existsSync(route))fs.unlinkSync(route);
 const resolved=path.resolve(profile),allowed=path.resolve(root,'.tmp')+path.sep;if(!resolved.startsWith(allowed)||path.basename(resolved)!==`student-assessments-${tag}_lms`)throw Error('Unexpected browser profile path.');await fs.promises.rm(resolved,{recursive:true,force:true,maxRetries:10,retryDelay:200});
});
