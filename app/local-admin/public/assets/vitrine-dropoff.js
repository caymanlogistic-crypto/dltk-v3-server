'use strict';
(window.VitrineViewLifecycle?.register ?? (start => start()))(scope => {
  const on=scope?.on ?? ((target,...event)=>target.addEventListener(...event));
  const flightFields=[
    ['stock','Сток сдачи',160],
    ['comment','Комментарий',6000],
    ['release','Релиз сдачи',160],
    ['validUntil','Действует до',8],
  ];
  let catalog = JSON.parse(document.getElementById('vitrine-dropoff-options')?.content || '{}');
  function supports(cell) {
    return cell.dataset.column==='M' && Number(cell.dataset.catalogId)>0 &&
      document.body.dataset.workspaceTable==='vyvoz' && cell.parentElement.hasAttribute('data-dropoff-details');
  }
  function details(cell) {
    return JSON.parse(cell.parentElement.dataset.dropoffDetails || '{}');
  }
  function catalogKey(value) {
    return (value||'').trim().replace(/\s+/g,' ').toLocaleLowerCase('ru');
  }
  function hasActiveTerminal(cell,value) {
    return Number(cell.dataset.referenceId)>0 && Object.hasOwn(catalog,catalogKey(value));
  }
  function profileText(value) {
    const profile=catalog[catalogKey(value)];
    return [profile?.B,profile?.C,profile?.D].filter(Boolean).join('\n');
  }
  function attach(panel,control,cell) {
    const initial=details(cell);
    const group=document.createElement('div');
    group.className='vitrine-editor-field-group ui-detail-card';
    const label=document.createElement('label');
    label.className='field-label';
    label.htmlFor=control.field.id;
    label.textContent='Терминал сдачи';
    control.field.setAttribute('aria-label','Терминал сдачи');
    group.append(label,control.element);
    panel.append(group);

    const profile=document.createElement('div');
    profile.className='vitrine-editor-field-group ui-detail-card';
    const note=document.createElement('div');
    note.className='vitrine-dropoff-profile registry-ui-secondary';
    profile.append(note);
    const showPoint=()=>{
      note.textContent=profileText(control.resolveValue());
      profile.hidden=!note.textContent;
    };
    control.field.addEventListener('input',showPoint);
    control.field.addEventListener('change',showPoint);
    showPoint();

    const fields={};
    for (const [name,title,maxLength] of flightFields) {
      const wrap=document.createElement('label');
      wrap.className='vitrine-editor-field-group';
      const heading=document.createElement('span');
      heading.className='field-label';
      heading.textContent=title;
      const field=name==='comment' ? document.createElement('textarea') : document.createElement('input');
      if (name==='comment') {
        field.className='field-textarea';
        field.rows=2;
      } else {
        field.className='field-input';
        field.type='text';
      }
      field.maxLength=maxLength;
      field.value=initial[name]??'';
      field.autocomplete='off';
      if (name==='validUntil') window.VitrineCompactInput.date.bind(field);
      fields[name]=field;
      wrap.append(heading,field);
      panel.append(wrap);
    }
    return {
      fields:Object.values(fields),
      dateField:fields.validUntil,
      profile,
      values:()=>({
        stock:fields.stock.value,
        comment:fields.comment.value,
        release:fields.release.value,
        booking:initial.booking??'',
        validUntil:fields.validUntil.value,
      }),
      dirty:()=>Object.entries(fields).some(([name,field])=>field.value!==(initial[name]??'')),
    };
  }
  function update(cell,result) {
    if (!result.dropoffDetails) return;
    const previous=Object.keys(result.dropoffDetails).length ? details(cell) : {};
    const updated={...previous,...result.dropoffDetails};
    cell.parentElement.dataset.dropoffDetails=JSON.stringify(updated);
    const display=cell.querySelector('[data-trip-dropoff-value]') ?? cell;
    const summary=[updated.stock,updated.release].filter(Boolean).join(' · ');
    // Keep using the existing M cell suffix without changing the raw terminal text.
    if (summary) display.dataset.dropoffRelease=summary;
    else delete display.dataset.dropoffRelease;
  }

  function copyText(cell,terminal=cell.querySelector('[data-trip-dropoff-value]')?.textContent.trim()??'',terminalLabel='Терминал сдачи') {
    const saved=details(cell);
    const fields=[
      [terminalLabel,terminal],
      ...flightFields.map(([name,label])=>[label,saved[name]]),
      ['Статус сдачи',window.VitrineGrid?.fieldColorStatusLabel?.(cell)],
    ];
    const lines=fields.filter(([,value])=>value?.trim()).map(([label,value])=>label+': '+value);
    const profile=Number(cell.dataset.referenceId) ? profileText(terminal) : '';
    if (profile) lines.push(profile);
    return lines.join('\n');
  }

  on(document,'click',async event=>{
    const button=event.target.closest('[data-trip-dropoff-copy]:not([hidden])');
    if (!button) return;
    const cell=button.closest('td');
    if (!supports(cell) || cell.hasAttribute('data-no-copy')) return;
    try {
      await navigator.clipboard.writeText(copyText(cell));
    } catch {
      window.PlanexNotifications.show({tone:'danger',message:'Не удалось скопировать данные в буфер обмена.'});
      return;
    }
    window.PlanexNotifications.show({tone:'success',message:'Скопировано в буфер обмена.'});
  });
  window.VitrineDropoff=Object.freeze({supports,hasActiveTerminal,copyText,attach,update,replaceOptions:options=>{catalog=options;}});
}, ['VitrineDropoff']);
