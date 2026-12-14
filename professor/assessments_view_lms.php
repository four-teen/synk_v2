<?php
if (!isset($class, $assessmentsReady) || $view !== 'assessments' || ($_SESSION['role'] ?? '') !== 'professor') { http_response_code(404); return; }
?>
<section class="assessment-workspace" id="assessmentWorkspace" aria-labelledby="assessmentWorkspaceTitle">
  <div class="assessment-heading">
    <div><p class="assessment-eyebrow">CLASSWORK</p><h2 id="assessmentWorkspaceTitle">Activities &amp; assessments</h2><p>Create and reuse quizzes, exams, and assignments for each grading period.</p></div>
    <?php if ($assessmentsReady): ?><button type="button" class="btn btn-primary" id="assessmentNew"><i class="bx bx-plus me-1" aria-hidden="true"></i>Create draft</button><?php endif; ?>
  </div>
  <p class="assessment-stage-note"><i class="bx bx-edit-alt" aria-hidden="true"></i>Drafts are private. You can edit published assessments at any time. Changes apply to new attempts; students who have started keep their original questions, answers, and timer.</p>
  <?php if (!$assessmentsReady): ?>
    <div class="lms-feedback-state" role="status">The assessment workspace needs to be set up. Ask your administrator to prepare LMS assessment storage.</div>
  <?php else: ?>
    <div id="assessmentLibrary">
      <div class="assessment-class-followup"><div><strong>Class submission report</strong><p>Generate once for this class. Each student is listed with all outstanding assessments.</p></div><button type="button" class="btn btn-primary" id="assessmentGenerateFollowup"><i class="bx bx-list-check" aria-hidden="true"></i>Generate submission report</button></div>
      <div class="assessment-period-bar">
        <div class="assessment-periods" role="group" aria-label="Grading period">
          <button type="button" data-period="midterm" class="is-active" aria-pressed="true"><span class="assessment-period-label"><i class="bx bx-sun" aria-hidden="true"></i>Midterm</span><span class="assessment-period-count" id="assessmentMidtermCount" title="Midterm assessments">0</span></button>
          <button type="button" data-period="final" aria-pressed="false"><span class="assessment-period-label"><i class="bx bx-flag" aria-hidden="true"></i>Final</span><span class="assessment-period-count" id="assessmentFinalCount" title="Final assessments">0</span></button>
        </div>
        <button type="button" class="btn btn-outline-primary" id="assessmentExamOpen" aria-haspopup="dialog" aria-controls="assessmentExamModal"><i class="bx bx-file" aria-hidden="true"></i>Generate exam</button>
      </div>
      <div class="assessment-toolbar">
        <div class="assessment-search"><label for="assessmentSearch" class="visually-hidden">Search assessment title or topic</label><i class="bx bx-search" aria-hidden="true"></i><input type="search" class="form-control" id="assessmentSearch" maxlength="200" placeholder="Search title or topic"></div>
        <div><label for="assessmentTypeFilter" class="visually-hidden">Filter by type</label><select class="form-select" id="assessmentTypeFilter"><option value="all">All types</option><option value="quiz">Quizzes</option><option value="exam">Exams</option><option value="assignment">Assignments</option></select></div>
        <button class="btn btn-outline-secondary" type="button" id="assessmentRefresh" aria-label="Refresh assessment list"><i class="bx bx-refresh" aria-hidden="true"></i></button>
      </div>
      <div id="assessmentList" class="assessment-list" aria-live="polite" aria-busy="true"><div class="card assessment-empty">Loading assessments...</div></div>
    </div>
    <div id="assessmentEditor" hidden>
      <div class="assessment-editor-heading">
        <div><button class="assessment-text-button" type="button" id="assessmentBack"><i class="bx bx-arrow-back" aria-hidden="true"></i>All assessments</button><h3 id="assessmentEditorTitle">New assessment</h3><span class="assessment-save-state" id="assessmentSaveState" role="status">Not saved yet</span></div>
        <div class="assessment-actions">
          <button type="button" class="btn btn-outline-primary" id="assessmentAddQuestion" data-assessment-question-add><i class="bx bx-plus" aria-hidden="true"></i>Add question</button>
          <button type="button" class="btn btn-outline-primary" id="assessmentAddBulk" data-assessment-bulk-open aria-haspopup="dialog" aria-controls="assessmentBulkModal"><i class="bx bx-list-plus" aria-hidden="true"></i>Add bulk questions</button>
          <button type="button" class="btn btn-outline-primary" id="assessmentPreview">Preview</button><button type="submit" form="assessmentForm" class="btn btn-primary" id="assessmentSave">Save draft</button><button type="submit" form="assessmentForm" class="btn btn-success" id="assessmentPublish">Publish</button>
        </div>
      </div>
      <p class="assessment-stage-note" id="assessmentLiveNote" role="note" hidden></p>
      <form id="assessmentForm">
        <div class="assessment-editor-grid">
          <div class="assessment-content">
            <section class="card assessment-form-card" aria-labelledby="assessmentContentTitle">
              <h4 id="assessmentContentTitle">Assessment details</h4>
              <div class="mb-3"><label class="form-label" for="assessmentTitle">Title <span aria-hidden="true">*</span></label><input class="form-control" id="assessmentTitle" type="text" maxlength="200" required placeholder="e.g. Quiz 1: Variables and data types"></div>
              <div><label class="form-label" for="assessmentInstructions">Instructions</label><textarea class="form-control" id="assessmentInstructions" rows="5" maxlength="20000" placeholder="Explain what students should do. For assignments, describe the expected work."></textarea></div>
            </section>
            <section id="assessmentQuestionsSection" aria-labelledby="assessmentQuestionsTitle">
              <div class="assessment-question-heading"><div><h4 id="assessmentQuestionsTitle">Questions</h4><p>Choose a type, set points, and prepare the answer key.</p></div><span class="assessment-total" id="assessmentQuestionTotal">0 questions / 0 points</span></div>
              <div class="assessment-question-empty" id="assessmentQuestionsEmpty" role="status"><i class="bx bx-help-circle" aria-hidden="true"></i><p><strong>No questions yet.</strong> Add a question or paste a batch from the action bar.</p></div>
              <div id="assessmentQuestions" class="assessment-questions"></div>
              <p class="assessment-help mt-2">Drafts can start without questions. Short answers accept the alternatives you list; essays require manual grading.</p>
            </section>
            <div class="card assessment-form-card" id="assessmentAssignmentNote" hidden><h4>Assignment instructions</h4><p class="assessment-help mb-0">Describe the work and set its total points in Settings. Students submit a written response. File attachments will be added separately.</p></div>
          </div>
          <aside class="card assessment-form-card assessment-settings" aria-labelledby="assessmentSettingsTitle">
            <h4 id="assessmentSettingsTitle">Settings</h4>
            <div><label class="form-label" for="assessmentPeriod">Grading period</label><select class="form-select" id="assessmentPeriod"><option value="midterm">Midterm</option><option value="final">Final</option></select></div>
            <div><label class="form-label" for="assessmentType">Type</label><select class="form-select" id="assessmentType"><option value="quiz">Quiz</option><option value="exam">Exam</option><option value="assignment">Assignment</option></select></div>
            <div><label class="form-label" for="assessmentTopic">Topic <span class="text-muted">(optional)</span></label><input class="form-control" id="assessmentTopic" type="text" maxlength="120" placeholder="e.g. Programming fundamentals"></div>
            <div id="assessmentAssignmentPoints" hidden><label class="form-label" for="assessmentPoints">Total points</label><input class="form-control" id="assessmentPoints" type="number" min="0.01" max="10000" step="0.01" value="100"></div>
            <div><label class="form-label" for="assessmentOpens">Opens <span class="text-muted">(optional)</span></label><input class="form-control" id="assessmentOpens" type="datetime-local" min="2000-01-01T00:00" max="2100-12-31T23:59"></div>
            <div><label class="form-label" for="assessmentDue">Due <span class="text-muted">(optional)</span></label><input class="form-control" id="assessmentDue" type="datetime-local" min="2000-01-01T00:00" max="2100-12-31T23:59"></div>
            <div id="assessmentTimer"><label class="form-label" for="assessmentTimeLimit">Time limit <span class="text-muted">(optional)</span></label><div class="input-group"><input class="form-control" id="assessmentTimeLimit" type="number" min="1" max="240" step="1" placeholder="No limit"><span class="input-group-text">min</span></div></div>
            <p class="assessment-help mb-0" id="assessmentSettingsHelp">Dates use Philippine time (Asia/Manila). Saving a draft does not publish it.</p>
          </aside>
        </div>
      </form>
      <div class="assessment-floating-actions" id="assessmentFloatingActions" role="group" aria-label="Unsaved assessment actions" hidden>
        <span class="assessment-floating-state" id="assessmentFloatingState">Not saved yet</span>
        <div class="assessment-actions">
          <button type="button" class="btn btn-outline-primary" id="assessmentAddQuestionBottom" data-assessment-question-add><i class="bx bx-plus" aria-hidden="true"></i>Add question</button>
          <button type="button" class="btn btn-outline-primary" id="assessmentAddBulkBottom" data-assessment-bulk-open aria-haspopup="dialog" aria-controls="assessmentBulkModal"><i class="bx bx-list-plus" aria-hidden="true"></i>Add bulk questions</button>
          <button type="button" class="btn btn-outline-primary" id="assessmentPreviewBottom">Preview</button><button type="submit" form="assessmentForm" class="btn btn-primary" id="assessmentSaveBottom">Save draft</button><button type="submit" form="assessmentForm" class="btn btn-success" id="assessmentPublishBottom">Publish</button>
        </div>
      </div>
    </div>
    <div class="modal fade assessment-bulk-modal" id="assessmentBulkModal" tabindex="-1" aria-labelledby="assessmentBulkTitle" aria-hidden="true">
      <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable modal-fullscreen-sm-down">
        <div class="modal-content">
          <div class="modal-header">
            <div class="assessment-bulk-heading"><span class="assessment-bulk-icon" aria-hidden="true"><i class="bx bx-list-plus"></i></span><h5 class="modal-title" id="assessmentBulkTitle">Add bulk questions</h5></div>
            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close bulk question import"></button>
          </div>
          <div class="modal-body" id="assessmentBulkBody">
            <p id="assessmentBulkMessage" class="assessment-bulk-message" role="alert" hidden></p>
            <section id="assessmentBulkPaste">
              <label class="form-label" for="assessmentBulkSource">Paste your quiz</label>
              <p class="assessment-bulk-help" id="assessmentBulkHelp">Start each question with a number. Put its choices on separate lines and include the correct answer.</p>
              <textarea class="form-control assessment-code-input" id="assessmentBulkSource" rows="13" spellcheck="false" autocapitalize="off" aria-describedby="assessmentBulkHelp assessmentBulkRoom" placeholder="1. Write or paste a question&#10;A. First choice&#10;B. Second choice&#10;Answer: B"></textarea>
              <p class="assessment-bulk-help mt-2 mb-0" id="assessmentBulkRoom"></p>
            </section>
            <section class="assessment-bulk-progress" id="assessmentBulkProgress" aria-labelledby="assessmentBulkProgressTitle" hidden>
              <div class="assessment-bulk-heading"><span class="assessment-bulk-icon" aria-hidden="true"><i class="bx bx-loader-alt" id="assessmentBulkProgressIcon"></i></span><div><h6 id="assessmentBulkProgressTitle">Checking questions</h6><p id="assessmentBulkCurrent" role="status"></p></div></div>
              <progress id="assessmentBulkBar" value="0" max="1" aria-label="Questions checked"></progress>
              <ul id="assessmentBulkChecked" class="assessment-bulk-checked" aria-label="Individual question checks"></ul>
            </section>
            <section id="assessmentBulkReview" aria-labelledby="assessmentBulkReviewTitle" hidden>
              <div class="assessment-bulk-review-head">
                <div><h6 id="assessmentBulkReviewTitle" tabindex="-1">Review questions</h6><p class="assessment-bulk-help mb-0" id="assessmentBulkSummary"></p></div>
                <div><label class="form-label" for="assessmentBulkPoints">Points per question</label><input type="number" class="form-control" id="assessmentBulkPoints" min="0.01" max="10000" step="0.01" value="1" required></div>
              </div>
              <details class="assessment-bulk-notes" id="assessmentBulkNotes" hidden><summary id="assessmentBulkNotesLabel">Detected quiz details</summary><div id="assessmentBulkNotesBody"></div></details>
              <ul class="assessment-bulk-list" id="assessmentBulkList" aria-label="Questions to review"></ul>
            </section>
          </div>
          <div class="modal-footer">
            <p id="assessmentBulkSelection" class="assessment-bulk-help assessment-bulk-selection" role="status" hidden></p>
            <button type="button" class="btn btn-outline-secondary" id="assessmentBulkCancel" data-bs-dismiss="modal">Cancel</button>
            <button type="button" class="btn btn-outline-secondary" id="assessmentBulkEdit" hidden>Edit paste</button>
            <button type="button" class="btn btn-primary" id="assessmentBulkProcess">Process questions</button>
            <button type="button" class="btn btn-primary" id="assessmentBulkAdd" hidden>Add questions</button>
          </div>
        </div>
      </div>
    </div>
    <div class="modal fade" id="assessmentPreviewModal" tabindex="-1" aria-labelledby="assessmentPreviewTitle" aria-hidden="true">
      <div class="modal-dialog modal-lg modal-dialog-scrollable"><div class="modal-content">
        <div class="modal-header"><div><p class="assessment-eyebrow mb-1">PROFESSOR PREVIEW</p><h5 class="modal-title" id="assessmentPreviewTitle">Assessment preview</h5></div><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close preview"></button></div>
        <div class="modal-body"><div class="form-check form-switch mb-4"><input class="form-check-input" type="checkbox" id="assessmentShowAnswers"><label class="form-check-label" for="assessmentShowAnswers">Show answer key</label></div><div id="assessmentPreviewBody"></div></div>
        <div class="modal-footer"><span class="assessment-help me-auto">Preview only. Responses are not recorded.</span><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Close</button></div>
      </div></div>
    </div>
    <div class="modal fade" id="assessmentScheduleModal" tabindex="-1" aria-labelledby="assessmentScheduleTitle" aria-hidden="true">
      <div class="modal-dialog modal-dialog-centered"><form class="modal-content" id="assessmentScheduleForm">
        <div class="modal-header"><h5 class="modal-title" id="assessmentScheduleTitle">Assessment schedule</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close schedule"></button></div>
        <div class="modal-body">
          <p id="assessmentScheduleName" class="assessment-plain-text"></p>
          <div class="mb-3"><label class="form-label" for="assessmentScheduleStart">Start <span class="text-muted">(optional)</span></label><input class="form-control" id="assessmentScheduleStart" type="datetime-local" min="2000-01-01T00:00" max="2100-12-31T23:59" aria-describedby="assessmentScheduleHelp"></div>
          <div class="mb-3"><label class="form-label" for="assessmentScheduleEnd">End <span class="text-muted">(optional)</span></label><input class="form-control" id="assessmentScheduleEnd" type="datetime-local" min="2000-01-01T00:00" max="2100-12-31T23:59" aria-describedby="assessmentScheduleHelp"></div>
          <p class="assessment-help mb-2" id="assessmentScheduleHelp">Dates use Philippine time (Asia/Manila). Start is when students can open the assessment; end is its due date. Leave a field blank to remove that date.</p>
          <p class="assessment-help mb-0" id="assessmentScheduleNote"></p>
        </div>
        <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-primary">Save schedule</button></div>
      </form></div>
    </div>
    <div class="modal fade" id="assessmentDuplicateModal" tabindex="-1" aria-labelledby="assessmentDuplicateTitle" aria-hidden="true">
      <div class="modal-dialog modal-dialog-centered"><form class="modal-content" id="assessmentDuplicateForm">
        <div class="modal-header"><h5 class="modal-title" id="assessmentDuplicateTitle">Duplicate assessment</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
        <div class="modal-body"><p id="assessmentDuplicateName" class="assessment-plain-text"></p><label class="form-label" for="assessmentDuplicatePeriod">Grading period for the copy</label><select class="form-select" id="assessmentDuplicatePeriod"><option value="midterm">Midterm</option><option value="final">Final</option></select><p class="assessment-help mt-3 mb-0">Creates a private draft with the same questions and answer key. Opening and due dates are cleared.</p></div>
        <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-primary">Create copy</button></div>
      </form></div>
    </div>
    <div class="modal fade" id="assessmentSubmissionsModal" tabindex="-1" aria-labelledby="assessmentSubmissionsTitle" aria-hidden="true"><div class="modal-dialog modal-lg modal-dialog-scrollable"><div class="modal-content"><div class="modal-header"><h5 class="modal-title" id="assessmentSubmissionsTitle">Student responses</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div><div class="modal-body" id="assessmentSubmissionsBody"></div><div class="modal-footer"><span class="assessment-help me-auto">Responses are saved. Grading and grade release will be added with the gradebook.</span><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Close</button></div></div></div></div>
    <div class="modal fade assessment-exam-modal" id="assessmentExamModal" tabindex="-1" aria-labelledby="assessmentExamTitle" aria-hidden="true">
      <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <form class="modal-content" id="assessmentExamForm">
          <div class="modal-header">
            <h5 class="modal-title" id="assessmentExamTitle">Generate exam</h5>
            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
          </div>
          <div class="modal-body">
            <div class="mb-3">
              <label class="form-label" for="assessmentExamSource">Question source</label>
              <select class="form-select" id="assessmentExamSource" disabled></select>
            </div>
            <label class="form-label" for="assessmentExamCount">Number of items</label>
            <input type="number" class="form-control" id="assessmentExamCount" min="1" step="1" required disabled aria-describedby="assessmentExamAvailable">
            <p class="assessment-help mb-0 mt-2" id="assessmentExamAvailable" role="status"></p>
            <p class="assessment-help mb-0 mt-2">Questions are numbered by chapter. The generator adjusts the TOS counts to fit the available questions and saves a matching private online exam draft.</p>
            <div class="alert alert-danger mt-3 mb-0" id="assessmentExamError" role="alert" hidden></div>
            <p class="assessment-help mb-0 mt-2" id="assessmentExamStatus" role="status"></p>
            <section class="assessment-exam-result" id="assessmentExamResult" aria-labelledby="assessmentExamKeyLabel" hidden>
              <div class="assessment-exam-result-actions">
                <a class="btn btn-outline-primary" id="assessmentExamDownload" download><i class="bx bx-download" aria-hidden="true"></i>Download Word</a>
                <a class="btn btn-outline-primary" id="assessmentExamKeyDownload" download><i class="bx bx-download" aria-hidden="true"></i>Download answer key</a>
                <a class="btn btn-outline-primary" id="assessmentExamTosDownload" download hidden><i class="bx bx-download" aria-hidden="true"></i>Download TOS (Word)</a>
                <button type="button" class="btn btn-outline-primary" id="assessmentExamTosRetry" hidden>Retry TOS</button>
                <button type="button" class="btn btn-outline-secondary" id="assessmentExamCopy"><i class="bx bx-copy" aria-hidden="true"></i>Copy answer key</button>
              </div>
              <p class="assessment-help mb-0 mt-2" id="assessmentExamTosPending" role="status" hidden>Preparing the Table of Specification…</p>
              <label class="form-label mt-3" id="assessmentExamKeyLabel" for="assessmentExamKey">Answer key</label>
              <textarea class="form-control" id="assessmentExamKey" rows="5" readonly></textarea>
            </section>
          </div>
          <div class="modal-footer">
            <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Close</button>
            <button type="submit" class="btn btn-primary" id="assessmentExamGenerate" disabled>Generate exam</button>
          </div>
        </form>
      </div>
    </div>
    <script id="assessmentConfig" type="application/json"><?= json_encode(['csrf_token'=>(string)$_SESSION['lms_assessment_csrf'], 'endpoint'=>'assessments_api_lms.php', 'context'=>array_intersect_key($_GET, array_flip(['offering_id','ay_id','semester','view','signature']))], JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?></script>
    <?php require __DIR__.'/assessment_followup_view_lms.php'; ?>
  <?php endif; ?>
</section>
<?php if ($assessmentsReady): ?><div id="assessmentWriteAnnouncement" class="visually-hidden" role="status"></div><?php endif; ?>
