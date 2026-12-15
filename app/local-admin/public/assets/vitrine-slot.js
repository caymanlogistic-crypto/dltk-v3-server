'use strict';
(() => {
  const maxDigits = 10;
  const requestLabel = 'Слот?';
  const hourPlaceholder = 'с 00 до 12 - 25.10.26';
  const dayPlaceholder = '08–09/12/26';
  const isRequest = value => /^слот\s*\?$/iu.test(value.trim());
  const digitsOnly = value => value.replace(/[^0-9]/g,'');
  const isDayMode = field => field.hasAttribute('data-slot-days');
  function read(value) {
    const input = value.trim();
    if (/^[0-9]{1,10}$/.test(input)) return input;
    if (!/^с [0-9]{2} до [0-9]{2} - [0-9]{2}\.[0-9]{2}\.(?:20)?[0-9]{2}$/.test(input)) return '';
    const digits = digitsOnly(input);
    return digits.slice(0,8)+digits.slice(-2);
  }

  function format(digits) {
    if (!digits) return '';
    let value = 'с '+digits.slice(0,2);
    if (digits.length>2) value += ' до '+digits.slice(2,4);
    if (digits.length>4) value += ' - '+digits.slice(4,6);
    if (digits.length>6) value += '.'+digits.slice(6,8);
    if (digits.length>8) value += '.'+digits.slice(8,maxDigits);
    return value;
  }

  function bindDigits(field, {maxDigits, placeholder, format, read, digitsOnlyPaste, phone, formula, skip}) {
    field.inputMode = formula ? 'text' : 'numeric';
    field.placeholder = placeholder;
    const isFormula=value=>formula && value.trimStart().startsWith('=');
    let formulaDraft=false;

    // Keep the typed digits while showing a country prefix inferred from the number.
    let phoneDraft;
    function setValue(digits,caret) {
      field.value = format(digits);
      if (phone) phoneDraft={value:field.value,digits};
      const positions = Array.from(field.value.matchAll(/[0-9]/g));
      const visibleCaret=phone && caret ? Math.max(0,caret+positions.length-digits.length) : caret;
      const next = visibleCaret ? (positions[visibleCaret-1]?.index ?? field.value.length-1)+1 : (positions[0]?.index ?? 0);
      field.setSelectionRange(next,next);
    }
    const fieldDigits=()=>{
      if (!phone) return digitsOnly(field.value);
      return field.value===phoneDraft?.value ? phoneDraft.digits : read(field.value)||digitsOnly(field.value);
    };
    const digitOffset=position=>{
      const visible=digitsOnly(field.value.slice(0,position)).length;
      return phone && position>0 ? Math.max(0,visible+fieldDigits().length-digitsOnly(field.value).length) : visible;
    };
    if (phone) field.form?.addEventListener('reset',()=>{phoneDraft=undefined;});

    field.addEventListener('beforeinput',event=>{
      if (skip?.(field)) return;
      if (isFormula(field.value) || (formulaDraft && field.value && !read(field.value))) return;
      if (formula && event.inputType==='insertText' && event.data==='=') {
        event.preventDefault();
        field.value='=';
        field.dispatchEvent(new InputEvent('input',{inputType:'insertText',bubbles:true}));
        return;
      }
      const start = digitOffset(field.selectionStart);
      const end = digitOffset(field.selectionEnd);
      const digits=fieldDigits();
      if (event.inputType === 'insertText' && (event.data === null || !/^[0-9]+$/.test(event.data)
          || digits.length-end+start+event.data.length>maxDigits)) {
        event.preventDefault();
        return;
      }
      if (phone && event.inputType === 'insertText') {
        event.preventDefault();
        setValue(digits.slice(0,start)+event.data+digits.slice(end),start+event.data.length);
        return;
      }
      if (event.inputType !== 'deleteContentBackward' && event.inputType !== 'deleteContentForward') return;
      event.preventDefault();
      const hasRange = field.selectionStart !== field.selectionEnd && start !== end;
      const from = hasRange || event.inputType === 'deleteContentForward' ? start : Math.max(0,start-1);
      const to = hasRange || event.inputType === 'deleteContentBackward' ? end : end+1;
      setValue(digits.slice(0,from)+digits.slice(to),from);
    });
    field.addEventListener('input',()=>{
      if (skip?.(field)) return;
      if (isFormula(field.value)) { formulaDraft=true; return; }
      if (formulaDraft && field.value && !read(field.value)) return;
      formulaDraft=false;
      const position = digitOffset(field.selectionStart);
      setValue(fieldDigits().slice(0,maxDigits),position);
    });
    if (digitsOnlyPaste || phone) field.addEventListener('drop',event=>event.preventDefault());
    field.addEventListener('paste',event=>{
      if (skip?.(field)) return;
      event.preventDefault();
      const text=event.clipboardData.getData('text/plain');
      if (isFormula(text) || isFormula(field.value)) {
        if (isFormula(text)) field.value=text.trim();
        else field.setRangeText(text,field.selectionStart,field.selectionEnd,'end');
        field.dispatchEvent(new InputEvent('input',{inputType:'insertFromPaste',bubbles:true}));
        return;
      }
      const value=digitsOnlyPaste ? (/^[0-9]+$/.test(text) ? text : '') : read(text);
      if (!value) return;
      const start = digitOffset(field.selectionStart);
      const end = digitOffset(field.selectionEnd);
      const digits=fieldDigits(), next = digits.slice(0,start)+value+digits.slice(end);
      if (next.length>maxDigits) return;
      setValue(next,start+value.length);
      field.dispatchEvent(new InputEvent('input',{inputType:'insertFromPaste',bubbles:true}));
    });
  }

  function readDate(value) {
    const input = value.trim();
    if (/^[0-9]{1,6}$/.test(input)) return input;
    const local = input.match(/^([0-9]{2})\.([0-9]{2})\.(?:20)?([0-9]{2})$/);
    if (local) return local.slice(1).join('');
    const iso = input.match(/^20([0-9]{2})-([0-9]{2})-([0-9]{2})$/);
    return iso ? iso.slice(1).reverse().join('') : '';
  }

  function readDocumentDate(value) {
    const input=value.trim();
    if (/^[0-9]{1,8}$/.test(input)) return input;
    const local=/^([0-9]{2})\.([0-9]{2})\.([0-9]{4})$/.exec(input);
    if (local) return local.slice(1).join('');
    const iso=/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/.exec(input);
    return iso ? iso.slice(1).reverse().join('') : '';
  }

  function formatPassportNumber(value) {
    const key=value.toUpperCase().replace(/[\s-]/g,'');
    const groups=key.match(/^([0-9]{2})([0-9]{2})([0-9]{6})$/)
      ?? key.match(/^(\p{L}{2})([0-9]{7})$/u);
    return groups ? groups.slice(1).join(' ') : /^(?:[0-9]{9}|\p{L}[0-9]{8})$/u.test(key) ? key : value;
  }

  function bindPassportNumber(field) {
    field.addEventListener('input',()=>{
      const {value,selectionStart}=field;
      const formatted=formatPassportNumber(value);
      if (value===formatted) return;
      const offset=value.slice(0,selectionStart).replace(/[\s-]/g,'').length;
      const characters=Array.from(formatted.matchAll(/\S/g));
      const caret=offset ? characters[offset-1].index+1 : 0;
      field.value=formatted;
      field.setSelectionRange(caret,caret);
    });
  }

  function readPhone(value) {
    const input=value.trim();
    if (!/^\+?[0-9(). \u00a0\u2009\u202f\-–—]+$/.test(input)) return '';
    const digits=digitsOnly(input);
    if (!digits) return '';
    const knownCode=/^(?:7[0-9]{10}|375[0-9]{9})$/.test(digits);
    return input.startsWith('+') && !knownCode ? '00'+digits : digits;
  }

  function formatPhone(digits) {
    const explicit=digits.startsWith('00');
    const number=explicit ? digits.slice(2) : digits;
    const belarus=number.match(/^375([1-4][0-9])([0-9]{3})([0-9]{2})([0-9]{2})$/)
      || (!explicit && number.match(/^810375([1-4][0-9])([0-9]{3})([0-9]{2})([0-9]{2})$/))
      || (!explicit && number.match(/^80(25|29|33|44)([0-9]{3})([0-9]{2})([0-9]{2})$/));
    if (belarus) return '+375 ('+belarus[1]+') '+belarus.slice(2).join(' ');
    const local=number.match(/^7([0-9]{3})([0-9]{3})([0-9]{2})([0-9]{2})$/)
      || (!explicit && number.match(/^8?([3489][0-9]{2})([0-9]{3})([0-9]{2})([0-9]{2})$/));
    if (local) return '+7 ('+local[1]+') '+local.slice(2).join(' ');
    return explicit && /^[1-9][0-9]{6,14}$/.test(number) ? '+'+number : digits;
  }

  function bindPhone(field) {
    bindDigits(field,{maxDigits:17,placeholder:'79160000000',format:formatPhone,read:readPhone,phone:true});
  }

  function validDate(digits) {
    if (digits.length!==6) return false;
    const [day,month,year]=digits.match(/../g).map(Number);
    const checked=new Date(Date.UTC(2000+year,month-1,day));
    return checked.getUTCMonth()===month-1 && checked.getUTCDate()===day;
  }

  function readDayRange(value) {
    const parts = /^([0-9]{2})(?:\/([0-9]{2})(?:\/([0-9]{2}))?)?\s*[-‐‑–—]\s*([0-9]{2})\/([0-9]{2})\/([0-9]{2})$/.exec(value.trim());
    if (!parts) return null;
    const [,first,firstMonth,firstYear,last,lastMonth,lastYear] = parts;
    const startMonth = firstMonth ?? lastMonth;
    const startYear = Number(firstYear ?? (Number(lastYear)-(startMonth>lastMonth ? 1 : 0)));
    if (startYear<0) return null;
    const year = String(startYear).padStart(2,'0');
    if (!validDate(first+startMonth+year) || !validDate(last+lastMonth+lastYear)) return null;
    const start = '20'+year+'-'+startMonth+'-'+first;
    const end = '20'+lastYear+'-'+lastMonth+'-'+last;
    return Date.parse(end)-Date.parse(start)===86400000 ? [start,end] : null;
  }

  function formatDayRange(first,last) {
    const [firstYear,firstMonth,firstDay] = first.split('-');
    const [lastYear,lastMonth,lastDay] = last.split('-');
    const start = firstYear!==lastYear ? firstDay+'/'+firstMonth+'/'+firstYear.slice(-2)
      : firstMonth!==lastMonth ? firstDay+'/'+firstMonth : firstDay;
    return start+'–'+lastDay+'/'+lastMonth+'/'+lastYear.slice(-2);
  }

  function bindDayMode(field,days,request,initialDaySlot) {
    let hourDraft = '';
    let dayDraft = '';
    function setMode(enabled,value) {
      days.checked = enabled;
      field.toggleAttribute('data-slot-days',enabled);
      field.inputMode = enabled ? 'text' : 'numeric';
      field.placeholder = enabled ? dayPlaceholder : hourPlaceholder;
      field.value = value;
      field.dispatchEvent(new Event('vitrine-slot-mode'));
    }
    const initialRange = readDayRange(field.value);
    if (initialRange) setMode(true,formatDayRange(...initialRange));
    else if (initialDaySlot) setMode(true,field.value);

    days.addEventListener('change',()=>{
      if (days.checked) {
        hourDraft = field.value;
        request.checked = false;
        setMode(true,dayDraft);
      } else {
        dayDraft = field.value;
        setMode(false,hourDraft);
      }
      field.focus();
    });
    request.addEventListener('change',()=>{
      if (!request.checked || !days.checked) return;
      dayDraft = field.value;
      setMode(false,hourDraft);
    });
    field.addEventListener('paste',event=>{
      const range = readDayRange(event.clipboardData.getData('text/plain'));
      if (!range) return;
      event.preventDefault();
      if (!days.checked) hourDraft = field.value;
      request.checked = false;
      setMode(true,formatDayRange(...range));
      field.setSelectionRange(field.value.length,field.value.length);
    });
  }

  function readPercent(value) {
    const number=value.trim().replace(/\s*%$/,'').replace('.',',');
    return /^[0-9]{1,3}(?:,[0-9]{1,2})?$/.test(number) ? number : '';
  }

  function bindPercent(field) {
    field.inputMode='decimal';
    field.placeholder='10,5';
    const replaceSelection=text=>field.value.slice(0,field.selectionStart)+text+field.value.slice(field.selectionEnd);
    const partial=/^[0-9]{0,3}(?:[.,][0-9]{0,2})?$/;
    field.addEventListener('beforeinput',event=>{
      if (event.inputType==='insertText' && !partial.test(replaceSelection(event.data??''))) event.preventDefault();
    });
    field.addEventListener('input',()=>{
      const {selectionStart,selectionEnd}=field;
      field.value=field.value.replace('.',',');
      field.setSelectionRange(selectionStart,selectionEnd);
    });
    field.addEventListener('paste',event=>{
      event.preventDefault();
      const value=readPercent(event.clipboardData.getData('text/plain'));
      if (!value || !partial.test(replaceSelection(value))) return;
      field.setRangeText(value,field.selectionStart,field.selectionEnd,'end');
      field.dispatchEvent(new InputEvent('input',{inputType:'insertFromPaste',bubbles:true}));
    });
  }

  function readTime(value) {
    const input = value.trim();
    if (/^[0-9]{1,4}$/.test(input)) return input;
    const parts = input.match(/^([0-9]{1,2}):([0-9]{2})$/);
    return parts ? parts[1].padStart(2,'0')+parts[2] : '';
  }

  function readTimeRange(value) {
    const input=value.trim();
    if (/^[0-9]{8}$/.test(input)) return input;
    const range=input.match(/^(?:с\s+)?([0-9]{1,4}(?::[0-9]{2})?)\s*(?:[-‐‑–—]|до)\s*([0-9]{1,4}(?::[0-9]{2})?)$/iu);
    if (!range) return readTime(input);
    const [from,to]=range.slice(1);
    if (from.length<=2 && to.length<=2) return from.padStart(2,'0')+'00'+to.padStart(2,'0')+'00';
    const times=[from,to].map(readTime);
    return times.every(time=>time.length>=3) ? times.map(time=>time.padStart(4,'0')).join('') : '';
  }

  const formatTime=digits=>digits.length>2 ? digits.slice(0,-2)+':'+digits.slice(-2) : digits;
  const formatTimeRange=digits=>digits.length<=4 ? formatTime(digits)
    : formatTime(digits.slice(0,4))+'–'+formatTime(digits.slice(4,8));

  function readInteger(value) {
    const input = value.trim();
    return /^(?:[0-9]+|[0-9]{1,3}(?:[ \u00a0\u202f][0-9]{3})+)$/.test(input) ? digitsOnly(input) : '';
  }

  function formatInteger(digits) {
    const first = digits.length % 3;
    const groups = digits.slice(first).match(/[0-9]{3}/g) ?? [];
    if (first) groups.unshift(digits.slice(0,first));
    return groups.join(' ');
  }

  function tripMarginDisplay(value) {
    const parts=value.trim().replace(/[ \u00a0\u202f]/g,'').match(/^([+-]?)([0-9]+)(?:[.,]([0-9]{1,2}))?$/);
    if (!parts) return value;
    const [,sign,whole,cents]=parts;
    const rounded=Number(whole)+(Number((cents??'').padEnd(2,'0'))>=50 ? 1 : 0);
    return (sign==='-' && rounded!==0 ? '-' : '')+formatInteger(String(rounded));
  }

  function readGroupedDecimal(value) {
    const input=value.trim();
    if (!/^(?:[0-9]+|[0-9]{1,3}(?:[ \u00a0\u202f][0-9]{3})+)(?:[.,][0-9]{1,2})?$/.test(input)) return '';
    return input.replace(/[ \u00a0\u202f]/g,'').replace('.',',');
  }

  function formatGroupedDecimal(value) {
    const [whole,fraction]=value.split(',');
    return formatInteger(whole)+(fraction===undefined ? '' : ','+fraction);
  }

  function bindDecimalMoney(field,{allowSign=false,precision=2,rejectInvalid=false}={}) {
    field.inputMode='decimal';
    const decimal=new RegExp('^[0-9]{0,12}(?:,[0-9]{0,'+precision+'})?$');
    let previous;
    function rememberInput() {
      previous={value:field.value,start:field.selectionStart,end:field.selectionEnd};
    }
    if (rejectInvalid) {
      rememberInput();
      field.addEventListener('focus',rememberInput);
      field.addEventListener('beforeinput',rememberInput);
    }
    field.addEventListener('input',()=>{
      const {value,selectionStart}=field;
      const spaces=/[ \u00a0\u202f]/g;
      const compact=value.replace(spaces,'').replace('.',',');
      const sign=allowSign && /^[+-]/.test(compact) ? compact[0] : '';
      const unsigned=compact.slice(sign.length);
      if (!decimal.test(unsigned)) {
        if (previous) {
          field.value=previous.value;
          field.setSelectionRange(previous.start,previous.end);
        }
        return;
      }
      const [whole,fraction]=unsigned.split(',');
      const formatted=sign+formatInteger(whole)+(fraction===undefined ? '' : ','+fraction);
      if (formatted!==value) {
        const cursor=value.slice(0,selectionStart).replace(spaces,'').length;
        let end=0;
        for (let count=0; count<cursor; end++) if (formatted[end]!==' ') count++;
        field.value=formatted;
        field.setSelectionRange(end,end);
      }
      if (rejectInvalid) rememberInput();
    });
  }

  function mask(maxDigits,placeholder,format,read) {
    return {format,read,bind:(field,{digitsOnlyPaste=false,formula=false}={})=>bindDigits(field,
      {maxDigits,placeholder:formula ? '=' : placeholder,format,read,digitsOnlyPaste,formula})};
  }
  window.VitrineSlot = Object.freeze({
    format,read,requestLabel,isRequest,hourPlaceholder,isDayMode,readDayRange,formatDayRange,bindDayMode,
    bind:field=>bindDigits(field,{maxDigits,placeholder:hourPlaceholder,format,read,skip:isDayMode})
  });
  window.VitrineCompactInput = Object.freeze({
    date:{...mask(6,'25.10.26',digits=>digits.match(/.{1,2}/g)?.join('.') ?? '',readDate),
      valid:validDate,invalidMessage:'Введите действительную дату в формате ДДММГГ.'},
    documentDate:mask(8,'ДД.ММ.ГГГГ',digits=>[digits.slice(0,2),digits.slice(2,4),digits.slice(4)].filter(Boolean).join('.'),readDocumentDate),
    passportNumber:{read:value=>value,format:formatPassportNumber,bind:bindPassportNumber},
    passportDepartment:mask(6,'000-000',digits=>[digits.slice(0,3),digits.slice(3)].filter(Boolean).join('-'),
      value=>/^(?:[0-9]{1,6}|[0-9]{3}[ -][0-9]{1,3})$/.test(value.trim()) ? digitsOnly(value) : ''),
    driverInn:mask(12,'000000000000',digits=>digits,value=>/^[0-9]{1,12}$/.test(value.trim()) ? value.trim() : ''),
    phone:{format:formatPhone,read:readPhone,bind:bindPhone},
    tripMarginDisplay,
    time:mask(4,'08:00',formatTime,readTime),
    'time-range':mask(8,'08:00–20:00',formatTimeRange,readTimeRange),
    weight:mask(15000,'25 990',formatInteger,readInteger),
    'decimal-weight':{read:readGroupedDecimal,format:formatGroupedDecimal,bind:(field,{formula=false}={})=>{
      bindDecimalMoney(field);
      field.placeholder=formula ? '=' : '25 990,5';
      if (!formula) return;
      field.inputMode='text';
      field.addEventListener('beforeinput',event=>{
        if (event.inputType!=='insertText' || event.data!=='=' || field.value.trimStart().startsWith('=')) return;
        event.preventDefault();
        field.value='=';
        field.dispatchEvent(new Event('input',{bubbles:true}));
      });
    }},
    'cargo-weights':{read:value=>value,format:value=>value,bind:field=>bindDecimalMoney(field,{precision:3})},
    distance:mask(15000,'1 250',formatInteger,readInteger),
    'cargo-value':{read:readGroupedDecimal,format:formatGroupedDecimal,bind:field=>{
      bindDecimalMoney(field);
      field.placeholder='1 000 000,50';
    }},
    'cargo-places':mask(15000,'1 250',formatInteger,readInteger),
    money:{...mask(15000,'25 000',formatInteger,readInteger),
      valid:value=>Number(value)>=1000 && Number(value)<=9999999,
      invalidMessage:'Введите сумму от 1 000 до 9 999 999.'},
    decimalMoney:{bind:bindDecimalMoney},
    percent:{read:readPercent,format:value=>value,bind:bindPercent,
      valid:value=>Number(value.replace(',','.'))>=0 && Number(value.replace(',','.'))<=100,
      invalidMessage:'Введите процент от 0 до 100, до двух знаков после запятой.'}
  });
})();
