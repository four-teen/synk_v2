<?php
// Delegation lifecycle and permissions on real native tables; roll back fixtures.
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
require __DIR__.'/../backend/db.php';require __DIR__.'/../backend/management_officers_helper.php';require __DIR__.'/../backend/management_payment_helper.php';require __DIR__.'/../backend/management_attendance_helper.php';require_once __DIR__.'/../backend/management_violations_helper.php';require __DIR__.'/../backend/student_login_helper.php';
require_once __DIR__.'/../backend/management_permit_handoffs_helper.php';
session_save_path(__DIR__.'/../temp');session_id('officerqa'.bin2hex(random_bytes(12)));session_start();
class OfficerQAConnection extends mysqli{
 public function start():void{parent::begin_transaction();}public function discard():void{parent::rollback();}
 public function begin_transaction($flags=0,$name=null):bool{return $this->query('SAVEPOINT officer_qa');}
 public function commit($flags=0,$name=null):bool{return $this->query('RELEASE SAVEPOINT officer_qa');}
 public function rollback($flags=0,$name=null):bool{$this->query('ROLLBACK TO SAVEPOINT officer_qa');return $this->query('RELEASE SAVEPOINT officer_qa');}
}
$checks=0;$check=static function(bool $ok,string $msg)use(&$checks):void{if(!$ok)throw new RuntimeException($msg);$checks++;};
$reject=static function(callable $fn,string $msg)use($check):void{try{$fn();}catch(DomainException|SynkManagementConflict|OutOfBoundsException $error){$check(true,$msg);return;}$check(false,$msg);};
$tables=['tbl_management_officers','tbl_management_officer_audit','tbl_useraccount','tbl_useraccount_roles','tbl_useraccount_faculty_links','tbl_faculty','tbl_student_management','tbl_student_management_enrolled_subjects','tbl_academic_settings','tbl_management_period_settings','tbl_management_organizations','tbl_management_contributions','tbl_management_events','tbl_management_event_sessions','tbl_management_violations','tbl_management_attendance_events','tbl_management_attendance_roster','tbl_management_attendance_logs','tbl_management_attendance_audit','tbl_management_student_qr_tokens','tbl_management_payments','tbl_management_payment_items','tbl_class_schedule','tbl_faculty_workload_sched'];
$tables[]='tbl_management_student_permits';
$snapshot=static function()use($conn,$tables):string{$rows=[];foreach($tables as$table)$rows[$table]=$conn->query('SELECT * FROM '.$table.' ORDER BY 1')->fetch_all(MYSQLI_ASSOC);return hash('sha256',json_encode($rows));};$before=$snapshot();
$db=new OfficerQAConnection($servername,$username,$password,$dbase);$db->set_charset('utf8mb4');$db->start();
try{
 $insert=static function(string $table,array $row)use($db):int{synk_management_execute($db,'INSERT INTO '.$table.' (`'.implode('`,`',array_keys($row)).'`) VALUES ('.implode(',',array_fill(0,count($row),'?')).')',str_repeat('s',count($row)),array_values($row));return (int)$db->insert_id;};
 $tag='OFFICERQA'.bin2hex(random_bytes(5));$college=$db->query("SELECT p.program_id,c.college_id,c.campus_id FROM tbl_program p JOIN tbl_college c ON c.college_id=p.college_id WHERE p.status='active' AND c.status='active' ORDER BY p.program_id LIMIT 1")->fetch_assoc();
 $org=$insert('tbl_management_organizations',['college_id'=>$college['college_id'],'organization_code'=>$tag,'organization_name'=>$tag]);$scope=['college_id'=>(int)$college['college_id'],'campus_id'=>(int)$college['campus_id'],'organization_id'=>$org,'organization_code'=>$tag,'organization_name'=>$tag];
 $faculty=$insert('tbl_faculty',['first_name'=>'OFFICER QA','last_name'=>$tag,'status'=>'active']);
 $manager=$insert('tbl_useraccount',['username'=>'Faculty manager','email'=>strtolower($tag).'faculty@sksu.edu.ph','password'=>'unused','role'=>'management','status'=>'active','management_college_id'=>$college['college_id'],'management_organization_id'=>$org]);synk_persist_useraccount_roles($db,$manager,['management'],'management');
 $insert('tbl_useraccount_faculty_links',['user_id'=>$manager,'faculty_id'=>$faculty]);
 $session=static function(int $user)use($tag):void{$_SESSION=['user_id'=>$user,'role'=>'management','auth_method'=>'google','username'=>$tag];};$session($manager);
 $period=synk_management_fetch_current_period($db,$scope);$input=static function(array $row=[])use($period):array{return $row+['term'=>$period['key'],'exam_term'=>$period['exam_term'],'current_term'=>$period['key'],'current_exam_term'=>$period['exam_term'],'current_period_version'=>$period['period_version']];};
 $student=$insert('tbl_student_management',['student_number'=>$tag,'first_name'=>'Officer','last_name'=>$tag,'email_address'=>strtolower($tag).'@sksu.edu.ph','source_sheet_name'=>'DEAN MANUAL','program_id'=>$college['program_id'],'ay_id'=>$period['ay_id'],'semester'=>$period['semester']]);
 $other=$insert('tbl_student_management',['student_number'=>$tag.'P','first_name'=>'Payer','last_name'=>$tag,'email_address'=>strtolower($tag).'payer@sksu.edu.ph','source_sheet_name'=>'DEAN MANUAL','program_id'=>$college['program_id'],'ay_id'=>$period['ay_id'],'semester'=>$period['semester']]);
 $grantInput=$input(['student_id'=>(string)$student,'can_view'=>'1','can_attendance'=>'0','can_payments'=>'0','expires_on'=>date('Y-m-d',strtotime('+30 days'))]);
 $reject(static function()use($db,$scope,$grantInput){$grantInput['can_view']='0';synk_management_officer_write($db,$scope,'officer_save',$grantInput);},'An empty permission grant was accepted.');
 $reject(static function()use($db,$scope,$grantInput){$grantInput['expires_on']='2020-01-01';synk_management_officer_write($db,$scope,'officer_save',$grantInput);},'Past expiry was accepted.');
 $reject(static function()use($db,$scope,$grantInput){$grantInput['student_id']='4294967295';synk_management_officer_write($db,$scope,'officer_save',$grantInput);},'Unavailable student was accepted.');
 $results=synk_management_officer_search($db,$scope,$tag);$check(count($results)===2,'Faculty cannot search their current students.');
 synk_management_officer_write($db,$scope,'officer_save',$grantInput);$rows=synk_management_officers_list($db,$scope);$check(count($rows)===1&&$rows[0]['effective_status']==='Active','Grant was not saved as active.');$officer=(int)$rows[0]['user_id'];$revision=(string)$rows[0]['revision'];
 $account=synk_find_useraccount_by_id($db,$officer);$check(synk_management_account_has_access($db,$account),'Delegated school account cannot access Management.');$check(count(synk_student_login_find_directory($db,strtolower($tag).'@sksu.edu.ph'))===1,'Personal Student login changed.');
 synk_management_complete_verified_login($db,['email'=>strtolower($tag).'@sksu.edu.ph','sub'=>'officer-qa-'.$tag,'email_verified'=>true,'name'=>'Officer QA']);$check($_SESSION['role']==='management'&&(int)$_SESSION['user_id']===$officer,'Verified officer Google identity did not enter Management under its own account.');
 $reject(static function()use($db,$tag){synk_management_complete_verified_login($db,['email'=>strtolower($tag).'@sksu.edu.ph','sub'=>'different-identity','email_verified'=>true,'name'=>'Wrong']);},'A different Google identity took over the officer account.');
 $session($officer);$p=synk_management_permissions($db,$scope);$check($p['view']&&!$p['setup']&&!$p['officers']&&!$p['payments']&&!$p['attendance'],'Viewer inherited elevated permissions.');
 foreach(['setup','payments','attendance','officers','manage_contributions','manage_events','manage_violations']as$op)$reject(static function()use($db,$scope,$op){synk_management_require_permission($db,$scope,$op);},'Viewer accessed '.$op);
 $reject(static function()use($db,$scope,$grantInput){synk_management_officer_write($db,$scope,'officer_save',$grantInput);},'Officer created or changed access.');
 $session($manager);$grantInput['revision']=$revision;$grantInput['can_view']='0';$grantInput['can_attendance']='1';$grantInput['can_payments']='1';synk_management_officer_write($db,$scope,'officer_save',$grantInput);
 $session($officer);$check(synk_management_permissions($db,$scope)['payments'],'Permission change did not take effect.');
 $reject(static function()use($db,$scope,$student){synk_management_require_permission($db,$scope,'payments',$student);},'Officer can collect their own payment.');
 $session($manager);$charge=synk_management_catalog_write($db,$scope,'contributions','save',$input(['title'=>$tag,'contribution_date'=>date('Y-m-d'),'amount'=>'100']))['record_id'];
 $event=synk_management_catalog_write($db,$scope,'events','save',$input(['title'=>$tag,'event_date'=>date('Y-m-d'),'absence_fine'=>'10']))['record_id'];
 $opened=synk_management_attendance_write($db,$scope,'attendance_open',$input(['event_id'=>$event]));$qr=synk_management_student_qr($db,$other);
 $session($officer);$reject(static function()use($db,$scope,$input,$event){synk_management_attendance_write($db,$scope,'attendance_close',$input(['event_id'=>$event,'attendance_revision'=>'1','confirm'=>'1']));},'Officer finalized attendance.');
 synk_management_attendance_write($db,$scope,'attendance_scan',$input(['event_id'=>$event,'qr_code'=>$qr]));
 $f=synk_management_student_financial_overview($db,$scope,$period,$other);$paid=synk_management_payment_post($db,$scope,$input(['student_id'=>(string)$other,'allocation_mode'=>'DISTRIBUTE','amount'=>'50','selected'=>'[]','account_version'=>$f['account_version'],'request_key'=>bin2hex(random_bytes(32))]));
 $receipt=synk_management_payment_receipt($db,(int)$paid['payment_id'],null,$scope);$check((int)$receipt['recorded_by']===$officer,'Receipt does not identify the actual student cashier.');
 $session($manager);$actions=array_column(synk_management_officer_audit($db,$scope),'action');$check(in_array('PAYMENT',$actions,true)&&in_array('ATTENDANCE_SCAN',$actions,true)&&in_array('GRANT',$actions,true),'Supervising faculty cannot see officer operations.');
 // Each management permission works by itself and never widens another operation.
 $write=static function(string $kind,string $action,array $data)use($db,$scope):array{return $kind==='violations'?synk_management_violation_write($db,$scope,$action,$data):synk_management_catalog_write($db,$scope,$kind,$action,$data);};
 $get=static function(string $kind,int $id)use($db,$scope):array{return $kind==='violations'?synk_management_violation_get($db,$scope,$id):synk_management_catalog_get($db,$scope,$kind,$id);};
 $siblingOrg=$insert('tbl_management_organizations',['college_id'=>$scope['college_id'],'organization_code'=>$tag.'S','organization_name'=>$tag.' SIBLING']);
 foreach(['contributions','events','violations']as$kind){
  $session($manager);$catalogGrant=$grantInput;foreach(array_keys(synk_management_operation_labels())as$op)$catalogGrant['can_'.$op]='0';$catalogGrant['can_manage_'.$kind]='1';$catalogGrant['revision']=(string)synk_management_officers_list($db,$scope)[0]['revision'];
  synk_management_officer_write($db,$scope,'officer_save',$catalogGrant);
  $session($officer);$p=synk_management_permissions($db,$scope);$check($p['manage_'.$kind]&&!$p['view']&&!$p['attendance']&&!$p['payments']&&!$p['setup']&&!$p['officers'],'Management-only grant inherited extra permissions.');
  synk_management_require_permission($db,$scope,$kind);
  foreach(['setup','officers','attendance','payments','records']as$op)$reject(static function()use($db,$scope,$op){synk_management_require_permission($db,$scope,$op);},$kind.' manager accessed '.$op);
  foreach(['contributions','events','violations']as$otherKind)if($otherKind!==$kind){$reject(static function()use($db,$scope,$otherKind){synk_management_require_permission($db,$scope,$otherKind);},'Management permission exposed another catalog.');$reject(static function()use($write,$otherKind,$input){$write($otherKind,'save',$input([]));},'Management permission authorized another catalog write.');}
  $payload=$input(['title'=>$tag.' CATALOG','violation_type'=>$tag.' CATALOG','contribution_date'=>date('Y-m-d'),'event_date'=>date('Y-m-d'),'amount'=>'15','absence_fine'=>'5','confirm'=>'1']);
  $id=$write($kind,'save',$payload)['record_id'];$record=$get($kind,$id);
  $check(($record['title'] ?? $record['violation_type'])===strtoupper($tag.' CATALOG'),'Officer could not add '.$kind);
  $payload['record_id']=(string)$id;$payload['version']=$record['version'];$payload['title']=$payload['violation_type']=$tag.' UPDATED';$write($kind,'save',$payload);$record=$get($kind,$id);
  $check(($record['title'] ?? $record['violation_type'])===strtoupper($tag.' UPDATED'),'Officer could not edit '.$kind);
  $reject(static function()use($write,$kind,$payload){$write($kind,'delete',$payload);},'Stale officer write was accepted.');$payload['version']=$record['version'];
  $foreignId=$insert('tbl_management_'.$kind,['college_id'=>$scope['college_id'],'organization_id'=>$siblingOrg,'ay_id'=>$period['ay_id'],'semester'=>$period['semester']]+($kind==='violations'?['violation_type'=>$tag,'amount'=>'1']:['title'=>$tag,($kind==='events'?'event_date':'contribution_date')=>date('Y-m-d'),'exam_term'=>$period['exam_term']]+($kind==='contributions'?['amount'=>'1']:[])));
  $reject(static function()use($write,$kind,$payload,$foreignId){$payload['record_id']=(string)$foreignId;$write($kind,'delete',$payload);},'Officer changed a sibling organization record.');
  if($kind==='events'){
   $ceremony=$write('flag_raising','save',$input(['title'=>$tag.' CEREMONY','event_date'=>date('Y-m-d')]))['record_id'];
   $ceremonyDelete=$input(['record_id'=>$ceremony,'version'=>$get('flag_raising',$ceremony)['version'],'confirm'=>'1']);
   $reject(static function()use($write,$ceremonyDelete){$write('flag_raising','delete',$ceremonyDelete);},'A student event manager could delete a ceremony.');
   $opened=synk_management_attendance_write($db,$scope,'attendance_open',$input(['event_id'=>$id]));
   $check($opened['attendance']['attendance_status']==='OPEN','Event manager cannot open attendance.');
   $reject(static function()use($db,$scope,$input,$id,$qr){synk_management_attendance_write($db,$scope,'attendance_scan',$input(['event_id'=>$id,'qr_code'=>$qr]));},'Event management implicitly enabled scanning.');
   $closed=synk_management_attendance_write($db,$scope,'attendance_close',$input(['event_id'=>$id,'attendance_revision'=>$opened['attendance']['revision'],'confirm'=>'1']));
   $reopened=synk_management_attendance_write($db,$scope,'attendance_reopen',$input(['event_id'=>$id,'attendance_revision'=>$closed['attendance']['revision'],'confirm'=>'1']));
   $check($reopened['attendance']['attendance_status']==='OPEN','Event manager cannot close/reopen attendance.');
   $payload['version']=$get($kind,$id)['version'];$reject(static function()use($write,$kind,$payload){$write($kind,'delete',$payload);},'Officer deleted an event with attendance.');
   unset($payload['record_id'],$payload['version']);$payload['title']=$tag.' DELETE';$id=$write($kind,'save',$payload)['record_id'];$payload['record_id']=(string)$id;
  }
  $payload['version']=$get($kind,$id)['version'];$write($kind,'delete',$payload);
  $reject(static function()use($get,$kind,$id){$get($kind,$id);},'Officer deletion retained '.$kind);
  if($kind==='contributions'){$paidPayload=$payload;$paidPayload['record_id']=(string)$charge;$paidPayload['version']=$get($kind,$charge)['version'];$reject(static function()use($write,$kind,$paidPayload){$write($kind,'delete',$paidPayload);},'Officer deleted a paid charge.');}
 }
 $session($manager);$actions=array_column(synk_management_officer_audit($db,$scope),'action');foreach(['CATALOG_ADD','CATALOG_UPDATE','CATALOG_DELETE','ATTENDANCE_OPEN','ATTENDANCE_CLOSE','ATTENDANCE_REOPEN']as$op)$check(in_array($op,$actions,true),'Missing supervising faculty audit: '.$op);
 $permitGrant=$grantInput;
 foreach(array_keys(synk_management_operation_labels()) as $op) $permitGrant['can_'.$op]='0';
 $permitGrant['can_manage_permits']='1';
 $permitGrant['revision']=(string)synk_management_officers_list($db,$scope)[0]['revision'];
 synk_management_officer_write($db,$scope,'officer_save',$permitGrant);
 $session($officer);
 $permitSearch=synk_management_permit_search($db,$scope,$period,['search'=>$tag.'P']);
 $check(count($permitSearch['rows'])===1 && $permitSearch['rows'][0]['student_id']===$other
     && !synk_management_operation_allowed(synk_management_permissions($db,$scope),'student_permits'),
     'The permit-only grant cannot search or also granted access to printing.');
 $permitInput=$input(['student_id'=>(string)$other]);
 $released=synk_management_permit_write($db,$scope,'permit_release',$permitInput);
 $returned=synk_management_permit_write($db,$scope,'permit_return',$permitInput);
 $check($released['permit']['state']==='released' && $returned['permit']['state']==='returned',
     'The delegated account could not release and return a permit.');
 $session($manager);
 $permitAudit=array_column(synk_management_officer_audit($db,$scope),'action');
 $check(in_array('PERMIT_RELEASE',$permitAudit,true) && in_array('PERMIT_RETURN',$permitAudit,true),
     'The permit handoffs were missing from the supervising faculty audit.');
 $grantInput['revision']=(string)synk_management_officers_list($db,$scope)[0]['revision'];synk_management_officer_write($db,$scope,'officer_save',$grantInput);
 $session($officer);foreach(['manage_contributions','manage_events','manage_violations','manage_permits']as$op)$reject(static function()use($db,$scope,$op){synk_management_require_permission($db,$scope,$op);},'Removed permission remained usable in a signed-in session.');$session($manager);
 $rows=synk_management_officers_list($db,$scope);$grantInput['revision']=(string)$rows[0]['revision'];synk_management_officer_write($db,$scope,'officer_revoke',$grantInput);
 $check(!synk_management_account_has_access($db,synk_find_useraccount_by_id($db,$officer)),'Revoked account remains authorized.');$session($officer);$reject(static function()use($db,$scope){synk_management_require_permission($db,$scope,'payments');},'Existing revoked session still has access.');
 $session($manager);$grantInput['revision']=(string)((int)$grantInput['revision']+1);synk_management_officer_write($db,$scope,'officer_save',$grantInput);
 $check(synk_management_account_has_access($db,synk_find_useraccount_by_id($db,$officer)),'Renewal did not restore permitted access.');
 $db->query("UPDATE tbl_management_officers SET expires_on='2020-01-01' WHERE user_id=".$officer);$check(!synk_management_account_has_access($db,synk_find_useraccount_by_id($db,$officer)),'Expired grant authorized login.');$db->query("UPDATE tbl_management_officers SET expires_on='".$grantInput['expires_on']."' WHERE user_id=".$officer);
 $db->query("UPDATE tbl_faculty SET status='inactive' WHERE faculty_id=".$faculty);$check(!synk_management_account_has_access($db,synk_find_useraccount_by_id($db,$officer)),'Inactive faculty supervisor left access active.');$db->query("UPDATE tbl_faculty SET status='active' WHERE faculty_id=".$faculty);
 $db->query("UPDATE tbl_useraccount SET status='inactive' WHERE user_id=".$manager);$check(!synk_management_account_has_access($db,synk_find_useraccount_by_id($db,$officer)),'Inactive supervisor left access active.');$db->query("UPDATE tbl_useraccount SET status='active' WHERE user_id=".$manager);
 $db->query("UPDATE tbl_student_management SET email_address='changed@sksu.edu.ph' WHERE student_id=".$student);$check(!synk_management_account_has_access($db,synk_find_useraccount_by_id($db,$officer)),'Directory identity change did not stop access.');$db->query("UPDATE tbl_student_management SET email_address='".strtolower($tag)."@sksu.edu.ph' WHERE student_id=".$student);
 $db->query('UPDATE tbl_management_officers SET semester=IF(semester=1,2,1) WHERE user_id='.$officer);$check(!synk_management_account_has_access($db,synk_find_useraccount_by_id($db,$officer)),'Previous semester grant remains active.');$db->query('UPDATE tbl_management_officers SET semester='.$period['semester'].' WHERE user_id='.$officer);
 $second=$insert('tbl_useraccount',['username'=>'Second faculty','email'=>strtolower($tag).'second@sksu.edu.ph','password'=>'unused','role'=>'management','status'=>'active','management_college_id'=>$college['college_id'],'management_organization_id'=>$org]);synk_persist_useraccount_roles($db,$second,['management'],'management');$secondFaculty=$insert('tbl_faculty',['first_name'=>'Second','last_name'=>$tag,'status'=>'active']);$insert('tbl_useraccount_faculty_links',['user_id'=>$second,'faculty_id'=>$secondFaculty]);
 $session($second);
 $shared=synk_management_officers_list($db,$scope);
 $check(count($shared)===1 && (int)$shared[0]['student_id']===$student && $shared[0]['supervisor_name']==='Faculty manager'
     && !$shared[0]['can_manage_access'],'A supervisor cannot see their colleague’s officer in the same organization.');
 $reject(static function()use($db,$scope,$grantInput){synk_management_officer_write($db,$scope,'officer_save',$grantInput);},'A colleague could change another supervisor’s authorization.');
 $reject(static function()use($db,$scope,$grantInput){synk_management_officer_write($db,$scope,'officer_revoke',$grantInput);},'A colleague could revoke another supervisor’s authorization.');
 $peerStudent=$insert('tbl_student_management',['student_number'=>$tag.'S','first_name'=>'Peer','last_name'=>$tag,
     'email_address'=>strtolower($tag).'peer@sksu.edu.ph','source_sheet_name'=>'DEAN MANUAL',
     'program_id'=>$college['program_id'],'ay_id'=>$period['ay_id'],'semester'=>$period['semester']]);
 $grantStudent=static function(int $id)use($grantInput): array {
     return ['student_id'=>(string)$id]+array_diff_key($grantInput,['revision'=>true]);
 };
 synk_management_officer_write($db,$scope,'officer_save',$grantStudent($peerStudent));
 $secondRows=array_column(synk_management_officers_list($db,$scope),'can_manage_access','student_id');
 $session($manager);
 $managerRows=array_column(synk_management_officers_list($db,$scope),'can_manage_access','student_id');
 $check(count($secondRows)===2 && count($managerRows)===2 && $secondRows[$student]===false && $secondRows[$peerStudent]===true
     && $managerRows[$student]===true && $managerRows[$peerStudent]===false,'Both supervisors did not see the same accounts with their respective controls.');

 $outsideScope=array_replace($scope,['organization_id'=>$siblingOrg]);
 $outsideStudent=$insert('tbl_student_management',['student_number'=>$tag.'X','first_name'=>'Outside','last_name'=>$tag,
     'email_address'=>strtolower($tag).'outside@sksu.edu.ph','source_sheet_name'=>'DEAN MANUAL',
     'program_id'=>$college['program_id'],'ay_id'=>$period['ay_id'],'semester'=>$period['semester']]);
 synk_management_execute($db,'UPDATE tbl_useraccount SET management_organization_id=? WHERE user_id=?','ii',[$siblingOrg,$second]);
 $session($second);
 synk_management_officer_write($db,$outsideScope,'officer_save',$grantStudent($outsideStudent));
 $outsideRows=synk_management_officers_list($db,$outsideScope);
 $check(count($outsideRows)===1 && (int)$outsideRows[0]['student_id']===$outsideStudent,'The list showed accounts across organizations in the same college.');
 $reject(static function()use($db,$scope){synk_management_officers_list($db,$scope);},'A supervisor listed an organization outside their assignment.');
 $session($manager);
 $insideRows=array_column(synk_management_officers_list($db,$scope),'student_id');
 $check(count($insideRows)===2 && !in_array((string)$outsideStudent,array_map('strval',$insideRows),true),'Another organization’s officer appeared in the list.');
 $session($manager);$existing=$insert('tbl_useraccount',['username'=>'Existing staff','email'=>strtolower($tag).'payer@sksu.edu.ph','password'=>'unused','role'=>'professor','status'=>'active']);$reject(static function()use($db,$scope,$grantInput,$other){$grantInput['student_id']=(string)$other;unset($grantInput['revision']);synk_management_officer_write($db,$scope,'officer_save',$grantInput);},'Existing shared account was taken over.');
 $evaluationStudent=$insert('tbl_student_management',['student_number'=>$tag.'E','first_name'=>'Evaluation','last_name'=>$tag,
     'email_address'=>strtolower($tag).'evaluation@sksu.edu.ph','source_sheet_name'=>'DEAN MANUAL',
     'program_id'=>$college['program_id'],'ay_id'=>$period['ay_id'],'semester'=>$period['semester']]);
 $evaluationInput=$input(['student_id'=>(string)$evaluationStudent,'can_check_evaluations'=>'1','expires_on'=>$grantInput['expires_on']]);
 $additionalFlags=['can_view'=>'1','can_payments'=>'1','can_manage_permits'=>'1'];
 synk_management_officer_write($db,$scope,'officer_save',$evaluationInput+$additionalFlags);
 $grants=array_column(synk_management_officers_list($db,$scope),null,'student_id');
 $evaluationGrant=$grants[$evaluationStudent];
 $check($evaluationGrant['effective_status']==='Active' && (int)$evaluationGrant['can_check_evaluations']===1
     && (int)$grants[$student]['can_check_evaluations']===0
     && synk_management_operation_summary($evaluationGrant,'can_')==='View records, Collect payments, Check faculty evaluation, Release/Return Permits',
     'The combined grant did not retain all selected permissions in the officer summary.');
 $evaluationAccount=(int)$evaluationGrant['user_id'];
 $session($evaluationAccount);
 $permissions=synk_management_require_permission($db,$scope,'check_evaluations');
 foreach (['dashboard','student_directory','student_records','records','payments','manage_permits'] as $operation) {
     $check(synk_management_operation_allowed($permissions,$operation),'The combined grant did not authorize '.$operation.'.');
 }
 $reject(static function()use($db,$scope,$evaluationStudent){synk_management_require_permission($db,$scope,'payments',$evaluationStudent);},
     'A combined grant allowed an officer to collect payments from themselves.');
 $reject(static function()use($db,$scope){synk_management_require_permission($db,$scope,'manage_exemptions');},
     'The combined grant allowed an unselected operation.');
 $session($manager);
 synk_management_officer_write($db,$scope,'officer_save',$evaluationInput+['revision'=>(string)$evaluationGrant['revision']]);
 $stored=synk_management_officer_record($db,$evaluationAccount);
 $check(synk_management_operation_summary($stored,'can_')==='Check faculty evaluation',
     'Editing the grant did not save the remaining selected permission.');
 $session($evaluationAccount);
 $permissions=synk_management_require_permission($db,$scope,'student_directory');
 $check($permissions['check_evaluations'],'The evaluation checker could not access the directory.');
 foreach(['dashboard','records','student_records','student_permits','payments','payment_corrections','exemptions',
     'manage_exemptions','manage_permits','officers','setup','reports','events','contributions','violations','attendance'] as $operation) {
     $reject(static function()use($db,$scope,$operation){synk_management_require_permission($db,$scope,$operation);},
         'The evaluation permission by itself allowed '.$operation.'.');
 }
 $check(count(synk_student_login_find_directory($db,strtolower($tag).'@sksu.edu.ph'))===1,'Delegation modified the student profile.');
}finally{$db->discard();$db->close();if(session_status()===PHP_SESSION_ACTIVE)session_destroy();}
$check($snapshot()===$before,'Officer tests changed real shared profiles, accounts or Management records.');echo 'Management officers: ',$checks,' checks passed; all fixtures rolled back.',PHP_EOL;
