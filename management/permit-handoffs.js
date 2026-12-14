'use strict';
(() => {
  const panel = document.getElementById('management-permit-handoffs');
  if (!panel) return;
  const config = JSON.parse(document.getElementById('management-config').textContent);
  const notice = document.getElementById('permit-handoff-notice');
  const error = document.getElementById('permit-handoff-error');
  const states = {released:['Released','warning'],returned:['Returned','success']};
  const show = (element, message) => { element.textContent = message; element.hidden = !message; };
  let busy = false;

  panel.addEventListener('click', async event => {
    const button = event.target.closest('[data-permit-action]');
    if (!button || busy) return;
    const row = button.closest('[data-student-id]');
    const name = row.querySelector('[data-permit-name]').textContent;
    const payload = new URLSearchParams({
      action:button.dataset.permitAction, csrf_token:config.csrf_token, college_id:config.college_id,
      campus_id:config.campus_id, organization_id:config.organization_id, term:config.term, exam_term:config.exam_term,
      current_term:config.current_term, current_exam_term:config.current_exam_term,
      current_period_version:config.current_period_version, student_id:row.dataset.studentId
    });
    busy = button.disabled = true;
    show(notice,'');
    show(error,'');
    try {
      const response = await fetch(config.endpoint,{
        method:'POST', credentials:'same-origin', headers:{Accept:'application/json'}, body:payload
      });
      const data = await response.json().catch(() => null);
      const state = data?.permit?.state;
      if (!response.ok || data?.status !== 'ok' || !states[state]) {
        throw new Error(data?.message || 'Unable to confirm the permit update. Try again.');
      }
      row.dataset.permitState = state;
      const badge = row.querySelector('[data-permit-badge]');
      badge.textContent = states[state][0];
      badge.className = 'badge text-wrap bg-label-'+states[state][1];
      for (const date of row.querySelectorAll('[data-permit-date]')) {
        date.textContent = data.permit[date.dataset.permitDate + '_date'] || '—';
      }
      if (state === 'returned') {
        button.replaceWith(document.createTextNode('—'));
        badge.focus();
      } else {
        button.dataset.permitAction = 'permit_return';
        button.textContent = 'Return';
        button.setAttribute('aria-label','Return permit for '+name);
        button.disabled = false;
        button.focus();
      }
      show(notice,data.message+' '+name);
    } catch (failure) {
      show(error,failure.message);
    } finally {
      button.disabled = false;
      busy = false;
    }
  });
})();
