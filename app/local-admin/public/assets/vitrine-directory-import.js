'use strict';
(() => {
  for (const dialog of document.querySelectorAll('[data-directory-import-dialog]')) connect(dialog);

  function connect(dialog) {
    const priceSetup = dialog.hasAttribute('data-terminal-price-dialog');
    const priceInDirectory = priceSetup && !document.querySelector('[data-terminal-tariff-filters]');

    const form = dialog.querySelector('form');
    const submit = dialog.querySelector('[data-import-submit]');
    const pick = dialog.querySelector('[data-import-pick]');
    const filename = dialog.querySelector('[data-import-filename]');
    const fileField = form.elements.workbook;
    const close = dialog.querySelector('[data-import-close]');
    const output = dialog.querySelector('[data-import-result]');
    const csrf = document.querySelector('meta[name="csrf-token"]').content;
    const tariffUrl = dialog.dataset.tariffExcel;
    const effectiveFrom = form.elements.effectiveFrom;
    const templates = [...dialog.querySelectorAll('[data-price-template]')];
    let url;
    let token = '', busy = false, saved = false;

    if (priceInDirectory) {
      try {
        const published = sessionStorage.getItem('vitrine-tariff-published');
        if (published) {
          sessionStorage.removeItem('vitrine-tariff-published');
          window.PlanexNotifications.show({tone:'success',message:'Прайс сохранён. ' + published});
        }
      } catch {}
    }
    function setBusy(value) {
      busy = value;
      for (const control of [pick,close,fileField,...templates]) control.disabled = value;
      if (effectiveFrom) effectiveFrom.disabled = value;
      submit.disabled = value || !fileField.files.length;
      dialog.setAttribute('aria-busy',String(value));
    }
    function resetReview() {
      token = '';
      output.hidden = true;
      submit.textContent = 'Проверить файл';
      submit.disabled = !fileField.files.length;
    }
    function updateFilename() {
      const name = fileField.files[0]?.name;
      filename.textContent = name ?? 'Файл не выбран';
    }
    async function request(options) {
      const response = await fetch(url,options);
      const result = await response.json().catch(()=>null);
      if (!response.ok || !result) throw new Error(result?.error?.message || 'Не удалось обработать Excel.');
      return result;
    }
    function report(error) {
      window.PlanexNotifications.show({tone:'danger',message:error.message});
    }

    document.addEventListener('click',event=>{
      const button = event.target.closest(priceSetup ? '[data-terminal-price-open]' : '[data-directory-import]');
      if (!button || dialog.open || event.defaultPrevented || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
      if (priceSetup) {
        url = button.dataset.priceExcel || tariffUrl;
        if (!url) return;
        event.preventDefault();
        dialog.querySelector('[data-price-title]').textContent = ' — ' + button.dataset.terminalName;
      } else {
        url = tariffUrl || window.VitrineGridScope.url('/api/vitrine/directory-excel');
      }
      if (window.VitrineGrid?.editing()) {
        window.PlanexNotifications.show({tone:'info',message:'Завершите редактирование ячейки перед загрузкой.'});
        return;
      }
      form.reset();
      updateFilename();
      resetReview();
      dialog.showModal();
    });
    for (const template of templates) {
      template.addEventListener('click',async ()=>{
        template.disabled = true;
        try {
          const address = new URL(url,location.href);
          if (template.dataset.priceTemplate==='split') address.searchParams.set('tariffScheme','split');
          await window.VitrineTableExport.downloadFile(address,'Тарифы терминалов');
        } catch (error) {
          report(error);
        } finally {
          template.disabled = busy;
        }
      });
    }
    close.addEventListener('click',()=>dialog.close());
    dialog.addEventListener('cancel',event=>{ if (busy) event.preventDefault(); });
    function openPublishedDate() {
      if (priceInDirectory) {
        location.reload();
        return;
      }
      const page = new URL(location.href);
      if (effectiveFrom) {
        page.searchParams.set('tariffDate',effectiveFrom.value);
        for (const filter of ['tariffPage','tariffQuery','tariffSheet']) page.searchParams.delete(filter);
      } else {
        for (const filter of ['q','client','archive']) page.searchParams.delete(filter);
      }
      location.replace(page);
    }
    dialog.addEventListener('close',()=>{ if (saved) openPublishedDate(); });
    pick.addEventListener('click',()=>fileField.click());
    fileField.addEventListener('change',updateFilename);
    form.addEventListener('change',resetReview);
    form.addEventListener('submit',async event=>{
      event.preventDefault();
      if (busy || saved) return;
      const workbook = fileField.files[0];
      if (!workbook || !/\.xlsx$/i.test(workbook.name) || workbook.size>1_900_000) {
        report(new Error('Выберите файл .xlsx размером до 1,9 МБ.'));
        return;
      }
      const data = new FormData(form);
      if (token) data.set('token',token);
      setBusy(true);
      try {
        const result = await request({method:'POST',headers:{'X-CSRF-Token':csrf},body:data});
        const counts = result.counts;
        output.textContent = effectiveFrom ? 'Терминалов — ' + counts.terminals + ', новых редакций — '
          + counts.updated + ', строк ставок — ' + counts.rows + '.' : 'Новых — ' + counts.added + ', изменённых — ' + counts.updated
          + ', из архива — ' + counts.restored + ', в архив — ' + counts.archived
          + ', без изменений — ' + counts.unchanged + '.';
        output.hidden = false;
        if (token) {
          saved = true;
          if (effectiveFrom) {
            try { sessionStorage.setItem('vitrine-tariff-published',output.textContent); } catch {}
            openPublishedDate();
            return;
          }
          output.textContent = 'Справочник заменён. ' + output.textContent;
          close.textContent = 'Готово';
        } else {
          token = result.token;
          submit.textContent = effectiveFrom ? 'Сохранить тарифы' : 'Заменить справочник';
        }
      } catch (error) {
        resetReview();
        report(error);
      } finally {
        setBusy(false);
        if (saved) {
          submit.hidden = true;
          fileField.disabled = true;
          pick.disabled = true;
          if (effectiveFrom) effectiveFrom.disabled = true;
          close.focus();
        }
      }
    });
  }
})();
