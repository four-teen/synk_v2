(() => {
  'use strict';
  const $ = id => document.getElementById(id);
  const root = $('studentOnlineAttendance');
  if (!root) return;
  const config = JSON.parse($('studentOnlineAttendanceConfig').textContent);
  const {escape, labels, periods, dateTime, request} = window.synkOnlineAttendanceLms;
  const picker = $('studentOaSubject');
  let selectedFromLink = '';
  try { selectedFromLink = decodeURIComponent(location.hash.slice(1)).replace(/,$/, ''); } catch {}
  let subjects = [];
  let busy = false;
  let timer;
  let loaded = false;

  function activeSession(session) {
    return session.state === 'open' && !session.checked_in_at && session.result === 'pending';
  }
  function timeMarkup(value) {
    return `<time datetime="${escape(value)}">${dateTime(value)}</time>`;
  }
  function sessionMarkup(session) {
    const result = session.state === 'scheduled' ? 'scheduled' : session.result;
    return `<li class="student-oa-session">
      <div class="student-oa-session-details">
        <h3>${escape(session.title || 'Attendance session')}</h3>
        <p class="student-oa-period">${periods[session.grading_period]}</p>
        <dl class="student-oa-window">
          <div><dt>Attendance Released</dt><dd>${timeMarkup(session.opens_at)}</dd></div>
          <div><dt>Due Date</dt><dd>${timeMarkup(session.closes_at)}</dd></div>
        </dl>
        ${session.checked_in_at ? `<p class="student-oa-recorded">Checked in ${timeMarkup(session.checked_in_at)}</p>` : ''}
      </div>
      <div class="student-oa-status">
        <span class="student-oa-pill" data-state="${result}">${labels[result]}</span>
        ${activeSession(session) ? `<button class="btn student-attendance-live" type="button" data-student-oa-checkin="${session.session_id}">Check in</button>` : ''}
      </div>
    </li>`;
  }
  function subjectMarkup(subject) {
    let present = 0, absent = 0;
    for (const session of subject.sessions) {
      if (session.result === 'present') present++;
      if (session.result === 'absent') absent++;
    }
    const details = [subject.section, subject.instructor].filter(Boolean).map(escape).join(' · ');
    return `<section class="card student-oa-subject">
      <header class="student-oa-card-heading">
        <div class="student-oa-subject-name">
          <h2>${escape(subject.subject_code)} ${escape(subject.title)}</h2>
          ${details ? `<p>${details}</p>` : ''}
        </div>
        <dl class="student-oa-totals" aria-label="Recorded attendance totals">
          <div><dt>Present</dt><dd data-attendance-count="present">${present}</dd></div>
          <div><dt>Absent</dt><dd data-attendance-count="absent">${absent}</dd></div>
          <div><dt>Total</dt><dd data-attendance-count="total">${present + absent}</dd></div>
        </dl>
      </header>
      ${subject.sessions.length ? `<ul>${subject.sessions.map(sessionMarkup).join('')}</ul>`
        : '<p class="student-oa-empty">No attendance sessions for this class.</p>'}
    </section>`;
  }
  function render() {
    const filtered = subjects.filter(subject => !picker.value || subject.subject_key === picker.value);
    $('studentOaList').innerHTML = filtered.length ? filtered.map(subjectMarkup).join('')
      : '<p class="card student-oa-empty-state">No online attendance sessions in your current subjects.</p>';
    updateControls();
  }
  function updateControls() {
    $('studentOaRefresh').disabled = busy;
    root.querySelectorAll('[data-student-oa-checkin]').forEach(button => { button.disabled = busy; });
  }
  function setBoundaryTimer(serverTime) {
    clearTimeout(timer);
    const now = Date.parse(serverTime);
    let next = Infinity;
    for (const subject of subjects) {
      for (const session of subject.sessions) {
        if (session.state !== 'scheduled' && session.state !== 'open') continue;
        const boundary = Date.parse(session.state === 'scheduled' ? session.opens_at : session.closes_at);
        if (boundary > now) next = Math.min(next,boundary);
      }
    }
    if (Number.isFinite(next)) timer = setTimeout(load,Math.min(2147483647,next-now+250));
  }
  async function task(action) {
    if (busy) return;
    busy = true;
    updateControls();
    $('studentOaError').hidden = true;
    try { await action(); }
    catch (error) {
      $('studentOaNotice').textContent = '';
      $('studentOaError').textContent = error.message;
      $('studentOaError').hidden = false;
    } finally {
      busy = false;
      updateControls();
    }
  }
  function load() {
    if (busy) {
      clearTimeout(timer);
      timer = setTimeout(load,1000);
      return;
    }
    task(async () => {
      $('studentOaNotice').textContent = 'Loading attendance…';
      const data = await request(config,'list');
      subjects = data.subjects;
      const old = loaded ? picker.value : selectedFromLink;
      const choices = new Map(subjects.map(subject => [subject.subject_key, `${subject.subject_code} · ${subject.instructor}`]));
      picker.replaceChildren(new Option('All subjects',''),...Array.from(choices,([key,label]) => new Option(label,key)));
      if (choices.has(old)) picker.value = old;
      loaded = true;
      $('studentOaFilter').hidden = choices.size < 2;
      $('studentOaNotice').textContent = '';
      render();
      setBoundaryTimer(data.server_time);
    });
  }
  picker.addEventListener('change',render);
  $('studentOaRefresh').addEventListener('click',load);
  root.addEventListener('click',event => {
    const button = event.target.closest('[data-student-oa-checkin]');
    if (!button) return;
    task(async () => {
      const sessionId = Number(button.dataset.studentOaCheckin);
      const data = await request(config,'check_in',{session_id:sessionId});
      for (const subject of subjects) {
        const session = subject.sessions.find(session => session.session_id === sessionId);
        if (session) Object.assign(session,{state:data.state,result:data.result,checked_in_at:data.checked_in_at});
      }
      render();
      $('studentOaNotice').textContent = data.checked_in_at ? `Check-in recorded at ${dateTime(data.checked_in_at)}.` : '';
      setBoundaryTimer(data.server_time);
    });
  });
  load();
})();
