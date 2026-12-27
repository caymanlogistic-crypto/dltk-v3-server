'use strict';
const diadocDisplayDate=value=>value?.split('-').reverse().join('.');
const diadocDateHintLabel=reading=>'По дате счёта'+(reading.invoiceDateToleranceDays ? ` (±${reading.invoiceDateToleranceDays} дней)` : '');
const diadocTripNumber=result=>result?.row ? `№${result.row}` : '';
const diadocTripLabel=result=>({
  found:diadocTripNumber(result),
  old_period:'Старый период · до 09.12.2026',date_review:'Даты расходятся',date_missing:'Нет даты рейса',
  container_missing:'Нет номера контейнера',ambiguous:'Найдено несколько рейсов',not_found:'Рейс не найден в новой базе',
  carrier_mismatch:'ИНН перевозчика не совпадает',carrier_unverified:'ИНН перевозчика рейса не подтверждён',
}[result?.state]??'');
const diadocTripSummary=result=>[...new Set([diadocTripNumber(result),diadocTripLabel(result)].filter(Boolean))].join(' · ');
const diadocPostingLabel='Разнесено';
const diadocWorkflowStates={
  review:'На проверке',
  senior_review:'На согласовании',
  waiting_support:'Ожидает УПД или акт',
  recheck_required:'Ожидает повторной сверки',
  prepare_pending:'Передача на подпись ожидает подтверждения',
  reject_pending:'Отклонение ожидает подтверждения',
  revoke_pending:'Аннулирование ожидает подтверждения',
  approved:'Согласовано',
  accepted:'Принято бухгалтерией',
  posted:'Разнесён ранее',
  rejected:'Отклонено',
  revoked:'Аннулировано',
  operation_failed:'Действие в Диадоке не подтверждено'
};

window.VitrineDiadocWorkflowLabel=workflow=>{
  if (workflow?.actionableStatus?.status) return workflow.actionableStatus.status;
  if (workflow?.workflowVersion===2 && workflow.state==='waiting_support') return 'Согласован · ожидает УПД или акт';
  if (workflow?.workflowVersion===2 && workflow.state==='operation_failed' && workflow.agreedBeforeSignatureFailure) {
    return 'Согласован · '+diadocWorkflowStates.operation_failed;
  }
  if (workflow?.workflowVersion===2 && ['prepare_pending','approved','accepted'].includes(workflow.state)) return 'Согласован';
  return Object.hasOwn(diadocWorkflowStates,workflow?.state) ? diadocWorkflowStates[workflow.state] : '';
};

window.VitrineDiadocWorkflowDocument=(link,workflow,posted=false,documentStatus='')=>{
  const actionable=workflow?.actionableStatus;
  const decision=workflow?.state==='review' ? '' : window.VitrineDiadocWorkflowLabel(workflow);
  const label=actionable?.status ?? (workflow?.workflowVersion===2 && (workflow.state==='waiting_support' || workflow.agreedBeforeSignatureFailure) ? decision
    : workflow?.workflowVersion===2 && workflow.signatureLabel
    ? [decision,workflow.signatureLabel].join(' · ')
    : posted ? diadocPostingLabel : decision);
  if (documentStatus==='Доступен') documentStatus='';
  if (!label && !documentStatus) return link;
  const cell=document.createElement('span');
  cell.append(link);
  if (documentStatus && !(documentStatus==='Аннулирован' && workflow?.state==='revoked')) {
    const availability=document.createElement('small');
    availability.className='registry-ui-secondary';
    availability.textContent=documentStatus;
    cell.dataset.diadocInvoiceActionable='';
    cell.append('\n',availability);
  }
  if (!label) return cell;
  const status=document.createElement('span');
  status.className='registry-ui-secondary';
  status.dataset.diadocInvoiceWorkflowLabel='';
  status.textContent=label;
  if (actionable?.nextStep) {
    cell.dataset.diadocInvoiceActionable='';
    const nextStep=document.createElement('small');
    nextStep.className='registry-ui-secondary';
    nextStep.dataset.diadocInvoiceNextStep='';
    nextStep.textContent=actionable.nextStep;
    cell.title=[label,actionable.nextStep].join('\n');
    cell.append('\n',status,'\n',nextStep);
  } else cell.append(documentStatus?'\n':' · ',status);
  return cell;
};

window.VitrineDiadocTransferChoice=(row,item)=>{
  const revision=item.transferRevision ?? item.recallRevision;
  if (!revision) return row;
  const header=row.firstElementChild;
  const label=document.createElement('label');
  label.className='vitrine-billing-row-number';
  const checkbox=document.createElement('input');
  checkbox.type='checkbox';
  checkbox.className='ui-checkbox';
  checkbox.dataset.diadocTransfer=String(item.id);
  checkbox.dataset.revision=revision;
  if (item.recallRevision) checkbox.dataset.bucket=item.bucket;
  checkbox.dataset.invoiceLabel=[item.title || item.number || 'Счёт без номера',item.partyName].filter(Boolean).join(' · ');
  checkbox.setAttribute('aria-label','Выбрать счёт '+checkbox.dataset.invoiceLabel);
  const number=document.createElement('span');
  number.textContent=header.textContent;
  label.append(checkbox,number);
  header.replaceChildren(label);
  return row;
};

function diadocPreviewRow(values,amountColumn=-1) {
  const row=document.createElement('tr');
  for (const [index,value] of values.entries()) {
    const cell=document.createElement('td');
    if ([amountColumn].flat().includes(index)) cell.className='registry-ui-number';
    cell.append(value instanceof Node ? value : value || '—');
    row.append(cell);
  }
  return row;
}

const diadocRegisterGroups=new Map([
  ['Подтверждён','Зелёный'],['Не требуется','Зелёный'],
  ['Ожидается','Жёлтый'],['На проверке','Оранжевый']
]);
const diadocInvoiceRubles=new Intl.NumberFormat('ru-RU',{style:'currency',currency:'RUB'});
const diadocInvoiceMoney=minor=>diadocInvoiceRubles.format(minor/100);

function diadocPaintGroup(cell,group) {
  window.VitrineDisplay.paintGroup(cell,group);
  if (!cell.dataset.displayColor) return;
  cell.classList.add('has-status-color');
  cell.dataset.statusColor=cell.dataset.displayColor;
}

window.VitrineDiadocInvoiceCells=(row,item)=>{
  const version=item.invoiceVersion;
  if (version) {
    const source=row.querySelector('a[data-diadoc-invoice-document]')?.closest('td');
    if (source) {
      const details=document.createElement('small');
      details.className='registry-ui-secondary';
      const change=version.sameFile ? 'Повтор того же файла.'
        : version.previousMinor===null ? 'У прежних версий разные суммы.'
        : version.currentMinor===version.previousMinor ? 'Сумма не изменилась.'
        : `Сумма ${version.currentMinor>version.previousMinor?'увеличилась':'уменьшилась'} с ${diadocInvoiceMoney(version.previousMinor)} до ${diadocInvoiceMoney(version.currentMinor)}.`;
      const sourceLabel=version.sameArrival ? 'Последнее вложение' : 'Последняя версия';
      const selection=version.received===null ? 'Последняя загрузка в ЛК.' : `${sourceLabel} · ${version.received} МСК.`;
      details.textContent=`${selection} ${change}`;
      source.dataset.multiline='';
      source.append('\n',details);
    }
  }
  const registerCell=row.querySelector('td[data-column="K"]');
  const group=diadocRegisterGroups.get(item.documentStatuses?.register);
  if (group) diadocPaintGroup(registerCell,group);
  const cell=row.querySelector('td[data-column="L"]');
  const amount=item.invoiceAmountMinor;
  if (!Number.isSafeInteger(amount) || amount<=0) return;
  cell.classList.add('registry-ui-number');
  cell.textContent=diadocInvoiceMoney(amount);
  const remaining=item.invoiceBalanceMinor;
  if (!Number.isSafeInteger(remaining) || remaining<0 || remaining>=amount) return;
  if (remaining===0) {
    diadocPaintGroup(cell,'Зелёный');
    cell.setAttribute('aria-label',cell.textContent+' · Оплачено полностью');
    return;
  }
  diadocPaintGroup(cell,'Оранжевый');
  const balance=document.createElement('small');
  balance.className='registry-ui-secondary';
  balance.textContent='Остаток '+diadocInvoiceMoney(remaining);
  cell.dataset.multiline='';
  cell.append('\n',balance);
};

