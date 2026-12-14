<?php
require_once __DIR__.'/management_catalog_helper.php';
require_once __DIR__.'/college_dean_students_helper.php';

function synk_management_permit_period_values(array $scope, array $period): array
{
    return [$scope['college_id'],$scope['organization_id'],$period['ay_id'],$period['semester'],$period['exam_term']];
}

function synk_management_permit_state(?array $record): array
{
    $result = ['state'=>!empty($record['returned_at']) ? 'returned' : (!empty($record['released_at']) ? 'released' : 'not_released')];
    foreach (['released','returned'] as $action) {
        $result[$action] = $result[$action.'_date'] = '';
        if (empty($record[$action.'_at'])) continue;
        $date = new DateTimeImmutable($record[$action.'_at'],new DateTimeZone('UTC'));
        $local = $date->setTimezone(new DateTimeZone('Asia/Manila'));
        $result[$action] = $local->format('M j, Y, g:i A').' · '.$record[$action.'_by_name'];
        $result[$action.'_date'] = $local->format('M j, Y');
    }
    return $result;
}

function synk_management_permit_search(mysqli $conn, array $scope, array $period, array $input): array
{
    synk_management_require_permission($conn,$scope,'manage_permits');
    $search = synk_management_input_text($input,'search',150,false,false);
    $page = synk_management_input_id($input['page'] ?? '1');
    $ready = synk_table_exists($conn,'tbl_management_student_permits') && synk_management_students_ready($conn);
    $result = ['search'=>$search,'page'=>$page,'ready'=>$ready,'rows'=>[],'has_next'=>false];
    if (!$ready || $search === '') return $result;

    $source = synk_dean_students_source($scope,['ay_id'=>$period['ay_id'],'semester'=>$period['semester']],$conn);
    $types = 'iiiis'.$source['types'];
    $values = array_merge(synk_management_permit_period_values($scope,$period),$source['params']);
    $searchSql = '';
    foreach (preg_split('/[\s,]+/u',$search,-1,PREG_SPLIT_NO_EMPTY) as $word) {
        $pattern = '%'.str_replace(['!','%','_'],['!!','!%','!_'],$word).'%';
        $searchSql .= " AND (student.student_number LIKE ? ESCAPE '!' OR CONCAT_WS(' ',student.last_name,
            student.first_name,student.middle_name,student.suffix_name) LIKE ? ESCAPE '!')";
        $types .= 'ss';
        $values = array_merge($values,[$pattern,$pattern]);
    }
    $rows = synk_management_query($conn,"SELECT student.student_id,student.student_number,student.last_name,
        TRIM(CONCAT_WS(' ',student.first_name,NULLIF(student.middle_name,''),NULLIF(student.suffix_name,''))) AS given_names,
        permit.released_at,permit.released_by_name,permit.returned_at,permit.returned_by_name
        FROM tbl_student_management student
        LEFT JOIN tbl_management_student_permits permit ON permit.student_id=student.student_id
            AND permit.college_id=? AND permit.organization_id=? AND permit.ay_id=? AND permit.semester=? AND permit.exam_term=?
        WHERE (permit.student_id IS NOT NULL OR EXISTS (SELECT 1 ".$source['sql']." AND s.student_id=student.student_id))"
        .$searchSql.' ORDER BY student.last_name,student.first_name,student.student_id LIMIT 26 OFFSET ?',
        $types.'i',array_merge($values,[($page-1)*25]));
    $result['has_next'] = count($rows)>25;
    foreach (array_slice($rows,0,25) as $row) {
        $result['rows'][] = ['student_id'=>(int)$row['student_id'],'student_number'=>$row['student_number'],
            'name'=>trim($row['last_name'].', '.$row['given_names'],', ')] + synk_management_permit_state($row);
    }
    return $result;
}

