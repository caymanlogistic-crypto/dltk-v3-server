'use strict';
(() => {
  const separator=' · ';
  const currencies=['USD','EUR','RUB','CNY','TRL','INR'];
  function element(tag,className='',text='') {
    const node=document.createElement(tag);
    if (className) node.className=className;
    if (text) node.textContent=text;
    return node;
  }
  function labelled(parent,label,control) {
    const group=element('label','vitrine-editor-field-group');
    group.append(element('span','field-label',label),control);
    parent.append(group);
    return control;
  }
  function input(parent,label,value='',mode='text') {
    const field=element('input','field-input');
    field.type='text';
    field.inputMode=mode;
    field.autocomplete='off';
    field.value=value;
    return labelled(parent,label,field);
  }
  function checkboxes(box,options,selected) {
    return options.map(name=>{
      const label=element('label','checkbox-item');
      const field=element('input');
      field.type='checkbox';
      field.checked=selected.includes(name);
      const mark=element('span','checkbox-mark');
      mark.setAttribute('aria-hidden','true');
      label.append(field,mark,element('span','checkbox-label',name));
      box.append(label);
      return {field,name};
    });
  }
  function checkedValues(checks) {
    return checks.filter(({field})=>field.checked).map(({name})=>name);
  }
  function textWithOptions(parent,options,initial,mixed=false) {
    const parts=initial.split(separator).map(part=>part.trim()).filter(Boolean);
    let known=parts.filter(part=>options.includes(part));
    let extra=parts.filter(part=>!options.includes(part));
    if (options.some(value=>value.includes('@'))) {
      known=options.filter(value=>(initial.match(/[a-z0-9._%+-]+@[a-z0-9.-]+\.[a-z]{2,}/ig)??[]).includes(value));
      extra=initial.split(/[\s,;]+/).filter(value=>value && !known.includes(value));
    }
    const checks=checkboxes(parent,options,known);
    const note=input(parent,mixed ? 'Дополнительно' : 'Можно дописать вручную',extra.join(separator));
    return {first:checks[0]?.field??note,typed:note,value:()=>[...checkedValues(checks),note.value.trim()].filter(Boolean).join(separator)};
  }
  function manualChoice(parent,options,initial,pickup,requestRef,firstCharacter) {
    const manual='\u0001manual';
    const [existing,...detail]=initial.split(separator);
    const known=options.some(option=>option.value===initial);
    const selected=pickup && options.some(option=>option.value===existing) ? existing : initial;
    const choices=pickup ? options : [...options,{value:manual,label:'Ввести вручную'}];
    const select=window.VitrineSelect.create(choices,
      requestRef && firstCharacter!==null ? manual
        : known || options.some(option=>option.value===selected) ? selected : initial ? manual : '',{
        searchable:!pickup,
        showLabels:!pickup,
        onSelect:()=>{
          sync();
          if (!field.parentElement.hidden) field.focus();
        }
      });
    select.field.setAttribute('aria-label',requestRef ? 'Выбрать из запросов' : 'Значение из справочника');
    parent.append(select.element);
    const field=input(parent,pickup ? 'Адрес' : requestRef ? 'Номер заявки' : 'Ввести вручную',pickup ? detail.join(separator) : known ? '' : initial);
    const manualButton=element('button','btn btn-secondary','Ввести вручную');
    manualButton.type='button';
    const sync=()=>{
      const current=select.resolveValue();
      field.parentElement.hidden=current!==(pickup ? 'Да' : manual);
      manualButton.hidden=pickup || current!==null;
    };
    if (!pickup) {
      parent.append(manualButton);
      select.field.addEventListener('input',sync);
      manualButton.addEventListener('click',()=>{
        const typed=select.field.value.trim();
        select.replaceOptions(choices,manual);
        field.value=typed;
        sync();
        field.focus();
      });
    }
    sync();
    return {first:select.field,typed:requestRef ? field : null,value:()=>{
      const value=select.resolveValue();
      if (value===null) {
        select.field.focus();
        throw new Error(requestRef ? 'В списке нет такого номера. Выберите «Ввести вручную».'
          : 'Выберите значение из списка или «Ввести вручную».');
      }
      if (value===manual) return field.value.trim();
      return pickup && value==='Да' && field.value.trim() ? [value,field.value.trim()].join(separator) : value??'';
    }};
  }
  function amounts(parent,initial,multiple) {
    const lines=initial.split('\n').filter(Boolean);
    const rows=[];
    const fieldset=element('div');
    parent.append(fieldset);
    function add(line='') {
      const parsed=line.match(/^(\d+(?:[,.]\d{1,2})?) ([A-Z]{3})(?: · (.*))?$/);
      const match=parsed && currencies.includes(parsed[2]) ? parsed : null;
      const group=element('div');
      fieldset.append(group);
      const sum=input(group,'Сумма',match?.[1]??'','decimal');
      const currency=window.VitrineSelect.create(
        [{value:'',label:'Выберите валюту'},...currencies.map(value=>({value,label:value}))],match?.[2]??'',{floating:true});
      currency.field.setAttribute('aria-label','Валюта');
      group.append(currency.element);
      const details=multiple || (line && !match)
        ? input(group,multiple ? 'Участок, НДС или пояснение' : 'Исходная запись',match?.[3]??(match ? '' : line)) : null;
      const row={sum,currency,details};
      rows.push(row);
      if (multiple) {
        const remove=element('button','btn btn-secondary','Убрать сумму');
        remove.type='button';
        remove.addEventListener('click',()=>{
          rows.splice(rows.indexOf(row),1);
          group.remove();
          if (!rows.length) add().sum.focus();
          else rows.at(-1).sum.focus();
        });
        group.append(remove);
      }
      return row;
    }
    (lines.length ? lines : ['']).forEach(add);
    if (multiple) {
      const more=element('button','btn btn-secondary','Добавить сумму');
      more.type='button';
      more.addEventListener('click',()=>add().sum.focus());
      parent.append(more);
    }
    return {first:rows[0].sum,typed:rows[0].sum,value:()=>{
      const result=[];
      for (const {sum,currency,details} of rows) {
        const number=sum.value.trim().replace(/[ \u00a0]/g,'');
        const unit=currency.resolveValue();
        const note=details?.value.trim()??'';
        if (!number && !unit) { if (note) result.push(note); continue; }
        if (!/^\d+(?:[,.]\d{1,2})?$/.test(number) || !unit) {
          (number && !unit ? currency.field : sum).focus();
          throw new Error('Укажите сумму и валюту для каждой позиции.');
        }
        result.push([number.replace(',','.')+' '+unit,note].filter(Boolean).join(separator));
      }
      return result.join('\n');
    }};
  }
  function load(parent,options,initial,cell) {
    const typeColumn=document.body.dataset.workspaceTable==='international-requests' ? 'G' : 'R';
    const transport=cell.closest('tr').querySelector('[data-column="'+typeColumn+'"]')?.textContent.trim()??'';
    if (!/^(LCL|LTL)(?:\s|$)/i.test(transport)) {
      const select=window.VitrineSelect.create(options,initial);
      select.field.setAttribute('aria-label','Тип контейнера');
      parent.append(select.element);
      return {first:select.field,value:select.resolveValue};
    }
    const parts=Object.fromEntries(initial.split(separator).filter(part=>part.includes(': ')).map(part=>part.split(/: (.*)/s,2)));
    const fields=[
      ['Мест',input(parent,'Количество мест',parts['Мест']??'','numeric')],
      ['Упаковка',input(parent,'Тип упаковки',parts['Упаковка']??'')],
      ['Объём, м³',input(parent,'Объём, м³',parts['Объём, м³']??'','decimal')],
      ['Размеры',input(parent,'Размеры грузовых мест',parts['Размеры']??'')],
      ['Примечание',input(parent,'Примечание',parts['Примечание']??(Object.keys(parts).length ? '' : initial))],
    ];
    return {first:fields[0][1],typed:fields[0][1],value:()=>fields.map(([name,field])=>field.value.trim() ? name+': '+field.value.trim() : '').filter(Boolean).join(separator)};
  }
  function mount(panel,cell,options,initial,firstCharacter) {
    const mode=cell.dataset.internationalEditor;
    const group=element('div','vitrine-editor-field-group');
    group.dataset.internationalComponents='';
    panel.append(group);
    const list=JSON.parse(cell.dataset.internationalChecks||'[]');
    let control;
    if (['manual-choice','pickup','request-ref'].includes(mode)) {
      control=manualChoice(group,options,initial,mode==='pickup',mode==='request-ref',firstCharacter);
    }
    else if (mode==='amounts' || mode==='amount') control=amounts(group,initial,mode==='amounts');
    else if (mode==='container') control=load(group,options,initial,cell);
    else if (mode==='select-and-checks') {
      const [term,...notes]=initial.split(separator);
      const choices=term && !options.some(option=>option.value===term) ? [...options,{value:term,label:term}] : options;
      const select=window.VitrineSelect.create(choices,term??'');
      select.field.setAttribute('aria-label','Условия перевозки');
      group.append(select.element);
      const details=textWithOptions(group,list,notes.join(separator),true);
      control={first:select.field,value:()=>[select.resolveValue(),details.value()].filter(Boolean).join(separator)};
    } else {
      control=textWithOptions(group,list.length ? list : options.filter(option=>option.value).map(option=>option.value),initial);
    }
    const original=control.value();
    const typed=firstCharacter!==null ? control.typed : null;
    if (typed) {
      typed.value=firstCharacter;
      typed.setSelectionRange(typed.value.length,typed.value.length);
    }
    return {first:typed??control.first,contains:node=>group.contains(node),
      dirty:()=>{try { return control.value()!==original; } catch { return true; }},
      value:()=>{
        const value=control.value();
        return value===original ? initial : value;
      }};
  }
  window.VitrineInternationalEditor={mount};
})();