const diadocHubTripColors={matched:'Зелёный',review:'Жёлтый',different:'Красный'};
const diadocHubTripAnnouncements={matched:'Рейсы проверены',review:'Требуется проверка'};

window.VitrineDiadocPaintHubTripCheck=(link,result)=>{
  const color=diadocHubTripColors[result.color];
  if (!color) return;
  link.dataset.diadocHubTripCheck=result.color;
  const cell=link.parentElement;
  diadocPaintGroup(cell,color);
  if (cell.dataset.displayColor) {
    const text='var(--status-display-text, var(--text-main))';
    link.style.setProperty('--accent',text);
    link.style.setProperty('--accent-hover',text);
  }
  const announcement=result.totalsDiffer ? 'Есть расхождение' : diadocHubTripAnnouncements[result.color];
  link.setAttribute('aria-label',[link.textContent,announcement].filter(Boolean).join(' · '));
};

window.VitrineDiadocMarkRateCheck=(link,fullyMatched,hasDifference)=>{
  if (link.hasAttribute('data-diadoc-hub-trip-check')) return;
  link.classList.toggle('vitrine-invoice-recognition-complete',fullyMatched===true);
  const different=hasDifference===true && fullyMatched!==true;
  link.toggleAttribute('data-diadoc-invoice-difference',different);
  if (different) link.setAttribute('aria-label',link.textContent+' · Есть расхождение');
  else link.removeAttribute('aria-label');
};

window.VitrineDiadocRenderTrips=(section,reading)=>{
  if (!section) return;
  section.hidden=true;
  if (!(reading?.pairs?.length || reading?.undated?.length)) return;
  const heading=section.querySelector('h3');
  heading.textContent='Даты и контейнеры';
  const source=reading.source==='register' ? 'Реестр' : 'Счёт';
  const services=reading.services??[];
  const rows=reading.pairs.flatMap((pair,index)=>services.some(item=>item.container===pair.container && item.date===pair.date)
    ? [] : [diadocPreviewRow([pair.container,diadocDisplayDate(pair.date),reading.dateField ? source+' · '+reading.dateField : source,
      diadocTripSummary(reading.pairResults?.[index])])]);
  for (const container of reading.undated??[]) {
    if (services.some(item=>item.container===container)) continue;
    rows.push(diadocPreviewRow([container,diadocDisplayDate(reading.invoiceDateHint),
      reading.invoiceDateHint ? diadocDateHintLabel(reading) : 'Дата не найдена',diadocTripSummary(reading.undatedResults?.[container])]));
  }
  if (!rows.length) return;
  section.querySelector('[data-diadoc-preview-trips-list]').replaceChildren(...rows);
  section.hidden=false;
};

function diadocPreviewLink(file,href) {
  const link=document.createElement('a');
  link.textContent=file.format ? file.name+' · '+file.format : file.name;
  link.href=href;
  link.target='_blank';
  link.rel='noopener';
  link.className='vitrine-cell-link';
  link.setAttribute('aria-label',link.textContent+' — открыть в новой вкладке');
  return link;
}

function diadocRegisterActions(container,item,endpoint,refresh,dialog=null) {
  if (!dialog) container.onkeydown=null;
  if (!item.registerRevision) return null;
  const context={cancel:null,posting:false,append:registerButton};
  function registerButton(row,file) {
    const button=document.createElement('button');
    const cancel=document.createElement('button');
    const prompt=document.createElement('span');
    button.type=cancel.type='button';
    button.dataset.registerCandidate=String(file.candidateId);
    button.className=cancel.className='btn btn-secondary btn-sm';
    const label=file.chosen ? 'Отменить выбор' : 'Выбрать реестр';
    button.textContent=label;
    button.setAttribute('aria-label',label+' · '+file.name);
    cancel.textContent='Отмена';
    const actions=document.createElement('span');
    actions.append(prompt,button,' ',cancel);
    cancel.hidden=true;
    row.append(file.chosen ? ' · Выбран · ' : ' · ',actions);
    function reset() {
      context.cancel=null;
      prompt.textContent='';
      button.textContent=label;
      button.setAttribute('aria-label',label+' · '+file.name);
      cancel.hidden=true;
      button.focus();
    }
    cancel.addEventListener('click',reset);
    button.addEventListener('click',async ()=>{
      if (context.posting) return;
      if (cancel.hidden) {
        context.cancel?.();
        context.cancel=reset;
        button.focus();
        prompt.textContent=file.chosen ? 'Отменить выбор файла? ' : 'Включить этот файл в комплект? ';
        button.textContent='Подтвердить';
        button.removeAttribute('aria-label');
        cancel.hidden=false;
        return;
      }
      context.posting=true;
      const controls=[...(dialog??container).querySelectorAll('button:enabled')];
      controls.forEach(control=>control.disabled=true);
      const failure='Не удалось сохранить выбор. Повторите попытку.';
      try {
        const response=await fetch(endpoint,{method:'POST',headers:{'Content-Type':'application/json',
          'X-CSRF-Token':document.querySelector('meta[name=csrf-token]').content},
          body:JSON.stringify({action:'choose-register',document:Number(item.id),
            revision:item.registerRevision,file:file.chosen ? 0 : file.candidateId})});
        const data=await response.json().catch(()=>null);
        if (!response.ok || !data?.saved) {
          const error=new Error(data?.error?.message || failure);
          error.stale=response.status===409;
          throw error;
        }
        if (button.isConnected) await refresh(file.candidateId);
      } catch (error) {
        window.PlanexNotifications.show({tone:'danger',message:error instanceof TypeError ? failure : error.message});
        if (error.stale && button.isConnected) await refresh(file.candidateId);
      } finally {
        context.posting=false;
        controls.forEach(control=>control.disabled=false);
        if (button.isConnected) button.focus();
      }
    });
  }
  if (!dialog) container.onkeydown=event=>{
    if (event.key==='Escape' && context.cancel && !context.posting) {
      event.preventDefault();
      context.cancel();
    }
  };
  return context;
}

function focusRegisterButton(container,id,fallback) {
  const target=container.querySelector('[data-register-candidate="'+CSS.escape(String(id))+'"]');
  (target??fallback)?.focus();
}

window.VitrineDiadocAppendRelatedPreviews=(container,previews,item={},endpoint,reload)=>{
  const actions=diadocRegisterActions(container,item,endpoint,async id=>{
    await reload();
    focusRegisterButton(container,id,container.querySelector('a'));
  });
  for (const file of previews??[]) {
    if (!file.previewUrl) continue;
    const link=diadocPreviewLink(file,file.previewUrl);
    if (!actions || !file.candidateId) {
      container.append(link);
      continue;
    }
    const group=document.createElement('span');
    group.className='inline-actions';
    // The inline selector uses the same keyboard focus as the invoice dialog.
    group.dataset.diadocInvoiceSelector='';
    group.append(link);
    actions.append(group,file);
    container.append(group);
  }
};