function synk_management_permit_write(mysqli $conn, array $scope, string $action, array $input): array
{
    synk_management_require_permission($conn,$scope,'manage_permits');
    if (!synk_table_exists($conn,'tbl_management_student_permits')) throw new RuntimeException('Permit tracking is unavailable.');
    if (!in_array($action,['permit_release','permit_return'],true)
        || !is_string($input['term'] ?? null) || !is_string($input['exam_term'] ?? null)) {
        throw new DomainException('Choose the permit and its Management period.');
    }
    $studentId = synk_management_input_id($input['student_id'] ?? null);
    $period = synk_management_view_term($conn,['term'=>$input['term'],'exam_term'=>$input['exam_term']],$scope);
    $values = array_merge(synk_management_permit_period_values($scope,$period),[$studentId]);
    $where = ' WHERE college_id=? AND organization_id=? AND ay_id=? AND semester=? AND exam_term=? AND student_id=?';
    if (!$conn->begin_transaction()) throw new RuntimeException('Unable to begin the permit update.');
    try {
        $actor = synk_management_lock_assignment($conn,$scope);
        synk_management_require_permission($conn,$scope,'manage_permits');
        if ($action === 'permit_release') {
            $current = synk_management_lock_current_term($conn,$input,$scope);
            if ($period['period_key'] !== $current['period_key']) {
                throw new SynkManagementConflict('Release permits in the current Management period.');
            }
        }
        $get = 'SELECT * FROM tbl_management_student_permits'.$where.' FOR UPDATE';
        $record = synk_management_query($conn,$get,'iiiisi',$values)[0] ?? null;
        $actorName = trim((string)$actor['username']) ?: 'Management';
        $audit = null;
        if ($action === 'permit_release' && !$record) {
            $source = synk_dean_students_source($scope,['ay_id'=>$period['ay_id'],'semester'=>$period['semester']],$conn);
            $section = synk_management_query($conn,"SELECT p.program_id,es.year_level,es.section_id,
                COALESCE(NULLIF(TRIM(sec.full_section),''),TRIM(sec.section_name),'') AS section_label,
                COALESCE(NULLIF(TRIM(p.program_code),''),p.program_name) AS course_label ".$source['sql'].
                ' AND s.student_id=? ORDER BY (sec.section_id IS NULL),es.student_enrollment_id LIMIT 1 FOR UPDATE',
                $source['types'].'i',array_merge($source['params'],[$studentId]))[0] ?? null;
            if (!$section) throw new OutOfBoundsException('The student is unavailable in the selected Management period.');
            synk_management_execute($conn,'INSERT INTO tbl_management_student_permits
                (college_id,organization_id,ay_id,semester,exam_term,student_id,program_id,year_level,section_id,
                 section_label,course_label,released_by,released_by_name,released_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,UTC_TIMESTAMP())',
                'iiiisiiiissis',array_merge($values,[(int)$section['program_id'],(int)$section['year_level'],(int)$section['section_id'],
                    mb_substr($section['section_label'],0,255,'UTF-8'),mb_substr($section['course_label'],0,255,'UTF-8'),
                    (int)$actor['user_id'],$actorName]));
            $message = 'Permit release recorded.';
            $audit = 'PERMIT_RELEASE';
        } elseif ($action === 'permit_return' && !$record) {
            throw new SynkManagementConflict('This permit needs a recorded release before it can be returned.');
        } elseif ($action === 'permit_return' && $record['returned_at'] === null) {
            synk_management_execute($conn,'UPDATE tbl_management_student_permits
                SET returned_by=?,returned_by_name=?,returned_at=UTC_TIMESTAMP()'.$where,
                'isiiiisi',array_merge([(int)$actor['user_id'],$actorName],$values));
            $message = 'Permit return recorded.';
            $audit = 'PERMIT_RETURN';
        } else {
            $message = $record['returned_at'] !== null ? 'Permit return is already recorded.' : 'Permit release is already recorded.';
        }
        if ($audit) synk_management_audit_officer_operation($conn,$scope,$audit,['student_id'=>$studentId,'period'=>$period['period_key']]);
        $saved = synk_management_query($conn,$get,'iiiisi',$values)[0];
        $result = ['message'=>$message,'permit'=>synk_management_permit_state($saved)];
        if (!$conn->commit()) throw new RuntimeException('Unable to save the permit update.');
        return $result;
    } catch (Throwable $error) {
        $conn->rollback();
        throw $error;
    }
}
