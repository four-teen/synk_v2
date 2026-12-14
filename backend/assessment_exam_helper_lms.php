<?php
require_once __DIR__.'/assessment_helper_lms.php';
require_once __DIR__.'/assessment_exam_document_lms.php';
require_once __DIR__.'/assessment_tos_document_lms.php';
require_once __DIR__.'/academic_term_helper.php';

function synk_assessment_exam_bank_lms(mysqli $lms, array $context, string $period, int $assessmentId): array
{
    $sourcePeriods = $period === 'final' ? ['midterm','final'] : [$period];
    $periodSlots = implode(',',array_fill(0,count($sourcePeriods),'?'));
    $params = array_merge(synk_assessment_scope_params_lms($context),$sourcePeriods);
    $types = 'iiii'.str_repeat('s',count($sourcePeriods));
    $sourceFilter = '';
    if ($assessmentId) {
        $sourceFilter = ' AND a.assessment_id=?';
        $types .= 'i';
        $params[] = $assessmentId;
    }
    $rows = synk_assessment_query_lms($lms,"SELECT a.assessment_id,a.title,a.grading_period,
        LEFT(COALESCE(NULLIF(a.topic,''),a.title),120) AS topic,q.prompt,q.options_json,q.answer_key_json
        FROM tbl_lms_assessments a JOIN tbl_lms_assessment_questions q USING (assessment_id)
        WHERE a.faculty_id=? AND a.offering_id=? AND a.ay_id=? AND a.semester=? AND a.grading_period IN ($periodSlots)
            AND a.status<>'archived' AND a.assessment_type IN ('quiz','exam') AND q.question_type='multiple_choice'
            AND NOT EXISTS (SELECT 1 FROM tbl_lms_assessment_logs g
                WHERE g.assessment_id=a.assessment_id AND g.action='generated_exam')"
        .$sourceFilter.' ORDER BY a.updated_at DESC,a.assessment_id DESC,q.sort_order,q.question_id',$types,$params);
    $items = [];
    $sources = [];
    foreach ($rows as $row) {
        $prompt = trim(str_replace(["\r\n","\r"],"\n",$row['prompt']));
        $choices = json_decode((string)$row['options_json'],true);
        $answer = json_decode((string)$row['answer_key_json'],true);
        if ($prompt === '' || !is_array($choices) || array_values($choices) !== $choices
            || count($choices) < 2 || count($choices) > 6 || !is_int($answer) || !isset($choices[$answer])
            || array_filter($choices,static function ($choice): bool { return !is_string($choice) || trim($choice) === ''; })) {
            continue;
        }
        // Copied assessments may contain the same prompt under different question IDs.
        $key = hash('sha256',$prompt);
        $id = (int)$row['assessment_id'];
        $sources[$id]['title'] = $row['title'];
        $sources[$id]['grading_period'] = $row['grading_period'];
        $sources[$id]['prompts'][$key] = true;
        $topic = trim(preg_replace('/\s+/u',' ',synk_exam_word_text_lms($row['topic'])));
        if (!isset($items[$key])) $items[$key] = ['prompt'=>$prompt,'choices'=>$choices,'answer'=>$answer,
            'topic'=>$topic !== '' ? $topic : 'Unspecified topic'];
    }
    return ['items'=>array_values($items),'sources'=>$sources];
}

function synk_assessment_exam_labels_lms(array $context, string $period): array
{
    $class = $context['class'];
    $course = implode(' - ',array_filter([$class['subject_code'],$class['descriptive_title']],'strlen'));
    $term = synk_semester_label((int)$class['semester']).', A.Y. '.(($class['academic_year_label'] ?? '') ?: '__________');
    return ['course'=>$course,'term'=>$term,'exam'=>ucfirst($period).' Examination'];
}

// Allocate whole items by largest remainder. Larger weights win equal remainders,
// with the supplied level or chapter order deciding any remaining ties.
function synk_assessment_exam_apportion_lms(int $count, array $weights): array
{
    $weightTotal = array_sum($weights);
    $priority = array_flip(array_keys($weights));
    $allocations = $remainders = [];
    foreach ($weights as $key=>$weight) {
        $share = $count * $weight;
        $allocations[$key] = intdiv($share,$weightTotal);
        $remainders[$key] = $share % $weightTotal;
    }
    $ranked = array_keys($weights);
    usort($ranked,static function ($left,$right) use ($remainders,$weights,$priority): int {
        return ($remainders[$right] <=> $remainders[$left])
            ?: ($weights[$right] <=> $weights[$left])
            ?: ($priority[$left] <=> $priority[$right]);
    });
    foreach (array_slice($ranked,0,$count-array_sum($allocations)) as $key) $allocations[$key]++;
    return $allocations;
}

