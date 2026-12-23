'use strict';
(window.VitrineViewLifecycle?.register ?? (start => start()))(scope => {
  const dialog = document.getElementById('trip-etrn-dialog');
  if (!dialog) return;
  const request = scope?.request ?? window.fetch.bind(window);
  const events = scope?.signal ? {signal:scope.signal} : undefined;
  const form = dialog.querySelector('form');
  const title = dialog.querySelector('#trip-etrn-title');
  const body = form.querySelector('.modal-body');
  const status = dialog.querySelector('[data-etrn-stage]');
  const summary = dialog.querySelector('[data-etrn-summary]');
  const fields = dialog.querySelector('[data-etrn-fields]');
  const history = dialog.querySelector('[data-etrn-history]');
  const historyList = history.querySelector('ol');
  const error = dialog.querySelector('[data-etrn-error]');
  const save = dialog.querySelector('[data-etrn-save]');
  const send = dialog.querySelector('[data-etrn-send]');
  const sendDialog = document.getElementById('trip-etrn-send-dialog');
  const sendDescription = sendDialog.querySelector('#trip-etrn-send-description');
  const sendError = sendDialog.querySelector('[data-etrn-send-error]');
  const sendCancel = sendDialog.querySelector('[data-etrn-send-cancel]');
  const sendConfirm = sendDialog.querySelector('[data-etrn-send-confirm]');
  const sendLabel = sendConfirm.querySelector('[data-etrn-send-label]');
  const sendSpinner = sendConfirm.querySelector('.ui-spinner');
  const sendTimes = sendDialog.querySelector('[data-etrn-send-times]');
  const draftReadiness = dialog.querySelector('[data-etrn-draft-readiness]');
  const konturPlaceholder = dialog.querySelector('[data-etrn-kontur-placeholder]');
  const directoryDialog = document.getElementById('trip-etrn-directory-review');
  const directoryTitle = directoryDialog.querySelector('#trip-etrn-directory-title');
  const directoryIntro = directoryDialog.querySelector('[data-etrn-directory-intro]');
  const directoryList = directoryDialog.querySelector('[data-etrn-directory-changes]');
  const directoryError = directoryDialog.querySelector('[data-etrn-directory-error]');
  const directoryContinue = directoryDialog.querySelector('[data-etrn-directory-continue]');
  const directoryCancel = directoryDialog.querySelector('[data-etrn-directory-cancel]');
  const addressDialog = document.getElementById('trip-etrn-address-picker');
  const addressTitle = addressDialog.querySelector('#trip-etrn-address-title');
  const addressOriginal = addressDialog.querySelector('[data-etrn-address-original]');
  const addressControl = addressDialog.querySelector('[data-etrn-address-control]');
  const addressVerified = addressDialog.querySelector('#trip-etrn-address-verified');
  const addressMessage = addressDialog.querySelector('[data-etrn-address-message]');
  const addressCancel = addressDialog.querySelector('[data-etrn-address-cancel]');
  const addressSubmit = addressDialog.querySelector('[data-etrn-address-submit]');
  const addressSubmitLabel = addressSubmit.querySelector('[data-etrn-address-submit-label]');
  const discard = dialog.querySelector('[data-etrn-discard]');
  const discardDialog = document.getElementById('trip-etrn-discard-dialog');
  const discardTitle = discardDialog.querySelector('#trip-etrn-discard-title');
  const discardQuestion = discardDialog.querySelector('#trip-etrn-discard-question');
  const discardError = discardDialog.querySelector('[data-etrn-discard-error]');
  const discardCancel = discardDialog.querySelector('[data-etrn-discard-cancel]');
  const discardConfirm = discardDialog.querySelector('[data-etrn-discard-confirm]');
  const trialSign = dialog.querySelector('[data-etrn-trial-sign]');
  const trialConfirm = dialog.querySelector('[data-etrn-trial-confirm]');
  const trialQuestion = dialog.querySelector('[data-etrn-trial-question]');
  const close = dialog.querySelector('[data-cell-history-close]');
  const csrf = document.querySelector('meta[name="csrf-token"]').content;
  const fieldHelp = window.VitrineFieldHelp.create(dialog);
  const fieldTips = JSON.parse(dialog.dataset.etrnHelp || '{}');
  let active, addressPicker, signingPlugin, sendPreparation;

  function helpForField(name,label,id,state,field) {
    const tip = fieldTips[name];
    if (!tip) return null;
    const [source,text] = tip;
    const actual = field?.actualSource;
    return fieldHelp.field(label,{
      source:actual || source,
      get text() {
        const directory = state?.result.directorySources?.[name];
        const sourcePending = state?.pendingSourceFields?.has(name);
        const preset = !sourcePending && state?.result.editableDefaultFields?.includes(name);
        const prefilled = !sourcePending && state?.result.prefilledFields?.includes(name);
        return [
          actual && source && actual!==source && 'Правило заполнения — '+source+'.',
          text,
          directory && 'Справочник для записи — «'+directory+'». Изменение можно отметить перед передачей.',
          preset && 'Новое значение для следующих ЭТрН можно отметить перед передачей.',
          prefilled && 'ЛК подставил это значение для текущего рейса.',
        ].filter(Boolean).join(' ');
      },
    },id);
  }

  const partyRoles = {
    consignor:'Грузоотправитель', carrier:'Перевозчик', consignee:'Грузополучатель', customer:'Заказчик',
  };
  const partyFieldLabels = {Inn:'ИНН', Kpp:'КПП', Edo:'ID ЭДО', Phone:'Телефон', Contract:'Договор'};
  const partyRequisites = Object.keys(partyRoles).flatMap(role=>[
    role+'Inn', role+'Kpp', role+'Edo', role+'Phone',
    ...(role==='customer' ? ['customerContract'] : []),
  ]);
  const addressLabels = {origin:'Адрес погрузки',destination:'Адрес выгрузки'};
  const sourceSelectors = new Set([
    ...Object.keys(partyRoles),...Object.keys(partyRoles).flatMap(role=>[role+'Inn',role+'Kpp']),
    ...Object.keys(addressLabels),'driver','vehicle','trailer','number','containerType','loaderMode','loadingOwnerMode','forwarder',
  ]);
  const loadingTimeFields = ['loadingPlan','loadingArrival','loadingDeparture'];
  const groups = [
    ['Время погрузки',loadingTimeFields],
    ['Стороны',['consignor','carrier','consignee','customer','forwarder']],
    ['Маршрут',['origin','destination']],
    ['Груз',['cargoName','cargoPlaces','gross','net','containerType']],
    ['Транспорт',['driver','vehicle','trailer']],
    ['Реквизиты сторон',partyRequisites],
    ['Дополнительные реквизиты',['number','waybillDate','deliveryDate','orderNumber','orderDate','loadingParty',
      'cargoCondition','package','seal','weightMethod']],
    ['Погрузка и реквизиты Т1',['driverPhone','driverInn','driverLicenseSeries','driverLicenseNumber','driverLicenseDate',
      'mark','containerCode','loadingPlaces','loadingTimezone',
      'loaderMode','loaderName','loaderInn','loaderPhone','loadingOwnerMode','loadingOwnerName','loadingOwnerInn','loadingOwnerPhone',
      'loadingOwnerReason','directives','redirectPhone','signer','signerPosition']],
    ['Тягач и прицеп',['vehicleModel','vehicleType','vehicleOwnership','vehicleMaxWeight','vehicleCapacity',
      'trailerModel','trailerType','trailerOwnership','trailerMaxWeight','trailerCapacity']],
  ];
  const forwarderOptions = [{value:'',label:'Уточнить'},{value:'Да',label:'Да'},{value:'Нет',label:'Нет'}];
  const loaderOptions = [{value:'',label:'Выберите'},{value:'1',label:'Грузоотправитель'},{value:'2',label:'Другая организация'}];
  const ownerOptions = [...loaderOptions,{value:'3',label:'Не установлен'}];
  const fieldLabels = {
    forwarder:'Экспедитор',
    origin:'Адрес погрузки',
    destination:'Адрес выгрузки',
    cargoName:'Наименование',
    cargoPlaces:'Мест',
    gross:'Брутто, кг', net:'Нетто, кг',
    consignorInn:'ИНН отправителя', consignorKpp:'КПП отправителя', consignorEdo:'ID ЭДО отправителя',
    consignorPhone:'Тел. отправителя', carrierPhone:'Тел. перевозчика',
    consigneeInn:'ИНН получателя', consigneeKpp:'КПП получателя', consigneeEdo:'ID ЭДО получателя',
    consigneePhone:'Тел. получателя', customerPhone:'Тел. заказчика', customerEdo:'ID ЭДО заказчика',
    loadingParty:'Кто грузит', weightMethod:'Метод взвешивания',
    originRegion:'Регион погрузки', originCity:'Город погрузки', originStreet:'Улица погрузки', originBuilding:'Дом погрузки',
    destinationRegion:'Регион выгрузки', destinationCity:'Город выгрузки', destinationStreet:'Улица выгрузки', destinationBuilding:'Дом выгрузки',
    driverLicenseSeries:'Серия ВУ', driverLicenseNumber:'Номер ВУ', driverLicenseDate:'Дата выдачи ВУ',
    containerCode:'Код вида тары', loadingArrival:'Прибытие на погрузку', loadingDeparture:'Убытие с погрузки',
    loadingPlaces:'Мест при погрузке', loadingTimezone:'Смещение UTC',
    loaderName:'Орг. погрузки', loaderInn:'ИНН исполнителя', loaderPhone:'Тел. исполнителя',
    loadingOwnerMode:'Владелец места', loadingOwnerName:'Имя владельца', loadingOwnerInn:'ИНН владельца',
    loadingOwnerPhone:'Тел. владельца', loadingOwnerReason:'Почему неизвестен',
    directives:'Указания отправителя', redirectPhone:'Тел. для переадресации', signerPosition:'Должность',
    vehicleModel:'Марка тягача', vehicleOwnership:'Владение тягачом', vehicleMaxWeight:'Грузоподъёмн. тягача, т',
    trailerModel:'Марка прицепа', trailerOwnership:'Владение прицепом', trailerMaxWeight:'Грузоподъёмн. прицепа, т',
  };
  const issuerOptions = [{value:'dltk',label:'ДЛТК'},{value:'client',label:'Клиент'}];
  const ownershipOptions = [
    {value:'',label:'Выберите'},
    {value:'1',label:'Собственность'},
    {value:'2',label:'Совместная собственность супругов'},
    {value:'3',label:'Аренда'},
    {value:'4',label:'Лизинг'},
    {value:'5',label:'Безвозмездное пользование'},
  ];

  const transportDefaultFields = new Set([
    'vehicleOwnership','vehicleMaxWeight','vehicleCapacity','trailerOwnership','trailerMaxWeight','trailerCapacity',
  ]);

  function node(tag, content, className) {
    const element = document.createElement(tag);
    if (content) element.textContent = content;
    if (className) element.className = className;
    return element;
  }

  async function getResult(state, body, signal=state.controller.signal) {
    const url = new URL(dialog.dataset.etrnUrl, location.href);
    url.searchParams.set('recordId',state.recordId);
    if (state.issuerOnly) url.searchParams.set('issuerOnly','1');
    const options = {signal};
    if (body) Object.assign(options, {
      method:'POST', headers:{'Content-Type':'application/json','X-CSRF-Token':csrf}, body:JSON.stringify(body),
    });
    const response = await request(url, options);
    const result = await response.json();
    if (!response.ok || result.error) {
      throw Object.assign(new Error(result.error?.message ?? 'Не удалось прочитать данные ЭТрН.'),
        {status:response.status,field:result.error?.details?.field,readiness:result.error?.details?.readiness,reopened:result.error?.details?.reopened,
          reviewSources:result.error?.details?.reviewSources,preparationRestricted:result.error?.details?.preparationRestricted});
    }
    return result;
  }

  async function loadForm(state) {
    let result = await getResult(state);
    let skipped = false;
    if (!state.issuerOnly && result.carrierNameLookup && !state.lookupCarrier && active===state) {
      state.lookupCarrier = true;
      try {
        const answer = await getResult(state,{intent:'resolveCarrierName',...result.carrierNameLookup});
        if (answer.saved && active===state) result = await getResult(state);
      } catch (problem) {
        if (problem.status===409 && active===state) result = await getResult(state);
      }
    }
    if (!state.issuerOnly && result.partySyncKey && active===state) {
      try {
        const sync = await getResult(state,{intent:'syncParties',key:result.partySyncKey});
        skipped = Boolean(sync.skipped);
        result = await getResult(state);
      } catch (problem) {
        if (problem.status===409 && active===state) result = await getResult(state);
        else skipped = true;
      }
    }
    if (skipped && active===state) {
      window.PlanexNotifications?.show({tone:'warning',message:'Проверьте связанные карточки. Часть реквизитов не записалась в справочник.'});
    }
    return result;
  }

  function showError(message, target=error) {
    error.textContent = message;
    error.hidden = false;
    focusControl(target);
  }

  function showWorking(state,message) {
    const previous = [...status.childNodes];
    const wasHidden = status.hidden;
    status.textContent = message;
    status.hidden = false;
    status.focus();
    fields.inert = true;
    return () => {
      if (active && active!==state) return;
      fields.inert = false;
      if (status.textContent!==message) return;
      status.replaceChildren(...previous);
      status.hidden = wasHidden;
    };
  }

  function focusControl(target) {
    const disclosure = target?.closest('details');
    if (disclosure) disclosure.open = true;
    target?.focus();
  }

  function eventDate(value) {
    if (!value) return '';
    const date = new Date(value);
    if (Number.isNaN(date.valueOf())) return '';
    return new Intl.DateTimeFormat('ru-RU',{dateStyle:'short',timeStyle:'short',timeZone:'Europe/Moscow'}).format(date);
  }

  function renderHistory(events) {
    history.hidden = !events.length;
    historyList.replaceChildren();
    const linked = new Set();
    for (const event of events) {
      const item = node('li');
      const heading = node('div',null,'vitrine-etrn-history-heading');
      heading.append(node('strong',[event.title,event.label].filter(Boolean).join(' · ')));
      const date = eventDate(event.at);
      if (date) {
        const time = node('time',date,'cell-muted');
        time.dateTime = event.at;
        heading.append(time);
      }
      item.append(heading);
      if (event.actor) item.append(node('span',event.actor,'cell-muted'));
      if (event.reason) item.append(node('span',event.reason));
      historyList.append(item);
      if (!event.href) continue;
      let href;
      try { href = new URL(event.href,location.href); } catch { continue; }
      if (!linked.has(href.href) && (href.origin===location.origin && href.pathname.endsWith('/kontur-data')
        || href.protocol==='https:' && ['logistika.kontur.ru','diadoc.kontur.ru'].includes(href.hostname))) {
        const link = node('a',href.origin===location.origin ? 'Открыть в данных подключений' : 'Открыть в Контуре');
        link.href = href.href;
        link.target = '_blank';
        link.rel = 'noopener';
        item.append(link);
        linked.add(href.href);
      }
    }
  }

  function render(state, result) {
    clearPreparationValidation(state);
    fieldHelp.close();
    for (const {calendar} of state.inputs?.values() ?? []) calendar?.close();
    state.result = result;
    const showDraftFields = result.editable || result.draftLocked;
    dialog.toggleAttribute('data-etrn-status-view',!showDraftFields && !state.issuerOnly);
    state.preparationReadiness = result.preparationReadiness;
    state.preparationRestricted = result.preparationRestricted;
    state.preparationFailed = false;
    state.inputs = new Map();
    state.addressControls = new Map();
    state.addressErrors ??= new Map();
    state.fieldErrors = new Set(result.invalidFields ?? []);
    state.pendingSourceFields = new Set();
    state.contractSelection = state.contractPicker = null;
    state.progress = [];
    state.partyNames = new Map();
    const date = result.date?.split('-').reverse().join('.');
    summary.textContent = ['Рейс '+result.row,result.container,date,result.trial ? 'Учебный контур' : ''].filter(Boolean).join(' · ');
    summary.hidden = false;
    const statusLabel = node('span',result.statusLabel);
    status.replaceChildren(statusLabel);
    if (result.stage.code && result.statusCell.fill) window.VitrineDisplay?.paint(statusLabel,result.statusCell.fill);
    state.issuerPicker = null;
    if (result.stage.updatedAt) status.append(node('small',' · '+eventDate(result.stage.updatedAt),'cell-muted'));
    if (result.draftLocked && !result.konturDraft) status.append(node('small',' · Для правки откатите черновик.','cell-muted'));
    if (result.stage.unconfirmed) status.append(node('small',' · новое состояние уточняется','cell-muted'));
    if (result.sendT1Pending) status.append(node('small',' · Уточняем результат отправки Т1','cell-muted'));
    if (result.diadocUnavailable && !state.issuerOnly) status.append(node('small',' · Диадок не отвечает','cell-muted'));
    if (result.diadocPartial && !result.konturDraft && !state.issuerOnly) {
      status.append(node('small',' · Дополните реквизиты в Диадоке перед подписанием.','cell-muted'));
    }
    status.hidden = !status.textContent;
    renderActions(state);
    const existing = fields.querySelectorAll('details[data-etrn-group]');
    const expanded = existing.length ? Array.from(existing).find(section=>section.open)?.dataset.etrnGroup : groups[0][0];
    fields.replaceChildren();
    renderHistory(state.issuerOnly ? [] : result.stage.history);
    if (state.issuerOnly || result.owner==='unknown' && result.issuerEditable) {
      if (result.issuerEditable) {
        const initial = issuerOptions.some(option=>option.value===result.owner) ? result.owner : '';
        const picker = window.VitrineSelect.create(issuerOptions,initial,{searchable:false,showLabels:true,floating:true});
        picker.field.id = 'trip-etrn-issuer';
        picker.field.setAttribute('aria-required','true');
        picker.field.setAttribute('aria-label','Оформитель ЭТрН');
        const wrap = node('div',null,'vitrine-invoice-field');
        const label = node('label','Оформитель ЭТрН *','field-label');
        label.htmlFor = picker.field.id;
        const help = helpForField('issuer','Оформитель ЭТрН',picker.field.id);
        wrap.append(label,window.VitrineFieldHelp.control(picker.element,help));
        fields.append(wrap);
        state.issuerPicker = picker;
      }
      renderActions(state);
      save.disabled = state.issuerPicker ? !state.issuerPicker.resolveValue() : false;
      return;
    }
    if (!showDraftFields) {
      if (result.stage.code==='checking') {
        const title = result.stage.displayTitle;
        fields.append(node('p',result.stage.actor==='ГИС ЭПД'
          ? 'ГИС ЭПД проверяет '+(title ? 'титул '+title : 'документ')+'.'
          : (title ? 'Титул '+title : 'Документ')+' передан на проверку.'));
      }
      const cargo = [['Мест',result.mirroredCargo?.cargoPlaces],
        ['Брутто, кг',result.mirroredCargo?.gross],['Нетто, кг',result.mirroredCargo?.net]].filter(item=>item[1]);
      if (cargo.length) fields.append(node('p',cargo.map(([label,value])=>label+': '+value).join(' · ')));
      return;
    }
    renderFields(state,result,expanded);
    if (state.contractSelection) schedulePreparationValidation(state,'customerContract');
    if (result.route?.deliveries.length>1) {
      const addresses = result.route.deliveries.map(address=>[address]);
      fields.append(disclosureList('Точки выгрузки ('+addresses.length+')',addresses));
    }
  }

  function renderDraftAvailability(state) {
    const issuerAction = state.issuerPicker || state.issuerOnly;
    if (!issuerAction) {
      save.hidden = Boolean(state.confirmSign) || !(state.result.canRetry || state.result.editable);
    }
    const editable = !save.hidden && state.result.editable && !issuerAction;
    draftReadiness.hidden = !editable || state.busy || state.preparationReadiness===100;
    if (draftReadiness.hidden) save.removeAttribute('aria-describedby');
    else {
      save.setAttribute('aria-describedby',draftReadiness.id);
      const badAddress = ['origin','destination'].find(name=>
        state.fieldErrors.has(name) && state.inputs.get(name)?.value().trim());
      draftReadiness.textContent = state.preparationValidation ? 'Проверяем заполнение…'
        : state.preparationFailed ? 'Не удалось проверить заполнение. Измените поле, чтобы повторить проверку.'
          : state.preparationRestricted ? 'Часть обязательных полей недоступна с вашей ролью.'
          : 'Готовность '+(state.preparationReadiness ?? 0)+'%. '+(badAddress
            ? 'Укажите адрес '+(badAddress==='origin' ? 'погрузки' : 'выгрузки')+' одной строкой, без контактов.'
            : 'Сохранение черновика доступно при 100%.');
    }
    if (!issuerAction) {
      save.disabled = state.busy || (editable && (Boolean(state.preparationValidation) || state.preparationReadiness!==100));
    }
    renderSigningAvailability(state);
  }

  function signingTimeErrors(state) {
    const times = loadingTimeFields.map(name=>state.inputs.get(name)?.value() ?? state.result.fields[name]?.value ?? '');
    const errors = new Set(loadingTimeFields.filter((name,index)=>{
      const value = times[index];
      if (!/^20\d{2}-\d{2}-\d{2}T(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/.test(value)) return true;
      const time = new Date(value+'Z');
      return !Number.isFinite(time.getTime()) || time.toISOString().slice(0,16)!==value.slice(0,16);
    }));
    const [,arrival,departure] = loadingTimeFields;
    const withSeconds = value=>value.length===16 ? value+':00' : value;
    if (!errors.has(arrival) && !errors.has(departure) && withSeconds(times[2])<withSeconds(times[1])) errors.add(departure);
    return errors;
  }

  function renderSigningAvailability(state,errors = signingTimeErrors(state)) {
    if (!send.hidden && !state.result.sendT1Pending) {
      send.disabled = state.busy || state.preparationReadiness!==100 || errors.size!==0;
    }
  }

  function renderActions(state) {
    const confirming = Boolean(state.confirmSign);
    send.hidden = confirming || state.issuerOnly || Boolean(state.issuerPicker)
      || !(state.result.canPrepareAndSignT1 || state.result.canSendT1 || state.result.sendT1Pending);
    send.textContent = state.result.sendT1Pending ? 'Проверить отправку' : 'Подписать и отправить';
    send.classList.toggle('btn-primary-success',!state.result.sendT1Pending);
    send.disabled = state.busy;
    konturPlaceholder.hidden = true;
    trialSign.hidden = trialConfirm.hidden = true;
    const konturDraftAction = state.result.editable && state.result.draftService==='Контур.Логистика';
    const primary = Boolean(state.issuerPicker || state.result.canRetry || konturDraftAction);
    save.classList.toggle('btn-primary',primary);
    save.classList.toggle('btn-secondary',!primary);
    if (state.issuerOnly || state.issuerPicker) {
      close.textContent = state.issuerPicker ? 'Отмена' : 'Закрыть';
      save.textContent = 'Сохранить оформителя';
      save.hidden = !state.issuerPicker;
      discard.hidden = true;
      renderDraftAvailability(state);
      return;
    }
    close.textContent = confirming ? 'Отмена' : 'Закрыть';
    save.textContent = state.result.canRetry ? 'Проверить создание'
      : konturDraftAction ? 'Сохранить черновик в Контуре' : 'Черновик';
    konturPlaceholder.hidden = confirming || !state.result.trial || !(state.result.editable || state.result.draftLocked);
    konturPlaceholder.disabled = !state.result.trial || state.busy
      || (state.result.draftLocked && state.preparationReadiness!==100);
    const externalDraft = state.result.diadocDraft;
    discard.textContent = externalDraft ? 'Откатить создание'
      : state.result.konturDraftDeleted ? 'Сбросить привязку' : 'Откатить черновик';
    discard.hidden = confirming || !state.result.canDiscard;
    trialSign.hidden = confirming || !state.result.trialSigning;
    if (state.result.trialSigning) trialSign.textContent = 'Учебно подписать '+state.result.trialSigning.title;
    trialConfirm.hidden = !state.confirmSign;
    renderDraftAvailability(state);
  }

  function confirmTrialSign(state,open) {
    state.confirmSign = open;
    trialQuestion.textContent = open ? 'Подтвердите подпись '+state.result.trialSigning.title+' в учебном контуре.' : '';
    trialQuestion.hidden = !open;
    fields.hidden = open;
    history.hidden = open || !state.result.stage.history.length;
    renderActions(state);
    (open ? close : trialSign.hidden ? close : trialSign).focus();
  }

  konturPlaceholder.addEventListener('click',async ()=>{
    const state = active;
    if (!state?.result?.trial || konturPlaceholder.hidden || konturPlaceholder.disabled || state.busy) return;
    const edits = preparationEdits(state);
    state.busy = close.disabled = true;
    konturPlaceholder.disabled = true;
    error.hidden = true;
    const restoreStatus = showWorking(state,'Собираем изменения…');
    renderDraftAvailability(state);
    let response;
    try {
      response = await getResult(state,{intent:'previewDirectoryChanges',fields:edits});
    } catch (problem) {
      if (active===state) showError(problem.message);
    } finally {
      restoreStatus();
      state.busy = close.disabled = false;
      if (active===state) renderActions(state);
    }
    if (active!==state || !response) return;
    if (!response.changes.length) {
      konturPlaceholder.focus({preventScroll:true});
      window.PlanexNotifications?.show({tone:'success',message:'Учебная проверка завершена.'});
      return;
    }
    state.directoryReview = {stamp:response.stamp,edits};
    const usesDefaults = response.changes.some(change=>change.kind==='default');
    directoryTitle.textContent = usesDefaults ? 'Сохранить выбранные изменения?' : 'Добавить/обновить информацию в справочниках?';
    directoryIntro.textContent = usesDefaults
      ? 'Отметьте, что сохранить. Выбранные значения по умолчанию станут общими для всех менеджеров в новых ЭТрН.'
      : 'Отметьте изменения, которые нужно сохранить.';
    directoryList.replaceChildren();
    directoryError.hidden = true;
    for (const change of response.changes) {
      const label = node('label',null,'checkbox-inline');
      const box = node('input',null,'ui-checkbox');
      box.type = 'checkbox';
      box.value = change.field;
      const isDefault = change.kind==='default';
      if (!isDefault) {
        const target = change.directory+' · '+change.record;
        label.title = target;
        box.setAttribute('aria-description',target);
      }
      const text = node('span',(isDefault ? 'Заменить значение по умолчанию · ' : '')+change.label+' : ');
      text.append(node('strong',(String(change.before ?? '') || 'Пусто')+' → '+change.after));
      label.append(box,text);
      const item = node('div',null,'field');
      item.append(label);
      directoryList.append(item);
    }
    directoryDialog.showModal();
  },events);

  directoryCancel.addEventListener('click',()=>directoryDialog.close(),events);
  directoryDialog.addEventListener('cancel',event=>{
    if (directoryContinue.disabled) event.preventDefault();
  },events);
  directoryDialog.addEventListener('close',()=>{
    if (active) {
      active.directoryReview = null;
      if (!konturPlaceholder.hidden && !konturPlaceholder.disabled) konturPlaceholder.focus({preventScroll:true});
    }
  },events);
  directoryDialog.querySelector('form').addEventListener('submit',async event=>{
    event.preventDefault();
    const state = active;
    const review = state?.directoryReview;
    if (!review || directoryContinue.disabled) return;
    const options = [...directoryList.querySelectorAll('input[type="checkbox"]')];
    const selected = options.filter(input=>input.checked).map(input=>input.value);
    directoryContinue.disabled = directoryCancel.disabled = true;
    options.forEach(input=>{ input.disabled = true; });
    directoryError.hidden = true;
    try {
      const response = await getResult(state,{intent:'applyDirectoryChanges',fields:review.edits,stamp:review.stamp,selected});
      if (active!==state) return;
      const edits = {...review.edits};
      for (const name of response.updated) {
        if (response.form.fields[name]?.value) delete edits[name];
      }
      reviewSources(state,response.form,edits,true);
      updateRow(state,response.form);
      directoryDialog.close();
      window.PlanexNotifications?.show({tone:'success',message:response.updated.length
        ? 'Отмеченные изменения сохранены. Учебная проверка завершена.' : 'Учебная проверка завершена без сохранения изменений.'});
    } catch (problem) {
      directoryError.textContent = problem.message;
      directoryError.hidden = false;
    } finally {
      directoryContinue.disabled = directoryCancel.disabled = false;
      options.forEach(input=>{ input.disabled = false; });
    }
  },events);

  function openDiscard(state) {
    state.confirmDiscard = true;
    const deletedInKontur = state.result.konturDraftDeleted;
    discardTitle.textContent = deletedInKontur ? 'Сбросить привязку?' : 'Откатить черновик?';
    discardQuestion.textContent = deletedInKontur
      ? 'Черновик уже удалён из Контур.Логистики. После сброса данные останутся в форме и будут доступны для редактирования.'
      : state.result.diadocDraft ? 'Неподписанный черновик будет удалён из Диадока.'
        : state.result.phase==='local' ? 'Черновик будет удалён из ЛК.' : 'Учебный черновик будет удалён.';
    discardConfirm.textContent = deletedInKontur ? 'Сбросить' : 'Откатить';
    discardError.hidden = true;
    discardDialog.showModal();
    discardCancel.focus();
  }

  discardCancel.addEventListener('click',()=>discardDialog.close(),events);
  discardDialog.addEventListener('cancel',event=>{
    if (active?.busy) event.preventDefault();
  },events);
  discardDialog.addEventListener('close',()=>{
    const state = active;
    if (discardDialog.open || !state?.confirmDiscard) return;
    state.confirmDiscard = false;
    if (!dialog.open) return;
    if (state.preparationReadiness===null) schedulePreparationValidation(state);
    (discard.hidden ? close : discard).focus({preventScroll:true});
  },events);

  function disclosureList(title, rows, grouped=true) {
    const disclosure = node('details',null,'vitrine-invoice-party');
    if (grouped) disclosure.name = 'trip-etrn-details';
    const caption = node('summary',title);
    caption.tabIndex = 0;
    const list = node('ol');
    for (const row of rows) list.append(node('li',row.filter(Boolean).join(' · ')));
    disclosure.append(caption,list);
    return disclosure;
  }

  function renderFields(state, result, expanded) {
    for (const [title,names] of groups) {
      const section = node('details',null,'vitrine-invoice-party');
      section.dataset.etrnGroup = title;
      section.name = 'trip-etrn-details';
      section.open = title===expanded;
      const heading = node('summary',title);
      heading.tabIndex = 0;
      const progress = node('strong');
      progress.dataset.etrnProgress = '';
      heading.append(' ',progress);
      const partyDetails = names===partyRequisites;
      const routeGroup = names.includes('origin');
      const block = node('div',null,partyDetails ? null : 'vitrine-invoice-party-fields');
      section.append(heading);
      const visible = names.filter(name=>result.fields[name]);
      section.append(block);
      if (partyDetails) renderPartyRequisites(state,block,visible,result.fields);
      else if (routeGroup) {
        block.dataset.etrnRoute = '';
        for (const name of visible) block.append(renderAddress(state,name,result.fields[name]));
      } else for (const name of visible) block.append(renderField(state,name,result.fields[name]));
      if (names.includes('forwarder') && result.fields.observers) {
        const rows = result.observers.map(({label,inn,kpp,operator,participantId})=>[label,
          inn && !label.includes(inn) ? 'ИНН '+inn : '',kpp && !label.includes(kpp) ? 'КПП '+kpp : '',operator,participantId]);
        const observers = disclosureList('Наблюдатели ('+rows.length+')',rows,false);
        if (!rows.length) observers.querySelector('ol').replaceWith(node('p','Наблюдатели не назначены.'));
        const help = helpForField('observers','Наблюдатели','trip-etrn-observers');
        const observerField = window.VitrineFieldHelp.control(observers,help);
        observerField.dataset.etrnObservers = '';
        section.append(observerField);
      }
      if (visible.length) {
        state.progress.push({names:visible,element:progress,signingTimes:names===loadingTimeFields});
        fields.append(section);
      }
    }
    updateProgress(state);
  }

  function renderPartyRequisites(state,block,visible,partyFields) {
    for (const [role,label] of Object.entries(partyRoles)) {
      const names = visible.filter(name=>name.startsWith(role));
      if (!names.length) continue;
      const row = node('div',null,'vitrine-invoice-party-fields');
      row.dataset.etrnPartyRow = role;
      row.setAttribute('role','group');
      row.setAttribute('aria-label',label);
      const heading = node('div');
      const name = node('strong');
      name.dataset.etrnPartyName = '';
      heading.append(node('span',label,'field-label'),name);
      row.append(heading);
      if (partyFields[role]) state.partyNames.set(role,name);
      for (const name of names) {
        row.append(renderField(state,name,partyFields[name],partyFieldLabels[name.slice(role.length)] ?? label));
      }
      block.append(row);
    }
  }

  const contractFields = ['customerInn','customerKpp','consignorInn','consignorKpp','waybillDate'];
  const contractItems = choices=>choices.map(({id,label})=>({value:id,label}));
  const defaultContract = choices=>choices.length===1 ? choices[0] : choices.find(choice=>choice.preferred);

  function refreshContracts(state,value) {
    const control = state.contractPicker;
    const {picker} = control;
    const fields = Object.fromEntries(contractFields.map(name=>[name,value(name)]));
    const key = JSON.stringify([value('forwarder'),fields]);
    if (control.key===key) return;
    const first = !control.key;
    control.key = key;
    clearTimeout(control.timer);
    if (first && value('forwarder')==='Да') return;
    picker.replaceOptions([]);
    if (state.contractSelection || (!first && !control.manual)) picker.field.value = '';
    state.contractSelection = null;
    picker.field.removeAttribute('aria-busy');
    if (value('forwarder')!=='Да' || ![fields.customerInn,fields.consignorInn].every(inn=>/^(?:\d{10}|\d{12})$/.test(inn))
      || ![fields.customerKpp,fields.consignorKpp].every(kpp=>!kpp || /^\d{9}$/.test(kpp))) return;
    const generation = ++control.generation;
    const current = ()=>active===state && state.contractPicker===control && control.key===key && control.generation===generation;
    picker.field.setAttribute('aria-busy','true');
    control.timer = setTimeout(async ()=>{
      if (!current()) return;
      try {
        const {contractChoices} = await getResult(state,{intent:'contractChoices',fields});
        if (!current()) return;
        const preferred = !control.manual && !picker.field.value && !state.busy ? defaultContract(contractChoices) : null;
        const reopen = document.activeElement===picker.field;
        picker.replaceOptions(contractItems(contractChoices),preferred?.id);
        if (preferred) {
          state.contractSelection = {id:preferred.id,chosen:false};
          schedulePreparationValidation(state,'customerContract');
        }
        if (reopen) picker.open();
        updateProgress(state);
      } catch (problem) {
        if (current()) window.PlanexNotifications?.show({tone:'warning',message:problem.message});
      } finally {
        if (current()) picker.field.removeAttribute('aria-busy');
      }
    },150);
  }

  function updateProgress(state) {
    const directoryFields = new Set(state.result.directorySourceFields);
    const prefilledFields = new Set([...(state.result.editableDefaultFields ?? []),...(state.result.prefilledFields ?? [])]);
    const value = name => (state.inputs.get(name)?.value() ?? state.result.fields[name]?.value ?? '').trim();
    if (state.contractPicker) refreshContracts(state,value);
    for (const [role,element] of state.partyNames) element.title = element.textContent = value(role);
    const rules = state.result.requiredRules ?? {};
    const required = name => state.result.fields[name].required
      || Array.isArray(rules[name]) && rules[name].every(rule => 'equals' in rule
        ? value(rule.field)===rule.equals : Boolean(value(rule.field))===rule.filled);
    const trailer = Boolean(value('trailer'));
    const driverInn = Boolean(value('driverInn'));
    const inactive = new Set([
      ...(!trailer ? ['trailer','trailerModel','trailerType','trailerOwnership','trailerMaxWeight','trailerCapacity'] : []),
      ...(driverInn ? ['driverLicenseSeries','driverLicenseNumber','driverLicenseDate'] : ['driverInn']),
      ...(value('loaderMode')!=='2' ? ['loaderName','loaderInn','loaderPhone'] : []),
      ...(value('loadingOwnerMode')!=='2' ? ['loadingOwnerName','loadingOwnerInn','loadingOwnerPhone'] : []),
      ...(value('loadingOwnerMode')!=='3' ? ['loadingOwnerReason'] : []),
    ]);
    for (const party of ['consignor','carrier','consignee','customer']) {
      if (/^\d{12}$/.test(value(party+'Inn'))) inactive.add(party+'Kpp');
    }
    const carrierKpp = fields.querySelector('#trip-etrn-carrierKpp');
    if (carrierKpp) carrierKpp.placeholder = inactive.has('carrierKpp') ? 'Не применяется' : '';
    for (const name of ['loaderName','loaderInn','loaderPhone','loadingOwnerName','loadingOwnerInn','loadingOwnerPhone',
      'loadingOwnerReason','trailerModel','trailerType','trailerOwnership','trailerMaxWeight','trailerCapacity']) {
      const wrapper = state.inputs.get(name)?.input.closest('.vitrine-invoice-field');
      const current = value(name);
      if (wrapper) wrapper.hidden = inactive.has(name) && (!current || current===state.result.fields[name].emptyValue)
        && !wrapper.contains(document.activeElement);
    }
    for (const side of state.addressControls.keys()) paintAddress(state,side);
    const timeErrors = signingTimeErrors(state);
    for (const {names,element,signingTimes} of state.progress) {
      const route = names.some(name=>Object.hasOwn(addressLabels,name));
      let total = route ? Object.keys(addressLabels).length : 0;
      let filled = 0, invalidOptional = false;
      for (const name of names) {
        const input = document.getElementById('trip-etrn-'+name);
        const field = state.result.fields[name];
        const current = value(name);
        const mandatory = !inactive.has(name) && (signingTimes || required(name));
        const review = Boolean(field.confirmPartyIdentity) && (current===field.value || !current);
        const issue = !inactive.has(name) && (signingTimes ? timeErrors.has(name) : state.fieldErrors.has(name) || review);
        if (input) {
          const invalid = mandatory && !current || issue || state.fieldErrors.has(name) && (
            directoryFields.has(name) || prefilledFields.has(name) || Boolean(state.result.directorySources?.[name])
          );
          const sourceKnown = current!=='' && !invalid && !route && !state.pendingSourceFields.has(name);
          input.toggleAttribute('data-etrn-missing',invalid);
          input.toggleAttribute('data-etrn-directory-source',sourceKnown && directoryFields.has(name));
          input.toggleAttribute('data-etrn-editable-default',sourceKnown && !field.readOnly && prefilledFields.has(name) && !directoryFields.has(name));
          if (mandatory && !field.readOnly) input.setAttribute('aria-required','true');
          else input.removeAttribute('aria-required');
          if (invalid || input.hasAttribute('data-etrn-address-unconfirmed')) input.setAttribute('aria-invalid','true');
          else input.removeAttribute('aria-invalid');
          const label = input.closest('.vitrine-invoice-field').querySelector('label');
          label.textContent = label.dataset.etrnLabel+(mandatory && !field.readOnly ? ' *' : '');
        }
        if (route) {
          if (input?.hasAttribute('data-etrn-address-confirmed')) filled++;
        } else if (mandatory || review) {
          total++;
          if (current && !issue) filled++;
        } else if (issue) invalidOptional = true;
      }
      if (signingTimes) {
        const complete = timeErrors.size===0;
        element.dataset.etrnSigningStatus = '';
        element.textContent = complete ? 'Можно подписать' : 'Заполнить для подписания (доступен только черновик)';
        element.classList.toggle('is-complete',complete);
        continue;
      }
      const checking = !route && names.some(name=>state.preparationValidation?.pending.has(name));
      const complete = filled===total && !invalidOptional && !checking;
      const percent = complete ? 100 : total ? Math.min(99,Math.floor(100*filled/total)) : 99;
      element.textContent = percent+'%';
      element.setAttribute('aria-label',route ? 'Подтверждено '+filled+' из '+total+' адресов, '+percent+'%'
        : 'Заполнено '+filled+' из '+total+' обязательных полей, '+percent+'%'+(checking ? ', проверка полей' : ''));
      element.classList.toggle('is-complete',complete);
    }
    renderSigningAvailability(state,timeErrors);
  }

  function renderAddress(state,side,field) {
    const label = addressLabels[side];
    const wrap = renderField(state,side,field,label);
    const input = wrap.querySelector('input');
    if (!state.result.editable) {
      const confirmed = Boolean(field.value) && field.value===state.result.edoAddresses?.[side]?.confirmedAddress;
      input.toggleAttribute('data-etrn-address-confirmed',confirmed);
      input.toggleAttribute('data-etrn-address-unconfirmed',!confirmed);
      return wrap;
    }
    const search = node('button','Подобрать и проверить','btn btn-secondary');
    search.type = 'button';
    search.setAttribute('aria-label','Подобрать и проверить — '+label.toLowerCase());
    search.setAttribute('aria-haspopup','dialog');
    search.setAttribute('aria-controls',addressDialog.id);
    const feedback = node('span',null,'vitrine-sr-only');
    feedback.id = input.id+'-verification';
    feedback.setAttribute('role','status');
    const controls = input.closest('.vitrine-ezz-field-control');
    const line = node('div',null,'vitrine-etrn-address-line');
    controls.replaceWith(line);
    line.append(controls,search);
    wrap.append(feedback);
    state.addressControls.set(side,{input,search,feedback,describedBy:input.getAttribute('aria-describedby')});
    search.addEventListener('click',()=>openAddressPicker(state,side));
    input.addEventListener('keydown',event=>{
      if (event.key!=='Enter' || event.isComposing) return;
      event.preventDefault();
      if (!search.disabled) search.click();
    });
    return wrap;
  }

  function addressFailure(state,side,value) {
    const failure = state.addressErrors.get(side);
    if (failure?.value===value) return failure.message;
    const binding = state.result.edoAddresses?.[side];
    return value===binding?.originalAddress ? (binding.confirmationIssue ?? '') : '';
  }

  function paintAddress(state,side) {
    const {input,search,feedback,describedBy} = state.addressControls.get(side);
    const value = input.value.trim();
    const failed = Boolean(addressFailure(state,side,value));
    const binding = state.result.edoAddresses?.[side];
    const confirmed = !failed && Boolean(value) && value===binding?.confirmedAddress;
    input.toggleAttribute('data-etrn-address-confirmed',confirmed);
    input.toggleAttribute('data-etrn-address-unconfirmed',!confirmed);
    const addressStatus = confirmed ? 'Адрес для ЭДО подтверждён.'
      : failed ? 'Адрес для ЭДО не подтверждён. Причина в окне подбора.' : 'Адрес для ЭДО не подтверждён.';
    if (feedback.textContent!==addressStatus) feedback.textContent = addressStatus;
    input.setAttribute('aria-describedby',[describedBy,feedback.id].filter(Boolean).join(' '));
    search.disabled = state.busy;
  }

  function showAddressMessage(message='',failed=false) {
    addressMessage.textContent = message;
    addressMessage.hidden = !message;
    addressMessage.toggleAttribute('data-etrn-address-error',failed);
    addressPicker.select.field.toggleAttribute('data-etrn-address-error',failed);
    if (failed) addressPicker.select.field.setAttribute('aria-invalid','true');
    else addressPicker.select.field.removeAttribute('aria-invalid');
  }

  function updateAddressAction(picker) {
    const field = picker.select.field;
    const address = field.value.trim();
    const confirmed = !field.hasAttribute('data-etrn-address-error') && Boolean(address) && address===picker.binding?.confirmedAddress;
    field.toggleAttribute('data-etrn-address-confirmed',confirmed);
    const message = confirmed ? 'Адрес для ЭДО подтверждён.' : '';
    if (addressVerified.textContent!==message) addressVerified.textContent = message;
    addressSubmit.disabled = picker.pending || !address || confirmed;
  }

  function setAddressSearchBusy(picker,busy) {
    picker.select.element.toggleAttribute('data-etrn-address-suggesting',busy);
    picker.select.field.setAttribute('aria-busy',String(busy));
  }

  function cancelAddressSearch(picker) {
    clearTimeout(picker.timer);
    picker.request?.abort();
    picker.request = null;
    setAddressSearchBusy(picker,false);
  }

  function searchAddresses(picker) {
    cancelAddressSearch(picker);
    picker.select.replaceOptions([]);
    const field = picker.select.field;
    field.placeholder = 'Населённый пункт, улица, дом';
    const query = field.value.trim();
    if (!picker.binding?.canCheck || query.length<3 || query===picker.binding.confirmedAddress) return;
    const controller = new AbortController();
    picker.request = controller;
    picker.timer = setTimeout(async ()=>{
      const current = ()=>addressPicker===picker && addressDialog.open && picker.request===controller;
      if (!current()) return;
      setAddressSearchBusy(picker,true);
      try {
        const {suggestions} = await getResult(picker.state,{
          intent:'suggestEdoAddress',side:picker.side,query,stamp:picker.binding.stamp,
        },controller.signal);
        if (!current()) return;
        if (!suggestions.length) {
          if (!addressMessage.hasAttribute('data-etrn-address-error')) {
            showAddressMessage('Вариантов нет. Уточните адрес и проверьте его.');
          }
          return;
        }
        picker.select.replaceOptions(suggestions.map(value=>({value,search:query})));
        if (document.activeElement===field && !addressMessage.hasAttribute('data-etrn-address-error')) picker.select.open();
      } catch {
        if (current() && !addressMessage.hasAttribute('data-etrn-address-error')) {
          showAddressMessage('Подсказки недоступны. Введите адрес вручную.');
        }
      } finally {
        if (picker.request===controller) {
          picker.request = null;
          setAddressSearchBusy(picker,false);
        }
      }
    },280);
  }

  function openAddressPicker(state,side) {
    if (active!==state || state.busy || addressDialog.open) return;
    const binding = state.result.edoAddresses?.[side];
    const initial = state.inputs.get(side).value().trim();
    const limitation = !binding ? (side==='origin'
      ? 'Выберите в рейсе терминал с одним адресом погрузки, чтобы проверить адрес для ЭДО.'
      : 'Выберите в рейсе одну точку выгрузки из справочника, чтобы проверить адрес для ЭДО.')
      : !binding.canCheck ? 'Нет права сохранять адрес для ЭДО в этом справочнике.' : '';
    const select = window.VitrineSelect.create([],initial,{
      searchable:true,highlightOnOpen:false,
      onSelect() {
        refreshAddressMessage();
      }
    });
    const picker = {state,side,binding,select,returnTo:state.addressControls.get(side).search};
    addressPicker = picker;
    const field = select.field;
    field.id = 'trip-etrn-address-query';
    field.maxLength = state.inputs.get(side).input.maxLength;
    field.placeholder = 'Населённый пункт, улица, дом';
    field.setAttribute('aria-describedby',addressMessage.id+' '+addressVerified.id);
    const spinner = node('span',null,'ui-spinner');
    spinner.setAttribute('aria-hidden','true');
    select.element.append(spinner);
    addressControl.append(select.element);
    addressTitle.textContent = addressLabels[side];
    addressOriginal.hidden = !binding?.originalAddress;
    addressOriginal.textContent = addressOriginal.hidden ? '' : 'Запись в справочнике — '+binding.originalAddress;
    addressDialog.toggleAttribute('data-etrn-address-can-check',Boolean(binding?.canCheck));
    addressSubmitLabel.textContent = binding?.canCheck ? 'Проверить адрес' : 'Применить к рейсу';
    addressSubmit.setAttribute('aria-busy','false');
    function refreshAddressMessage() {
      const priorError = addressFailure(state,side,field.value.trim());
      showAddressMessage(limitation || priorError,!limitation && Boolean(priorError));
      updateAddressAction(picker);
    }
    refreshAddressMessage();
    field.addEventListener('input',()=>{
      refreshAddressMessage();
      searchAddresses(picker);
    });
    addressDialog.showModal();
    field.focus();
    searchAddresses(picker);
  }

  addressCancel.addEventListener('click',()=>addressDialog.close(),events);
  addressDialog.addEventListener('cancel',event=>{
    if (addressPicker?.pending) event.preventDefault();
  },events);
  addressDialog.addEventListener('close',()=>{
    const picker = addressPicker;
    if (!picker || addressDialog.open) return;
    addressPicker = null;
    cancelAddressSearch(picker);
    picker.select.element.remove();
    if (active===picker.state) {
      (picker.state.addressControls.get(picker.side)?.search ?? picker.returnTo).focus({preventScroll:true});
    }
  },events);
  scope?.signal?.addEventListener('abort',()=>{
    if (addressPicker) cancelAddressSearch(addressPicker);
  },{once:true});

  addressDialog.querySelector('form').addEventListener('submit',async event=>{
    event.preventDefault();
    const picker = addressPicker;
    if (!picker || addressSubmit.disabled) return;
    const {state,side,binding,select} = picker;
    if (active!==state || state.busy) return;
    const address = select.field.value.trim();
    if (!binding?.canCheck) {
      const control = state.inputs.get(side);
      control.set(address);
      control.input.dispatchEvent(new Event('input',{bubbles:true}));
      addressDialog.close();
      return;
    }
    cancelAddressSearch(picker);
    const updates = preparationEdits(state);
    clearPreparationValidation(state);
    picker.pending = state.busy = addressSubmit.disabled = addressCancel.disabled = true;
    addressSubmit.setAttribute('aria-busy','true');
    select.element.inert = true;
    showAddressMessage('Проверяем адрес…');
    try {
      const result = await getResult(state,{intent:'checkEdoAddress',side,address,stamp:binding.stamp});
      if (active!==state || addressPicker!==picker) return;
      if (!result.confirmed) {
        if (result.form) {
          picker.binding = result.form.edoAddresses?.[side] ?? binding;
          reviewSources(state,result.form,updates,true);
          updateRow(state,result.form);
        }
        throw new Error(result.message);
      }
      state.addressErrors.delete(side);
      delete updates[side];
      state.busy = false;
      reviewSources(state,result.form,updates);
      updateRow(state,result.form);
      addressDialog.close();
    } catch (problem) {
      if (active===state && addressPicker===picker) {
        const message = problem.message || 'Не удалось проверить адрес.';
        state.addressErrors.set(side,{value:address,message});
        showAddressMessage(message,true);
      }
    } finally {
      picker.pending = state.busy = addressCancel.disabled = false;
      addressSubmit.setAttribute('aria-busy','false');
      select.element.inert = false;
      if (active===state && addressPicker===picker && addressDialog.open) {
        updateAddressAction(picker);
        if (Object.keys(preparationEdits(state)).length) schedulePreparationValidation(state);
        else renderDraftAvailability(state);
        updateProgress(state);
        select.field.focus({preventScroll:true});
      }
    }
  },events);

  function renderField(state,name,field,displayLabel=fieldLabels[name] ?? field.label) {
    const wrap = node('div',null,'vitrine-invoice-field');
    const label = node('label',displayLabel,'field-label');
    label.dataset.etrnLabel = displayLabel;
    label.title = field.label;
    const note = node('small',null,'vitrine-invoice-difference');
    const changed = state.changedFields?.has(name);
    const edoAddressUpdate = Object.hasOwn(addressLabels,name) && field.source==='Адрес для ЭДО';
    if (changed && field.source && !edoAddressUpdate) note.append('Обновлено из «'+field.source+'». ');
    if (state.oldEdits?.has(name)) note.append('До обновления введено: '+(state.oldEdits.get(name) || 'пусто')+'. ');
    if (Object.hasOwn(field,'previousManual')) {
      note.append('Ранее введено вручную: '+(field.previousManual || 'пусто')+'. Сверьте с '+(field.source ? '«'+field.source+'»' : 'текущими данными')+'. ');
    }
    if (field.confirmPartyIdentity) note.append(field.confirmPartyIdentity);
    let input, control, value, set;
    const options = {forwarder:forwarderOptions,loaderMode:loaderOptions,loadingOwnerMode:ownerOptions,
      vehicleOwnership:ownershipOptions,trailerOwnership:ownershipOptions}[name];
    if (options && !field.readOnly) {
      const picker = window.VitrineSelect.create(options,field.value,{searchable:false,showLabels:true,floating:true});
      input = picker.field;
      control = picker.element;
      value = () => picker.resolveValue() ?? '';
      set = next => picker.replaceOptions(options,next);
    } else if (name==='customerContract' && state.result.canChooseContract && !field.readOnly) {
      const choices = contractItems(state.result.contractChoices);
      const preferred = (!state.result.phase || state.result.phase==='discarded') && !field.value && state.result.fields.forwarder?.value==='Да'
        ? defaultContract(state.result.contractChoices) : null;
      const picker = window.VitrineSelect.create(choices,preferred?.id ?? '',{
        searchable:true,showLabels:true,floating:true,
        onSelect(id) {
          state.contractPicker.manual = false;
          state.contractSelection = {id,chosen:true};
        }
      });
      state.contractPicker = {picker,generation:0,manual:false};
      if (preferred) state.contractSelection = {id:preferred.id,chosen:false};
      input = picker.field;
      input.maxLength = 1000;
      if (!preferred) input.value = field.value;
      input.addEventListener('input',()=>{ state.contractSelection = null; state.contractPicker.manual = true; });
      control = picker.element;
      value = () => input.value;
      set = next => { input.value = next; state.contractSelection = null; state.contractPicker.manual = true; };
    } else {
      input = node('input',null,'field-input');
      input.type = loadingTimeFields.includes(name) ? 'datetime-local'
        : ['deliveryDate','orderDate','waybillDate','driverLicenseDate'].includes(name) ? 'date' : 'text';
      input.value = field.value;
      if (name==='trailer') input.placeholder = 'Не назначен';
      if (options) input.value = options.find(option=>option.value===field.value)?.label ?? field.value;
      input.maxLength = 1000;
      input.readOnly = field.readOnly;
      control = input;
      value = () => input.value;
      set = next => { input.value = next; };
      if (field.emptyValue) {
        value = () => input.value.trim() ? input.value : field.emptyValue;
        input.addEventListener('change',()=>{ input.value = value(); });
      }
    }
    input.id = 'trip-etrn-'+name;
    input.setAttribute('aria-label',field.label);
    if (input.value.length>35) input.title = input.value;
    note.hidden = !note.textContent;
    note.id = input.id+'-hint';
    if (!note.hidden) input.setAttribute('aria-describedby',note.id);
    label.htmlFor = input.id;
    const help = helpForField(name,displayLabel,input.id,state,field);
    wrap.append(label,window.VitrineFieldHelp.control(control,help),note);
    if (!field.readOnly && loadingTimeFields.includes(name)) window.VitrineTimePicker?.attachDateTime(dialog,input);
    const calendar = !field.readOnly && ['date','datetime-local'].includes(input.type)
      ? window.VitrineCalendar?.attach(dialog,input,{required:field.required,canOpen:()=>!fields.inert && !input.readOnly})
      : null;
    if (calendar) calendar.toggle.setAttribute('aria-label','Открыть календарь — '+displayLabel);
    if (!field.readOnly) state.inputs.set(name,{input,initial:field.value,label:field.label,value,set,calendar,
      trackExplicitEdit: Boolean(field.emptyValue) || transportDefaultFields.has(name) || name==='loadingDeparture'});
    return wrap;
  }

  function rowButton(state) {
    const attr = state.issuerOnly ? '[data-trip-etrn-issuer]' : ':not([data-trip-etrn-issuer])';
    return state.button.isConnected && state.button.matches('[data-trip-etrn-record]')
      ? state.button : document.querySelector('[data-trip-etrn-record="'+state.recordId+'"]'+attr);
  }

  function updateRow(state,result) {
    let button = rowButton(state);
    if (!button) return;
    if (state.issuerOnly) {
      button.textContent = issuerOptions.find(option=>option.value===result.owner)?.label ?? 'Выбрать';
      if (result.issuer) button.removeAttribute('title');
      button = button.closest('tr')?.querySelector('[data-column="DY"] [data-trip-etrn-record]');
      if (!button) return;
    }
    if (!result.statusCell) return;
    const readiness = result.statusCell.readiness;
    const hasReadiness = Number.isInteger(readiness);
    const ready = readiness===100;
    const label = button.querySelector('[data-etrn-status-label]') ?? button;
    label.textContent = result.statusCell.label;
    label.classList.toggle('vitrine-tariff-back',hasReadiness);
    button.toggleAttribute('data-etrn-readiness',hasReadiness);
    button.toggleAttribute('data-etrn-complete',ready);
    if (hasReadiness) button.setAttribute('aria-label',ready
      ? 'ЭТрН готова к сохранению черновика, 100%, открыть карточку' : 'Готовность ЭТрН '+readiness+'%, открыть карточку');
    else button.removeAttribute('aria-label');
    if (ready) button.title = 'Можно сохранить черновик ЭТрН';
    else button.removeAttribute('title');
    const cell = button.closest('td');
    const fill = result.statusCell.fill;
    cell.classList.toggle('has-status-color', Boolean(fill));
    if (fill) {
      cell.dataset.statusColor = fill;
      cell.style.setProperty('--status-fill',fill);
    } else {
      delete cell.dataset.statusColor;
      cell.style.removeProperty('--status-fill');
    }
    window.VitrineDisplay?.paintCell(cell);
  }

  function reviewSources(state,current,updates,keepOwnEdits=false) {
    const old = state.result.fields;
    const previousContract = state.contractSelection;
    state.changedFields = new Set(Object.keys(current.fields).filter(name=>old[name]?.sourceStamp!==current.fields[name].sourceStamp
      && !(keepOwnEdits && Object.hasOwn(updates,name))));
    state.oldEdits = new Map(Object.entries(updates).filter(([name])=>state.changedFields.has(name)));
    render(state,current);
    for (const [name,value] of Object.entries(updates)) {
      if (state.changedFields.has(name)) continue;
      if (name==='customerContract' && previousContract) {
        if (!state.contractPicker || contractFields.some(field=>old[field]?.value!==current.fields[field]?.value)
            || !current.contractChoices.some(choice=>choice.id===previousContract.id && choice.label===value)) continue;
        state.inputs.get(name)?.set(value);
        state.contractSelection = previousContract;
        state.contractPicker.manual = false;
      } else {
        const control = state.inputs.get(name);
        if (!control) continue;
        control.set(value);
        if (control.trackExplicitEdit) control.explicitEdit = true;
      }
    }
    syncLoadingDeparture(state);
    if (Object.keys(preparationEdits(state)).length) {
      state.preparationReadiness = null;
      queueMicrotask(()=>{ if (active===state) schedulePreparationValidation(state); });
    }
    updateProgress(state);
    const changed = Array.from(state.changedFields).map(name=>current.fields[name]?.label).filter(Boolean);
    const target = Array.from(state.changedFields).map(name=>state.inputs.get(name)?.input).find(Boolean);
    return {changed,target};
  }

  async function open(button) {
    active?.controller.abort();
    const state = {recordId:button.dataset.tripEtrnRecord,issuerOnly:button.hasAttribute('data-trip-etrn-issuer'),
      button,controller:new AbortController(),busy:false};
    active = state;
    fieldHelp.close();
    status.textContent = '';
    summary.hidden = false;
    summary.textContent = 'Рейс '+button.closest('td').dataset.row;
    status.hidden = true;
    error.hidden = true;
    save.hidden = send.hidden = konturPlaceholder.hidden = history.hidden = discard.hidden = true;
    draftReadiness.hidden = true;
    trialSign.hidden = trialConfirm.hidden = trialQuestion.hidden = true;
    close.removeAttribute('aria-describedby');
    fields.hidden = false;
    fields.replaceChildren();
    dialog.setAttribute('data-etrn-status-view','');
    delete body.dataset.etrnLoaded;
    close.textContent = 'Закрыть';
    title.textContent = state.issuerOnly ? 'Оформитель ЭТрН' : 'ЭТрН · Т1';
    dialog.showModal();
    status.textContent = 'Загрузка…';
    status.hidden = false;
    status.focus();
    try {
      const result = await loadForm(state);
      if (active!==state) return;
      state.recordId = String(result.record);
      delete body.dataset.etrnLoaded;
      body.style.setProperty('--ezz-loading-height',body.offsetHeight+'px');
      render(state,result);
      body.dataset.etrnLoaded = '';
      const firstEditable = Array.from(state.inputs.values())
        .find(({input})=>!input.closest('details:not([open])') && input.getClientRects().length)?.input;
      const fieldOrHeading = firstEditable?.type==='datetime-local' ? title : firstEditable;
      (state.issuerPicker?.field ?? fieldOrHeading ?? (status.hidden ? close : status)).focus({preventScroll:true});
    } catch (problem) {
      if (active===state) {
        status.hidden = true;
        showError(problem.message,state.inputs?.get(problem.field)?.input);
      }
    }
  }

  function clearPreparationValidation(state) {
    const validation = state.preparationValidation;
    if (!validation) return;
    state.preparationValidation = null;
    clearTimeout(validation.timer);
    validation.controller.abort();
  }

  function preparationEdits(state) {
    const updates = {};
    for (const [name,input] of state.inputs) {
      if (name==='loadingDeparture' && followsLoadingArrival(state,input)) continue;
      const value = input.value();
      if (!input.input.disabled && (input.explicitEdit || input.initial!==value)) updates[name] = value;
    }
    if (state.contractSelection) updates.customerContract = state.inputs.get('customerContract').value();
    return updates;
  }

  function followsLoadingArrival(state,departure) {
    return departure && !departure.explicitEdit && !state.result.fields.loadingDeparture?.manual;
  }

  function syncLoadingDeparture(state) {
    const arrival = state.inputs.get('loadingArrival');
    const departure = state.inputs.get('loadingDeparture');
    if (arrival && followsLoadingArrival(state,departure)) departure.set(arrival.value());
  }

  function schedulePreparationValidation(state,name) {
    if (!state.result.editable || state.busy || state.confirmDiscard || state.confirmSign) return;
    const pending = state.preparationValidation?.pending ?? new Set();
    if (name) pending.add(name);
    clearPreparationValidation(state);
    const validation = {controller:new AbortController(),pending};
    state.preparationValidation = validation;
    state.preparationReadiness = null;
    state.preparationFailed = false;
    renderDraftAvailability(state);
    validation.timer = setTimeout(async ()=>{
      const current = ()=>active===state && dialog.open && !state.busy && !state.confirmDiscard
        && !state.confirmSign && state.preparationValidation===validation;
      if (!current()) return;
      try {
        const edits = preparationEdits(state);
        const result = await getResult(state,{intent:'validatePreparation',fields:edits},validation.controller.signal);
        if (current()) {
          const defaults = {...(result.transportValues ?? result.transportCapacities ?? {}),...result.phoneValues};
          for (const [name,value] of Object.entries(defaults)) {
            const control = state.inputs.get(name);
            if (!control || control.explicitEdit || Object.hasOwn(edits,name) || control.initial!==control.value()) continue;
            if (control.initial!==value) control.set(value);
            control.initial = value;
          }
          state.preparationReadiness = result.readiness;
          state.preparationRestricted = result.preparationRestricted;
          state.result.directorySources = result.directorySources;
          state.result.directorySourceFields = result.directorySourceFields;
          state.result.editableDefaultFields = result.editableDefaultFields;
          state.result.prefilledFields = result.prefilledFields;
          state.pendingSourceFields.clear();
          state.fieldErrors = new Set([...result.invalidFields,
            ...result.missingFields.filter(name=>!Object.hasOwn(addressLabels,name)),
          ]);
        }
      } catch {
        if (current()) state.preparationFailed = true;
      } finally {
        if (current()) {
          state.preparationValidation = null;
          updateProgress(state);
          renderDraftAvailability(state);
        }
      }
    },180);
  }

  function refreshProgress(event) {
    if (!active) return;
    if (event.target===active.issuerPicker?.field) {
      save.disabled = !active.issuerPicker.resolveValue();
    }
    const name = event.target.id?.replace(/^trip-etrn-/,'');
    const control = active.inputs?.get(name);
    if (control) {
      if (control.trackExplicitEdit) control.explicitEdit = true;
      const current = control.value().trim();
      if (name==='loadingArrival') syncLoadingDeparture(active);
      if (active.addressErrors.get(name)?.value!==current) active.addressErrors.delete(name);
      active.fieldErrors.delete(name);
      if (sourceSelectors.has(name)) {
        active.pendingSourceFields = new Set(Object.keys(active.result.fields));
      } else active.pendingSourceFields.add(name);
      if (['cargoPlaces','loadingPlaces'].includes(name) && current && !/^[1-9]\d{0,3}$/.test(current)) {
        active.fieldErrors.add(name);
      }
      event.target.title = event.target.value.length>35 ? event.target.value : '';
      if (!loadingTimeFields.includes(name)) schedulePreparationValidation(active,name);
    }
    if (active.progress?.length) updateProgress(active);
  }
  form.addEventListener('input',refreshProgress);
  form.addEventListener('change',refreshProgress);
  function activateCell(event) {
    if (event.defaultPrevented || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey || dialog.open
      || window.VitrineRangePaste?.busy()) return;
    const cell = event.target.closest('[data-edit-cell]:is([data-column="DY"],[data-column="DX"])');
    const button = event.target.closest('[data-trip-etrn-record]') ?? cell?.querySelector('[data-trip-etrn-record]');
    if (!button) return;
    event.preventDefault();
    event.stopPropagation();
    open(button);
  }
  document.addEventListener('dblclick',activateCell,{...events,capture:true});
  document.addEventListener('click',event=>{
    if (event.detail===0) activateCell(event);
  },{...events,capture:true});
  document.addEventListener('keydown',event => {
    if (event.defaultPrevented || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey || event.repeat
      || window.VitrineRangePaste?.busy()) return;
    const target = event.target.closest('[data-trip-etrn-record]');
    const cell = event.target.closest('[data-edit-cell]:is([data-column="DY"],[data-column="DX"])');
    const button = target ?? cell?.querySelector('[data-trip-etrn-record]');
    const activate = ['Enter',' '].includes(event.key);
    if (button && activate && !dialog.open) {
      event.preventDefault();
      event.stopImmediatePropagation();
      open(button);
    }
  },{...events,capture:true});

  dialog.addEventListener('keydown',event=>{
    if (event.key!=='Tab' || event.defaultPrevented || event.altKey || event.ctrlKey || event.metaKey) return;
    const stops = Array.from(dialog.querySelectorAll('button,input,select,textarea,a[href],summary,[tabindex]'))
      .filter(control=>{
        const collapsed = control.closest('details:not([open])');
        return control.tabIndex>=0 && !control.matches(':disabled') && control.getClientRects().length
          && !control.closest('[hidden],[inert]') && (!collapsed || control===collapsed.querySelector('summary'));
      });
    const current = stops.indexOf(document.activeElement);
    if (!stops.length || current>=0 && (event.shiftKey ? current>0 : current<stops.length-1)) return;
    event.preventDefault();
    (event.shiftKey ? stops.at(-1) : stops[0]).focus();
  });

  let statusRevision;
  let checkingStatusRevision = false;
  async function refreshStatusRows() {
    const cells = [...document.querySelectorAll('td[data-column="DY"][data-row]:not([hidden])')];
    if (!cells.length || document.hidden || checkingStatusRevision) return;
    checkingStatusRevision = true;
    try {
      const url = new URL(dialog.dataset.etrnUrl,location.href);
      url.searchParams.set('statusRevision','1');
      const response = await request(url,{cache:'no-store'});
      if (!response.ok) return;
      const {revision} = await response.json();
      if (revision!==statusRevision && (statusRevision!==undefined || revision)) {
        const rowIds = cells.map(cell=>Number(cell.dataset.row)).filter(row=>row>0);
        if (rowIds.length) await window.VitrineRows?.refreshManifest({rowIds,keepViewport:true,keepVisible:true});
      }
      statusRevision = revision;
    } catch { /* Retry without clearing the current rows. */ }
    finally { checkingStatusRevision = false; }
  }

  scope?.repeat(async () => {
    const state = active;
    if (!state) return refreshStatusRows();
    if (!state.result || state.busy || state.issuerOnly || state.issuerPicker || state.confirmDiscard || state.confirmSign || state.result.editable || state.result.canRetry) return;
    const previous = state.result;
    try {
      const current = await getResult(state);
      if (active!==state || state.result!==previous || state.busy || state.confirmDiscard || state.confirmSign
          || JSON.stringify(current.stage)===JSON.stringify(previous.stage)
          && current.statusCell.label===previous.statusCell.label && current.statusCell.fill===previous.statusCell.fill
          && current.canDiscard===previous.canDiscard && current.canSendT1===previous.canSendT1
          && current.sendT1Pending===previous.sendT1Pending && current.revision===previous.revision) return;
      const historyHref = history.contains(document.activeElement) ? document.activeElement.href : null;
      render(state,current);
      updateRow(state,current);
      if (sendDialog.open && (!current.canSendT1 || current.revision!==previous.revision)) {
        sendDialog.close();
        showError('Черновик изменился. Откройте актуальную карточку Т1.');
      }
      if (historyHref) {
        const next = Array.from(history.querySelectorAll('a[href]')).find(link=>link.href===historyHref);
        (next ?? status).focus();
      }
    } catch { /* Leave the last confirmed state visible until the next successful read. */ }
  },15000);

  form.addEventListener('submit',async event => {
    event.preventDefault();
    const state = active;
    if (!state?.result || state.busy || state.confirmDiscard || save.hidden || save.disabled) return;
    if (state.issuerPicker) {
      const issuer = state.issuerPicker.resolveValue();
      if (!issuer) {
        showError('Выберите, кто оформляет ЭТрН.',state.issuerPicker.field);
        return;
      }
      error.hidden = true;
      state.busy = save.disabled = close.disabled = true;
      try {
        await getResult(state,{intent:'setIssuer',issuer,previous:state.result.issuer});
        if (active!==state) return;
        const result = await loadForm(state);
        if (active!==state) return;
        updateRow(state,result);
        if (state.issuerOnly) dialog.close();
        else {
          render(state,result);
          (state.inputs.values().next().value?.input ?? status).focus();
        }
      } catch (problem) {
        if (active===state) showError(problem.message,state.issuerPicker?.field);
      } finally {
        state.busy = close.disabled = false;
        if (state.issuerPicker) save.disabled = !state.issuerPicker.resolveValue();
        else renderDraftAvailability(state);
      }
      return;
    }
    if (!state.result.editable && !state.result.canRetry) return;
    clearPreparationValidation(state);
    updateProgress(state);
    const updates = preparationEdits(state);
    error.hidden = true;
    const restoreStatus = showWorking(state,state.result.canRetry ? 'Проверяем черновик…' : 'Сохраняем черновик…');
    state.busy = save.disabled = close.disabled = discard.disabled = true;
    renderDraftAvailability(state);
    try {
      const {record,revision,sourceRevision} = state.result;
      const intent = state.result.canRetry ? 'recover'
        : state.result.draftService==='Контур.Логистика' ? 'saveKonturDraft' : 'saveDraft';
      const result = await getResult(state,{record,revision,sourceRevision,intent,fields:updates,
        contractSelection:state.contractSelection});
      if (active!==state) return;
      restoreStatus();
      updateRow(state,result);
      if (result.phase==='local' && !result.draftIssue && !result.missing?.length
        && !result.konturDraft && !result.diadocDraft) {
        dialog.close();
        window.PlanexNotifications?.show({tone:'warning',title:'Черновик ЭТрН',message:'Данные сохранены в черновике.'});
        return;
      }
      state.changedFields = null;
      state.oldEdits = null;
      render(state,result);
      if (result.draftIssue || result.missing?.length) {
        const missing = new Set(result.missing ?? []);
        for (const [name,input] of state.inputs) {
          if (missing.has(input.label)) state.fieldErrors.add(name);
        }
        updateProgress(state);
        const controls = Array.from(state.inputs);
        const target = (controls.find(([name,input])=>result.fields[name].confirmPartyIdentity && missing.has(input.label))
          ?? controls.find(([,input])=>missing.has(input.label)))?.[1].input;
        const prompt = 'Черновик сохранён в ЛК. Заполните: ';
        showError(result.draftIssue ? 'Черновик сохранён в ЛК. '+result.draftIssue : prompt+result.missing.join(', ')+'.',target);
      } else if (result.phase==='pending') {
        save.disabled = false;
        save.focus();
      } else {
        const message = result.konturDraft ? 'Создан черновик в Контур.Логистике.'
          : result.diadocDraft ? 'Создан черновик в Диадоке.'
          : result.phase==='linked' ? 'Учебный черновик Т1 привязан к рейсу.'
          : 'Черновик Т1 сохранён в ЛК.';
        window.PlanexNotifications?.show({tone:'success',message});
        status.focus();
      }
    } catch (problem) {
      if (active!==state) return;
      if (problem.reopened || problem.reviewSources) {
        try {
          const current = await getResult(state);
          if (active!==state) return;
          restoreStatus();
          const {changed,target} = reviewSources(state,current,updates);
          updateRow(state,current);
          const context = changed.length ? ' Изменились: '+changed.join(', ')+'.' : '';
          showError(problem.message+context,target);
          return;
        } catch { /* Keep the open form and its values if reloading the sources fails. */ }
      }
      restoreStatus();
      if (Number.isInteger(problem.readiness)) {
        state.preparationReadiness = problem.readiness;
        state.preparationRestricted = problem.preparationRestricted;
      }
      const target = state.inputs?.get(problem.field)?.input;
      if (target) {
        state.fieldErrors.add(problem.field);
        updateProgress(state);
      }
      if (problem.field || problem.reopened || problem.reviewSources) showError(problem.message,target);
      else {
        window.PlanexNotifications?.show({tone:'danger',message:problem.message});
        close.disabled = false;
        (status.hidden ? close : status).focus();
      }
    } finally {
      state.busy = close.disabled = discard.disabled = false;
      if (active===state) renderDraftAvailability(state);
      restoreStatus();
      if (!error.hidden && active===state && state.result.phase==='pending') save.focus();
    }
  });
  discard.addEventListener('click',()=>{
    const state = active;
    if (!state?.result?.canDiscard || state.busy || discardDialog.open) return;
    clearPreparationValidation(state);
    updateProgress(state);
    error.hidden = true;
    openDiscard(state);
  });
  async function signT1(prepared) {
    if (!window.cadesplugin) {
      signingPlugin ??= new Promise((resolve,reject)=>{
        const script = document.createElement('script');
        script.src = dialog.dataset.etrnSigningSrc;
        script.onload = resolve;
        script.onerror = ()=>{
          script.remove();
          reject(new Error('Не удалось загрузить КриптоПро.'));
        };
        document.head.append(script);
      });
      try { await signingPlugin; } catch (problem) {
        signingPlugin = null;
        throw problem;
      }
    }
    await window.cadesplugin;
    const plugin = window.cadesplugin;
    if (!plugin?.CreateObjectAsync) throw new Error('Включите расширение КриптоПро и подключите токен КЭП.');
    const store = await plugin.CreateObjectAsync('CAdESCOM.Store');
    await store.Open(plugin.CAPICOM_CURRENT_USER_STORE,plugin.CAPICOM_MY_STORE,plugin.CAPICOM_STORE_OPEN_MAXIMUM_ALLOWED);
    try {
      const certificates = await store.Certificates;
      const selected = await certificates.Find(plugin.CAPICOM_CERTIFICATE_FIND_SHA1_HASH,prepared.thumbprint);
      const count = await selected.Count;
      if (count!==1) throw new Error(count===0 ? 'Подключите токен с сертификатом подписанта.'
        : 'КриптоПро нашёл несколько копий сертификата подписанта.');
      const signer = await plugin.CreateObjectAsync('CAdESCOM.CPSigner');
      await signer.propset_Certificate(await selected.Item(1));
      const data = await plugin.CreateObjectAsync('CAdESCOM.CadesSignedData');
      await data.propset_ContentEncoding(plugin.CADESCOM_BASE64_TO_BINARY);
      await data.propset_Content(prepared.content);
      return (await data.SignCades(signer,plugin.CADESCOM_CADES_BES,true)).replace(/\s/g,'');
    } finally {
      await store.Close();
    }
  }
  function showSigningTimes(times) {
    sendTimes.replaceChildren();
    for (const [label,value] of [['План подачи на выгрузку',times.plan],['Прибытие на погрузку',times.arrival],['Убытие с погрузки',times.departure]]) {
      const [date,time] = (value || '').split('T');
      sendTimes.append(node('li',label+' · '+(time ? date.split('-').reverse().join('.')+' '+time.slice(0,5) : 'Не указано')));
    }
    sendTimes.hidden = false;
  }

  send.addEventListener('click',async ()=>{
    const state = active;
    if (state?.result?.sendT1Pending && !state.busy) {
      state.busy = send.disabled = true;
      try {
        const {form:result,retry} = await getResult(state,{intent:'checkSendT1'});
        if (active!==state) return;
        render(state,result);
        updateRow(state,result);
        if (retry) window.PlanexNotifications?.show({tone:'success',message:'Т1 в Контуре остаётся черновиком. Можно повторить отправку.'});
        status.focus();
      } catch (problem) {
        if (active===state) showError(problem.message);
      } finally {
        state.busy = false;
        if (active===state) renderActions(state);
      }
      return;
    }
    if (!(state?.result?.canSendT1 || state?.result?.canPrepareAndSignT1) || send.disabled || state.busy || sendDialog.open) return;
    const direct = state.result.canPrepareAndSignT1;
    const [plan,arrival,departure] = loadingTimeFields.map(name=>state.inputs.get(name)?.value() || '');
    error.hidden = true;
    sendDescription.textContent = ['Рейс '+state.result.row,state.result.container].filter(Boolean).join(' · ')
      + '. Сверьте фактические дату и время прибытия и убытия перед подписью.';
    sendError.hidden = true;
    sendTimes.hidden = true;
    const pending = {controller:new AbortController(),revision:state.result.revision};
    sendPreparation = pending;
    if (direct) {
      pending.draft = {record:state.result.record,revision:state.result.revision,sourceRevision:state.result.sourceRevision,
        intent:'saveKonturDraft',fields:preparationEdits(state),contractSelection:state.contractSelection};
      pending.times = {plan,arrival,departure};
      showSigningTimes(pending.times);
      sendConfirm.disabled = false;
      sendDialog.showModal();
      return;
    }
    sendConfirm.disabled = true;
    sendSpinner.hidden = false;
    sendConfirm.setAttribute('aria-busy','true');
    sendLabel.textContent = 'Проверяем Т1…';
    sendDialog.showModal();
    try {
      pending.data = await getResult(state,{intent:'prepareSendT1',revision:pending.revision},pending.controller.signal);
      if (active!==state || sendPreparation!==pending) return;
      showSigningTimes(pending.data);
      sendConfirm.disabled = false;
    } catch (problem) {
      if (active!==state || sendPreparation!==pending) return;
      sendError.textContent = problem.message;
      sendError.hidden = false;
      sendError.focus();
    } finally {
      if (sendPreparation===pending) {
        sendSpinner.hidden = true;
        sendConfirm.setAttribute('aria-busy','false');
        sendLabel.textContent = 'Подписать и отправить';
      }
    }
  });
  sendCancel.addEventListener('click',()=>sendDialog.close());
  sendDialog.addEventListener('cancel',event=>{
    if (active?.busy) event.preventDefault();
  });
  sendDialog.addEventListener('close',()=>{
    sendPreparation?.controller.abort();
    sendPreparation = null;
    if (dialog.open && !send.hidden && !send.disabled) send.focus();
  });
  sendConfirm.addEventListener('click',async ()=>{
    const state = active;
    const pending = sendPreparation;
    if (!sendDialog.open || !(state?.result?.canSendT1 || state?.result?.canPrepareAndSignT1)
        || state.busy || !(pending?.data || pending?.draft)
        || pending.revision!==state.result.revision) return;
    sendError.hidden = true;
    state.busy = sendConfirm.disabled = sendCancel.disabled = true;
    sendSpinner.hidden = false;
    sendConfirm.setAttribute('aria-busy','true');
    sendLabel.textContent = 'Подписываем Т1…';
    let sending = false;
    const directEdits = pending.draft?.fields;
    let creatingDraft = Boolean(pending.draft);
    try {
      if (pending.draft) {
        sendLabel.textContent = 'Сохраняем черновик…';
        const draft = await getResult(state,pending.draft);
        pending.draft = null;
        if (active!==state) return;
        render(state,draft);
        updateRow(state,draft);
        if (!draft.canSendT1) {
          throw new Error(draft.draftIssue || 'Проверьте реквизиты черновика Т1.');
        }
        pending.revision = draft.revision;
        sendLabel.textContent = 'Проверяем Т1…';
        pending.data = await getResult(state,{intent:'prepareSendT1',revision:draft.revision},pending.controller.signal);
        if (!Object.keys(pending.times).every(name=>pending.data[name]===pending.times[name])) {
          pending.data = null;
          throw new Error('Время в черновике изменилось. Откройте подтверждение и сверьте значения.');
        }
        creatingDraft = false;
      }
      const {data:prepared,revision} = pending;
      sendLabel.textContent = 'Подписываем Т1…';
      const signature = await signT1(prepared);
      if (active!==state || !sendDialog.open) return;
      sendLabel.textContent = 'Отправляем Т1…';
      sending = true;
      const {form:result} = await getResult(state,{intent:'sendT1',revision,token:prepared.token,signature});
      if (active!==state) return;
      render(state,result);
      updateRow(state,result);
      sendDialog.close();
      status.focus();
      window.PlanexNotifications?.show({tone:'success',message:'Контур принял Т1. Документ на проверке.'});
    } catch (problem) {
      if (active!==state) return;
      if (sending || creatingDraft || problem.status===409) {
        try {
          const current = await getResult(state);
          if (active!==state) return;
          if (creatingDraft && current.editable && directEdits
              && (problem.reviewSources || problem.reopened || current.revision!==pending.revision)) {
            sendDialog.close();
            const {changed,target} = reviewSources(state,current,directEdits);
            updateRow(state,current);
            showError(problem.message+(changed.length ? ' Изменились: '+changed.join(', ')+'.' : ''),target);
            return;
          }
          if (!current.canSendT1 || current.revision!==pending.revision) {
            sendDialog.close();
            if (creatingDraft && current.editable && current.revision===pending.revision) {
              showError(problem.message,state.inputs.get(problem.field)?.input);
            } else {
              render(state,current);
              updateRow(state,current);
              showError(problem.message || 'Обновите статус Т1.');
            }
            return;
          }
        } catch { /* Keep the last confirmed state. */ }
      }
      sendError.textContent = problem.message || 'КриптоПро не подтвердил подпись Т1.';
      sendError.hidden = false;
      sendError.focus();
    } finally {
      state.busy = sendCancel.disabled = false;
      sendConfirm.disabled = sending || !pending.data;
      sendSpinner.hidden = true;
      sendConfirm.setAttribute('aria-busy','false');
      sendLabel.textContent = 'Подписать и отправить';
      if (active===state) renderActions(state);
    }
  });
  trialSign.addEventListener('click',()=>{
    if (active?.result?.trialSigning && !active.busy) confirmTrialSign(active,true);
  });
  trialConfirm.addEventListener('click',async ()=>{
    const state = active;
    if (!state?.confirmSign || state.busy) return;
    error.hidden = true;
    const restoreStatus = showWorking(state,'Проверяем учебную подпись…');
    state.busy = close.disabled = trialConfirm.disabled = true;
    try {
      const {revision,trialSigning:{title}} = state.result;
      const result = await getResult(state,{intent:'trialSign',confirmed:true,revision,title});
      if (active!==state) return;
      restoreStatus();
      confirmTrialSign(state,false);
      render(state,result);
      updateRow(state,result);
      status.focus();
    } catch (problem) {
      if (active===state) {
        restoreStatus();
        showError(problem.message);
      }
    } finally {
      state.busy = close.disabled = trialConfirm.disabled = false;
      restoreStatus();
    }
  });
  discardConfirm.addEventListener('click',async ()=>{
    const state = active;
    if (!state?.confirmDiscard || !discardDialog.open || !state.result.canDiscard || state.busy) return;
    discardError.hidden = true;
    const label = discardConfirm.textContent;
    discardConfirm.textContent = state.result.konturDraftDeleted ? 'Сбрасываем…' : 'Откатываем…';
    state.busy = discardCancel.disabled = discardConfirm.disabled = true;
    try {
      const {record,revision} = state.result;
      const result = await getResult(state,{record,revision,intent:'discard',confirmed:true,fields:{}});
      if (active!==state) return;
      updateRow(state,result);
      state.confirmDiscard = false;
      discardDialog.close();
      dialog.close();
      const message = state.result.diadocDraft ? 'Черновик удалён из Диадока.'
        : state.result.konturDraftDeleted ? 'Привязка черновика сброшена.' : 'Черновик Т1 удалён.';
      window.PlanexNotifications?.show({tone:'success',message});
    } catch (problem) {
      if (active!==state) return;
      if (problem.status===403 || problem.status===409) {
        try {
          const current = await getResult(state);
          if (active!==state) return;
          if (current.revision!==state.result.revision || !current.canDiscard) {
            const updates = preparationEdits(state);
            state.confirmDiscard = false;
            discardDialog.close();
            reviewSources(state,current,updates);
            updateRow(state,current);
            showError(problem.message);
            return;
          }
        } catch { /* Leave the last confirmed state visible until the next successful read. */ }
      }
      discardError.textContent = problem.message;
      discardError.hidden = false;
      discardError.focus();
    } finally {
      state.busy = discardCancel.disabled = discardConfirm.disabled = false;
      discardConfirm.textContent = label;
      if (active===state && dialog.open && !discardDialog.open) {
        renderActions(state);
        if (state.preparationReadiness===null) schedulePreparationValidation(state);
      }
    }
  });
  close.addEventListener('click',()=>{
    if (active?.confirmSign) {
      error.hidden = true;
      confirmTrialSign(active,false);
    } else dialog.close();
  });
  dialog.addEventListener('cancel',event=>{
    if (active?.busy || active?.confirmDiscard || active?.confirmSign) {
      event.preventDefault();
      if (!active.busy) close.click();
    }
  });
  dialog.addEventListener('close',()=>{
    if (dialog.open) return;
    if (discardDialog.open) discardDialog.close();
    const state = active;
    active = null;
    if (!state) return;
    state.controller.abort();
    clearPreparationValidation(state);
    fieldHelp.close();
    for (const {calendar} of state.inputs?.values() ?? []) calendar?.close();
    clearTimeout(state.contractPicker?.timer);
    save.disabled = false;
    (state.button.isConnected ? state.button : rowButton(state))?.focus({preventScroll:true});
  });
},[]);
