'use strict';
(()=>{
 const page=document.getElementById('management-officers'),form=document.getElementById('officer-permission-form');if(!page||!form)return;
 const config=JSON.parse(document.getElementById('management-config').textContent),rows=JSON.parse(document.getElementById('management-officer-data').textContent);
 const error=document.getElementById('officer-error'),notice=document.getElementById('officer-notice'),results=document.getElementById('officer-search-results');
 const permissionInputs=[...form.querySelectorAll('input[name^="can_"]')];
 const evaluationOnly=form.elements.can_check_evaluations;
 let busy=false,searchVersion=0;
 const show=(element,text)=>{element.textContent=text;element.hidden=!text;};
 function syncPermissions(){
  for(const input of permissionInputs){
   if(input===evaluationOnly)continue;
   if(evaluationOnly.checked)input.checked=false;
   input.disabled=evaluationOnly.checked;
  }
 }
 evaluationOnly.addEventListener('change',syncPermissions);
 async function request(action,values){const response=await fetch(config.endpoint,{method:'POST',credentials:'same-origin',headers:{Accept:'application/json'},body:new URLSearchParams({action,csrf_token:config.csrf_token,college_id:config.college_id,campus_id:config.campus_id,organization_id:config.organization_id,current_term:config.current_term,current_exam_term:config.current_exam_term,current_period_version:config.current_period_version,...values})});let data;try{data=await response.json();}catch(_){throw Error('The response could not be read. Reload this page and try again.');}if(!response.ok||data.status!=='ok')throw Error(data.message||'Unable to update access.');return data;}
 function select(row){
  if(busy)return;
  form.reset();
  form.elements.student_id.value=row.student_id;
  form.elements.revision.value=row.revision||'';
  document.getElementById('officer-selected-name').textContent=row.first_name+' '+row.last_name;
  document.getElementById('officer-selected-email').textContent=row.email_address||row.email;
  for(const input of permissionInputs)input.checked=Number(row[input.name])===1;
  syncPermissions();
  form.elements.expires_on.value=row.expires_on||'';
  form.hidden=false;
  form.scrollIntoView({block:'nearest',behavior:'smooth'});
  show(error,'');
 }
 document.getElementById('officer-search-form').addEventListener('submit',async event=>{event.preventDefault();const version=++searchVersion;show(error,'');results.textContent='Searching…';try{const data=await request('officer_search',{search:document.getElementById('officer-search').value});if(version!==searchVersion)return;results.replaceChildren();if(!data.students.length)results.textContent='No matching students in your college for the current semester.';for(const row of data.students){const line=document.createElement('div');line.className='management-officer-result';const text=document.createElement('span');text.textContent=row.first_name+' '+row.last_name+' · '+row.student_number+' · '+(row.email_address||'No school email');const button=document.createElement('button');button.type='button';button.className='btn btn-sm btn-outline-primary';button.textContent=row.assigned_elsewhere?'Assigned to another manager':'Select student';button.disabled=row.assigned_elsewhere;button.addEventListener('click',()=>select(rows.find(saved=>String(saved.student_id)===String(row.student_id))||row));line.append(text,button);results.append(line);}}catch(failure){if(version===searchVersion){results.textContent='';show(error,failure.message);}}});
 document.getElementById('officer-cancel').addEventListener('click',()=>{form.hidden=true;form.reset();});
 page.addEventListener('click',async event=>{const edit=event.target.closest('[data-officer-edit]'),revoke=event.target.closest('[data-officer-revoke]');if(edit){select(rows.find(row=>String(row.student_id)===edit.dataset.officerEdit));return;}if(!revoke||busy)return;const row=rows.find(row=>String(row.student_id)===revoke.dataset.officerRevoke);if(!window.confirm('Revoke Management access for '+row.first_name+' '+row.last_name+'? Their personal Student account stays available.'))return;busy=true;revoke.disabled=true;try{await request('officer_revoke',{student_id:row.student_id,revision:row.revision});try{sessionStorage.setItem('management-officer-notice','Student officer access revoked.');}catch(_){}location.reload();}catch(failure){show(error,failure.message);busy=false;revoke.disabled=false;}});
 form.addEventListener('submit',async event=>{
  event.preventDefault();
  if(busy||!form.reportValidity())return;
  busy=true;
  const payload=Object.fromEntries(new FormData(form));
  for(const input of permissionInputs)payload[input.name]=input.checked?'1':'0';
  const controls=form.querySelectorAll('input,button');
  controls.forEach(control=>control.disabled=true);
  show(error,'');
  try{
   const result=await request('officer_save',payload);
   try{sessionStorage.setItem('management-officer-notice',result.message);}catch(_){}
   location.reload();
  }catch(failure){
   show(error,failure.message);
   busy=false;
   controls.forEach(control=>control.disabled=false);
   syncPermissions();
  }
 });
 try{const text=sessionStorage.getItem('management-officer-notice');if(text){show(notice,text);sessionStorage.removeItem('management-officer-notice');}}catch(_){}
})();
