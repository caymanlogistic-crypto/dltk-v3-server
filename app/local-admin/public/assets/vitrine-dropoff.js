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
  function profile(value) {
    const key=(value||'').trim().replace(/\s+/g,' ').toLocaleLowerCase('ru');
    return catalog[key]??{};
  }
  function profileText(value) {
    const {B,C,D}=profile(value);
    return [B,C,D].filter(Boolean).join('\n');
  }
  function profileSections(value) {
    const {B,C,D=''}=profile(value);
    let stock='';
    const instruction=D.replace(/^[ \t]*Сток[ \t]*:[ \t]*([^\r\n]+)/imu,(line,content)=>{
      const [name,coordinates]=content.split(/\.\s+(?=Координаты[ \t]*:)/iu,2);
      stock=name.trim().replace(/\.$/,'');
      return stock ? (coordinates??'') : line;
    }).trim();
    return {stock,comment:[B,C,instruction].filter(Boolean).join('\n')};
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
    const stockLabel=document.createElement('div');
    stockLabel.className='field-label';
    stockLabel.textContent='Сток сдачи';
    const stockValue=document.createElement('div');
    stockValue.className='registry-ui-secondary';
    const commentLabel=document.createElement('div');
    commentLabel.className='field-label';
    commentLabel.textContent='Комментарий';
    const commentValue=document.createElement('div');
    commentValue.className='vitrine-editor-note vitrine-dropoff-profile registry-ui-secondary';
    const showPoint=()=>{
      const {stock,comment}=profileSections(control.resolveValue());
      stockValue.textContent=stock || '—';
      commentValue.textContent=comment;
      commentLabel.hidden=commentValue.hidden=!comment;
    };
    control.field.addEventListener('input',showPoint);
    control.field.addEventListener('change',showPoint);
    group.append(label,control.element,stockLabel,stockValue,commentLabel,commentValue);
    panel.append(group);
    showPoint();

    const fields={};
    for (const [name,title] of [['release','Релиз сдачи'],['validUntil','Действует до']]) {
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
      values:()=>({release:fields.release.value,booking:initial.booking??'',validUntil:fields.validUntil.value}),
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
