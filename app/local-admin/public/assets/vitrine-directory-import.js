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
    const discountReview = dialog.querySelector('[data-discount-review]');
    const csrf = document.querySelector('meta[name="csrf-token"]').content;
    const tariffUrl = dialog.dataset.tariffExcel;
    const effectiveFrom = form.elements.effectiveFrom;
    const template = dialog.querySelector('[data-price-template]');
    let calendar;
    if (priceSetup) {
      window.VitrineCompactInput.documentDate.bind(effectiveFrom);
      calendar = window.VitrineCalendar.attach(dialog,effectiveFrom,{kind:'date',fullYear:true,required:true});
      effectiveFrom.addEventListener('input',()=>{
        effectiveFrom.removeAttribute('aria-invalid');
        resetReview();
      });
    }
    const reviewControls = [pick,close,fileField,template,effectiveFrom,calendar?.toggle].filter(Boolean);
    const effectiveDate = () => calendar ? calendar.value() : effectiveFrom?.value;
    let url;
    let token = '', busy = false, saved = false;

    if (priceInDirectory) {
      try {
        const published = sessionStorage.getItem('vitrine-tariff-published');
        if (published) {
          sessionStorage.removeItem('vitrine-tariff-published');
          window.PlanexNotifications.show({tone:'success',message:'Тарифы сохранены. ' + published});
        }
      } catch {}
    }
    function setBusy(value) {
      busy = value;
      for (const control of reviewControls) control.disabled = value;
      if (value) calendar?.close();
      submit.disabled = value || !fileField.files.length;
      dialog.setAttribute('aria-busy',String(value));
    }
    function resetReview() {
      token = '';
      output.hidden = true;
      if (discountReview) discountReview.hidden = true;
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
      effectiveFrom?.removeAttribute('aria-invalid');
      updateFilename();
      resetReview();
      dialog.showModal();
    });
    template?.addEventListener('click',async ()=>{
      template.disabled = true;
      try {
        const address = new URL(url,location.href);
        address.searchParams.set('tariffScheme','split');
        await window.VitrineTableExport.downloadFile(address,'Тарифы терминалов');
      } catch (error) {
        report(error);
      } finally {
        template.disabled = busy;
      }
    });
    close.addEventListener('click',()=>dialog.close());
    dialog.addEventListener('cancel',event=>{ if (busy) event.preventDefault(); });
    function openPublishedDate() {
      if (priceInDirectory) {
        location.reload();
        return;
      }
      const page = new URL(location.href);
      if (effectiveFrom) {
        page.searchParams.set('tariffDate',effectiveDate());
        for (const filter of ['tariffPage','tariffQuery','tariffSheet']) page.searchParams.delete(filter);
      } else {
        for (const filter of ['q','client','archive']) page.searchParams.delete(filter);
      }
      location.replace(page);
    }
    dialog.addEventListener('close',()=>{
      calendar?.close();
      if (saved) openPublishedDate();
    });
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
      if (calendar && !effectiveDate()) {
        effectiveFrom.setAttribute('aria-invalid','true');
        effectiveFrom.focus();
        report(new Error('Введите действительную дату начала действия.'));
        return;
      }
      const data = new FormData(form);
      if (calendar) data.set('effectiveFrom',effectiveDate());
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
        if (discountReview) {
          const items = (result.discounts ?? []).map(discount => {
            const item = document.createElement('li');
            item.textContent = discount.label + ' · прайс ' + discount.base + ' ₽ · скидка ' + discount.discount
              + '% · к оплате ' + discount.payment + ' ₽';
            return item;
          });
          discountReview.replaceChildren(...items);
          discountReview.hidden = !items.length;
        }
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
