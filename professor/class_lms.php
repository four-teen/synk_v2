<?php
session_start();
ob_start();
require_once __DIR__ . '/../backend/db.php';
require_once __DIR__ . '/../backend/db_lms.php';
require_once __DIR__ . '/../backend/professor_class_helper_lms.php';
synk_professor_require_login($conn);
header('Cache-Control: no-store, private');
$class = null;
$roster = null;
$pageError = '';
$backUrl = 'workload.php';
$view = 'overview';
$assessmentsReady = false;
$gradingReady = false;
$gradebookReady = false;
$onlineAttendanceReady = false;
$announcementsReady = false;
$overviewSummary = null;
$materialsReady = false;
$materials = [];
$materialsCount = null;
try {
    if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD'], true)) {
        header('Allow: GET, HEAD');
        throw new DomainException('Open this class from your workload.', 405);
    }
    $context = synk_professor_class_context_lms($conn, $_GET);
    $portal = $context['portal'];
    $class = $context['class'];
    $view = $context['view'];
    $backUrl .= '?term=' . (int)$class['ay_id'] . '-' . (int)$class['semester'];
    $lmsConn = synk_database_connection_lms($conn);
    if (in_array($view, ['overview','materials'], true)) {
        require_once __DIR__.'/../backend/learning_material_helper_lms.php';
        try {
            $materialsReady = synk_material_ready_lms($lmsConn);
            if ($materialsReady) {
                $materials = synk_material_list_lms($lmsConn,$context);
                $materialsCount = count($materials);
            }
        } catch (Throwable $error) { $materialsReady = false; error_log('LMS learning material list is temporarily unavailable.'); }
        if ($view === 'materials' && empty($_SESSION['lms_material_csrf'])) $_SESSION['lms_material_csrf'] = bin2hex(random_bytes(32));
    }
    if ($view === 'announcements') {
        require_once __DIR__.'/../backend/announcement_helper_lms.php';
        $announcementsReady = synk_announcement_ready_lms($lmsConn);
        if (empty($_SESSION['lms_announcement_csrf'])) $_SESSION['lms_announcement_csrf'] = bin2hex(random_bytes(32));
    }
    if ($view === 'overview') {
        require_once __DIR__ . '/../backend/class_overview_helper_lms.php';
        $overviewSummary = synk_class_overview_summary_lms($lmsConn, $context);
        require_once __DIR__.'/../backend/class_student_status_helper_lms.php';
        $classMembers=synk_professor_workload_student_memberships($conn,[$class],(int)$class['ay_id'],(int)$class['semester']);
        $classRosterCount=count(synk_class_student_counted_members_lms($classMembers[(int)$class['offering_id']]??[],synk_class_student_status_map_lms($lmsConn,$context)));
    }
    if ($view === 'assessments') {
        require_once __DIR__ . '/../backend/assessment_helper_lms.php';
        $assessmentsReady = synk_assessment_ready_lms($lmsConn);
        if (empty($_SESSION['lms_assessment_csrf'])) $_SESSION['lms_assessment_csrf'] = bin2hex(random_bytes(32));
    }
    if ($view === 'grading') {
        require_once __DIR__ . '/../backend/grading_helper_lms.php';
        $gradingReady = synk_grading_ready_lms($lmsConn);
        if (empty($_SESSION['lms_grading_csrf'])) $_SESSION['lms_grading_csrf'] = bin2hex(random_bytes(32));
    }
    if ($view === 'gradebook') {
        require_once __DIR__.'/../backend/gradebook_helper_lms.php';
        $gradebookReady = synk_gradebook_ready_lms($lmsConn);
        if (empty($_SESSION['lms_gradebook_csrf'])) $_SESSION['lms_gradebook_csrf'] = bin2hex(random_bytes(32));
    }
    if ($view === 'attendance') {
        require_once __DIR__.'/../backend/gradebook_helper_lms.php';
        $onlineAttendanceReady = synk_online_attendance_ready_lms($lmsConn) && synk_gradebook_ready_lms($lmsConn);
        if (empty($_SESSION['lms_online_attendance_csrf'])) $_SESSION['lms_online_attendance_csrf'] = bin2hex(random_bytes(32));
    }
    if ($view === 'students') {
        require_once __DIR__ . '/../backend/class_student_status_helper_lms.php';
        require_once __DIR__.'/../backend/professor_student_email_helper.php';
        $roster = synk_class_students_roster_lms($conn,$lmsConn,$context);
        $canEditStudentEmail = synk_professor_student_email_current_class($conn,$class);
        if (empty($_SESSION['lms_class_students_csrf'])) $_SESSION['lms_class_students_csrf'] = bin2hex(random_bytes(32));
    }
} catch (DomainException $error) {
    http_response_code(in_array($error->getCode(), [400, 401, 403, 404, 405, 503], true) ? $error->getCode() : 403);
    $pageError = $error->getMessage();
    $class = null;
} catch (Throwable $error) {
    http_response_code(503);
    error_log('Professor LMS class workspace is unavailable. Check the LMS connection and application logs.');
    $pageError = 'Your class workspace is temporarily unavailable. Please try again later or contact your administrator.';
    $class = null;
}
$professorPortalDisplayName = $portal['faculty_name'] ?? (string)($_SESSION['username'] ?? 'Professor');
$professorPortalDisplayEmail = $portal['email'] ?? (string)($_SESSION['email'] ?? '');
$professorPortalCompactHeader = true;
?>
<!DOCTYPE html>
<html lang="en" class="light-style layout-menu-fixed" dir="ltr" data-theme="theme-default" data-assets-path="../assets/" data-template="vertical-menu-template-free">
<head>
  <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= $class ? synk_professor_h($class['subject_code']) . ' | ' : '' ?>Manage Class | synQ</title>
  <link rel="icon" type="image/png" href="../assets/img/favicon/synk-icon-login.png">
  <link rel="stylesheet" href="../assets/vendor/fonts/boxicons.css">
  <link rel="stylesheet" href="../assets/vendor/css/core.css">
  <link rel="stylesheet" href="../assets/vendor/css/theme-default.css">
  <link rel="stylesheet" href="../assets/css/demo.css">
  <link rel="stylesheet" href="../assets/vendor/libs/perfect-scrollbar/perfect-scrollbar.css">
  <link rel="stylesheet" href="custom_css.css?v=<?= (int)filemtime(__DIR__.'/custom_css.css') ?>">
  <link rel="stylesheet" href="class_lms.css?v=<?= (int)filemtime(__DIR__.'/class_lms.css') ?>">
  <?php if ($class && in_array($view, ['overview','students','assessments','grading','gradebook','announcements','materials','attendance'], true)): ?><link rel="stylesheet" href="feedback_lms.css?v=<?= (int)filemtime(__DIR__.'/feedback_lms.css') ?>"><?php endif; ?>
  <?php if ($view === 'students' && $class): ?><link rel="stylesheet" href="class_students_lms.css?v=<?= (int)filemtime(__DIR__.'/class_students_lms.css') ?>"><?php endif; ?>
  <?php if ($view === 'materials' && $class): ?><link rel="stylesheet" href="learning_materials_lms.css?v=<?= (int)filemtime(__DIR__.'/learning_materials_lms.css') ?>"><?php endif; ?>
  <?php if ($view === 'announcements' && $class): ?><link rel="stylesheet" href="announcements_lms.css?v=<?= (int)filemtime(__DIR__.'/announcements_lms.css') ?>"><?php endif; ?>
  <?php if ($view === 'assessments' && $class): ?><link rel="stylesheet" href="assessments_lms.css?v=<?= (int)filemtime(__DIR__.'/assessments_lms.css') ?>"><?php endif; ?>
  <?php if ($view === 'grading' && $class): ?><link rel="stylesheet" href="grading_lms.css?v=<?= (int)filemtime(__DIR__.'/grading_lms.css') ?>"><?php endif; ?>
  <?php if ($view === 'gradebook' && $class): ?><link rel="stylesheet" href="gradebook_lms.css?v=<?= (int)filemtime(__DIR__.'/gradebook_lms.css') ?>"><?php endif; ?>
  <?php if ($view === 'attendance' && $class): ?><link rel="stylesheet" href="online_attendance_lms.css?v=<?= (int)filemtime(__DIR__.'/online_attendance_lms.css') ?>"><?php endif; ?>
  <script src="../assets/vendor/js/helpers.js"></script><script src="../assets/js/config.js"></script>