window.VitrineDiadocRenderServices=(services,reading,matched=null,comparison=null,workflow=null)=>{
  if (!services) return;
  services.hidden=true;
  if (!reading) return;
  const currency=new Intl.NumberFormat('ru-RU',{style:'currency',currency:'RUB'});
  const money=amount=>Number.isInteger(amount) ? currency.format(amount/100) : '';
  const rows=reading.services??[];
  const rateRows=reading.carrierRates??[];
  if (matched===null && !rows.length && !rateRows.length && reading.state!=='review' && !reading.serviceReview
    && comparison?.state!=='posted' && !comparison?.messages?.length) return;
  const heading=services.querySelector('h3');
  heading.dataset.originalTitle??=heading.textContent;
  heading.textContent=matched===null ? heading.dataset.originalTitle : 'Сверка по рейсам';
  services.querySelector('[data-diadoc-preview-service-container]').textContent=rows.some(row=>row.transportReference)
    ? 'Контейнер / ТРН' : 'Контейнер';
  const list=services.querySelector('[data-diadoc-preview-service-list]');
  const note=services.querySelector('[data-diadoc-preview-service-note]');
  const showTotal=matched===null && Number.isFinite(reading.serviceInvoiceTotal) &&
    !(rows.length===1 && rows[0].amountMinor===reading.serviceInvoiceTotal);
  note.textContent=[reading.serviceReview==='revoked' ? 'Счёт аннулирован' : '',
    showTotal ? `Итого по счёту ${currency.format(reading.serviceInvoiceTotal/100)}` : ''].filter(Boolean).join(' · ');
  note.hidden=!note.textContent;
  const mapping={transport:'Y Расход · CW/CX Счёт перевозчика',
    idle:'DL/DM Полученный счёт за простой',overweight:'DL/DM Доплата по сверке'};
  const dateOf=(start,end)=>{
    if (start) return [diadocDisplayDate(start),end && end!==start ? diadocDisplayDate(end) : ''].filter(Boolean).join('–');
    if (!reading.invoiceDateHint) return '';
    const estimate=document.createElement('span');
    const source=document.createElement('small');
    source.className='registry-ui-secondary';
    source.textContent=diadocDateHintLabel(reading);
    estimate.append(diadocDisplayDate(reading.invoiceDateHint),document.createElement('br'),source);
    return estimate;
  };
  const registryTotals=new Map((comparison?.registryTripTotals??[]).map(total=>[`${total.container}|${total.date}`,total]));
  const viewRows=[...rateRows.map(rate=>({...rate,label:rate.label??'Ставка с выездом за МКАД',type:'transport'})),...rows];
  const rateKey=(entry,trip)=>{
    const letters=(entry.fields??[]).join('/');
    const group={'Y/CW/CX':'transport','DL/DM':'idle'}[letters]??entry.fields?.[0];
    return trip && group && entry.amountMinor>0 ? `${trip}:${group}` : null;
  };
  const positions=new Map();
  for (const entry of viewRows) {
    const key=rateKey(entry,entry.tripResult?.row);
    if (key===null) continue;
    if (!positions.has(key)) positions.set(key,[]);
    positions.get(key).push(entry);
    if (key.endsWith(':idle')) {
      const supplement=/^\s*простой\s*(?:\+|и)\s*перевес\s*$/iu.test(entry.label) ? 'combined'
        : ['idle','overweight'].includes(entry.type) ? entry.type : 'unallocated';
      const typedKey=key+':'+supplement;
      if (!positions.has(typedKey)) positions.set(typedKey,[]);
      positions.get(typedKey).push(entry);
    }
  }
  const amounts=new Map();
  const totals=new Map();
  const groupedServices=new Set();
  const postedWithoutSource=[];
  const historicalWithoutSource=[];
  const byTrip=new Map();
  for (const line of comparison?.lines??[]) {
    if (line.old && comparison.state==='posted' && line.date && !registryTotals.has(`${line.container}|${line.date}`)
      && !viewRows.some(entry=>entry.tripResult?.state==='old_period' && (entry.container??null)===(line.container??null)
        && entry.date===line.date && (entry.dateTo??entry.date)===(line.dateTo??line.date)
        && entry.amountMinor===line.incomingMinor && entry.label===line.service)) {
      historicalWithoutSource.push(line);
    }
    if (!line.trip || line.old) continue;
    if (!byTrip.has(line.trip)) byTrip.set(line.trip,[]);
    byTrip.get(line.trip).push(line);
    if (!line.key) continue;
    const key=`${line.trip}:${line.key}`+(line.supplement ? ':'+line.supplement : '');
    const entries=positions.get(key)??[];
    if (entries.length && entries.reduce((sum,entry)=>sum+entry.amountMinor,0)===line.incomingMinor) {
      if (entries.length===1) amounts.set(entries[0],line);
      else {
        entries.forEach(entry=>groupedServices.add(entry));
        totals.set(entries.at(-1),line);
      }
    } else if (comparison.state==='posted') postedWithoutSource.push(line);
  }
  function serviceRow([label,reference,date,billed,expected,fields,trip],difference,[status,colorGroup]) {
    const differenceForUs=Number.isInteger(difference) ? -difference : null;
    const sign=differenceForUs<0 ? '−' : differenceForUs>0 ? '+' : '';
    const differenceText=differenceForUs===null ? '' : sign+money(Math.abs(differenceForUs));
    const row=diadocPreviewRow([label,reference,date,billed,expected,differenceText,fields,trip,status],[3,4,5]);
    if (differenceForUs) {
      const amount=document.createElement('strong');
      amount.className=differenceForUs<0 ? 'invoice-difference--negative' : 'invoice-difference--positive';
      amount.textContent=differenceText;
      row.cells[5].replaceChildren(amount);
    }
    if (colorGroup) window.VitrineDisplay?.paintGroup?.(row.cells[8],colorGroup);
    return row;
  }
  const oldPeriodLabel=diadocTripLabel({state:'old_period'});
  const issueColor=issue=>issue===oldPeriodLabel || issue==='Расход уже учтён в рейсе.' ? null : 'Жёлтый';
  function checkStatus(line,tripResult,amount,hasField) {
    if (reading.serviceReview==='revoked') return ['Счёт аннулирован'];
    if (line?.issue) return [line.issue,issueColor(line.issue)];
    if (tripResult?.state && tripResult.state!=='found') return [diadocTripLabel(tripResult),tripResult.state==='old_period' ? null : 'Жёлтый'];
    if (line?.differenceMinor===0) return ['Совпало','Зелёный'];
    if (Number.isInteger(line?.differenceMinor)) return ['Расхождение'];
    if (amount===0) return ['Без начисления'];
    if (!Number.isInteger(amount)) return ['Нет суммы по счёту','Жёлтый'];
    if (!hasField) return ['Не определено поле ЛК для услуги','Жёлтый'];
    return ['Стоимость не сверена','Жёлтый'];
  }
  const registryRows=[...registryTotals.values()].map(total=>{
    const check=checkStatus(total,total.trip ? {state:'found'} : null,total.incomingMinor,true);
    if (total.needsBreakdown && !total.totalOnly) {
      check[0]+=' · нужна разбивка доплат';
      if (total.issue!==oldPeriodLabel && reading.serviceReview!=='revoked') check[1]='Жёлтый';
    }
    return serviceRow(['Итого за рейс по реестру',total.container,dateOf(total.date),money(total.incomingMinor),
      money(total.baseMinor),'',total.trip ? `№${total.trip}` : ''],total.differenceMinor,check);
  });
  const registryTrips=new Set([...registryTotals.values()].map(total=>total.trip));
  const supplementTrips=new Set((comparison?.lines??[]).filter(line=>line.supplement).map(line=>line.trip));
  const lastServices=new Map();
  for (const service of viewRows) if (service.tripResult?.state==='found') lastServices.set(service.tripResult.row,service);
  const sumField=(group,field)=>group.every(line=>Number.isInteger(line[field]))
    ? group.reduce((sum,line)=>sum+line[field],0) : null;
  list.replaceChildren(...viewRows.flatMap(service=>{
    if (registryTotals.has(`${service.container}|${service.date}`)
      && !(supplementTrips.has(service.tripResult?.row) && (service.fields??[]).join('/')==='DL/DM')) return [];
    const fields=service.fieldLabel ? `${service.fields.join(' / ')} ${service.fieldLabel}`
      : (mapping[service.type]??service.fields?.join(' / '));
    const difference=/^доплат[аы] без денежной разбивки$/iu.test(service.label);
    const sharedAmount=/общая сумма[^.]*контейнер|сумм по каждому контейнеру/iu.test(service.label+' '+(service.note??''));
    const tripReference=service.container || (service.transportReference ? 'ТРН '+service.transportReference : '');
    const trip=diadocTripNumber(service.tripResult);
    const line=amounts.get(service),total=totals.get(service);
    const check=reading.serviceReview==='revoked' ? ['Счёт аннулирован']
      : reading.tripReviewReason==='register_breakdown' && service.tripResult?.state==='found' ? ['В реестре только итог за рейс','Жёлтый']
      : sharedAmount && service.tripResult?.state==='found' && !line ? ['Нет сумм по контейнерам','Жёлтый']
      : service.dateConflict ? ['Даты расходятся','Жёлтый']
      : service.type==='part_of_carrier_rate' && service.tripResult?.state==='found' ? ['В общей ставке']
      : groupedServices.has(service) ? ['Сверка в итоге по услуге']
      : checkStatus(line,service.tripResult,service.amountMinor,fields);
    const rendered=serviceRow([difference ? 'Разница по рейсу' : service.label,tripReference,
      service.dateConflict ? 'Даты расходятся' : dateOf(service.date,service.dateTo),
      money(service.amountMinor),money(line?.baseMinor),fields,trip],line?.differenceMinor,check);
    const result=[rendered];
    if (total) result.push(serviceRow(['Итого по услуге',tripReference,'',
      money(total.incomingMinor),money(total.baseMinor),fields,trip],total.differenceMinor,
      checkStatus(total,service.tripResult,total.incomingMinor,fields)));
    const tripNumber=service.tripResult?.row;
    const group=byTrip.get(tripNumber)??[];
    if (group.length>1 && !registryTrips.has(tripNumber) && lastServices.get(tripNumber)===service) {
      const incoming=sumField(group,'incomingMinor');
      const base=sumField(group,'baseMinor');
      const delta=incoming===null || base===null ? null : incoming-base;
      const issue=group.find(entry=>entry.issue)?.issue;
      const check=issue ? [issue,issueColor(issue)]
        : group.some(entry=>entry.differenceMinor!==null && entry.differenceMinor!==0) ? ['Расхождение по услугам']
        : checkStatus({differenceMinor:delta},service.tripResult,incoming,true);
      result.push(serviceRow(['Итого по рейсу',tripReference,'',money(incoming),money(base),'',trip],delta,check));
    }
    return result;
  }),...registryRows,...historicalWithoutSource.map(line=>serviceRow([line.service,line.container??'',dateOf(line.date,line.dateTo),
    money(line.incomingMinor),'','',''],null,[oldPeriodLabel])),
  ...postedWithoutSource.map(line=>serviceRow([line.service,'','',money(line.incomingMinor),money(line.baseMinor),
    mapping[line.key]??line.key,`№${line.trip}`],line.differenceMinor,['Разнесено'])));
  if (!list.children.length) {
    const empty=diadocPreviewRow([matched===null ? 'Услуги не распознаны' : 'Нет услуг по рейсам новой базы']);
    empty.firstElementChild.colSpan=9;
    list.append(empty);
  }
  const message=services.querySelector('[data-diadoc-rate-message]');
  let result='';
  if (comparison?.state==='posted') result='Разнесено · '+comparison.actor;
  else if (comparison?.readOnly) result='Счёт доступен для просмотра.';
  else if (workflow?.workflowVersion!==2 && comparison?.state==='different' && !comparison.canPost) {
    result='Расхождение может принять только старший.';
  }
  const messages=(comparison?.messages??[]).map(text=>text==='Нужен реестр.' && registryTotals.size
    ? 'Нужен оригинал реестра.' : text);
  const periods=comparison?.periodTotals;
  if (Number.isInteger(periods?.historicalMinor) && Number.isInteger(periods?.currentMinor)) {
    messages.push(`Старый период · ${money(periods.historicalMinor)}. Новый период · ${money(periods.currentMinor)}.`);
  }
  if ([...registryTotals.values()].some(total=>total.totalOnly)) {
    messages.push('В реестре только итог за рейс. Для разнесения нужна разбивка услуг.');
  }
  message.textContent=[...messages,result].filter(Boolean).join(' ');
  message.hidden=!message.textContent;
  const paymentList=services.querySelector('[data-diadoc-trip-payments]');
  if (paymentList) {
    const payments=(comparison?.tripPayments??[]).map(payment=>{
      const item=document.createElement('li');
      item.textContent=`Рейс №${payment.tripNumber} · оплачено ${money(payment.paidMinor)} · остаток ${money(payment.balanceMinor)}`;
      return item;
    });
    paymentList.replaceChildren(...payments);
    paymentList.hidden=!payments.length;
  }
  services.hidden=false;
};