function synk_assessment_exam_bloom_counts_lms(int $count, array $availability): array
{
    $weights = SYNK_TOS_BLOOM_PERCENTAGES_LMS;
    $counts = array_fill_keys(array_keys($weights),0);
    $remaining = min($count,array_sum($availability));
    while ($remaining > 0) {
        // Apply the original targets first, then reapportion any unfilled slots
        // using only levels with questions still available.
        foreach (synk_assessment_exam_apportion_lms($remaining,$weights) as $level=>$target) {
            $take = min($target,$availability[$level]-$counts[$level]);
            $counts[$level] += $take;
            $remaining -= $take;
            if ($counts[$level] === $availability[$level]) unset($weights[$level]);
        }
    }
    return $counts;
}

function synk_assessment_exam_select_lms(array $items, int $count): array
{
    $byLevel = array_fill_keys(array_keys(SYNK_TOS_BLOOM_PERCENTAGES_LMS),[]);
    foreach ($items as $item) {
        $level = synk_assessment_bloom_level_lms(['prompt'=>$item['prompt'],'options'=>$item['choices']]);
        $item['bloom_level'] = $level;
        $byLevel[$level][$item['topic']][] = $item;
    }
    $chapterAvailability = array_map(static function(array $chapters): array {
        return array_map('count',$chapters);
    },$byLevel);
    $targets = synk_assessment_exam_bloom_counts_lms($count,array_map('array_sum',$chapterAvailability));
    $byChapter = [];
    foreach ($targets as $level=>$target) {
        if (!$target) continue;
        $availability = $chapterAvailability[$level];
        ksort($availability,SORT_NATURAL | SORT_FLAG_CASE);
        // Split each level across chapters in proportion to its available questions.
        foreach (synk_assessment_exam_apportion_lms($target,$availability) as $chapter=>$take) {
            if (!$take) continue;
            $pool = $byLevel[$level][$chapter];
            shuffle($pool);
            $byChapter[$chapter][$level] = array_slice($pool,0,$take);
        }
    }
    ksort($byChapter,SORT_NATURAL | SORT_FLAG_CASE);
    $ordered = [];
    foreach ($byChapter as $chapterLevels) {
        foreach ($chapterLevels as $levelItems) {
            foreach ($levelItems as $item) $ordered[] = $item;
        }
    }
    return $ordered;
}

