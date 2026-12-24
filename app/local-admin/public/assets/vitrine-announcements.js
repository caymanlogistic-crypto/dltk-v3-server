(() => {
  'use strict';
  const dialog = document.getElementById('workspace-announcements');
  if (!dialog || dialog.dataset.announcementsMounted) return;
  dialog.dataset.announcementsMounted = 'true';

  const tones = {info:'Синий', warning:'Жёлтый', danger:'Красный', success:'Зелёный'};
  const groups = {all:'Все активные сотрудники', managers:'Менеджеры', logists:'Логисты', dispatchers:'Диспетчеры'};
  const dateFormat = new Intl.DateTimeFormat('ru-RU', {
    day:'2-digit',month:'2-digit',year:'numeric',hour:'2-digit',minute:'2-digit',timeZone:'Europe/Moscow'
  });
  const csrf = document.querySelector('meta[name="csrf-token"]').content;
  const endpoint = dialog.dataset.announcementEndpoint;
  const panels = {
    compose:dialog.querySelector('[data-announcement-compose]'),
    list:dialog.querySelector('[data-announcement-list-view]')
  };
  const nav = dialog.querySelector('[data-announcement-navigation]');
  const heading = document.getElementById('workspace-announcement-title');
  const list = dialog.querySelector('[data-announcement-list]');
  const status = dialog.querySelector('[data-announcement-list-status]');
  const more = dialog.querySelector('[data-announcement-more]');
  const modalFocus = new WeakMap();
  let view = 'mine', opener, cursor, listRun = 0;
  let visibleNotice, polling = false, pollTimer, pollGeneration = 0;

  function element(tag, text, className) {
    const node = document.createElement(tag);
    if (text) node.textContent = text;
    if (className) node.className = className;
    return node;
  }
  function button(label, type = 'secondary') {
    const node = element('button',label,'btn btn-' + type);
    node.type = 'button';
    return node;
  }
  function date(value) {
    return dateFormat.format(new Date(value.replace(' ','T') + 'Z')) + ' МСК';
  }
  function scheduleInput(value) {
    // All values accepted by this field use Moscow time. MySQL stores UTC.
    return new Date(Date.parse(value.replace(' ','T') + 'Z') + 10800000).toISOString().slice(0,16);
  }
  function notice(message, tone = 'danger') {
    window.PlanexNotifications.show({message,tone});
  }
  async function api(action, body, query = {}) {
    const url = new URL(endpoint,location.href);
    const options = {headers:{Accept:'application/json','X-CSRF-Token':csrf}, cache:'no-store'};
    if (body) {
      options.method = 'POST';
      options.headers['Content-Type'] = 'application/json';
      options.body = JSON.stringify({action,...body});
    } else {
      url.search = new URLSearchParams({view:action,...query});
    }
    const response = await fetch(url,options).catch(() => {
      throw new Error('Нет связи с ЛК. Повторите действие.');
    });
    const result = await response.json().catch(() => ({}));
    if (!response.ok) {
      const error = new Error(result.error?.message || 'Не удалось выполнить действие.');
      error.status = response.status;
      error.code = result.error?.code;
      throw error;
    }
    if (!result || typeof result!=='object' || !Object.keys(result).length) {
      throw new Error('ЛК не подтвердил действие. Повторите попытку.');
    }
    return result;
  }

  function linkDestination(value) {
    if (!value || /[\u0000-\u0020\\]/.test(value)) return null;
    if (value.startsWith('/') && !value.startsWith('//')) {
      const base = document.querySelector('meta[name="app-base-path"]')?.content || '';
      const normalized = new URL(value,location.origin);
      if (normalized.origin!==location.origin) return null;
      const path = normalized.pathname;
      const underBase = path===base || path.startsWith(base+'/');
      return (underBase ? path : base+path) + normalized.search + normalized.hash;
    }
    if (!/^https?:\/\//i.test(value)) return null;
    try {
      const url = new URL(value);
      return url.username || url.password ? null : url.href;
    } catch { return null; }
  }
  function inlineContent(parent, text) {
    const pattern = /\*\*([^*\n]+)\*\*|\[([^\]\n]+)\]\(([^)\s]+)\)/g;
    let end = 0;
    for (const match of text.matchAll(pattern)) {
      parent.append(text.slice(end,match.index));
      if (match[1]) {
        parent.append(element('strong',match[1]));
      } else {
        const href = linkDestination(match[3]);
        if (href) {
          const link = element('a',match[2]);
          link.href = href;
          parent.append(link);
        } else {
          parent.append(match[0]);
        }
      }
      end = match.index + match[0].length;
    }
    parent.append(text.slice(end));
  }
  const richTags = new Set(['p','div','strong','ul','li','br','a']);
  function richFragment(html, editing = false) {
    const template = document.createElement('template');
    template.innerHTML = html;
    const fragment = document.createDocumentFragment();
    function copy(node, target, depth = 0) {
      if (depth>32) return;
      if (node.nodeType===Node.TEXT_NODE) {
        target.append(node.textContent);
        return;
      }
      if (node.namespaceURI!=='http://www.w3.org/1999/xhtml' ||
          ['script','style','template'].includes(node.localName)) return;
      const tag = node.localName==='b' ? 'strong' : node.localName;
      const originalLink = tag==='a' ? node.getAttribute('href') : null;
      const href = linkDestination(originalLink);
      if (richTags.has(tag) && (tag!=='a' || href)) {
        const element = document.createElement(tag);
        if (href) element.setAttribute('href',editing ? originalLink : href);
        target.append(element);
        target = element;
      }
      for (const child of node.childNodes) copy(child,target,depth+1);
    }
    for (const child of template.content.childNodes) copy(child,fragment);
    return fragment;
  }
  function messageContent(item, editing = false) {
    const body = element('div','','ws-tickets-description');
    if (item.bodyHtml) {
      body.append(richFragment(item.bodyHtml,editing));
      return body;
    }
    let bullets;
    for (const line of item.body.split(/\r?\n/)) {
      const item = line.match(/^- (.+)/);
      if (item) {
        if (!bullets) {
          bullets = element('ul');
          body.append(bullets);
        }
        const li = element('li');
        inlineContent(li,item[1]);
        bullets.append(li);
      } else {
        bullets = null;
        if (!line) { body.append(element('br')); continue; }
        const paragraph = element('p');
        inlineContent(paragraph,line);
        body.append(paragraph);
      }
    }
    return body;
  }
  function initiator(name) {
    return element('div','Инициатор: ' + name,'registry-ui-modal-help mt-section');
  }
  function acknowledgedText() {
    return element('span','Ознакомление подтверждено','field-msg');
  }

  function applyAcknowledgement(id, focusedButton) {
    for (const control of document.querySelectorAll('[data-announcement-ack-button]')) {
      if (control.dataset.announcementAckButton!==String(id)) continue;
      const confirmation = acknowledgedText();
      control.replaceWith(confirmation);
      if (control===focusedButton) {
        confirmation.tabIndex = -1;
        confirmation.focus({preventScroll:true});
      }
    }
    for (const label of dialog.querySelectorAll('[data-announcement-ack-state]')) {
      if (label.dataset.announcementAckState===String(id)) label.textContent = ' · Ознакомление подтверждено';
    }
    if (String(visibleNotice?.item.id)===String(id)) visibleNotice.item.acknowledgedAt = true;
  }

  function ackButton(item, preview) {
    const acknowledge = button('Ознакомился','primary');
    acknowledge.dataset.announcementAckButton = preview ? 'preview' : String(item.id);
    acknowledge.addEventListener('click',async () => {
      acknowledge.disabled = true;
      try {
        if (!preview) await api('ack',{id:item.id});
        item.acknowledgedAt = true;
        applyAcknowledgement(preview ? 'preview' : item.id,acknowledge);
      } catch {
        acknowledge.disabled = false;
        acknowledge.focus({preventScroll:true});
        notice('Не удалось сохранить подтверждение. Повторите действие.');
      }
    });
    return acknowledge;
  }

  document.addEventListener('focusin',event => {
    const panel = event.target.closest('dialog[open]');
    if (panel && !event.target.closest('.toast-stack--system')) modalFocus.set(panel,event.target);
  });
  function popupFocusFallback() {
    const panel = [...document.querySelectorAll('dialog[open]')].at(-1);
    if (!panel) return document.querySelector('#vitrine-display-menu summary, [data-announcement-open="mine"]');
    const previous = modalFocus.get(panel);
    if (previous?.getClientRects().length && !previous.disabled) return previous;
    return [...panel.querySelectorAll('button:not([disabled]), input:not([disabled]), [tabindex="0"]')]
      .find(control=>control.getClientRects().length && !control.closest('.toast-stack--system'));
  }

  function showPopup(item, preview = false) {
    const body = messageContent(item);
    body.classList.add('toast-invoice-list');
    if (preview) body.prepend(element('p','Предпросмотр','field-msg'));
    if (item.acknowledgedAt) body.append(acknowledgedText());
    return window.PlanexNotifications.show({
      tone:item.tone,title:item.title,message:item.body,content:body,
      workItem:item.tone==='danger',large:true,persistent:true,closeLabel:'Закрыть',
      button:Number(item.requiresAck) && !item.acknowledgedAt ? ackButton(item,preview) : null,
      footer:initiator(item.author),dedupeKey:preview ? 'announcement-preview' : 'announcement-' + item.id,
      focusFallback:popupFocusFallback,
      onDismiss:preview ? undefined : async () => {
        try {
          await api('dismiss',{id:item.id});
          pollGeneration++;
          if (visibleNotice?.item.id===item.id) visibleNotice = undefined;
          queuePoll(240);
        } catch (error) {
          notice(error.message || 'Не удалось закрыть уведомление.');
          throw error;
        }
      },
    });
  }

  function queuePoll(delay = 4000) {
    clearTimeout(pollTimer);
    pollTimer = setTimeout(poll,delay);
  }
  async function poll() {
    if (document.hidden || polling) return;
    polling = true;
    const generation = pollGeneration;
    try {
      const {item} = await api('pending');
      if (document.hidden || generation!==pollGeneration) return;
      if (visibleNotice && String(visibleNotice.item.id)!==String(item?.id)) {
        visibleNotice.popup.close();
        visibleNotice = undefined;
      }
      if (!item) return;
      if (!visibleNotice) {
        const popup = showPopup(item);
        if (!popup) return;
        visibleNotice = {item,popup};
      }
      if (item.acknowledgedAt && !visibleNotice.item.acknowledgedAt) applyAcknowledgement(item.id);
      if (item.shownAt || visibleNotice.recorded) return;
      await new Promise(resolve => setTimeout(resolve,80));
      if (document.hidden || visibleNotice?.item.id!==item.id) return;
      await api('shown',{id:item.id});
      if (visibleNotice?.item.id===item.id) visibleNotice.recorded = true;
    } catch (error) {
      if (error.status===401 || error.status===403) {
        visibleNotice?.popup.close();
        visibleNotice = undefined;
      }
    } finally {
      polling = false;
      if (!document.hidden) queuePoll(generation===pollGeneration ? 4000 : 240);
    }
  }
  document.addEventListener('visibilitychange',() => {
    clearTimeout(pollTimer);
    if (!document.hidden) void poll();
  });
  window.addEventListener('focus',() => void poll());
  void poll();

  function entrySummary(item) {
    const summary = element('summary','','ws-tickets-description');
    summary.append(element('strong',item.title));
    return summary;
  }
  function messageEntry(item) {
    const entry = element('details','','mt-section');
    const summary = entrySummary(item);
    const state = element('small',date(item.publishAt),'registry-ui-modal-secondary');
    if (Number(item.requiresAck)) {
      const label = element('span',item.acknowledgedAt ? ' · Ознакомление подтверждено' : ' · Нужно ознакомиться');
      label.dataset.announcementAckState = String(item.id);
      state.append(label);
    }
    summary.append(state);
    const body = messageContent(item);
    entry.append(summary,body);
    if (Number(item.requiresAck) && !item.acknowledgedAt) entry.append(ackButton(item,false));
    entry.append(initiator(item.author));
    entry.addEventListener('toggle',() => {
      if (entry.open && !item.shownAt) {
        api('shown',{id:item.id}).then(() => { item.shownAt = true; }).catch(() => {});
      }
    });
    return entry;
  }

  function registerEntry(item) {
    const entry = element('details','','mt-section');
    const summary = entrySummary(item);
    const label = item.cancelledAt ? 'Отменено' : Number(item.scheduled) ? 'Запланировано' : 'Отправлено';
    summary.append(element('small',label+' · '+date(item.publishAt),'registry-ui-modal-secondary'));
    const totals = element('p','','field-msg');
    function setTotals(count,shown,acknowledged) {
      totals.textContent = 'Получателей: '+count+' · Показано: '+shown +
        (Number(item.requiresAck) ? ' · Ознакомились: '+acknowledged : '');
    }
    setTotals(item.recipients,item.shown,item.acknowledged);
    const recipients = element('ul','','ws-tickets-context');
    recipients.hidden = true;
    const recipientsStatus = element('p','','field-msg');
    const loadRecipients = button('Получатели');
    loadRecipients.addEventListener('click',async () => {
      loadRecipients.disabled = true;
      try {
        const result = await api('receipts',null,{id:item.id});
        recipients.replaceChildren(...result.recipients.map(recipient => {
          const state = recipient.acknowledgedAt ? ' · Ознакомился '+date(recipient.acknowledgedAt) :
            recipient.shownAt ? ' · Показано '+date(recipient.shownAt) : ' · Пока не показано';
          return element('li',recipient.name+state);
        }));
        recipients.hidden = false;
        recipientsStatus.textContent = '';
        loadRecipients.textContent = 'Обновить список';
        setTotals(result.recipients.length,result.recipients.filter(row=>row.shownAt).length,
          result.recipients.filter(row=>row.acknowledgedAt).length);
      } catch (error) { recipientsStatus.textContent = error.message; }
      finally { loadRecipients.disabled = false; }
    });
    const actions = element('div','','vitrine-catalog-actions');
    actions.append(loadRecipients);
    if (Number(item.scheduled)) {
      const edit = button('Изменить');
      const cancel = button('Отменить рассылку');
      edit.addEventListener('click',() => editSchedule(item));
      cancel.addEventListener('click',() => {
        confirmAction('Отменить рассылку?', 'Отменить рассылку', [
          element('p',item.title),element('p',date(item.publishAt),'field-msg')
        ],async () => {
          await api('cancel',{id:item.id,revision:Number(item.revision)});
          notice('Рассылка отменена.','success');
          void displayList();
        });
      });
      actions.append(edit,cancel);
    }
    entry.append(summary,messageContent(item),element('p',item.audience.map(key=>groups[key]).join(', '),'field-msg'),
      totals,actions,recipientsStatus,recipients,initiator(item.author));
    return entry;
  }

  async function displayList(append = false) {
    const requestedView = view;
    const run = ++listRun;
    if (!append) {
      list.replaceChildren();
      cursor = null;
    }
    more.disabled = true;
    more.hidden = true;
    status.textContent = 'Загрузка…';
    try {
      const data = await api(requestedView,null,cursor ? {before:cursor} : {});
      if (listRun!==run || view!==requestedView) return;
      list.append(...data.items.map(view==='mine' ? messageEntry : registerEntry));
      status.textContent = list.childElementCount ? '' :
        (view==='mine' ? 'У вас пока нет уведомлений.' : 'Рассылок пока нет.');
      cursor = data.next;
    } catch (error) {
      if (listRun===run) status.textContent = error.message || 'Не удалось загрузить список.';
    } finally {
      if (listRun===run) {
        more.hidden = !cursor;
        more.disabled = false;
      }
    }
  }

  function switchView(next) {
    view = next;
    calendar?.close();
    clock?.close();
    previewPopup?.close();
    previewPopup = undefined;
    heading.textContent = next==='mine' ? 'Мои уведомления' :
      next==='compose' && editing ? 'Редактирование рассылки' : 'Центр уведомлений';
    panels.list.hidden = next==='compose';
    if (panels.compose) panels.compose.hidden = next!=='compose';
    if (nav) {
      nav.hidden = next==='mine';
      for (const tab of nav.querySelectorAll('[data-announcement-view]')) {
        const selected = tab.dataset.announcementView===next && !(next==='compose' && editing);
        tab.setAttribute('aria-pressed',String(selected));
        tab.classList.toggle('btn-primary',selected);
        tab.classList.toggle('btn-secondary',!selected);
      }
    }
    if (next==='compose') {
      form.elements.title.focus({preventScroll:true});
    } else {
      void displayList();
    }
  }

  let previewPopup;
  const form = panels.compose;
  const editor = document.getElementById('announcement-body');
  const confirm = document.getElementById('workspace-announcement-confirm');
  let toneSelect, calendar, clock, editing, savedDraft, requestKey, confirmReturnFocus;
  let confirmationPending = false;
  function scheduleFields(value) {
    const [day,time] = value.split('T');
    form.elements.scheduleDate.value = day.split('-').reverse().join('.');
    form.elements.scheduleTime.value = time;
  }
  function refreshTiming() {
    const scheduled = form.elements.timing.value==='later';
    form.elements.scheduleDate.disabled = !scheduled;
    form.elements.scheduleTime.disabled = !scheduled;
    form.querySelector('[data-announcement-datetime]').hidden = !scheduled;
    if (!scheduled) {
      calendar.close();
      clock.close();
    }
    form.querySelector('[data-announcement-submit]').textContent = editing ? 'Сохранить' : scheduled ? 'Запланировать' : 'Отправить';
  }
  function setAuthor(name) {
    form.querySelector('[data-announcement-author]').replaceChildren(initiator(name));
  }
  function resetForm() {
    form.reset();
    editor.replaceChildren();
    for (const control of form.querySelectorAll('[data-announcement-format][aria-pressed]')) {
      control.setAttribute('aria-pressed','false');
      control.classList.remove('btn-primary');
      control.classList.add('btn-secondary');
    }
    toneSelect.replaceOptions(toneOptions,'info');
    editing = null;
    requestKey = null;
    form.querySelector('[data-announcement-edit-cancel]').hidden = true;
    const linkToggle = form.querySelector('[data-announcement-format="link"]');
    linkToggle.setAttribute('aria-expanded','false');
    document.getElementById('announcement-link-fields').hidden = true;
    setAuthor(dialog.dataset.announcementActor);
    refreshTiming();
  }
  function editSchedule(item) {
    if (!editing) savedDraft = {
      ...composeData(),requestKey,scheduleDate:form.elements.scheduleDate.value,scheduleTime:form.elements.scheduleTime.value,
    };
    editing = item;
    form.elements.title.value = item.title;
    editor.replaceChildren(...messageContent(item,true).childNodes);
    form.elements.requiresAck.checked = Boolean(Number(item.requiresAck));
    for (const choice of form.elements.audience) choice.checked = item.audience.includes(choice.value);
    toneSelect.replaceOptions(toneOptions,item.tone);
    form.elements.timing.value = 'later';
    scheduleFields(scheduleInput(item.publishAt));
    setAuthor(item.author);
    form.querySelector('[data-announcement-edit-cancel]').hidden = false;
    refreshTiming();
    switchView('compose');
  }
  function composeData() {
    const day = calendar.value();
    const time = form.elements.scheduleTime.value;
    return {
      title:form.elements.title.value.trim(),body:editor.innerText.trim(),bodyHtml:editor.innerHTML,
      tone:toneSelect.resolveValue(),
      audience:[...form.elements.audience].filter(input=>input.checked).map(input=>input.value),
      requiresAck:form.elements.requiresAck.checked,
      schedule:form.elements.timing.value==='later' ? (day && time ? day+'T'+time : '') : null,
    };
  }
  function restoreDraft() {
    if (!savedDraft) return;
    const draft = savedDraft;
    savedDraft = null;
    form.elements.title.value = draft.title;
    editor.replaceChildren(...messageContent(draft,true).childNodes);
    form.elements.requiresAck.checked = draft.requiresAck;
    for (const choice of form.elements.audience) choice.checked = draft.audience.includes(choice.value);
    toneSelect.replaceOptions(toneOptions,draft.tone);
    form.elements.timing.value = draft.schedule===null ? 'now' : 'later';
    form.elements.scheduleDate.value = draft.scheduleDate;
    form.elements.scheduleTime.value = draft.scheduleTime;
    requestKey = draft.requestKey;
    refreshTiming();
  }
  function checkContent(data) {
    if (!data.title || !data.body || data.body.length>2000) {
      (data.title ? editor : form.elements.title).focus();
      notice(data.body.length>2000 ? 'Сократите текст сообщения до 2000 символов.' :
        'Введите заголовок и текст сообщения.','warning');
      return false;
    }
    return true;
  }
  function confirmAction(title,label,content,submit,trigger=document.activeElement) {
    const primary = confirm.querySelector('[data-announcement-confirm-submit]');
    const back = confirm.querySelector('[data-announcement-confirm-cancel]');
    document.getElementById('workspace-announcement-confirm-title').textContent = title;
    confirm.querySelector('[data-announcement-confirm-body]').replaceChildren(...content);
    primary.textContent = label;
    confirmReturnFocus = trigger;
    primary.onclick = async () => {
      if (confirmationPending) return;
      confirmationPending = true;
      primary.disabled = back.disabled = true;
      try {
        await submit();
        confirmReturnFocus = view==='register' ? nav.querySelector('[data-announcement-view="register"]') : trigger;
        confirm.close();
      } catch (error) {
        if (error.code==='announcement_schedule') {
          confirmReturnFocus = form.elements.scheduleTime;
          confirm.close();
        }
        notice(error.message || 'Не удалось сохранить рассылку.');
      } finally {
        confirmationPending = false;
        primary.disabled = back.disabled = false;
        if (confirm.open) primary.focus();
      }
    };
    confirm.showModal();
  }
  function attachEditor() {
    const toggle = form.querySelector('[data-announcement-format="link"]');
    const linkFields = document.getElementById('announcement-link-fields');
    const label = document.getElementById('announcement-link-caption');
    const url = document.getElementById('announcement-link-url');
    const insertLink = form.querySelector('[data-announcement-link-insert]');
    const commands = {bold:'bold',list:'insertUnorderedList'};
    const controls = [...form.querySelectorAll('[data-announcement-format]')];
    let lastRange;
    function rememberSelection() {
      const selection = document.getSelection();
      if (!selection.rangeCount || !editor.contains(selection.getRangeAt(0).commonAncestorContainer)) return;
      lastRange = selection.getRangeAt(0).cloneRange();
      for (const control of controls) {
        const command = commands[control.dataset.announcementFormat];
        if (!command) continue;
        const pressed = document.queryCommandState(command);
        control.setAttribute('aria-pressed',String(pressed));
        control.classList.toggle('btn-primary',pressed);
        control.classList.toggle('btn-secondary',!pressed);
      }
    }
    function edit(command,value) {
      editor.focus();
      if (lastRange && editor.contains(lastRange.commonAncestorContainer)) {
        const selection = document.getSelection();
        selection.removeAllRanges();
        selection.addRange(lastRange);
      }
      document.execCommand('styleWithCSS',false,false);
      document.execCommand(command,false,value);
      rememberSelection();
    }
    document.addEventListener('selectionchange',rememberSelection);
    editor.addEventListener('pointerup',rememberSelection);
    editor.addEventListener('click',event => {
      if (event.target.closest('a')) event.preventDefault();
    });
    editor.addEventListener('drop',event => event.preventDefault());
    editor.addEventListener('paste',event => {
      event.preventDefault();
      rememberSelection();
      const html = event.clipboardData?.getData('text/html');
      if (html) {
        const clean = element('div');
        clean.append(richFragment(html,true));
        edit('insertHTML',clean.innerHTML);
      } else {
        edit('insertText',event.clipboardData?.getData('text/plain') || '');
      }
    });
    for (const control of controls) {
      control.addEventListener('mousedown',event => {
        if (document.activeElement===editor) {
          rememberSelection();
          event.preventDefault();
        }
      });
      control.addEventListener('click',() => {
        if (control===toggle) {
          linkFields.hidden = !linkFields.hidden;
          toggle.setAttribute('aria-expanded',String(!linkFields.hidden));
          if (!linkFields.hidden) {
            const selected = lastRange?.toString() || '';
            label.value = selected;
            url.value = '';
            (selected ? url : label).focus();
          }
        } else {
          edit(commands[control.dataset.announcementFormat]);
        }
      });
    }
    linkFields.addEventListener('keydown',event => {
      if (event.key==='Enter' && event.target instanceof HTMLInputElement && !event.isComposing) {
        event.preventDefault();
        insertLink.click();
      } else if (event.key==='Escape') {
        event.preventDefault();
        linkFields.hidden = true;
        toggle.setAttribute('aria-expanded','false');
        toggle.focus({preventScroll:true});
      }
    });
    insertLink.addEventListener('click',() => {
      const caption = label.value.trim(), target = url.value.trim();
      if (!caption || !linkDestination(target)) {
        notice('Введите текст и полный адрес http://, https:// или путь в ЛК, начинающийся с /.','warning');
        (caption ? url : label).focus();
        return;
      }
      linkFields.hidden = true;
      toggle.setAttribute('aria-expanded','false');
      const link = element('a',caption);
      link.setAttribute('href',target);
      edit('insertHTML',link.outerHTML);
    });
  }

  const toneOptions = Object.entries(tones).map(([value,label])=>({value,label}));
  if (form) {
    const scheduleDate = form.elements.scheduleDate, scheduleTime = form.elements.scheduleTime;
    window.VitrineCompactInput.documentDate.bind(scheduleDate);
    window.VitrineCompactInput.time.bind(scheduleTime);
    calendar = window.VitrineCalendar.attach(dialog,scheduleDate,{kind:'date',fullYear:true,min:window.VitrineCalendar.todayKey()});
    clock = window.VitrineTimePicker.attachTime(dialog,scheduleTime);
    toneSelect = window.VitrineSelect.create(toneOptions,'info',{showLabels:true,floating:true});
    toneSelect.field.setAttribute('aria-labelledby','announcement-tone-label');
    toneSelect.field.addEventListener('keydown',event => {
      if (event.key==='Enter' && !event.defaultPrevented && !event.isComposing) {
        event.preventDefault();
        event.stopPropagation();
        toneSelect.open();
      }
    });
    form.querySelector('[data-announcement-tone]').append(toneSelect.element);
    resetForm();
    attachEditor();

    form.addEventListener('change',event => {
      if (event.target.name==='timing') refreshTiming();
      if (event.target.name==='audience' && event.target.checked) {
        for (const other of form.elements.audience) {
          if (other!==event.target && (other.value==='all' || event.target.value==='all')) other.checked = false;
        }
      }
    });
    form.querySelector('[data-announcement-preview]').addEventListener('click',() => {
      const data = composeData();
      if (!checkContent(data)) return;
      previewPopup?.close();
      previewPopup = showPopup({...data,author:editing?.author || dialog.dataset.announcementActor},true);
    });
    form.querySelector('[data-announcement-edit-cancel]').addEventListener('click',() => {
      resetForm();
      restoreDraft();
      switchView('register');
    });
    form.addEventListener('submit',async event => {
      event.preventDefault();
      const submit = form.querySelector('[data-announcement-submit]');
      if (submit.disabled || confirm.open) return;
      const data = composeData();
      if (!checkContent(data)) return;
      let scheduledAt;
      if (data.schedule!==null) {
        const validDate = calendar.value();
        const validTime = /^(?:[01]\d|2[0-3]):[0-5]\d$/.test(scheduleTime.value);
        if (!validDate || !validTime) {
          notice(validDate ? 'Укажите время отправки по Москве в формате ЧЧ:ММ.' :
            'Укажите дату отправки в формате ДД.ММ.ГГГГ.','warning');
          (validDate ? scheduleTime : scheduleDate).focus();
          return;
        }
        scheduledAt = Date.parse(data.schedule+'+03:00');
        if (!Number.isFinite(scheduledAt) || scheduledAt<=Date.now()) {
          notice('Выберите будущее время отправки по Москве.','warning');
          scheduleTime.focus();
          return;
        }
      }
      if (!data.audience.length) {
        notice('Выберите получателей.','warning');
        form.elements.audience[0].focus();
        return;
      }
      const currentEdit = editing;
      submit.disabled = true;
      try {
        const {recipients} = await api('recipients',{audience:data.audience});
        if (!dialog.open || view!=='compose' || editing!==currentEdit) return;
        if (!recipients.length) throw new Error('В выбранных отделах нет получателей.');
        if (JSON.stringify(data)!==JSON.stringify(composeData())) return;
        previewPopup?.close();
        previewPopup = undefined;
        const names = element('ul','','ws-tickets-context');
        names.append(...recipients.map(recipient=>element('li',recipient.name)));
        const scheduleLabel = scheduledAt ? dateFormat.format(scheduledAt)+' МСК' : 'Сейчас';
        confirmAction('Проверка рассылки',submit.textContent,[
          element('p',data.title),element('p','Отправка: '+scheduleLabel),
          element('p','Цвет: '+tones[data.tone]+(data.requiresAck ? ' · Требуется ознакомление' : '')),
          element('p','Получателей: '+recipients.length),names
        ],async () => {
          requestKey ??= [...crypto.getRandomValues(new Uint8Array(16))].map(byte=>byte.toString(16).padStart(2,'0')).join('');
          const result = await api('save',{
            ...data,requestKey,recipientIds:recipients.map(recipient=>recipient.id),
            ...(currentEdit ? {id:Number(currentEdit.id),revision:Number(currentEdit.revision)} : {})
          });
          if (result.replayed && !result.matches) {
            requestKey = null;
            notice('Предыдущая рассылка уже сохранена. Изменённый текст остался в форме.','warning');
            return;
          }
          resetForm();
          if (currentEdit) restoreDraft();
          switchView('register');
          notice(result.replayed ? 'Эта рассылка уже сохранена. Проверьте журнал.' :
            data.schedule ? 'Рассылка запланирована.' : 'Рассылка отправлена.','success');
          void poll();
        },submit);
      } catch (error) {
        notice(error.message || 'Не удалось проверить получателей.');
      } finally { submit.disabled = false; }
    });
    confirm.addEventListener('cancel',event => {
      if (confirmationPending) event.preventDefault();
    });
    confirm.addEventListener('close',() => {
      confirmReturnFocus?.focus({preventScroll:true});
      confirmReturnFocus = undefined;
    });
    confirm.querySelector('[data-announcement-confirm-cancel]').addEventListener('click',() => confirm.close());
    nav.addEventListener('click',event => {
      const target = event.target.closest('[data-announcement-view]');
      if (!target) return;
      if (target.dataset.announcementView==='compose' && editing) {
        resetForm();
        restoreDraft();
      }
      switchView(target.dataset.announcementView);
    });
  }

  more.addEventListener('click',() => void displayList(true));
  dialog.querySelector('[data-announcement-close]').addEventListener('click',() => dialog.close());
  dialog.addEventListener('close',() => {
    calendar?.close();
    clock?.close();
    previewPopup?.close();
    previewPopup = undefined;
    const folder = opener?.closest('details');
    (folder?.querySelector('summary') || opener)?.focus({preventScroll:true});
  });
  document.addEventListener('click',event => {
    const trigger = event.target.closest('[data-announcement-open]');
    if (!trigger) return;
    event.preventDefault();
    opener = trigger;
    dialog.showModal();
    const folder = trigger.closest('details');
    if (folder) folder.open = false;
    switchView(trigger.dataset.announcementOpen);
  });
})();
