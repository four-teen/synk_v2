<?php
// Exercise the actual JSON endpoint with an isolated QA session. No account records are written.
// Temporary assessment drafts are tagged and removed by exact ID in finally.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
require_once __DIR__.'/../backend/db.php';
require_once __DIR__.'/../backend/assessment_helper_lms.php';
require_once __DIR__.'/../backend/db_lms.php';
$lms=synk_database_connection_lms($conn);$root=dirname(__DIR__);$checks=0;
$check=static function(bool $ok,string $message)use(&$checks):void{if(!$ok)throw new RuntimeException($message);$checks++;};
$tag='AssessmentHttpQA'.bin2hex(random_bytes(12));$token=bin2hex(random_bytes(24));
$route=$root.'/tmp/assessment-http-'.bin2hex(random_bytes(10)).'_lms.php';$cookieJar=$root.'/temp/'.$tag.'.cookies';
$coreSnapshot=static function()use($conn):array{return $conn->query('CHECKSUM TABLE tbl_useraccount,tbl_useraccount_roles,tbl_useraccount_faculty_links,tbl_faculty,tbl_class_schedule,tbl_faculty_workload_sched,tbl_student_management,tbl_student_management_enrolled_subjects,tbl_academic_settings')->fetch_all(MYSQLI_ASSOC);};
$lmsSnapshot=static function()use($lms):array{return $lms->query('CHECKSUM TABLE tbl_lms_assessments,tbl_lms_assessment_questions,tbl_lms_assessment_logs')->fetch_all(MYSQLI_ASSOC);};
$before=$coreSnapshot();$lmsBefore=$lmsSnapshot();
$bootstrap= <<<'PHP'
<?php
if (!in_array($_SERVER['REMOTE_ADDR']??'', ['127.0.0.1','::1'], true) || !is_string($_GET['qa']??null) || !hash_equals(QA_TOKEN,$_GET['qa'])) { http_response_code(404); exit; }
require CORE_DB;
require CLASS_HELPER;
session_start();
header('Content-Type: application/json');header('Cache-Control: no-store');
if (!empty($_GET['logout'])) { $_SESSION=[];session_destroy();echo '{"ok":true}';exit; }
$users=$conn->query("SELECT DISTINCT u.user_id,l.faculty_id FROM tbl_useraccount u JOIN tbl_useraccount_faculty_links l ON l.user_id=u.user_id JOIN tbl_faculty f ON f.faculty_id=l.faculty_id JOIN tbl_faculty_workload_sched fw ON fw.faculty_id=f.faculty_id WHERE u.status='active' AND f.status='active' ORDER BY u.user_id")->fetch_all(MYSQLI_ASSOC);
$term=synk_fetch_current_academic_term($conn);
foreach ($users as $user) {
    $account=synk_find_useraccount_by_id($conn,(int)$user['user_id']);
    if (!synk_useraccount_has_active_role($conn,$account,'professor')) continue;
    $classes=synk_professor_fetch_subject_rows_by_academic_year($conn,(int)$user['faculty_id'],(int)$term['ay_id'],(int)$term['semester']);
    if (!$classes) continue;
    $_SESSION=['user_id'=>(int)$user['user_id'],'role'=>'professor','username'=>'Assessment QA','email'=>$account['email'],'lms_assessment_csrf'=>bin2hex(random_bytes(32))];
    $url=synk_professor_class_url_lms($classes[0],'assessments');$context=[];parse_str((string)parse_url($url,PHP_URL_QUERY),$context);
    echo json_encode(['context'=>$context,'csrf_token'=>$_SESSION['lms_assessment_csrf'],'php_version'=>PHP_VERSION]);exit;
}
http_response_code(503);echo '{"message":"No assigned active professor is available for the HTTP test."}';
PHP;
file_put_contents($route,str_replace(['QA_TOKEN','CORE_DB','CLASS_HELPER'],[var_export($token,true),var_export($root.'/backend/db.php',true),var_export($root.'/backend/professor_class_helper_lms.php',true)],$bootstrap));
$request=static function(string $url,?string $body=null,bool $cookies=true,string $method='POST')use($cookieJar):array{
    $curl=curl_init($url);$options=[CURLOPT_RETURNTRANSFER=>true,CURLOPT_HEADER=>false,CURLOPT_TIMEOUT=>20,CURLOPT_FOLLOWLOCATION=>false];
    $headers=[];
    $options[CURLOPT_HEADERFUNCTION]=static function ($curl,string $line) use (&$headers): int {
        $parts=explode(':',$line,2);
        if(count($parts)===2) $headers[strtolower($parts[0])]=trim($parts[1]);
        return strlen($line);
    };
    if($cookies){$options[CURLOPT_COOKIEJAR]=$cookieJar;$options[CURLOPT_COOKIEFILE]=$cookieJar;}
    if($method==='POST'){$options[CURLOPT_POST]=true;$options[CURLOPT_POSTFIELDS]=$body??'';$options[CURLOPT_HTTPHEADER]=['Content-Type: application/json'];}
    curl_setopt_array($curl,$options);$text=curl_exec($curl);if($text===false)throw new RuntimeException(curl_error($curl));
    $status=curl_getinfo($curl,CURLINFO_HTTP_CODE);curl_close($curl);
    if (($headers['content-type']??'')==='application/vnd.openxmlformats-officedocument.wordprocessingml.document') {
        return ['status'=>$status,'document'=>$text,'headers'=>$headers];
    }
    $data=json_decode($text,true);
    if(!is_array($data))throw new RuntimeException('Invalid API JSON: '.substr($text,0,300));return ['status'=>$status,'data'=>$data];
};
$bootstrapUrl='http://localhost/synk/tmp/'.basename($route).'?qa='.$token;
$apiUrl='http://localhost/synk/professor/assessments_api_lms.php';
try {
    $r=$request($bootstrapUrl,null,true,'GET');$check($r['status']===200,'Could not establish the isolated assessment test session.');
    $session=$r['data'];$check(strpos($session['php_version'],'7.1.')===0,'The HTTP test must run on the actual PHP 7.1 server.');
    $call=static function(string $action,array $payload=[],array $overrides=[])use($session,$request,$apiUrl):array{
        return $request($apiUrl,json_encode(array_replace(['action'=>$action,'payload'=>$payload,'context'=>$session['context'],'csrf_token'=>$session['csrf_token']],$overrides)));
    };
    $sample=['grading_period'=>'midterm','assessment_type'=>'quiz','title'=>$tag,'instructions'=>str_repeat('📝',20000),
        'opens_at'=>'2026-11-15T08:00','due_at'=>'2026-11-15T09:00','time_limit_minutes'=>30,'questions'=>[
            ['question_type'=>'multiple_choice','prompt'=>"What does `echo` output?\n```php\n<?php\n    echo \"<script>alert(1)</script>\";\n?>\n```",'points'=>2.5,'options'=>['A','B'],'answer_key'=>1],
            ['question_type'=>'true_false','prompt'=>'Test statement.','points'=>1,'answer_key'=>false],
            ['question_type'=>'short_answer','prompt'=>'Type a name.','points'=>2,'answer_key'=>['PHP']],
            ['question_type'=>'essay','prompt'=>'Explain.','points'=>5]
        ]];
    $r=$call('save',$sample);$check($r['status']===200&&$r['data']['ok'],'The real JSON endpoint could not create a draft.');
    $record=$r['data']['assessment'];$id=$record['assessment_id'];
    $check($record['total_points']===10.5&&count($record['questions'])===4&&$record['questions'][1]['answer_key']===false,'Question types and totals survive the real HTTP request.');
    $check($record['instructions']===$sample['instructions'],'The full allowed Unicode instructions save without truncation.');
    $check($record['questions'][0]['prompt']===$sample['questions'][0]['prompt'],'Code fences, literal HTML, and code indentation survive a real database save.');
    $r=$call('detail',['assessment_id'=>$id]);$check($r['status']===200&&$r['data']['assessment']['title']===$tag,'The same session can reopen its own assessment.');
    $r=$call('save',array_replace($sample,['assessment_id'=>$id,'version'=>1,'grading_period'=>'final']));
    $check($r['status']===200&&$r['data']['assessment']['version']===2,'A signed update saves and advances its revision.');
    $r=$call('save',array_replace($sample,['assessment_id'=>$id,'version'=>1]));$check($r['status']===409,'A stale HTTP update must be rejected.');
    $r=$call('duplicate',['assessment_id'=>$id,'version'=>2,'grading_period'=>'midterm']);
    $check($r['status']===200&&$r['data']['assessment']['grading_period']==='midterm'&&$r['data']['assessment']['opens_at']===null,'HTTP duplication preserves questions but clears draft dates.');
    $check($r['data']['assessment']['questions'][0]['prompt']===$sample['questions'][0]['prompt'],'Real database duplication preserves code formatting exactly.');
    $copyId=$r['data']['assessment']['assessment_id'];
    $examPrompt='Identify the shortest source label '.$tag.'.';
    $longPrompt='Which statement is most accurate '.$tag.'?';
    $codePrompt=$examPrompt."\n\n```python\n\nlabels = ['CPU', 'RAM']\n   \nif labels:\n    print(labels[1])\n\n```\n\nWhat label is printed?";
    $shortExamItem=['question_type'=>'multiple_choice','prompt'=>$codePrompt,'points'=>1,
        'options'=>['CPU','RAM','Cache','Disk'],'answer_key'=>1];
    $longExamItem=['question_type'=>'multiple_choice','prompt'=>$longPrompt,'points'=>1,
        'options'=>['The process can be understood by breaking it down into smaller and independently testable steps.',
            'The details must be discarded before any behavior can be understood.','Repeat the first step.','Ignore the problem.'],'answer_key'=>0];
    $exam=$call('save',['grading_period'=>'midterm','assessment_type'=>'exam','title'=>$tag.' Exam',
        'questions'=>[$shortExamItem,$longExamItem,$shortExamItem,$sample['questions'][1]]]);
    $check($exam['status']===200,'Unable to prepare the exam question fixture.');
    $examId=$exam['data']['assessment']['assessment_id'];
    $resources=$call('exam_sources',['grading_period'=>'midterm']);
    $examSources=array_column($resources['data']['sources'],null,'assessment_id');
    $check($resources['status']===200 && $examSources[$examId]['item_count']===2 && $examSources[$examId]['grading_period']==='midterm'
        && $examSources[$copyId]['item_count']===1 && !isset($examSources[$id]),
        'The Midterm bank counts unique Midterm questions only.');
    $combined=$call('exam_sources',['grading_period'=>'final']);
    $combinedSources=array_column($combined['data']['sources'],null,'assessment_id');
    $check($combined['status']===200 && $combinedSources[$examId]['grading_period']==='midterm'
        && $combinedSources[$copyId]['grading_period']==='midterm' && $combinedSources[$id]['grading_period']==='final',
        'The Final bank lists eligible assessments from both periods.');
    $generate=['grading_period'=>'midterm','assessment_id'=>$examId,'item_count'=>2];
    $check($call('generate_exam',array_replace($generate,['assessment_id'=>$id,'item_count'=>1]))['status']===422
        && $call('generate_exam',array_replace($generate,['item_count'=>3]))['status']===422
        && $call('generate_exam',$generate,['csrf_token'=>'bad'])['status']===403,
        'Exam generation enforces period, available item count and authorization.');
    $finalFromMidterm=$call('generate_exam',array_replace($generate,['grading_period'=>'final']));
    $check($finalFromMidterm['status']===200 && strpos($finalFromMidterm['headers']['content-disposition'],'-Final-Exam-')!==false,
        'A Midterm assessment can supply questions for a Final exam labeled Final.');
    $beforeExam=$lmsSnapshot();
    $export=$call('generate_exam',$generate);
    $check($export['status']===200 && preg_match('/filename="[^"]+-Midterm-Exam-[A-F0-9]{8}\.docx"/',$export['headers']['content-disposition'])
        && $beforeExam===$lmsSnapshot(),'The exam downloads as Word and does not write to LMS records.');
    $examPath=tempnam(sys_get_temp_dir(),'synk-exam-test-');
    try {
        file_put_contents($examPath,$export['document']);
        $document=new ZipArchive();
        $check($document->open($examPath)===true,'The Word response is a valid package.');
        try {
            $word=new DOMDocument();
            $check($word->loadXML($document->getFromName('word/document.xml'),LIBXML_NONET),'The generated Word body is valid XML.');
            $xpath=new DOMXPath($word);
            $xpath->registerNamespace('w','http://schemas.openxmlformats.org/wordprocessingml/2006/main');
            $nameLine=$xpath->query('//w:body/w:p[starts-with(normalize-space(.),"Name:")]')->item(0);
            $check($nameLine instanceof DOMElement && !$xpath->query('preceding-sibling::w:p//w:sz[@w:val="20"]',$nameLine)->length,
                'Exam body sizing starts at the student information line.');
            $bodyParagraphs=$xpath->query('self::w:p | following-sibling::w:p | following-sibling::w:tbl//w:p',$nameLine);
            foreach ($bodyParagraphs as $paragraph) {
                $check($xpath->evaluate('w:pPr/w:rPr/w:sz/@w:val="20" and not(.//w:r[not(w:rPr/w:sz/@w:val="20")])',$paragraph),
                    'Exam body paragraphs and choices use 10 pt through the signature blocks.');
            }
            $table=$xpath->query('//w:body/w:tbl');
            $check($table->length===1 && $xpath->query('./w:tr/w:tc',$table->item(0))->length===4
                && strpos($table->item(0)->textContent,'CPU')!==false,
                'Short options print in one two-by-two table per question.');
            $codeQuestion=$xpath->query('//w:body/w:p[.//w:t="What label is printed?"]')->item(0);
            $check($codeQuestion instanceof DOMElement && $xpath->query('.//w:br',$codeQuestion)->length===4
                && $xpath->query('.//w:t[.="    print(labels[1])"]',$codeQuestion)->length===1,
                'Code prints one line at a time with its indentation and with no empty lines around the block.');
            $check($xpath->evaluate('string(w:pPr/w:spacing/@w:before)',$codeQuestion)==='0'
                && $xpath->query('./w:tr[last()]/w:tc/w:p[w:pPr/w:spacing/@w:after="0"]',$table->item(0))->length===2
                && $xpath->query('//w:body/w:p[.//w:t="Ignore the problem."][w:pPr/w:spacing/@w:after="0"]')->length===1,
                'The next question follows directly after the final choice in both layouts.');
            $body=$xpath->query('//w:body')->item(0)->textContent;
            $check(substr_count($body,$examPrompt)===1 && substr_count($body,$longPrompt)===1
                && strpos($body,'GENERAL INSTRUCTIONS')!==false && strpos($body,'Program Chairperson')!==false
                && strpos($body,'{{EXAM_')===false && strpos($body,'Answer key')===false,
                'The document fills the questionnaire template and excludes duplicate items and student-visible keys.');
            $printedKey='';
            foreach ($xpath->query('//w:body/w:p') as $paragraph) {
                if (strpos($paragraph->textContent,$examPrompt)!==false) $printedKey.='B';
                if (strpos($paragraph->textContent,$longPrompt)!==false) $printedKey.='A';
            }
            $check(strlen($printedKey)===2 && $export['headers']['x-synk-exam-key']===$printedKey,
                'The private answer key follows the generated question order.');
        } finally { $document->close(); }
    } finally { unlink($examPath); }
    foreach ([['csrf_token'=>'bad'],['csrf_token'=>['bad']],['context'=>array_replace($session['context'],['semester'=>$session['context']['semester']==='1'?'2':'1'])],
        ['context'=>array_diff_key($session['context'],['signature'=>true])]] as $bad) {
        $r=$call('detail',['assessment_id'=>$id],$bad);$check($r['status']===403&&empty($r['data']['assessment']),'A CSRF or signed-class failure must not reveal draft questions.');
    }
    $r=$call('detail',['assessment_id'=>2147483647]);$check($r['status']===404,'Unknown assessment IDs must not return data.');
    $r=$call('save',array_replace($sample,['title'=>'']));$check($r['status']===422,'The real endpoint validates required draft fields.');
    $r=$call('release_grades',['assessment_id'=>$id]);$check($r['status']===400,'The workspace must reject unimplemented grade release.');
    $r=$call('archive',['assessment_id'=>$copyId,'version'=>1]);$check($r['status']===200,'A draft can be archived through the real API.');
    $r=$call('list');$ids=array_column($r['data']['assessments'],'assessment_id');
    $check($r['status']===200&&in_array($id,$ids,true)&&!in_array($copyId,$ids,true),'The refreshed list includes the draft and excludes the archived copy.');
    $listed=array_column($r['data']['assessments'],null,'assessment_id');
    $check($listed[$id]['answered_count']===0 && is_int($listed[$id]['student_count']) && $listed[$id]['student_count']>=0,'The PHP 7.1 list endpoint returns integer submission and roster counts for cards.');
    $beforeSchedule=$call('detail',['assessment_id'=>$id])['data']['assessment'];
    $schedule=['assessment_id'=>$id,'version'=>2,'opens_at'=>'2026-12-01T08:00','due_at'=>'2026-12-01T09:00'];
    $r=$call('schedule',$schedule,['csrf_token'=>'bad']);$check($r['status']===403,'Scheduling requires the same CSRF protection as editing.');
    $r=$call('schedule',$schedule,['context'=>array_replace($session['context'],['semester'=>$session['context']['semester']==='1'?'2':'1'])]);
    $check($r['status']===403,'Scheduling requires a valid signed class context.');
    $r=$call('schedule',$schedule);
    $check($r['status']===200&&$r['data']['assessment']['opens_at']==='2026-12-01 08:00:00'&&$r['data']['assessment']['due_at']==='2026-12-01 09:00:00'&&$r['data']['assessment']['status']==='draft','The real HTTP shortcut saves both dates without publishing.');
    $check($r['data']['assessment']['questions']===$beforeSchedule['questions'],'The schedule endpoint must retain original question IDs, prompts and answer keys.');
    $r=$call('schedule',$schedule);$check($r['status']===409,'A stale schedule must not overwrite another revision.');
    $r=$call('schedule',array_replace($schedule,['version'=>3,'due_at'=>'2026-12-01T07:00']));$check($r['status']===422,'The real schedule endpoint rejects an end before its start.');
    $r=$call('schedule',array_replace($schedule,['version'=>3,'opens_at'=>null,'due_at'=>null]));
    $check($r['status']===200&&$r['data']['assessment']['opens_at']===null&&$r['data']['assessment']['due_at']===null,'The HTTP shortcut can remove optional dates.');
    $transfer=['assessment_id'=>$id,'version'=>4,'grading_period'=>'midterm'];
    $r=$call('transfer',$transfer,['csrf_token'=>'bad']);$check($r['status']===403,'Transfers require a valid CSRF token.');
    $r=$call('transfer',$transfer,['context'=>array_replace($session['context'],['signature'=>'bad'])]);$check($r['status']===403,'Transfers require a signed class context.');
    $r=$call('transfer',array_replace($transfer,['grading_period'=>'other']));$check($r['status']===422,'Transfers validate the destination period.');
    $r=$call('transfer',$transfer);
    $check($r['status']===200&&$r['data']['assessment']['grading_period']==='midterm'&&$r['data']['assessment']['version']===5&&$r['data']['assessment']['questions']===$beforeSchedule['questions'],'The real transfer endpoint moves the same assessment without replacing question IDs.');
    $r=$call('transfer',$transfer);$check($r['status']===409,'Stale transfers cannot overwrite newer changes.');
    $r=$call('transfer',array_replace($transfer,['version'=>5,'grading_period'=>'final']));$check($r['status']===200&&$r['data']['assessment']['grading_period']==='final'&&$r['data']['assessment']['version']===6,'The real endpoint supports moving back to Final.');
    $r=$call('transfer',['assessment_id'=>$copyId,'version'=>2,'grading_period'=>'final']);$check($r['status']===409,'Archived assessments cannot be transferred.');
    $r=$call('transfer',array_replace($transfer,['assessment_id'=>2147483647]));$check($r['status']===404,'Unknown assessments cannot be transferred.');
    $r=$call('transfer',array_replace($transfer,['version'=>6,'title'=>'Extra edit']));$check($r['status']===400,'Transfer requests cannot carry extra edits.');
    $r=$request($apiUrl,'invalid json');$check($r['status']===400,'Malformed JSON must be rejected.');
    $r=$request($apiUrl,str_repeat('a',1048577));$check($r['status']===413,'Oversized assessment requests must be rejected.');
    $r=$request($apiUrl,null,true,'GET');$check($r['status']===405,'The assessment API must reject GET.');
    $r=$request($apiUrl,'{}',false);$check($r['status']===401,'An anonymous client must not read drafts or answer keys.');
} finally {
    // The random title tag identifies only records created by this run. Check IDs before deleting.
    $testRows=synk_assessment_query_lms($lms,'SELECT assessment_id,title FROM tbl_lms_assessments WHERE title LIKE ?','s',['%'.$tag.'%']);
    foreach($testRows as $testRow){
        if(strpos($testRow['title'],$tag)===false)throw new RuntimeException('Unexpected assessment cleanup target.');
        synk_assessment_query_lms($lms,'DELETE FROM tbl_lms_assessments WHERE assessment_id=?','i',[(int)$testRow['assessment_id']]);
    }
    try{$request($bootstrapUrl.'&logout=1',null,true,'GET');}catch(Throwable $ignored){}
    if(is_file($route))unlink($route);if(is_file($cookieJar))unlink($cookieJar);
}
$check($coreSnapshot()===$before,'Real API operations must not change core account, academic, roster, or scheduling records.');
$check($lmsSnapshot()===$lmsBefore,'Temporary HTTP assessment records and logs were not fully removed.');
echo 'LMS assessment HTTP: ',$checks,' checks passed on PHP ',$session['php_version'],'. Temporary drafts removed; core records unchanged.',PHP_EOL;
