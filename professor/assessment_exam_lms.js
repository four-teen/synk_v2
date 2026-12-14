(() => {
  'use strict';
  window.synkSetupExamGenerator = ({getPeriod, periods, api, request, refresh}) => {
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
    const keyDownload = $('assessmentExamKeyDownload');
    const tosDownload = $('assessmentExamTosDownload');
    const tosRetry = $('assessmentExamTosRetry');
    const tosPending = $('assessmentExamTosPending');
    const fileType = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
    let period, sourcePeriods, controller, assessmentId, requestId, generating;
    let maxExamItems = 100;
    let limits = new Map();

    function showError(message = '') {
      error.textContent = message;
      error.hidden = !message;
    }

    function clearDownload(link) {
      if (link.hasAttribute('href')) URL.revokeObjectURL(link.href);
      link.removeAttribute('href');
      link.removeAttribute('download');
    }

    function setDownload(link, blob, filename) {
      clearDownload(link);
      link.href = URL.createObjectURL(blob);
      link.download = filename;
    }

    function clearResult() {
      [download,keyDownload,tosDownload].forEach(clearDownload);
      assessmentId = null;
      tosDownload.hidden = tosRetry.hidden = tosPending.hidden = true;
      answerKey.value = '';
      result.hidden = true;
    }

    function updateControls() {
      const available = limits.get(source.value) ?? 0;
      const max = Math.min(available,maxExamItems);
      count.max = max || '';
      source.disabled = !!controller || !limits.get('0');
      count.disabled = submit.disabled = !!controller || !max;
      availability.textContent = limits.size
        ? (available ? `${available.toLocaleString('en-PH')} unique multiple-choice ${available === 1 ? 'item' : 'items'} available.`
            + (available > max ? ` Choose up to ${max} for the exam.` : '')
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

    async function wordResponse(action, payload, signal) {
      let response;
      try { response = await request(action,payload,fileType,signal); }
      catch { throw Error('The connection was interrupted. Try again with the same selection.'); }
      if (!response.ok || response.headers.get('Content-Type')?.split(';')[0] !== fileType) {
        const data = await response.json().catch(() => null);
        throw Error(data?.message || 'The workspace did not return the Word file.');
      }
      const filename = response.headers.get('Content-Disposition')?.match(/filename="([a-z0-9_-]+\.docx)"/i)?.[1];
      const blob = await response.blob();
      if (!filename || !blob.size) throw Error('The Word file was incomplete. Try the download again.');
      return {filename,blob,headers:response.headers};
    }

    async function prepareTos(signal) {
      tosRetry.hidden = true;
      tosPending.hidden = false;
      try {
        const {filename,blob} = await wordResponse('exam_tos',{assessment_id:assessmentId},signal);
        if (signal.aborted) return;
        setDownload(tosDownload,blob,filename);
        tosDownload.hidden = false;
      } catch (problem) {
        if (!signal.aborted) {
          tosRetry.hidden = false;
          showError(problem.message);
        }
      } finally {
        if (!signal.aborted) tosPending.hidden = true;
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
      requestId = null;
      clearResult();
      modal.show();
      run('Checking available questions…',async signal => {
        const data = await api('exam_sources',{grading_period:period},signal);
        if (signal.aborted) return;
        maxExamItems = data.max_exam_items || 100;
        limits.set('0',data.item_count);
        for (const item of data.sources) {
          limits.set(String(item.assessment_id),item.item_count);
          const sourcePeriod = period === 'final' ? ` · ${periods[item.grading_period]}` : '';
          source.add(new Option(`${item.title}${sourcePeriod} · ${item.item_count} available`,item.assessment_id));
        }
        status.textContent = '';
      });
    });
    dialog.addEventListener('hide.bs.modal', event => {
      if (generating) {
        event.preventDefault();
        return;
      }
      controller?.abort();
      controller = null;
      clearResult();
    });
    dialog.addEventListener('hidden.bs.modal', () => opener.focus({preventScroll:true}));

    source.addEventListener('change', () => {
      count.value = '';
      requestId = null;
      clearResult();
      showError();
      status.textContent = '';
      updateControls();
    });
    count.addEventListener('input', () => {
      requestId = null;
      clearResult();
      showError();
      status.textContent = '';
    });
    $('assessmentExamForm').addEventListener('submit', event => {
      event.preventDefault();
      if (submit.disabled || !count.reportValidity()) return;
      const itemCount = Number(count.value);
      requestId ??= Array.from(crypto.getRandomValues(new Uint8Array(16)), byte => byte.toString(16).padStart(2,'0')).join('');
      const payload = {grading_period:period,assessment_id:Number(source.value),item_count:itemCount,request_id:requestId};
      clearResult();
      run('Preparing the Word exam and online draft…',async signal => {
        generating = true;
        try {
          const {filename,blob,headers} = await wordResponse('generate_exam',payload,signal);
          const key = headers.get('X-Synk-Exam-Key');
          const id = Number(headers.get('X-Synk-Exam-Assessment'));
          if (signal.aborted) return;
          if (!Number.isSafeInteger(id) || id < 1 || !key || key.length !== itemCount || !/^[A-F]+$/.test(key)) {
            throw Error('The exam response was incomplete. Try again with the same selection.');
          }
          assessmentId = id;
          requestId = null;
          const keyFilename = filename.replace(/\.docx$/i,'-Answer-Key.txt');
          answerKey.value = filename + '\n\n' + [...key].map((letter,index) => `${index+1}. ${letter}`).join('\n');
          setDownload(download,blob,filename);
          setDownload(keyDownload,new Blob([answerKey.value.replace(/\n/g,'\r\n')+'\r\n'],{type:'text/plain;charset=utf-8'}),keyFilename);
          result.hidden = false;
          status.textContent = `Online exam draft created with ${itemCount} ${itemCount === 1 ? 'item' : 'items'}.`;
          keyDownload.click();
          download.focus();
          refresh().catch(() => {
            if (assessmentId === id) status.textContent += ' Use Refresh to update the assessment list.';
          });
        } finally {
          generating = false;
        }
        await prepareTos(signal);
      });
    });

    tosRetry.addEventListener('click',() => run(status.textContent,prepareTos));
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