</head>
<body>
<div class="layout-wrapper layout-content-navbar"><div class="layout-container">
  <?php include __DIR__.'/sidebar.php'; ?>
  <div class="layout-page">
    <?php include __DIR__.'/navbar.php'; ?>
    <div class="content-wrapper">
      <main class="container-xxl flex-grow-1 container-p-y pt-3 class-lms-page">
        <div class="class-lms-heading">
          <a class="btn btn-outline-secondary class-lms-back" href="<?= synk_professor_h($backUrl) ?>"><i class="bx bx-arrow-back" aria-hidden="true"></i>Back to my workload</a>
          <?php if ($pageError === ''): ?><div class="class-lms-heading-copy"><h1>Manage Class</h1><p>Your teaching space for this subject and section.</p></div><?php endif; ?>
        </div>
        <?php if ($pageError !== ''): ?>
          <section class="card class-lms-empty" role="alert"><i class="bx bx-info-circle" aria-hidden="true"></i><h1>Class workspace unavailable</h1><p><?= synk_professor_h($pageError) ?></p><a class="btn btn-primary" href="<?= synk_professor_h($backUrl) ?>">Go to my workload</a></section>
        <?php else: ?>
          <header class="card class-lms-hero">
            <div class="class-lms-identity">
              <h2 class="class-lms-subject"><?= synk_professor_h($class['subject_code']) ?>: <?= synk_professor_h($class['descriptive_title']) ?></h2>
              <p class="class-lms-context"><span class="class-lms-section"><?= synk_professor_h($class['section_display'] ?: 'Section pending') ?></span><span class="class-lms-context-divider" aria-hidden="true">&middot;</span><span class="class-lms-program"><?= synk_professor_h($class['program_label']) ?></span></p>
            </div>
          </header>
          <nav class="class-lms-tabs" aria-label="Class workspace views" style="--class-lms-active-x: <?= ['overview'=>10,'students'=>30,'assessments'=>50,'grading'=>70,'gradebook'=>90,'attendance'=>90,'announcements'=>10,'materials'=>10][$view] ?>%">
            <span class="class-lms-tab-surface" aria-hidden="true">
              <svg class="class-lms-notch-desktop" viewBox="0 0 84 48" preserveAspectRatio="xMidYMin meet" focusable="false"><path d="M0 0 C6 0 10 0 10 6 A32 32 0 0 0 74 6 C74 0 78 0 84 0 V48 H0 Z" fill="white"/></svg>
              <svg class="class-lms-notch-mobile" viewBox="0 0 76 44" preserveAspectRatio="xMidYMin meet" focusable="false"><path d="M0 0 C5 0 8 0 8 4 A30 30 0 0 0 68 4 C68 0 71 0 76 0 V44 H0 Z" fill="white"/></svg>
              <svg class="class-lms-notch-small" viewBox="0 0 66 44" preserveAspectRatio="xMidYMin meet" focusable="false"><path d="M0 0 C3 0 6 0 6 4 A27 27 0 0 0 60 4 C60 0 63 0 66 0 V44 H0 Z" fill="white"/></svg>
            </span>
            <a href="<?= synk_professor_h(synk_professor_class_url_lms($class)) ?>" aria-label="Class overview"<?= in_array($view,['overview','announcements','materials'],true)?' aria-current="page"':'' ?>><i class="bx bx-grid-alt" aria-hidden="true"></i><span>Overview</span></a>
            <a href="<?= synk_professor_h(synk_professor_class_url_lms($class,'students')) ?>" aria-label="Students"<?= $view==='students'?' aria-current="page"':'' ?>><i class="bx bx-group" aria-hidden="true"></i><span>Students</span></a>
            <a href="<?= synk_professor_h(synk_professor_class_url_lms($class,'assessments')) ?>" aria-label="Activities and assessments"<?= $view==='assessments'?' aria-current="page"':'' ?>><i class="bx bx-task" aria-hidden="true"></i><span>Activities</span></a>
            <a href="<?= synk_professor_h(synk_professor_class_url_lms($class,'grading')) ?>" aria-label="Grading system"<?= $view==='grading'?' aria-current="page"':'' ?>><i class="bx bx-slider-alt" aria-hidden="true"></i><span>Grading</span></a>
            <a href="<?= synk_professor_h(synk_professor_class_url_lms($class,'gradebook')) ?>" aria-label="Grade Book"<?= in_array($view,['gradebook','attendance'],true)?' aria-current="page"':'' ?>><i class="bx bx-spreadsheet" aria-hidden="true"></i><span>Grade Book</span></a>
          </nav>
          <?php if ($view === 'students'): ?>
            <?php include __DIR__.'/class_students_view_lms.php'; ?>
          <?php elseif ($view === 'materials'): ?>
            <?php include __DIR__.'/learning_materials_view_lms.php'; ?>
          <?php elseif ($view === 'announcements'): ?>
            <?php include __DIR__.'/announcements_view_lms.php'; ?>
          <?php elseif ($view === 'assessments'): ?>
            <?php include __DIR__ . '/assessments_view_lms.php'; ?>
          <?php elseif ($view === 'grading'): ?>
            <?php include __DIR__ . '/grading_view_lms.php'; ?>
          <?php elseif ($view === 'gradebook'): ?>
            <?php include __DIR__ . '/gradebook_view_lms.php'; ?>
          <?php elseif ($view === 'attendance'): ?>
            <?php include __DIR__ . '/online_attendance_view_lms.php'; ?>
          <?php else: ?>
            <?php include __DIR__ . '/class_overview_lms.php'; ?>
          <?php endif; ?>
        <?php endif; ?>
      </main>
      <?php include __DIR__.'/../footer.php'; ?>
    </div>
  </div>
