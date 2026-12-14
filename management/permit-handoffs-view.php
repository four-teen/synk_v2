<?php
if (!isset($permitResults,$term,$currentTerm,$pageUrl)) { http_response_code(404); exit; }
$h = 'synk_management_h';
$states = ['not_released'=>['Not released','secondary'],'released'=>['Released','warning'],'returned'=>['Returned','success']];
$current = $term['period_key'] === $currentTerm['period_key'];
$search = $permitResults['search'];
?>
<section class="card management-panel" id="management-permit-handoffs" aria-label="Student permit search and results">
  <div class="card-body">
    <p class="text-muted mb-3"><?= $h($term['period_text']) ?></p>
    <?php if (!$permitResults['ready']): ?>
      <p class="alert alert-info mb-0">Run the Management permit tracking setup to record releases and returns.</p>
    <?php else: ?>
      <form method="get" action="permit-handoffs.php" class="mb-3">
        <input type="hidden" name="term" value="<?= $h($term['key']) ?>">
        <input type="hidden" name="exam_term" value="<?= $h($term['exam_term']) ?>">
        <label class="form-label" for="permit-handoff-search">Student name or number</label>
        <div class="d-flex gap-2 flex-wrap">
          <input class="form-control flex-grow-1 w-auto" id="permit-handoff-search" name="search" type="search" maxlength="150" required value="<?= $h($search) ?>">
          <button class="btn btn-primary" type="submit">Search</button>
        </div>
      </form>
      <?php if (!$current): ?><p class="text-muted mb-3">Open the current Management period to record new releases. Outstanding permits from this period can still be returned.</p><?php endif; ?>
      <p class="alert alert-success" id="permit-handoff-notice" role="status" hidden></p>
      <p class="alert alert-danger" id="permit-handoff-error" role="alert" hidden></p>
      <?php if ($search !== '' && !$permitResults['rows']): ?><p class="text-muted mb-0">No matching students on this page.</p><?php endif; ?>
      <?php if ($permitResults['rows']): ?>
        <div class="table-responsive">
          <table class="table align-middle mb-0">
            <thead><tr><th scope="col">Student</th><th scope="col">Status</th><th scope="col">Handoff dates</th><th scope="col">Action</th></tr></thead>
            <tbody>
            <?php foreach ($permitResults['rows'] as $student):
                $state = $student['state'];
                $action = $state === 'released' ? 'permit_return' : 'permit_release';
                $label = $state === 'released' ? 'Return' : 'Release';
            ?>
              <tr data-student-id="<?= $student['student_id'] ?>" data-permit-state="<?= $state ?>">
                <th scope="row" class="text-break"><strong data-permit-name><?= $h($student['name']) ?></strong><small class="d-block text-muted"><?= $h($student['student_number']) ?></small></th>
                <td><span class="badge bg-label-<?= $states[$state][1] ?> text-wrap" data-permit-badge tabindex="-1"><?= $states[$state][0] ?></span></td>
                <td><dl class="management-permit-dates">
                  <dt>Released</dt><dd data-permit-date="released"><?= $h($student['released_date'] ?: '—') ?></dd>
                  <dt>Returned</dt><dd data-permit-date="returned"><?= $h($student['returned_date'] ?: '—') ?></dd>
                </dl></td>
                <td><?php if ($state === 'released' || ($state === 'not_released' && $current)): ?>
                  <button type="button" class="btn btn-sm btn-outline-primary" data-permit-action="<?= $action ?>" aria-label="<?= $h($label.' permit for '.$student['name']) ?>"><?= $label ?></button>
                <?php else: ?>—<?php endif; ?></td>
              </tr>
            <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
      <?php if ($permitResults['page'] > 1 || $permitResults['has_next']): ?>
        <nav class="d-flex flex-wrap align-items-center gap-2 mt-3" aria-label="Permit search pages">
          <?php if ($permitResults['page'] > 1): ?><a class="btn btn-sm btn-outline-primary" href="<?= $h($pageUrl('permit-handoffs.php',['search'=>$search,'page'=>$permitResults['page']-1])) ?>">Previous</a><?php endif; ?>
          <span>Page <?= $permitResults['page'] ?></span>
          <?php if ($permitResults['has_next']): ?><a class="btn btn-sm btn-outline-primary" href="<?= $h($pageUrl('permit-handoffs.php',['search'=>$search,'page'=>$permitResults['page']+1])) ?>">Next</a><?php endif; ?>
        </nav>
      <?php endif; ?>
    <?php endif; ?>
  </div>
</section>
