<?php
require_once __DIR__.'/assessment_helper_lms.php';
require_once __DIR__.'/assessment_exam_document_lms.php';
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
    $rows = synk_assessment_query_lms($lms,"SELECT a.assessment_id,a.title,a.grading_period,q.prompt,q.options_json,q.answer_key_json
        FROM tbl_lms_assessments a JOIN tbl_lms_assessment_questions q USING (assessment_id)
        WHERE a.faculty_id=? AND a.offering_id=? AND a.ay_id=? AND a.semester=? AND a.grading_period IN ($periodSlots)
            AND a.status<>'archived' AND a.assessment_type IN ('quiz','exam') AND q.question_type='multiple_choice'"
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
        if (!isset($items[$key])) $items[$key] = ['prompt'=>$prompt,'choices'=>$choices,'answer'=>$answer];
    }
    return ['items'=>array_values($items),'sources'=>$sources];
}

function synk_assessment_exam_request_lms(mysqli $lms, array $context, string $action, array $payload): array
{
    $generate = $action === 'generate_exam';
    $fields = $generate ? ['grading_period','assessment_id','item_count'] : ['grading_period'];
    if (array_diff(array_keys($payload),$fields)) throw new DomainException('Choose a valid source for this exam.',400);
    $period = $payload['grading_period'] ?? '';
    if (!in_array($period,['midterm','final'],true)) throw new DomainException('Choose Midterm or Final.',422);
    $assessmentId = synk_assessment_id_lms($payload['assessment_id'] ?? null,true);
    $count = $payload['item_count'] ?? null;
    if ($generate && (!is_int($count) || $count < 1)) throw new DomainException('Enter a whole number of items greater than zero.',422);

    $bank = synk_assessment_exam_bank_lms($lms,$context,$period,$assessmentId);
    $available = count($bank['items']);
    if (!$generate) {
        $sources = [];
        foreach ($bank['sources'] as $id => $source) {
            $sources[] = ['assessment_id'=>$id,'title'=>$source['title'],'grading_period'=>$source['grading_period'],
                'item_count'=>count($source['prompts'])];
        }
        return ['item_count'=>$available,'sources'=>$sources];
    }
    if ($count > $available) {
        $message = $available ? 'Choose '.number_format($available).' items or fewer from this source.'
            : 'This source has no eligible multiple-choice questions for this exam.';
        throw new DomainException($message,422);
    }
    $items = $bank['items'];
    shuffle($items);
    $items = array_slice($items,0,$count);
    $class = $context['class'];
    $course = implode(' - ',array_filter([$class['subject_code'],$class['descriptive_title']],'strlen'));
    $term = ucfirst($period).' Examination, '.synk_semester_label((int)$class['semester']).', A.Y. '
        .(($class['academic_year_label'] ?? '') ?: '__________');
    $code = trim(substr(preg_replace('/[^A-Za-z0-9]+/','-',$class['subject_code']),0,48),'-') ?: 'Course';
    $filename = $code.'-'.ucfirst($period).'-Exam-'.strtoupper(bin2hex(random_bytes(4))).'.docx';
    return ['document'=>synk_assessment_exam_docx_lms($course,$term,$items),'filename'=>$filename,
        'answer_key'=>implode('',array_map(static function (array $item): string { return chr(65+$item['answer']); },$items))];
}
