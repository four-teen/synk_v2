<?php
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
require_once __DIR__.'/../backend/db.php';require_once __DIR__.'/../backend/student_assessment_helper_lms.php';require_once __DIR__.'/../backend/professor_class_helper_lms.php';require_once __DIR__.'/fixtures/professor-workload-students-data.php';
$checks=0;$check=static function(bool $ok,string $message)use(&$checks):void{if(!$ok)throw new RuntimeException($message);$checks++;};
$denied=static function(callable $fn,int $code)use($check):void{try{$fn();$check(false,'An invalid delivery request succeeded.');}catch(DomainException $e){$check($e->getCode()===$code,$e->getMessage().' / expected '.$code);}};
$lms=synk_database_connection_lms($conn);$originalSession=$_SESSION??[];
$coreTables='tbl_useraccount,tbl_useraccount_roles,tbl_useraccount_faculty_links,tbl_faculty,tbl_class_schedule,tbl_faculty_workload_sched,tbl_academic_settings,tbl_student_management,tbl_student_management_enrolled_subjects,tbl_student_portal_sessions';
$lmsTables='tbl_lms_assessments,tbl_lms_assessment_questions,tbl_lms_assessment_logs,tbl_lms_assessment_attempts';
$before=$conn->query('CHECKSUM TABLE '.$coreTables)->fetch_all(MYSQLI_ASSOC);$lmsBefore=$lms->query('CHECKSUM TABLE '.$lmsTables)->fetch_all(MYSQLI_ASSOC);
$conn->begin_transaction();$lms->begin_transaction();
try{
    $f=professor_students_fixtures($conn,true);$sid=$f['students']['active'];$actor=$f['user_id'];
    $context=['portal'=>['faculty_id'=>$f['faculty_id']],'class'=>array_replace($f['offerings'][0],['ay_id'=>$f['term']['ay_id'],'semester'=>$f['term']['semester']])];
    $sample=['grading_period'=>'midterm','assessment_type'=>'quiz','title'=>'Published QA quiz','instructions'=>'Answer every item.','time_limit_minutes'=>30,'questions'=>[
        ['question_type'=>'multiple_choice','prompt'=>"What is `2 + 2`?\n```php\necho 2 + 2;\n```",'points'=>2,'options'=>['3','4'],'answer_key'=>1],
        ['question_type'=>'true_false','prompt'=>'2 > 3','points'=>1,'answer_key'=>false],
        ['question_type'=>'short_answer','prompt'=>'Language name','points'=>1,'answer_key'=>['PHP','Hypertext Preprocessor']],
        ['question_type'=>'essay','prompt'=>'Explain your program','points'=>5]
    ]];
    $draft=synk_assessment_save_lms($lms,$context,$sample,$actor);$id=$draft['assessment_id'];
    $participation=static function(int $assessmentId)use($conn,$lms,$context):array {
        $rows=array_column(synk_assessment_list_with_participation_lms($conn,$lms,$context),null,'assessment_id');
        return $rows[$assessmentId];
    };
    $counts=$participation($id);
    $check($counts['answered_count']===0 && $counts['student_count']===3,'Assessment cards use the three actual distinct enrolled students, including legacy membership, rather than the recorded headcount of 260.');
    $check(!isset($counts['answers_json'],$counts['student_id']),'Assessment card counts expose no individual student or answer data.');
    $subjectCards=synk_student_subjects_lms($conn,$sid);
    $check(count($subjectCards)===2,'Enrolled subject cards must be available before publishing.');
    $check(count(synk_student_subjects_lms($conn,$f['students']['inactive']))===1,'Legacy enrollment must still have a subject card.');
    foreach(['foreign','withdrawn','wrong_term']as$key)$check(synk_student_subjects_lms($conn,$f['students'][$key])===[],'Subject cards must exclude foreign, inactive and historical rosters.');
    $check(synk_student_assessment_list_lms($conn,$lms,$sid)===[],'Students must never see private drafts.');
    $denied(static function()use($conn,$lms,$sid,$id){synk_student_assessment_action_lms($conn,$lms,$sid,'detail',['assessment_id'=>$id]);},404);
    $empty=$sample;$empty['questions']=[];$denied(static function()use($lms,$context,$empty,$actor){synk_assessment_publish_lms($lms,$context,$empty,$actor);},422);
    $past=$sample;$past['due_at']='2000-01-01T00:00';$denied(static function()use($lms,$context,$past,$actor){synk_assessment_publish_lms($lms,$context,$past,$actor);},422);
    $published=synk_assessment_publish_lms($lms,$context,array_replace($sample,['assessment_id'=>$id,'version'=>1]),$actor);
    $check($published['status']==='published'&&$published['version']===2,'Publish saves and advances the draft in the same operation.');
    $check(count(synk_student_assessment_list_lms($conn,$lms,$sid))===1,'An enrolled student sees the published assessment.');
    $visible=synk_student_assessment_list_lms($conn,$lms,$sid);
    $check($visible[0]['question_count']===4&&strpos(json_encode($visible),'answer_key')===false&&!isset($visible[0]['questions']),'Assessment cards expose the item count without disclosing questions or answer keys.');
    $check(in_array($visible[0]['subject_key'],array_column($subjectCards,'subject_key'),true),'Published work must map to the enrolled faculty subject card.');
    $check(count(synk_student_assessment_list_lms($conn,$lms,$f['students']['inactive']))===1,'Legacy enrollment matching works for student delivery.');
    foreach(['foreign','withdrawn','wrong_term']as$key){
        $check(synk_student_assessment_list_lms($conn,$lms,$f['students'][$key])===[],'Unenrolled or inactive students must not see the assessment.');
        $denied(static function()use($conn,$lms,$f,$key,$id){synk_student_assessment_action_lms($conn,$lms,$f['students'][$key],'start',['assessment_id'=>$id]);},404);
    }
    $denied(static function()use($lms,$context,$sample,$id,$actor){synk_assessment_save_lms($lms,$context,array_replace($sample,['assessment_id'=>$id,'version'=>1]),$actor);},409);
    $denied(static function()use($lms,$context,$id,$actor){synk_assessment_archive_lms($lms,$context,['assessment_id'=>$id,'version'=>2],$actor);},409);
    $detail=synk_student_assessment_action_lms($conn,$lms,$sid,'detail',['assessment_id'=>$id]);
    $check($detail['attempt']===null&&$detail['assessment']['questions']===[],'Before Start, student detail must not disclose questions.');
    $check($detail['result']===null,'Results must not be disclosed before an attempt.');
    $orders=[];$originalIds=array_column($published['questions'],'question_id');sort($originalIds);
    for($shuffle=0;$shuffle<12;$shuffle++){
        $lms->query('SAVEPOINT random_order');
        $random=synk_student_assessment_action_lms($conn,$lms,$sid,'start',['assessment_id'=>$id]);
        $ids=array_column($random['assessment']['questions'],'question_id');$orders[implode(',',$ids)]=true;sort($ids);
        $check($ids===$originalIds,'Random delivery includes every question exactly once.');
        $lms->query('ROLLBACK TO SAVEPOINT random_order');
    }
    $check(count($orders)>1,'New student attempts must receive randomized question orders.');
    $started=synk_student_assessment_action_lms($conn,$lms,$sid,'start',['assessment_id'=>$id]);$attempt=$started['attempt'];
    $check(count($started['assessment']['questions'])===4&&!strpos(json_encode($started),'answer_key'),'Student attempts include four question types but never answer keys.');
    $check($started['result']===null,'Starting an attempt must not disclose correctness.');
    $check($attempt['deadline_at']>$attempt['started_at'],'The server starts the configured assessment timer.');
    $again=synk_student_assessment_action_lms($conn,$lms,$sid,'start',['assessment_id'=>$id]);
    $check($again['attempt']['attempt_id']===$attempt['attempt_id']&&$again['attempt']['deadline_at']===$attempt['deadline_at'],'A second tab or reload must resume the same attempt without resetting the timer.');
    $check($again['assessment']['questions']===$started['assessment']['questions'],'Reloads must preserve the randomized question order and original choices.');
    $questions=array_column($started['assessment']['questions'],null,'question_type');$answers=[$questions['multiple_choice']['question_id']=>1,$questions['true_false']['question_id']=>false,$questions['short_answer']['question_id']=>"hYpertext \t preprocessor",$questions['essay']['question_id']=>'Literal <script>code</script>'];
    $saved=synk_student_assessment_action_lms($conn,$lms,$sid,'save',['assessment_id'=>$id,'version'=>1,'answers'=>$answers]);
    $check($participation($id)['answered_count']===0,'Saved in-progress answers do not count as submitted student responses.');
    $check($saved['attempt']['version']===2&&$saved['attempt']['answers']===$answers,'Student responses, including False and code-like text, must round-trip.');
    $check($saved['result']===null,'Saving answers must not create a correctness oracle.');
    $listed=synk_student_assessment_list_lms($conn,$lms,$sid);
    $check($listed[0]['deadline_at']===$attempt['deadline_at'],'The dashboard receives the effective attempt timer deadline.');
    $notices=synk_student_assessment_deadline_notices_lms($listed,synk_assessment_now_lms());
    $check(count($notices)===1&&!$notices[0]['is_complete']&&$notices[0]['is_today'],'An in-progress timed assessment gets a pending deadline notice today.');
    $check($listed[0]['result']===null&&strpos(json_encode($listed),'answers')===false&&strpos(json_encode($listed),'answer_key')===false,'The assessment list must withhold correctness and private answer data while an attempt is editable.');
    $denied(static function()use($conn,$lms,$sid,$id,$answers){synk_student_assessment_action_lms($conn,$lms,$sid,'save',['assessment_id'=>$id,'version'=>1,'answers'=>$answers]);},409);
    $denied(static function()use($conn,$lms,$sid,$id){synk_student_assessment_action_lms($conn,$lms,$sid,'save',['assessment_id'=>$id,'version'=>2,'answers'=>[2147483647=>'bad']]);},422);
    $invalid=$answers;$invalid[$questions['true_false']['question_id']]='false';$denied(static function()use($conn,$lms,$sid,$id,$invalid){synk_student_assessment_action_lms($conn,$lms,$sid,'save',['assessment_id'=>$id,'version'=>2,'answers'=>$invalid]);},422);
    $submitted=synk_student_assessment_action_lms($conn,$lms,$sid,'submit',['assessment_id'=>$id,'version'=>2,'answers'=>$answers]);
    $check($submitted['attempt']['status']==='submitted','Submitting locks the saved student responses.');
    $notices=synk_student_assessment_deadline_notices_lms(synk_student_assessment_list_lms($conn,$lms,$sid),synk_assessment_now_lms());
    $check(count($notices)===1&&$notices[0]['is_complete'],'Successful submission turns the original dashboard deadline green.');
    $counts=$participation($id);
    $check($counts['answered_count']===1 && $counts['student_count']===3,'Submitting adds one answered student while preserving the full roster total.');
    $check($submitted['result']===['correct_count'=>3,'mistake_count'=>0,'pending_review_count'=>1,'checked_count'=>3],'Final results must count typed objective answers and normalized short-answer alternatives while leaving essays for review.');
    $check(strpos(json_encode($submitted),'answer_key')===false,'Final results must expose aggregate totals without answer keys.');
    $repeat=synk_student_assessment_action_lms($conn,$lms,$sid,'submit',['assessment_id'=>$id,'version'=>2,'answers'=>[]]);
    $check($repeat['attempt']['answers']===$answers&&$repeat['attempt']['version']===3,'Duplicate submissions must not overwrite or resubmit answers.');
    $check($repeat['result']===$submitted['result'],'Repeated submission must preserve result totals.');
    $check($participation($id)['answered_count']===1,'A repeated submission never counts the same student twice.');
    $lms->query('SAVEPOINT assessment_participation_scope');
    foreach (['foreign','withdrawn','wrong_term','second'] as $excludedStudent) {
        $now=synk_assessment_now_lms();
        synk_assessment_query_lms($lms,"INSERT INTO tbl_lms_assessment_attempts (assessment_id,student_id,status,answers_json,started_at,submitted_at,updated_at) VALUES (?,?,'submitted','{}',?,?,?)",'iisss',[$id,$f['students'][$excludedStudent],$now,$now,$now]);
    }
    $check($participation($id)['answered_count']===1,'Foreign, withdrawn, historical and other-class attempts do not inflate the answered count.');
    $lms->query('ROLLBACK TO SAVEPOINT assessment_participation_scope');
    $reopened=synk_student_assessment_action_lms($conn,$lms,$sid,'detail',['assessment_id'=>$id]);
    $check($reopened['result']===$submitted['result'],'Previously submitted work must retain its results when reopened.');
    $listed=synk_student_assessment_list_lms($conn,$lms,$sid);
    $check($listed[0]['result']===$submitted['result']&&strpos(json_encode($listed),'answers')===false&&strpos(json_encode($listed),'answer_key')===false,'Submitted assessment cards must receive the same aggregate result without saved answers or keys.');
    $mistakesRecord=synk_assessment_publish_lms($lms,$context,$sample,$actor);$mistakesId=$mistakesRecord['assessment_id'];
    $mistakesStart=synk_student_assessment_action_lms($conn,$lms,$sid,'start',['assessment_id'=>$mistakesId]);$mistakesQuestions=array_column($mistakesStart['assessment']['questions'],null,'question_type');
    $mistakes=synk_student_assessment_action_lms($conn,$lms,$sid,'submit',['assessment_id'=>$mistakesId,'version'=>1,'answers'=>[$mistakesQuestions['multiple_choice']['question_id']=>0,$mistakesQuestions['true_false']['question_id']=>true]]);
    $check($mistakes['result']===['correct_count'=>0,'mistake_count'=>3,'pending_review_count'=>1,'checked_count'=>3],'Incorrect choices, incorrect True/False and an unanswered short answer must count as mistakes, not essays.');
    $responses=synk_assessment_submissions_lms($conn,$lms,$context,$id);
    $check(count($responses)===1&&$responses[0]['student_id']===$sid&&$responses[0]['answers']===$answers,'The assigned professor can review the submitted answers.');
    $other=$context;$other['portal']['faculty_id']++;$denied(static function()use($conn,$lms,$other,$id){synk_assessment_submissions_lms($conn,$lms,$other,$id);},404);
    $secondSid=$f['students']['inactive'];synk_student_assessment_action_lms($conn,$lms,$secondSid,'start',['assessment_id'=>$id]);
    synk_assessment_query_lms($lms,"UPDATE tbl_lms_assessment_attempts SET deadline_at='2000-01-01 00:00:00' WHERE assessment_id=? AND student_id=?",'ii',[$id,$secondSid]);
    $expired=synk_student_assessment_action_lms($conn,$lms,$secondSid,'save',['assessment_id'=>$id,'version'=>1,'answers'=>$answers]);
    $check($expired['attempt']['status']==='expired'&&$expired['attempt']['answers']===[],'Late payloads must be rejected while retaining responses saved before the deadline.');
    $check($participation($id)['answered_count']===1,'Expired attempts do not inflate the submitted response count.');
    $check($expired['result']===['correct_count'=>0,'mistake_count'=>3,'pending_review_count'=>1,'checked_count'=>3],'Expired attempts must use only the last saved answers for result totals.');
    $listed=synk_student_assessment_list_lms($conn,$lms,$secondSid);$listed=array_column($listed,null,'assessment_id');
    $check($listed[$id]['result']===$expired['result'],'Expired assessment cards must show results for retained answers.');
    $closed=synk_assessment_close_lms($lms,$context,['assessment_id'=>$id,'version'=>2],$actor);
    $check($closed['status']==='closed','Professors can close published assessments.');
    $check($participation($id)['answered_count']===1,'Closed assessment cards retain their submitted student count.');
    $denied(static function()use($conn,$lms,$f,$id){synk_student_assessment_action_lms($conn,$lms,$f['students']['failed'],'start',['assessment_id'=>$id]);},409);
    $scheduled=$sample;$scheduled['opens_at']='2099-01-01T08:00';$scheduled=synk_assessment_publish_lms($lms,$context,$scheduled,$actor);
    $denied(static function()use($conn,$lms,$sid,$scheduled){synk_student_assessment_action_lms($conn,$lms,$sid,'start',['assessment_id'=>$scheduled['assessment_id']]);},409);
    $assignment=['grading_period'=>'final','assessment_type'=>'assignment','title'=>'Written project','instructions'=>'Describe your solution.','total_points'=>100];
    $assignment=synk_assessment_publish_lms($lms,$context,$assignment,$actor);
    $data=synk_student_assessment_action_lms($conn,$lms,$sid,'start',['assessment_id'=>$assignment['assessment_id']]);
    $data=synk_student_assessment_action_lms($conn,$lms,$sid,'submit',['assessment_id'=>$assignment['assessment_id'],'version'=>1,'answers'=>['assignment_response'=>'0']]);
    $check($data['attempt']['answers']['assignment_response']==='0','Assignments accept written responses including the string zero.');
    $check($participation($assignment['assessment_id'])['answered_count']===1,'Final-period written assignments receive their own submitted student count.');
    $conn->query('SAVEPOINT assessment_empty_roster');
    synk_assessment_query_lms($conn,'UPDATE tbl_student_management_enrolled_subjects SET is_active=0 WHERE faculty_id=?','i',[$f['faculty_id']]);
    $counts=$participation($id);
    $check($counts['answered_count']===0 && $counts['student_count']===0,'An empty current roster displays zero answered out of zero students without counting historical attempts.');
    $conn->query('ROLLBACK TO SAVEPOINT assessment_empty_roster');
    $check($data['result']===['correct_count'=>0,'mistake_count'=>0,'pending_review_count'=>1,'checked_count'=>0],'Assignments must await professor review rather than being marked as mistakes.');
    $listed=array_column(synk_student_assessment_list_lms($conn,$lms,$sid),null,'assessment_id');
    $check($listed[$assignment['assessment_id']]['result']===$data['result'],'Written assignment cards must retain the pending professor review summary.');
    require_once __DIR__.'/../backend/assessment_exam_helper_lms.php';
    $_SESSION['lms_assessment_csrf']=bin2hex(random_bytes(32));
    $bank=$sample;
    $examPrompts=['Which keyword declares a constant?','What is the purpose of a loop?','Calculate the result of 2 + 2.',
        'Which line causes the error?','Which approach is most efficient given the memory limit?','Design a program that meets these requirements.'];
    $bank['questions']=array_map(static function(string $prompt)use($sample):array {
        return array_replace($sample['questions'][0],['prompt'=>$prompt]);
    },array_reverse($examPrompts));
    $source=synk_assessment_save_lms($lms,$context,$bank,$actor);
    $examContext=array_replace_recursive($context,['class'=>['subject_code'=>'CS 111','descriptive_title'=>'Fundamentals of Programming']]);
    $generated=synk_assessment_exam_request_lms($lms,$examContext,'generate_exam',
        ['assessment_id'=>$source['assessment_id'],'grading_period'=>'midterm','item_count'=>6],$actor);
    $generatedId=$generated['assessment_id'];
    $denied(static function()use($conn,$lms,$sid,$generatedId){
        synk_student_assessment_action_lms($conn,$lms,$sid,'start',['assessment_id'=>$generatedId]);
    },404);
    $record=synk_assessment_detail_lms($lms,$context,$generatedId);
    $publishedGenerated=synk_assessment_publish_lms($lms,$context,$record,$actor);
    foreach ([$sid,$secondSid] as $studentId) {
        $taking=synk_student_assessment_action_lms($conn,$lms,$studentId,'start',['assessment_id'=>$generatedId]);
        $items=$taking['assessment']['questions'];
        $check(array_column($items,'prompt')===$examPrompts
            &&array_column($items,'options')===array_column($publishedGenerated['questions'],'options')
            &&strpos(json_encode($taking),'answer_key')===false,
            'Published generated exams preserve printed item and option order and keep keys private.');
    }
    $conn->query('DELETE FROM tbl_faculty_workload_sched WHERE faculty_id='.$f['faculty_id']);
    $check(synk_student_assessment_list_lms($conn,$lms,$sid)===[],'Reassigning the class removes student delivery access immediately.');
}finally{$lms->rollback();$conn->rollback();$_SESSION=$originalSession;}
$after=$conn->query('CHECKSUM TABLE '.$coreTables)->fetch_all(MYSQLI_ASSOC);
$changed=[];foreach($after as $index=>$row)if($row!==$before[$index])$changed[]=$row['Table'];
$check($after===$before,'Core academic, student, account, workload and scheduling data changed: '.implode(', ',$changed));
$check($lms->query('CHECKSUM TABLE '.$lmsTables)->fetch_all(MYSQLI_ASSOC)===$lmsBefore,'Temporary delivery records were not rolled back.');
echo 'LMS assessment delivery: ',$checks,' checks passed. All fixtures rolled back.',PHP_EOL;
