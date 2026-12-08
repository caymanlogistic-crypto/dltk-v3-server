'use strict';
(window.VitrineViewLifecycle?.register ?? (start => start()))(scope => {
  let catalog = JSON.parse(document.getElementById('vitrine-dropoff-options')?.content || '{}');
  function supports(cell) {
    return cell.dataset.column==='M' && Number(cell.dataset.catalogId)>0 &&
      document.body.dataset.workspaceTable==='vyvoz' && cell.parentElement.hasAttribute('data-dropoff-details');
  }
  function details(cell) {
    return JSON.parse(cell.parentElement.dataset.dropoffDetails || '{}');
  }
  function profileText(value) {
    const key=(value||'').trim().replace(/\s+/g,' ').toLocaleLowerCase('ru');
    const profile=catalog[key];
    return [profile?.B,profile?.C,profile?.D].filter(Boolean).join('\n');
  }
  function attach(panel,control,cell) {
    const initial=details(cell);
    const group=document.createElement('div');
    group.className='vitrine-editor-field-group ui-detail-card';
    const label=document.createElement('label');
    label.className='field-label';
    label.htmlFor=control.field.id;
    label.textContent='Точка сдачи';
    control.field.setAttribute('aria-label','Точка сдачи');
    const point=document.createElement('div');
    point.className='vitrine-editor-note vitrine-dropoff-profile registry-ui-secondary';
    const showPoint=()=>{
      const text=profileText(control.resolveValue());
      point.textContent=text;
      point.hidden=!text;
    };
    control.field.addEventListener('input',showPoint);
    control.field.addEventListener('change',showPoint);
    group.append(label,control.element,point);
    panel.append(group);
    showPoint();

    const fields={};
    for (const [name,title] of [['release','Релиз сдачи'],['booking','Букинг'],['validUntil','Действует до']]) {
      const wrap=document.createElement('label');
      wrap.className='vitrine-editor-field-group';
      const heading=document.createElement('span');
      heading.className='field-label';
      heading.textContent=title;
      const field=document.createElement('input');
      field.className='field-input';
      field.type='text';
      field.maxLength=name==='validUntil' ? 8 : 160;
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
      values:()=>Object.fromEntries(Object.entries(fields).map(([name,field])=>[name,field.value])),
      dirty:()=>Object.entries(fields).some(([name,field])=>field.value!==(initial[name]??'')),
    };
  }
  function update(cell,result) {
    if (!result.dropoffDetails) return;
    const previous=Object.keys(result.dropoffDetails).length ? details(cell) : {};
    const updated={...previous,...result.dropoffDetails};
    cell.parentElement.dataset.dropoffDetails=JSON.stringify(updated);
    if (updated.release) cell.dataset.dropoffRelease=updated.release;
    else delete cell.dataset.dropoffRelease;
  }
  window.VitrineDropoff=Object.freeze({supports,profileText,attach,update,replaceOptions:options=>{catalog=options;}});
}, ['VitrineDropoff']);