(window.VitrineViewLifecycle?.register ?? (start=>start()))(scope=>{
  const dialog=document.querySelector('dialog[data-diadoc-invoice-selector]');
  if (!dialog) return;
  const root=dialog.closest('.vitrine-grid-region');
  const files=dialog.querySelector('[data-diadoc-preview-files]');
  const status=dialog.querySelector('[data-diadoc-preview-status]');
  const retry=dialog.querySelector('[data-diadoc-preview-retry]');
  const trips=dialog.querySelector('[data-diadoc-preview-trips]');
  const services=dialog.querySelector('[data-diadoc-preview-services]');
  const footer=dialog.querySelector('[data-diadoc-preview-footer]');
  const archive=dialog.querySelector('[data-diadoc-preview-archive]');
  const bundle=dialog.querySelector('[data-diadoc-preview-bundle]');
  const ratePost=dialog.querySelector('[data-diadoc-rate-post]');
  const approve=dialog.querySelector('[data-diadoc-invoice-approve]');
  const reviewReturnCancel=dialog.querySelector('[data-diadoc-review-return-cancel]');
  const summaryButton=dialog.querySelector('[data-diadoc-summary-action]');
  const summaryCancel=dialog.querySelector('[data-diadoc-summary-cancel]');
  const rateError=dialog.querySelector('[data-diadoc-rate-error]');
  const title=dialog.querySelector('#diadoc-invoice-selector-title');
  const party=dialog.querySelector('[data-diadoc-preview-party]');
  const close=dialog.querySelector('.modal-close');
  const compactSummary=Boolean(dialog.querySelector('[data-diadoc-invoice-summary]'));
  const workflowStatus=dialog.querySelector('[data-diadoc-workflow-status]');
  const workflowPayment=dialog.querySelector('[data-diadoc-workflow-payment]');
  const paymentPaid=workflowPayment?.querySelector('[data-diadoc-workflow-paid]');
  const paymentPaidStatus=workflowPayment?.querySelector('[data-diadoc-workflow-paid-status]');
  const paymentBalance=workflowPayment?.querySelector('[data-diadoc-workflow-balance]');
  const currency=new Intl.NumberFormat('ru-RU',{style:'currency',currency:'RUB'});
  const workflowButtons=[...dialog.querySelectorAll('[data-diadoc-workflow-action]')];
  const revocationLinks=[...dialog.querySelectorAll('[data-diadoc-revocation-document]')];
  const workflowDialog=root.querySelector('[data-diadoc-workflow-dialog]');
  const workflowField=name=>workflowDialog?.querySelector('[data-diadoc-workflow-'+name+']');
  const workflowForm=workflowDialog?.querySelector('form');
  const workflowComment=workflowForm?.elements.comment;
  const workflowConfirm=workflowField('confirm');
  const workflowCancel=workflowField('cancel');
  const workflowError=workflowField('error');
  const request=scope?.request ?? window.fetch.bind(window);
  const on=scope?.on ?? ((target,type,listener)=>target.addEventListener(type,listener));
  const isReviewList=Boolean(root.querySelector('[data-diadoc-batch]'));
  let opener, documentId, pending, comparison, approval, summary, posting=false, refreshTransferList=false;
  let invoiceWorkflow=null, workflowDraft=null, workflowTrigger=null, workflowNeedsReload=false, hasWorkflowRegister=false;

  function renderWorkflow(workflow) {
    invoiceWorkflow=workflow;
    if (workflowStatus) {
      const revocationOnly=workflowStatus.hasAttribute('data-diadoc-revocation-only');
      const label=!revocationOnly || ['recheck_required','revoked','revoke_pending'].includes(workflow?.state)
        ? window.VitrineDiadocWorkflowLabel(workflow) : '';
      const waiting=compactSummary && workflow?.workflowVersion===2 && workflow.state==='waiting_support';
      workflowStatus.hidden=!label;
      workflowStatus.querySelector('[data-diadoc-workflow-state]').textContent=waiting ? 'Согласован' : label;
      const accounting=workflow?.accounting;
      const hasPayment=Number.isInteger(accounting?.paidMinor) && Number.isInteger(accounting?.balanceMinor);
      if (workflowPayment) {
        workflowPayment.hidden=!label || !hasPayment;
        const paidAmount=hasPayment ? currency.format(accounting.paidMinor/100) : '';
        const balanceAmount=hasPayment ? currency.format(accounting.balanceMinor/100) : '';
        const fullyPaid=hasPayment && accounting.balanceMinor===0 && accounting.paidMinor>0;
        if (compactSummary) {
          paymentPaid.textContent=paidAmount;
          paymentBalance.textContent=balanceAmount;
          paymentPaidStatus.hidden=!fullyPaid;
        } else {
          workflowPayment.textContent=!hasPayment ? '' : fullyPaid
            ? 'Оплачен' : `Оплачено ${paidAmount} · Остаток ${balanceAmount}`;
        }
      }
      const waitingForClosing=waiting && workflow.waitingForClosing!==false;
      const defaultClosingReason=waitingForClosing && workflow.blockReason==='Решение сохранено. Ожидается УПД или акт.';
      const signatureLabel=waiting ? (waitingForClosing ? 'Ожидает УПД или акт' : '') : workflow?.signatureLabel;
      const details=[
        ['block',[defaultClosingReason ? '' : workflow?.blockReason,
          accounting?.state==='review' ? accounting.diagnosticMessage : ''].filter(Boolean).join(' ')],
        ['comment',workflow?.comment ? `Комментарий · ${workflow.comment}` : ''],
        ['signature',signatureLabel],
      ];
      for (const [field,text] of details) {
        const element=workflowStatus.querySelector(`[data-diadoc-workflow-${field}]`);
        if (element) {
          element.textContent=text || '';
          element.hidden=!text;
        }
      }
      if (label && workflow?.needsRecheck) {
        retry.textContent='Обновить сверку';
        retry.hidden=false;
      } else if (retry.textContent==='Обновить сверку') {
        retry.hidden=true;
      }
    }
    for (const button of workflowButtons) {
      const operation=button.dataset.diadocWorkflowAction;
      button.hidden=!workflow?.actions?.includes(operation);
      if (operation==='revoke') {
        button.textContent=workflow?.source==='manual' ? 'Аннулировать' : 'Аннулировать в Диадоке';
      }
      if (operation==='escalate' && workflow?.workflowVersion===2) button.textContent='Передать старшему на согласование';
    }
    const recoveryUrls=workflow?.recoveryDocuments??[];
    const urls=recoveryUrls.length ? recoveryUrls : (workflow?.revocationDocuments??[]);
    while (revocationLinks.length>2) revocationLinks.pop().remove();
    if (workflow?.workflowVersion===2 && revocationLinks.length) {
      for (let index=revocationLinks.length;index<urls.length;index++) {
        const previous=revocationLinks.at(-1);
        const link=previous.cloneNode();
        previous.after(link);
        revocationLinks.push(link);
      }
    }
    for (const [index,link] of revocationLinks.entries()) {
      const url=urls[index];
      link.hidden=!url;
      if (recoveryUrls.length) {
        link.textContent=recoveryUrls.length===1 ? 'Проверить прежнее поручение в Диадоке'
          : `Проверить прежнее поручение ${index+1} в Диадоке`;
      } else if (workflow?.workflowVersion===2) {
        link.textContent=index===0 ? 'Открыть счёт в Диадоке' : `Открыть закрывающий документ ${index} в Диадоке`;
      }
      if (url) link.href=url;
      else link.removeAttribute('href');
    }
    const hasRevocationLinks=urls.length>0;
    if (ratePost) {
      ratePost.hidden=!(comparison?.canPost && (!workflow || workflow.workflowVersion===2 || workflow.state==='accepted'));
      ratePost.className=comparison?.state==='different' ? 'btn btn-danger' : 'btn btn-primary btn-success';
    }
    if (hasRevocationLinks || workflowButtons.some(button=>!button.hidden) || ratePost && !ratePost.hidden) footer.hidden=false;
  }

  function url(parameters={}) {
    const target=new URL(root.dataset.endpoint,location.href);
    const bucket=opener.dataset.diadocInvoiceBucket;
    if (bucket) target.searchParams.set('tab',bucket);
    const key=bucket==='terminals' ? 'id' : dialog.dataset.detailKey;
    target.searchParams.set(key,documentId??opener.dataset.diadocInvoiceDocument);
    for (const [key,value] of Object.entries(parameters)) target.searchParams.set(key,value);
    return target;
  }

  function showCarrierPostingStatus(workflow) {
    if (!root.matches('[data-carrier-received-inbox][data-inbox-tab="carriers"]')) return;
    const label=workflow?.state==='accepted' ? diadocPostingLabel
      : ['revoked','revoke_pending'].includes(workflow?.state) ? window.VitrineDiadocWorkflowLabel(workflow) : '';
    if (!label) return;
    const id=documentId??opener?.dataset.diadocInvoiceDocument;
    const link=id && root.querySelector(`#${CSS.escape('carrier-inbox-document-'+id)}`);
    const cell=link?.parentElement;
    const status=cell?.querySelector('[data-diadoc-invoice-workflow-label]');
    if (status) status.textContent=label;
    const nextStep=cell?.querySelector('[data-diadoc-invoice-next-step]');
    if (nextStep) {
      cell.replaceChildren(link,' · ',status);
      cell.parentElement?.removeAttribute('data-multiline');
      delete cell.dataset.diadocInvoiceActionable;
      cell.removeAttribute('title');
    }
  }

  let registerActions=null;
  async function load() {
    registerActions=null;
    pending?.abort();
    const controller=new AbortController();
    pending=controller;
    const matchedView=opener.hasAttribute('data-diadoc-invoice-matched');
    status.textContent=matchedView ? '' : 'Загружаем документы…';
    retry.hidden=true;
    retry.textContent='Повторить загрузку';
    footer.hidden=true;
    archive.hidden=true;
    archive.removeAttribute('href');
    if (bundle) {
      bundle.hidden=true;
      bundle.removeAttribute('href');
    }
    files.replaceChildren();
    files.hidden=true;
    if (trips) trips.hidden=true;
    if (services) services.hidden=true;
    if (approve) approve.hidden=true;
    if (reviewReturnCancel) reviewReturnCancel.hidden=true;
    if (summaryButton) summaryButton.hidden=true;
    if (summaryCancel) summaryCancel.hidden=true;
    comparison=null;
    renderWorkflow(null);
    approval=null;
    summary=null;
    try {
      const response=await request(url(services ? {comparison:'1'} : {}),{signal:controller.signal});
      const data=await response.json().catch(()=>null);
      if (controller.signal.aborted || !dialog.open) return;
      if (!response.ok || !data) {
        throw new Error(data?.error?.message || (matchedView ? 'Не удалось открыть сверку.' : 'Не удалось открыть список документов.'));
      }
      const item=data.document??data;
      documentId=Number.isSafeInteger(item.id) && item.id>0 ? item.id : null;
      approval=item.approval??null;
      hasWorkflowRegister=Boolean(item.hasRegister);
      party.textContent=[item.partyName,item.source==='manual' ? 'Загружен файлом' : ''].filter(Boolean).join(' · ');
      party.hidden=!party.textContent;
      registerActions=diadocRegisterActions(files,item,url(),async candidate=>{
        // Refresh the source row while the dialog is still open, even if the
        // employee closes the card before the detail request completes.
        const linkId=opener?.id;
        const detail={result:null};
        root.dispatchEvent(new CustomEvent('diadoc-approval-changed',{detail}));
        const loaded=await load();
        if (dialog.open && loaded) focusRegisterButton(files,candidate,close);
        await detail.result;
        if (linkId && opener?.id===linkId) opener=document.getElementById(linkId)??opener;
        if (!dialog.open && document.activeElement===document.body) opener?.focus();
      },dialog);
      for (const file of item.previews??[]) {
        const row=document.createElement('li');
        row.append(diadocPreviewLink(file,file.previewUrl??url({preview:file.index,version:item.archiveVersion})));
        if (!item.rawArchive && Number.isInteger(file.index)) {
          const download=document.createElement('a');
          download.className='vitrine-cell-link';
          download.textContent='Скачать';
          download.setAttribute('aria-label','Скачать '+file.name);
          download.href=url({file:file.index,version:item.archiveVersion});
          if (!compactSummary) row.append(' · ');
          row.append(download);
        }
        if (file.candidateId && registerActions) registerActions.append(row,file);
        files.append(row);
      }
      files.hidden=!files.children.length;
      const matched=matchedView ? item.matchedServices : null;
      comparison=item.rateComparison??null;
      if (comparison?.state==='posted') showCarrierPostingStatus(item.workflow);
      if (matchedView && comparison) window.VitrineDiadocMarkRateCheck(opener,comparison.fullyMatched,
        comparison.state!=='posted' && comparison.hasDifference);
      window.VitrineDiadocRenderTrips(trips,item.tripReading);
      window.VitrineDiadocRenderServices(services,item.serviceReading??item.tripReading,matched,comparison,item.workflow);
      if (summaryButton && item.summaryAction && (matchedView || item.summaryAction!=='hide')) {
        summary={archiveVersion:item.archiveVersion,hidden:item.summaryAction!=='restore',revoked:item.summaryAction==='hide-revoked'};
        summaryButton.textContent=summary.hidden ? 'Скрыть из сводки' : 'Вернуть в сводку';
        summaryButton.hidden=false;
        footer.hidden=false;
      }
      renderWorkflow(item.workflow??null);
      if (approve && (approval?.revision || approval?.recallRevision)) {
        approve.textContent=approval.reviewReason ? 'Вернуть на сверку' :
          approval.recallRevision ? 'Вернуть с работы' : 'Передать в работу';
        approve.className=approval.recallRevision ? 'btn btn-secondary' : 'btn btn-primary btn-success';
        approve.hidden=false;
        footer.hidden=false;
      }
      const registerNotice=item.needsRegister && !comparison?.messages?.some(message=>
        message==='Нужен реестр.' || message==='Нужен исправленный реестр.');
      status.textContent=item.recognitionMessage || item.registerReviewMessage || (registerNotice ? 'Нужен реестр.' : (!item.needsRegister && files.hidden
        ? (item.archive ? 'В комплекте нет документов для предварительного просмотра.' : 'Оригинал ещё загружается из Диадока.')
        : ''));
      if (approval?.approved) status.textContent=[status.textContent,approval.reviewReason || 'Счёт передан в работу.']
        .filter(Boolean).join(' ');
      if (approval?.hidden) status.textContent=[status.textContent,'Верните счёт в сводку перед передачей.'].filter(Boolean).join(' ');
      if (bundle && item.bundleUrl) {
        bundle.href=item.bundleUrl;
        bundle.textContent=item.bundleLabel || 'Скачать счёт и реестр';
        bundle.hidden=false;
        footer.hidden=false;
      }
      if (item.rawArchive && item.archive && item.archiveVersion) {
        archive.hidden=false;
        archive.textContent=item.source==='manual' ? 'Скачать комплект'
          : item.bundleUrl ? 'Архив сообщения Диадока' : 'Скачать комплект Диадока';
        archive.href=url({archive:'1',version:item.archiveVersion});
        footer.hidden=false;
      }
      return true;
    } catch (error) {
      if (controller.signal.aborted || !dialog.open) return;
      status.textContent=error instanceof TypeError
        ? (matchedView ? 'Не удалось открыть сверку.' : 'Не удалось открыть список документов.') : error.message;
      retry.hidden=false;
      return false;
    }
  }

  on(document,'diadoc-workflow-refresh',event=>{
    if (!dialog.open || !invoiceWorkflow) return;
    if (posting || workflowDialog?.open) {
      event.detail.result=false;
      return;
    }
    const focused=document.activeElement;
    event.detail.result=load().then(loaded=>{
      if (dialog.open && (!dialog.contains(document.activeElement) || document.activeElement?.closest('[hidden]'))) {
        const target=focused?.isConnected && !focused.closest('[hidden]') && dialog.contains(focused) ? focused : close;
        target.focus();
      }
      return loaded;
    });
  });

  on(root,'click',event=>{
    const trigger=event.target.closest('[data-diadoc-invoice-document]');
    if (!trigger || trigger.target==='_blank' || event.defaultPrevented || event.button!==0
        || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
    event.preventDefault();
    opener=trigger;
    documentId=null;
    workflowDraft=null;
    const name=trigger.dataset.diadocInvoiceTrips??trigger.textContent.trim();
    title.textContent=name;
    party.hidden=true;
    if (rateError) rateError.hidden=true;
    trigger.focus({preventScroll:true});
    dialog.showModal();
    close.focus();
    void load();
  });
  if (workflowDialog) {
    for (const button of workflowButtons) on(button,'click',()=>{
      const operation=button.dataset.diadocWorkflowAction;
      if (posting || !invoiceWorkflow?.actions?.includes(operation)) return;
      if (workflowDraft?.operation!==operation) workflowDraft={operation,comment:''};
      workflowTrigger=button;
      workflowNeedsReload=false;
      const withComment=operation!=='prepare';
      const negativeDecision=['reject','revoke'].includes(operation);
      const reasonLabel=operation==='reject' ? 'Причина'
        : operation==='revoke' ? 'Причина аннулирования (необязательно)' : 'Комментарий (необязательно)';
      workflowField('title').textContent=button.textContent+'?';
      workflowField('document').textContent=[title.textContent,party.textContent,
        hasWorkflowRegister ? 'Счёт и реестр целиком' : ''].filter(Boolean).join(' · ');
      const revocationHint=workflowField('revocation-hint');
      const warnings=[];
      if (operation==='revoke') {
        if (invoiceWorkflow.source!=='manual') {
          warnings.push('ЛК покажет ссылки на документы. Предложения нужно подписать в Диадоке.');
        }
        if (invoiceWorkflow.accounting?.hasOnec) {
          warnings.push('Этот счёт находится в 1С. Сообщите бухгалтерии об аннулировании.');
        }
      }
      revocationHint.textContent=warnings.join(' ');
      revocationHint.hidden=!warnings.length;
      workflowField('reason').hidden=!withComment;
      workflowField('reason-label').textContent=reasonLabel;
      workflowComment.disabled=!withComment;
      workflowComment.value=workflowDraft.comment;
      workflowError.hidden=true;
      workflowConfirm.disabled=false;
      workflowConfirm.classList.toggle('btn-danger',negativeDecision);
      workflowConfirm.classList.toggle('btn-primary',!negativeDecision);
      workflowConfirm.textContent=operation==='revoke' ? 'Начать аннулирование' : button.textContent;
      workflowDialog.showModal();
    });
    on(workflowCancel,'click',()=>workflowDialog.close());
    on(workflowDialog,'cancel',event=>{
      if (posting) event.preventDefault();
    });
    on(workflowDialog,'close',async ()=>{
      if (workflowDraft) workflowDraft.comment=workflowComment.value;
      if (!dialog.open) return;
      if (workflowNeedsReload) await load();
      if (dialog.open) (workflowTrigger?.hidden ? close : workflowTrigger??close).focus();
    });
    on(workflowComment,'input',()=>{
      if (!workflowNeedsReload) workflowError.hidden=true;
    });
    on(workflowForm,'submit',async event=>{
      event.preventDefault();
      const operation=workflowDraft?.operation;
      if (posting || workflowNeedsReload || !invoiceWorkflow?.actions?.includes(operation)) return;
      const comment=workflowComment.disabled ? '' : workflowComment.value.trim();
      posting=true;
      workflowConfirm.disabled=true;
      workflowCancel.disabled=true;
      workflowComment.readOnly=true;
      workflowError.hidden=true;
      const failure='Не удалось выполнить действие со счётом.';
      try {
        const response=await request(url(),{method:'POST',headers:{'Content-Type':'application/json',
          'X-CSRF-Token':document.querySelector('meta[name=csrf-token]').content},
          body:JSON.stringify({action:'invoice-workflow',operation,document:Number(documentId??opener.dataset.diadocInvoiceDocument),
            revision:invoiceWorkflow.revision,comment})});
        const data=await response.json().catch(()=>null);
        if (!response.ok || !data?.saved || !data.workflow) {
          workflowNeedsReload=response.status===409;
          throw new Error(data?.error?.message || failure);
        }
        workflowDraft=null;
        renderWorkflow(data.workflow);
        if (operation==='approve' && data.workflow.workflowVersion===2 && data.workflow.state==='waiting_support') {
          window.PlanexNotifications.show({tone:'info',message:data.workflow.waitingForClosing
            ? 'Счёт согласован. Передадим в бухгалтерию, когда поступит УПД или акт.'
            : 'Счёт согласован. Передадим в бухгалтерию, когда будет доступен полный комплект.'});
        }
        if (data.workflow.warning) window.PlanexNotifications.show({tone:'warning',message:data.workflow.warning});
        refreshTransferList=true;
        workflowNeedsReload=true;
        workflowDialog.close();
      } catch (error) {
        if (!workflowDialog.open) return;
        workflowError.textContent=error instanceof TypeError ? failure : error.message;
        workflowError.hidden=false;
        if (workflowNeedsReload) workflowError.textContent+=' Закройте подтверждение и проверьте обновлённый счёт.';
      } finally {
        posting=false;
        workflowConfirm.disabled=workflowNeedsReload;
        workflowCancel.disabled=false;
        workflowComment.readOnly=false;
        if (workflowDialog.open) (workflowNeedsReload ? workflowCancel : workflowConfirm).focus();
      }
    });
  }
  if (summaryCancel) on(summaryCancel,'click',()=>{
    summaryCancel.hidden=true;
    summaryButton.textContent='Скрыть из сводки';
    summaryButton.focus();
  });
  if (summaryButton) on(summaryButton,'click',async ()=>{
    if (posting || !summary) return;
    if (summary.hidden && summaryCancel.hidden) {
      summaryCancel.hidden=false;
      summaryButton.textContent=summary.revoked ? 'Перенести в архив' : 'Подтвердить старый период';
      return;
    }
    posting=true;
    summaryButton.disabled=true;
    summaryCancel.disabled=true;
    close.disabled=true;
    try {
      const response=await request(url(),{method:'POST',headers:{'Content-Type':'application/json',
        'X-CSRF-Token':document.querySelector('meta[name=csrf-token]').content},
        body:JSON.stringify({action:'summary-visibility',document:Number(documentId??opener.dataset.diadocInvoiceDocument),
          archiveVersion:summary.archiveVersion,hidden:summary.hidden})});
      const data=await response.json();
      if (!response.ok || !data.saved) throw new Error(data.error?.message || 'Не удалось обновить сводку.');
      dialog.close();
      root.dispatchEvent(new Event('diadoc-summary-changed'));
      window.PlanexNotifications?.show({tone:'success',message:summary.hidden ? 'Счёт скрыт из сводки.' : 'Счёт возвращён в сводку.'});
    } catch (error) {
      window.PlanexNotifications?.show({tone:'danger',message:error instanceof TypeError || error instanceof SyntaxError
        ? 'Не удалось обновить сводку.' : error.message});
    } finally {
      posting=false;
      summaryButton.disabled=false;
      summaryCancel.disabled=false;
      close.disabled=false;
      if (dialog.open) summaryButton.focus();
    }
  });
  if (ratePost) on(ratePost,'click',async ()=>{
    if (posting || !comparison?.canPost) return;
    posting=true;
    rateError.hidden=true;
    ratePost.disabled=true;
    close.disabled=true;
    try {
      const response=await request(url(),{method:'POST',headers:{'Content-Type':'application/json',
        'X-CSRF-Token':document.querySelector('meta[name=csrf-token]').content},
        body:JSON.stringify({action:'post-rates',document:Number(documentId??opener.dataset.diadocInvoiceDocument),revision:comparison.revision})});
      const data=await response.json();
      if (!response.ok || data.state!=='posted') {
        if (response.status===409) await load();
        throw new Error(data.error?.message || 'Не удалось разнести счёт.');
      }
      if (opener.hasAttribute('data-diadoc-invoice-matched')) {
        window.VitrineDiadocMarkRateCheck(opener,comparison.fullyMatched,false);
      }
      showCarrierPostingStatus(invoiceWorkflow);
      dialog.close();
      window.PlanexNotifications?.show({tone:'success',message:'Счёт разнесён.'});
    } catch (error) {
      rateError.textContent=error instanceof TypeError || error instanceof SyntaxError ? 'Не удалось разнести счёт.' : error.message;
      rateError.hidden=false;
      services.hidden=false;
    } finally {
      posting=false;
      close.disabled=false;
      ratePost.disabled=false;
      if (dialog.open && document.activeElement===document.body) (ratePost.hidden ? close : ratePost).focus();
    }
  });
  function cancelReviewReturn() {
    reviewReturnCancel.hidden=true;
    approve.textContent='Вернуть на сверку';
    approve.className='btn btn-secondary';
    status.textContent=approval.reviewReason;
    approve.focus();
  }
  if (reviewReturnCancel) on(reviewReturnCancel,'click',cancelReviewReturn);
  if (approve) on(approve,'click',async ()=>{
    const recall=Boolean(approval?.recallRevision);
    const forReview=Boolean(approval?.reviewReason);
    const revision=recall ? approval.recallRevision : approval?.revision;
    if (posting || !revision) return;
    if (forReview && reviewReturnCancel.hidden) {
      reviewReturnCancel.hidden=false;
      approve.textContent='Подтвердить возврат';
      approve.className='btn btn-primary';
      status.textContent='Вернуть счёт на сверку в хаб? Он исчезнет из входящих до повторной передачи.';
      reviewReturnCancel.focus();
      return;
    }
    const action=forReview ? 'return-for-review' : recall ? 'recall-approval' : 'approve';
    const failure=forReview ? 'Не удалось вернуть счёт на сверку.' :
      recall ? 'Не удалось вернуть счёт с работы.' : 'Не удалось передать счёт в работу.';
    const success=forReview ? 'Счёт возвращён на сверку в хаб.' :
      recall ? 'Счёт возвращён с работы.' : 'Счёт передан в работу.';
    posting=true;
    let saved=false;
    approve.disabled=true;
    close.disabled=true;
    if (summaryButton) summaryButton.disabled=true;
    if (summaryCancel) summaryCancel.disabled=true;
    if (reviewReturnCancel) reviewReturnCancel.disabled=true;
    try {
      const response=await request(url(),{method:'POST',headers:{'Content-Type':'application/json',
        'X-CSRF-Token':document.querySelector('meta[name=csrf-token]').content},
        body:JSON.stringify({action,document:Number(documentId??opener.dataset.diadocInvoiceDocument),revision})});
      const data=await response.json().catch(()=>null);
      if (!response.ok || !data?.saved) {
        if (response.status===409) await load();
        throw new Error(data?.error?.message || failure);
      }
      saved=true;
      if (isReviewList || recall) {
        refreshTransferList=true;
        dialog.close();
      } else {
        await load();
      }
      window.PlanexNotifications?.show({tone:'success',message:success});
    } catch (error) {
      window.PlanexNotifications?.show({tone:'danger',message:error instanceof TypeError
        ? failure : error.message});
    } finally {
      posting=false;
      approve.disabled=false;
      close.disabled=false;
      if (summaryButton) summaryButton.disabled=false;
      if (summaryCancel) summaryCancel.disabled=false;
      if (reviewReturnCancel) reviewReturnCancel.disabled=false;
      if (dialog.open) (saved || approve.hidden ? close : approve).focus();
    }
  });
  on(dialog,'cancel',event=>{
    if (posting || registerActions?.posting) event.preventDefault();
    else if (registerActions?.cancel) {
      event.preventDefault();
      registerActions.cancel();
    }
    else if (reviewReturnCancel && !reviewReturnCancel.hidden) {
      event.preventDefault();
      cancelReviewReturn();
    }
  });
  on(retry,'click',async ()=>{
    const recheck=invoiceWorkflow?.needsRecheck;
    if (recheck && rateError) rateError.hidden=true;
    close.focus();
    await load();
    if (recheck && dialog.open && document.activeElement===close) {
      if (!retry.hidden) retry.focus();
      else if (ratePost && !ratePost.hidden) ratePost.focus();
    }
  });
  on(dialog,'close',async ()=>{
    if (dialog.open) return;
    pending?.abort();
    const linkId=opener?.id;
    const active=document.activeElement;
    if (active===document.body || dialog.contains(active)) {
      const target=opener?.isConnected ? opener : document.getElementById(linkId)
        ?? root.querySelector('.vitrine-diadoc-toolbar [aria-current="page"]');
      target?.focus();
    }
    if (refreshTransferList) {
      refreshTransferList=false;
      const detail={result:null};
      root.dispatchEvent(new CustomEvent('diadoc-approval-changed',{detail}));
      await detail.result;
      if (document.activeElement===document.body) {
        (document.getElementById(linkId) ?? root.querySelector('.vitrine-diadoc-toolbar [aria-current="page"]'))?.focus();
      }
    }
  });
  scope?.cleanup(()=>pending?.abort());
});

window.VitrineViewLifecycle?.register(scope=>{
  const dialog=document.querySelector('[data-diadoc-batch]');
  if (!dialog) return;
  const root=dialog.closest('[data-endpoint]');
  const open=root.querySelector('[data-diadoc-batch-open]');
  const action=dialog.dataset.diadocBatch;
  const recall=action==='recall-approval-batch';
  const actionLabel=open.textContent.trim();
  const failure=recall ? 'Не удалось вернуть счета с работы. Повторите попытку.' : 'Не удалось передать счета. Повторите попытку.';
  const cancel=dialog.querySelector('[data-diadoc-batch-cancel]');
  const form=dialog.querySelector('form');
  const confirm=form.querySelector('button[type="submit"]');
  const documents=dialog.querySelector('[data-diadoc-batch-documents]');
  const errorText=dialog.querySelector('[data-diadoc-batch-error]');
  const body=root.querySelector('tbody[data-register-list-rows],tbody[data-terminal-invoice-rows]');
  const choices=new Map();
  let saving=false;
  let reloadAfterClose=false;

  function syncChoices() {
    const available=new Map([...body.querySelectorAll('[data-diadoc-transfer]')]
      .map(input=>[Number(input.dataset.diadocTransfer),input]));
    for (const [id,choice] of choices) {
      if (available.get(id)?.dataset.revision!==choice.revision) choices.delete(id);
    }
    for (const [id,input] of available) input.checked=choices.has(id);
    open.textContent=choices.size ? `${actionLabel} (${choices.size})` : actionLabel;
    open.disabled=choices.size===0;
  }
  scope.observe(new MutationObserver(syncChoices)).observe(body,{childList:true});
  scope.on(body,'change',event=>{
    const input=event.target;
    if (!input.matches('[data-diadoc-transfer]')) return;
    const id=Number(input.dataset.diadocTransfer);
    if (input.checked) choices.set(id,{revision:input.dataset.revision,label:input.dataset.invoiceLabel,bucket:input.dataset.bucket});
    else choices.delete(id);
    syncChoices();
  });
  scope.on(open,'click',()=>{
    const items=[...choices.values()].map(({label})=>{
      const item=document.createElement('li');
      item.textContent=label;
      return item;
    });
    documents.replaceChildren(...items);
    errorText.hidden=true;
    confirm.disabled=false;
    dialog.showModal();
  });
  scope.on(cancel,'click',()=>dialog.close());
  scope.on(dialog,'cancel',event=>{if (saving) event.preventDefault();});
  scope.on(dialog,'close',async ()=>{
    const activeTab=root.querySelector('.vitrine-diadoc-toolbar [aria-current="page"]');
    (open.disabled ? activeTab : open)?.focus();
    if (reloadAfterClose) {
      reloadAfterClose=false;
      const detail={result:null};
      root.dispatchEvent(new CustomEvent('diadoc-approval-changed',{detail}));
      await detail.result;
      if (document.activeElement===document.body) activeTab?.focus();
    }
  });
  scope.on(form,'submit',async event=>{
    event.preventDefault();
    if (saving || confirm.disabled || !choices.size) return;
    saving=true;
    cancel.disabled=true;
    confirm.disabled=true;
    errorText.hidden=true;
    const selected=[...choices].map(([document,{revision,bucket}])=>({document,revision,bucket}));
    try {
      const response=await scope.request(root.dataset.endpoint,{method:'POST',
        headers:{'X-CSRF-Token':document.querySelector('meta[name=csrf-token]').content,'Content-Type':'application/json'},
        body:JSON.stringify({action,documents:selected})});
      const data=await response.json().catch(()=>null);
      if (!response.ok || !data?.saved) {
        reloadAfterClose=response.status===409;
        const label=choices.get(data?.error?.details?.document)?.label;
        throw new Error([label,data?.error?.message || failure].filter(Boolean).join(' · '));
      }
      choices.clear();
      syncChoices();
      reloadAfterClose=true;
      dialog.close();
      const message=recall
        ? (selected.length===1 ? 'Счёт возвращён с работы.' : `Возвращено с работы счетов: ${selected.length}.`)
        : (selected.length===1 ? 'Счёт передан в работу.' : `Передано в работу счетов: ${selected.length}.`);
      window.PlanexNotifications.show({tone:'success',message});
    } catch (error) {
      errorText.textContent=error instanceof TypeError ? failure : error.message;
      errorText.hidden=false;
      window.PlanexNotifications.show({tone:'danger',message:errorText.textContent});
    } finally {
      saving=false;
      cancel.disabled=false;
      confirm.disabled=reloadAfterClose;
      if (dialog.open) (confirm.disabled ? cancel : confirm).focus();
    }
  });
});