</div><div class="layout-overlay layout-menu-toggle"></div></div>
<script src="../assets/vendor/libs/jquery/jquery.js"></script><script src="../assets/vendor/libs/popper/popper.js"></script><script src="../assets/vendor/js/bootstrap.js"></script><script src="../assets/vendor/libs/perfect-scrollbar/perfect-scrollbar.js"></script><script src="../assets/vendor/js/menu.js"></script><script src="../assets/js/main.js"></script>
<?php if ($class && in_array($view, ['overview','students','assessments','grading','gradebook','announcements','materials','attendance'], true)): ?><script src="../assets/js/sweetalert2.all.min.js"></script><script src="feedback_lms.js?v=<?= (int)filemtime(__DIR__.'/feedback_lms.js') ?>" defer></script><?php endif; ?>
<?php if ($view === 'students' && $class): ?>
  <script src="student-email-editor.js?v=<?= (int)filemtime(__DIR__.'/student-email-editor.js') ?>" defer></script>
  <script src="class_students_lms.js?v=<?= (int)filemtime(__DIR__.'/class_students_lms.js') ?>" defer></script>
<?php endif; ?>
<?php if ($view === 'materials' && $class && $materialsReady): ?><script src="learning_materials_lms.js?v=<?= (int)filemtime(__DIR__.'/learning_materials_lms.js') ?>" defer></script><?php endif; ?>
<?php if ($view === 'announcements' && $class && $announcementsReady): ?><script src="announcements_lms.js?v=<?= (int)filemtime(__DIR__.'/announcements_lms.js') ?>" defer></script><?php endif; ?>
<?php if ($view === 'overview' && $class): ?><script src="class_overview_lms.js?v=<?= (int)filemtime(__DIR__.'/class_overview_lms.js') ?>" defer></script><?php endif; ?>
<?php if ($view === 'assessments' && $class && $assessmentsReady): ?>
  <script src="content_lms.js?v=<?= (int)filemtime(__DIR__.'/content_lms.js') ?>" defer></script>
  <script src="assessment_paste_lms.js?v=<?= (int)filemtime(__DIR__.'/assessment_paste_lms.js') ?>" defer></script>
  <script src="assessment_bulk_lms.js?v=<?= (int)filemtime(__DIR__.'/assessment_bulk_lms.js') ?>" defer></script>
  <script src="assessment_exam_lms.js?v=<?= (int)filemtime(__DIR__.'/assessment_exam_lms.js') ?>" defer></script>
  <script src="assessments_lms.js?v=<?= (int)filemtime(__DIR__.'/assessments_lms.js') ?>" defer></script>
<?php endif; ?>
<?php if ($view === 'grading' && $class && $gradingReady): ?><script src="grading_lms.js?v=<?= (int)filemtime(__DIR__.'/grading_lms.js') ?>" defer></script><?php endif; ?>
<?php if ($view === 'gradebook' && $class && $gradebookReady): ?><script src="gradebook_lms.js?v=<?= (int)filemtime(__DIR__.'/gradebook_lms.js') ?>" defer></script><?php endif; ?>
<?php if ($view === 'attendance' && $class && $onlineAttendanceReady): ?><script src="../assets/js/online_attendance_lms.js?v=<?= (int)filemtime(__DIR__.'/../assets/js/online_attendance_lms.js') ?>" defer></script><script src="online_attendance_lms.js?v=<?= (int)filemtime(__DIR__.'/online_attendance_lms.js') ?>" defer></script><?php endif; ?>
</body>
</html>