// Generation uses the caller's LMS transaction and keeps the session lock through commit,
// so a retry from the same browser can reuse the saved question order and answer key.
function synk_assessment_exam_request_lms(mysqli $lms, array $context, string $action, array $payload, int $actor): array
{
    $generate = $action === 'generate_exam';
    $fields = $generate ? ['grading_period','assessment_id','item_count','request_id'] : ['grading_period'];
    if (array_diff(array_keys($payload),$fields)) throw new DomainException('Choose a valid source for this exam.',400);
    $period = $payload['grading_period'] ?? '';
    if (!in_array($period,['midterm','final'],true)) throw new DomainException('Choose Midterm or Final.',422);
    $assessmentId = synk_assessment_id_lms($payload['assessment_id'] ?? null,true);
    $count = $payload['item_count'] ?? null;
    if ($generate && (!is_int($count) || $count < 1 || $count > SYNK_ASSESSMENT_QUESTION_LIMIT_LMS)) {
        throw new DomainException('Enter a whole number from 1 to '.SYNK_ASSESSMENT_QUESTION_LIMIT_LMS.' for the online exam.',422);
    }

    if ($generate) {
        $requestId = $payload['request_id'] ?? bin2hex(random_bytes(16));
        if (!is_string($requestId) || !preg_match('/^[a-f0-9]{32}$/D',$requestId)) {
            throw new DomainException('Start a new exam generation request.',422);
        }
        $requestKey = hash_hmac('sha256',$requestId,(string)$_SESSION['lms_assessment_csrf']);
        $code = trim(substr(preg_replace('/[^A-Za-z0-9]+/','-',$context['class']['subject_code']),0,48),'-') ?: 'Course';
        $suffix = strtoupper(substr($requestKey,0,8));
        $stem = $code.'-'.ucfirst($period).'-Exam-'.$suffix;
        $title = $code.' '.ucfirst($period).' Exam '.$suffix;
        $prior = synk_assessment_query_lms($lms,"SELECT a.assessment_id,g.details_json
            FROM tbl_lms_assessments a JOIN tbl_lms_assessment_logs g USING (assessment_id)
            WHERE a.faculty_id=? AND a.offering_id=? AND a.ay_id=? AND a.semester=? AND g.action='generated_exam'
                AND g.details_json LIKE ?",
            'iiiis',array_merge(synk_assessment_scope_params_lms($context),['%"request_key":"'.$requestKey.'"%']));
        foreach ($prior as $row) {
            $generation = json_decode($row['details_json'],true);
            if (($generation['request_key'] ?? '') !== $requestKey) continue;
            $record = synk_assessment_detail_lms($lms,$context,(int)$row['assessment_id'],true);
            if ($record['version'] !== $generation['version'] || $record['status'] !== 'draft' || $record['grading_period'] !== $period
                || $generation['source'] !== $assessmentId || count($record['questions']) !== $count) {
                throw new DomainException('This exam request already created a draft. Check the assessment list.',409);
            }
            return synk_assessment_exam_export_lms($context,$record,$generation['stem']);
        }
    }

    $bank = synk_assessment_exam_bank_lms($lms,$context,$period,$assessmentId);
    $available = count($bank['items']);
    if (!$generate) {
        $sources = [];
        foreach ($bank['sources'] as $id => $source) {
            $sources[] = ['assessment_id'=>$id,'title'=>$source['title'],'grading_period'=>$source['grading_period'],
                'item_count'=>count($source['prompts'])];
        }
        return ['item_count'=>$available,'sources'=>$sources,'max_exam_items'=>SYNK_ASSESSMENT_QUESTION_LIMIT_LMS];
    }
    if ($count > $available) {
        $message = $available ? 'Choose '.number_format($available).' items or fewer from this source.'
            : 'This source has no eligible multiple-choice questions for this exam.';
        throw new DomainException($message,422);
    }
    $items = synk_assessment_exam_select_lms($bank['items'],$count);
    $questions = array_map(static function (array $item): array {
        return ['question_type'=>'multiple_choice','prompt'=>$item['prompt'],'options'=>$item['choices'],
            'answer_key'=>$item['answer'],'points'=>1];
    },$items);
    $topics = array_column($items,'topic');
    $record = synk_assessment_save_lms($lms,$context,['grading_period'=>$period,'assessment_type'=>'exam','title'=>$title,
        'instructions'=>'Read each question carefully. Choose the letter of the best answer.',
        'topic'=>count(array_unique($topics)) === 1 ? $topics[0] : '', 'questions'=>$questions],$actor);
    $id = $record['assessment_id'];
    synk_assessment_log_lms($lms,$id,$actor,'generated_exam',['stem'=>$stem,'request_key'=>$requestKey,
        'source'=>$assessmentId,'topics'=>$topics,'levels'=>array_column($items,'bloom_level'),'version'=>$record['version']]);
    return synk_assessment_exam_export_lms($context,$record,$stem);
}

function synk_assessment_exam_export_lms(array $context, array $record, string $stem): array
{
    $items = array_map(static function (array $question): array {
        return ['prompt'=>$question['prompt'],'choices'=>$question['options'],'answer'=>$question['answer_key']];
    },$record['questions']);
    $labels = synk_assessment_exam_labels_lms($context,$record['grading_period']);
    return ['document'=>synk_assessment_exam_docx_lms($labels['course'],$labels['exam'].', '.$labels['term'],$items),
        'filename'=>$stem.'.docx','assessment_id'=>$record['assessment_id'],
        'answer_key'=>implode('',array_map(static function (array $item): string { return chr(65+$item['answer']); },$items))];
}

function synk_assessment_exam_tos_lms(mysqli $lms, array $context, array $payload): array
{
    if (array_diff(array_keys($payload),['assessment_id'])) {
        throw new DomainException('Choose a generated exam for this table of specification.',400);
    }
    $id = synk_assessment_id_lms($payload['assessment_id'] ?? null);
    $record = synk_assessment_detail_lms($lms,$context,$id,true);
    $log = synk_assessment_generation_lms($lms,$id);
    if (!$log || $record['version'] !== $log['version'] || $record['status'] !== 'draft'
        || count($log['topics']) !== count($record['questions'])) {
        throw new DomainException('The exam draft has changed. The TOS is available for the originally generated draft.',409);
    }
    // Earlier exports already have a numbered order. Classify those items in place.
    $levels = $log['levels'] ?? array_map('synk_assessment_bloom_level_lms',$record['questions']);
    $table = synk_assessment_tos_table_lms($log['topics'],$levels);
    return ['filename'=>$log['stem'].'-TOS.docx','document'=>synk_assessment_tos_docx_lms(
        synk_assessment_exam_labels_lms($context,$record['grading_period']),$table,$context['portal']['faculty_name'] ?? '')];
}
