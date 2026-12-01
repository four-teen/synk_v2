(() => {
  'use strict';
  window.synkSetupExamGenerator = ({getPeriod, periods, api, request}) => {
    const $ = id => document.getElementById(id);
    const opener = $('assessmentExamOpen');
    const dialog = $('assessmentExamModal');
    const modal = new bootstrap.Modal(dialog);
    const source = $('assessmentExamSource');
    const count = $('assessmentExamCount');
    const submit = $('assessmentExamGenerate');
    const availability = $('assessmentExamAvailable');
    const status = $('assessmentExamStatus');
    const error = $('assessmentExamError');
    const result = $('assessmentExamResult');
    const download = $('assessmentExamDownload');
    const answerKey = $('assessmentExamKey');
    const fileType = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
    let period, sourcePeriods, controller, objectUrl;
    let limits = new Map();

    function showError(message = '') {
      error.textContent = message;
      error.hidden = !message;
    }

    function clearResult() {
      if (objectUrl) URL.revokeObjectURL(objectUrl);
      objectUrl = null;
      download.removeAttribute('href');
      download.removeAttribute('download');
      answerKey.value = '';
      result.hidden = true;
    }

    function updateControls() {
      const max = limits.get(source.value) ?? 0;
      count.max = max || '';
      source.disabled = !!controller || !limits.get('0');
      count.disabled = submit.disabled = !!controller || !max;
      availability.textContent = limits.size
        ? (max ? `${max.toLocaleString('en-PH')} unique multiple-choice ${max === 1 ? 'item' : 'items'} available.`
          : `No eligible multiple-choice questions in ${sourcePeriods}.`)
        : '';
    }

    async function run(message, work) {
      if (controller) return;
      const current = new AbortController();
      controller = current;
      showError();
      status.textContent = message;
      updateControls();
      try { await work(current.signal); }
      catch (problem) {
        if (current.signal.aborted) return;
        status.textContent = '';
        showError(problem.message);
      } finally {
        if (controller === current) {
          controller = null;
          updateControls();
        }
      }
    }

    opener.addEventListener('click', () => {
      period = getPeriod();
      const periodName = periods[period];
      sourcePeriods = period === 'final' ? 'Midterm and Final' : periodName;
      $('assessmentExamTitle').textContent = `Generate ${periodName} exam`;
      limits = new Map();
      source.replaceChildren(new Option(`All ${sourcePeriods} assessments`,'0'));
      count.value = '';
      clearResult();
      modal.show();
      run('Checking available questions…',async signal => {
        const data = await api('exam_sources',{grading_period:period},signal);
        if (signal.aborted) return;
        limits.set('0',data.item_count);
        for (const item of data.sources) {
          limits.set(String(item.assessment_id),item.item_count);
          const sourcePeriod = period === 'final' ? ` · ${periods[item.grading_period]}` : '';
          source.add(new Option(`${item.title}${sourcePeriod} · ${item.item_count} available`,item.assessment_id));
        }
        status.textContent = '';
      });
    });
    dialog.addEventListener('hide.bs.modal', () => {
      controller?.abort();
      controller = null;
      clearResult();
    });
    dialog.addEventListener('hidden.bs.modal', () => opener.focus({preventScroll:true}));

    source.addEventListener('change', () => {
      count.value = '';
      clearResult();
      showError();
      status.textContent = '';
      updateControls();
    });
    count.addEventListener('input', () => {
      clearResult();
      showError();
      status.textContent = '';
    });
    $('assessmentExamForm').addEventListener('submit', event => {
      event.preventDefault();
      if (submit.disabled || !count.reportValidity()) return;
      const itemCount = Number(count.value);
      const payload = {grading_period:period,assessment_id:Number(source.value),item_count:itemCount};
      clearResult();
      run('Preparing the Word exam…',async signal => {
        let response;
        try { response = await request('generate_exam',payload,fileType,signal); }
        catch { throw Error('The connection was interrupted. Try generating the exam again.'); }
        if (!response.ok || response.headers.get('Content-Type')?.split(';')[0] !== fileType) {
          const data = await response.json().catch(() => null);
          throw Error(data?.message || 'The workspace did not return a Word exam.');
        }
        const filename = response.headers.get('Content-Disposition')?.match(/filename="([a-z0-9_-]+\.docx)"/i)?.[1];
        const key = response.headers.get('X-Synk-Exam-Key');
        const blob = await response.blob();
        if (signal.aborted) return;
        if (!filename || !key || key.length !== itemCount || !/^[A-F]+$/.test(key) || !blob.size) {
          throw Error('The Word exam or its answer key was incomplete. Try generating it again.');
        }
        objectUrl = URL.createObjectURL(blob);
        download.href = objectUrl;
        download.download = filename;
        answerKey.value = filename + '\n\n' + [...key].map((letter,index) => `${index+1}. ${letter}`).join('\n');
        result.hidden = false;
        status.textContent = `Exam ready with ${itemCount.toLocaleString('en-PH')} ${itemCount === 1 ? 'item' : 'items'}.`;
        download.focus();
      });
    });
    $('assessmentExamCopy').addEventListener('click', async () => {
      try {
        await navigator.clipboard.writeText(answerKey.value);
        status.textContent = 'Answer key copied.';
      } catch {
        answerKey.focus();
        answerKey.select();
        status.textContent = 'The answer key is selected. Use your device’s Copy command.';
      }
    });
  };
})();
