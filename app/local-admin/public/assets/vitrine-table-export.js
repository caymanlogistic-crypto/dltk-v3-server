'use strict';
(window.VitrineViewLifecycle?.register ?? (start => start()))(scope => {
  const fetch = scope?.request ?? window.fetch.bind(window);
  const button = document.querySelector('[data-vitrine-export]');
  const table = document.querySelector('.vitrine-table');

  const mime = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
  const spreadsheet = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
  const relationships = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
  const packageRelationships = 'http://schemas.openxmlformats.org/package/2006/relationships';
  const xmlHeader = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';

  function xmlText(value) {
    return value.replace(/_x[0-9a-fA-F]{4}_/g, match => '_x005F_' + match.slice(1))
      .replace(/[\x00-\x08\x0B\x0C\x0E-\x1F\uFFFE\uFFFF]/gu, '')
      .replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/\r/g,'&#13;');
  }

  const carrierPrintWidths = {
    number:4, E:15, F:12, 'unloading-date':12, G:7, H:15, I:5, J:8, K:24, M:16, O:12, P:18, Y:12, 'idle-overweight':12,
  };
  const carrierPrintStyles = {F:4, 'unloading-date':4, G:5, Y:3, J:8, 'idle-overweight':3};

  function templateCellStyle(print, row, column) {
    if (row === (print.headerRow ?? 0)) return 1;
    if (row === (print.totalRow ?? 2)) return print.totals.includes(column) ? 7 : 6;
    return carrierPrintStyles[print.fields[column]] ?? 2;
  }

  function worksheet(rows, widths, print) {
    const content = rows.map((row,index) =>
      '<row r="' + (index + 1) + '"' + (print && index === (print.headerRow ?? 0) ? ' ht="26" customHeight="1"' : '') + '>'
      + row.map((value, column) => {
        const attrs = print ? ' r="' + excelColumn(column) + (index + 1) + '" s="'
          + templateCellStyle(print, index, column) + '"' : '';
        if (print && index === (print.totalRow??2) && print.totals.includes(column)) {
          const ref = excelColumn(column);
          const firstRow=(print.headerRow??0)+2;
          return '<c' + attrs + '><f>SUM(' + ref + '$'+firstRow+':INDEX(' + ref + ':' + ref + ',ROW()-1))</f><v>'+(print.filled ? value : 0)+'</v></c>';
        }
        if (print?.filled && index>(print.headerRow??0) && index<print.totalRow && print.fields[column]==='idle-overweight') {
          if (value==='') return '<c'+attrs+'><f>IF(COUNT(Доплаты!A'+index+':B'+index+')=0,"",SUM(Доплаты!A'+index+':B'+index+'))</f></c>';
          return '<c'+attrs+'><f>SUM(Доплаты!A'+index+':B'+index+')</f><v>'+value+'</v></c>';
        }
        if (print && !print.filled && index === 1 && print.fields[column] === 'idle-overweight') {
          return '<c' + attrs + '><f>IF(COUNT(INDEX(Доплаты!A:B,ROW(),1),INDEX(Доплаты!A:B,ROW(),2))=0,"",SUM(INDEX(Доплаты!A:B,ROW(),1),INDEX(Доплаты!A:B,ROW(),2)))</f><v>0</v></c>';
        }
        if (print && value === '') return '<c' + attrs + '/>';
        return typeof value === 'number' ? '<c' + attrs + '><v>' + value + '</v></c>' :
          '<c' + attrs + ' t="inlineStr"><is><t xml:space="preserve">' + xmlText(String(value)) + '</t></is></c>';
      }).join('') + '</row>'
    );
    const controls = print ? '<sheetPr><pageSetUpPr fitToPage="1"/></sheetPr>' : '';
    const format = print ? '<sheetFormatPr defaultRowHeight="18"/>' : '';
    const frozenRows=(print?.headerRow ?? 0)+1;
    const sizing = widths.length ? '<sheetViews><sheetView workbookViewId="0"><pane ySplit="'+frozenRows+'" topLeftCell="A'+(frozenRows+1)+'" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
      + format + '<cols>' + widths.map((width,index) => '<col min="' + (index + 1) + '" max="' + (index + 1) + '" width="' + width + '" customWidth="1"/>').join('') + '</cols>' : '';
    const pageSetup = print ? '<pageMargins left="0.3" right="0.3" top="0.45" bottom="0.45" header="0.2" footer="0.2"/>'
      + '<pageSetup paperSize="9" orientation="landscape" fitToWidth="1" fitToHeight="0" blackAndWhite="1"/>' : '';
    const titleMerge=print?.headerRow===1 && widths.length>1 ? '<mergeCells count="1"><mergeCell ref="A1:'+excelColumn(widths.length-1)+'1"/></mergeCells>' : '';
    return '<worksheet xmlns="' + spreadsheet + '">' + controls + sizing + '<sheetData>' + content.join('') + '</sheetData>' + titleMerge + pageSetup + '</worksheet>';
  }

  function printStyles() {
    const font = bold => '<font>' + (bold ? '<b/>' : '') + '<sz val="10"/><color rgb="FF000000"/><name val="IBM Plex Sans"/></font>';
    const line = edge => '<' + edge + ' style="thin"><color rgb="FF595959"/></' + edge + '>';
    const border = '<border>' + ['left','right','top','bottom'].map(line).join('') + '<diagonal/></border>';
    const totalBorder = '<border><left/><right/><top style="medium"><color rgb="FF000000"/></top><bottom/><diagonal/></border>';
    const cell = (fontId, fillId, borderId, numFmtId, horizontal) => '<xf fontId="' + fontId + '" fillId="' + fillId
      + '" borderId="' + borderId + '" numFmtId="' + numFmtId + '" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyNumberFormat="1" applyAlignment="1">'
      + '<alignment vertical="center" horizontal="' + horizontal + '" wrapText="1"/></xf>';
    const formats = [
      cell(0,0,0,0,'left'), cell(1,2,1,0,'center'), cell(0,0,1,0,'left'),
      cell(0,0,1,166,'right'), cell(0,0,1,164,'center'), cell(0,0,1,165,'center'),
      cell(1,0,2,0,'right'), cell(1,0,2,166,'right'), cell(0,0,1,3,'right'),
    ];
    return '<styleSheet xmlns="' + spreadsheet + '"><numFmts count="3">'
      + '<numFmt numFmtId="164" formatCode="dd.mm.yyyy"/><numFmt numFmtId="165" formatCode="hh:mm"/>'
      + '<numFmt numFmtId="166" formatCode="#,##0.00"/></numFmts>'
      + '<fonts count="2">' + font(false) + font(true) + '</fonts>'
      + '<fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill>'
      + '<fill><patternFill patternType="solid"><fgColor rgb="FFE6E6E6"/><bgColor indexed="64"/></patternFill></fill></fills>'
      + '<borders count="3"><border><left/><right/><top/><bottom/><diagonal/></border>' + border + totalBorder + '</borders>'
      + '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
      + '<cellXfs count="' + formats.length + '">' + formats.join('') + '</cellXfs>'
      + '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>';
  }

  const crcTable = Array.from({length:256}, (_,index) => {
    let crc = index;
    for (let bit = 0; bit < 8; bit++) crc = (crc >>> 1) ^ (crc & 1 ? 0xEDB88320 : 0);
    return crc;
  });
  function checksum(bytes) {
    let crc = 0xFFFFFFFF;
    for (const byte of bytes) crc = (crc >>> 8) ^ crcTable[(crc ^ byte) & 255];
    return (crc ^ 0xFFFFFFFF) >>> 0;
  }

  function workbook(rows, widths, print) {
    const stylesType = print ? '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>' : '';
    const stylesLink = print ? '<Relationship Id="rId2" Type="' + relationships + '/styles" Target="styles.xml"/>' : '';
    const sheetName = print ? 'Реестр' : 'Таблица';
    const printTitles = print ? '<definedNames><definedName name="_xlnm.Print_Titles" localSheetId="0">Реестр!$1:$'+((print.headerRow??0)+1)+'</definedName></definedNames>' : '';
    const extras = print?.fields.includes('idle-overweight');
    const extrasType = extras ? '<Override PartName="/xl/worksheets/sheet2.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>' : '';
    const extrasLink = extras ? '<Relationship Id="rId3" Type="' + relationships + '/worksheet" Target="worksheets/sheet2.xml"/>' : '';
    const extrasSheet = extras ? '<sheet name="Доплаты" sheetId="2" r:id="rId3"/>' : '';
    const files = {
      '[Content_Types].xml': '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>' + stylesType + extrasType + '</Types>',
      '_rels/.rels': '<Relationships xmlns="' + packageRelationships + '"><Relationship Id="rId1" Type="' + relationships + '/officeDocument" Target="xl/workbook.xml"/></Relationships>',
      'xl/workbook.xml': '<workbook xmlns="' + spreadsheet + '" xmlns:r="' + relationships + '"><sheets><sheet name="' + sheetName + '" sheetId="1" r:id="rId1"/>' + extrasSheet + '</sheets>' + printTitles + '</workbook>',
      'xl/_rels/workbook.xml.rels': '<Relationships xmlns="' + packageRelationships + '"><Relationship Id="rId1" Type="' + relationships + '/worksheet" Target="worksheets/sheet1.xml"/>' + stylesLink + extrasLink + '</Relationships>',
      'xl/worksheets/sheet1.xml': worksheet(rows, widths, print),
      ...(print ? {'xl/styles.xml': printStyles()} : {}),
      ...(extras ? {'xl/worksheets/sheet2.xml': worksheet([['Простой, ₽','Перевес, ₽'],...(print.charges??[['','']])], [20,20],
        {fields:['Y','Y'],totals:[],filled:print.filled,totalRow:-1})} : {}),
    };
    // XLSX is an Open Packaging Convention ZIP. Store the XML parts without compression.
    const encoder = new TextEncoder(), parts = [], directory = [];
    let offset = 0, directorySize = 0;
    for (const [path, xml] of Object.entries(files)) {
      const name = encoder.encode(path), data = encoder.encode(xmlHeader + xml), crc = checksum(data);
      const local = new DataView(new ArrayBuffer(30)), record = new DataView(new ArrayBuffer(46));
      local.setUint32(0,0x04034B50,true);
      local.setUint16(4,20,true);
      local.setUint16(12,33,true); // DOS date: 1980-01-01
      local.setUint32(14,crc,true);
      local.setUint32(18,data.length,true);
      local.setUint32(22,data.length,true);
      local.setUint16(26,name.length,true);
      record.setUint32(0,0x02014B50,true);
      record.setUint16(4,20,true);
      new Uint8Array(record.buffer,6,26).set(new Uint8Array(local.buffer,4,26));
      record.setUint32(42,offset,true);
      parts.push(local.buffer,name,data);
      directory.push(record.buffer,name);
      offset += local.byteLength + name.length + data.length;
      directorySize += record.byteLength + name.length;
    }
    const end = new DataView(new ArrayBuffer(22)), count = Object.keys(files).length;
    end.setUint32(0,0x06054B50,true);
    end.setUint16(8,count,true);
    end.setUint16(10,count,true);
    end.setUint32(12,directorySize,true);
    end.setUint32(16,offset,true);
    return new Blob([...parts,...directory,end.buffer],{type:mime});
  }

  function downloadBlob(blob, name) {
    const link = document.createElement('a');
    const filename = name.replace(/[\\/:*?"<>|]/g,'-');
    const url = URL.createObjectURL(blob);
    link.href = url;
    link.download = filename + '.xlsx';
    document.body.append(link);
    link.click();
    link.remove();
    setTimeout(() => URL.revokeObjectURL(url), 60_000);
  }
  function download(rows,name,widths=[]) {
    downloadBlob(workbook(rows,widths),name);
  }
  async function downloadFile(url,name) {
    const response = await fetch(url);
    if (!response.ok) {
      const result = await response.json().catch(() => null);
      throw new Error(result?.error?.message || 'Не удалось скачать Excel.');
    }
    downloadBlob(await response.blob(),name);
  }
  function excelColumn(index) {
    let name = '';
    for (let number = index + 1; number > 0; number = Math.floor((number - 1) / 26)) {
      name = String.fromCharCode(65 + (number - 1) % 26) + name;
    }
    return name;
  }

  async function downloadCarrierRegisterTemplate(url, name) {
    const response = await fetch(url);
    const result = await response.json().catch(() => null);
    if (!response.ok || !Array.isArray(result?.columns)) {
      throw new Error(result?.error?.message || 'Не удалось скачать шаблон реестра.');
    }
    const headings = result.columns.map(column => column.label);
    const values = result.columns.map(column => column.field === 'number' ? 1 : '');
    const rows = [headings, values];
    const fields = result.columns.map(column => column.field);
    const widths = headings.map((heading, index) => carrierPrintWidths[fields[index]]
      ?? Math.min(22, Math.max(10, Math.ceil(heading.length / 2) + 3)));
    const totals = fields.flatMap((field,index) => field === 'Y' || field === 'idle-overweight' ? [index] : []);
    if (totals.length) {
      const row = Array(values.length).fill('');
      const label = fields.findLastIndex((field,index)=>index<totals[0] && !totals.includes(index));
      const target = label>=0 ? label : fields.findIndex((field,index)=>!totals.includes(index));
      if (target>=0) row[target] = 'Итого';
      rows.push(row);
    }
    downloadBlob(workbook(rows, widths, {fields,totals}), name);
  }

  function downloadFilledCarrierRegister(register) {
    const {columns,trips}=register.snapshot;
    downloadTripRegistry(columns,trips,register.number+' '+register.carrier,
      register.number+' · '+register.carrier+' · '+register.from+' – '+register.to);
  }

  function downloadTripRegistry(columns,trips,name,title) {
    const fields=columns.map(column=>column.field);
    const rows=[
      [title],
      columns.map(column=>column.label),
      ...trips.map((trip,index)=>fields.map(field=>{
        if (field==='number') return index+1;
        if (field==='Y' && trip.rate!=null) return trip.rate/100;
        if (field==='idle-overweight') return trip.idle==null ? '' : (trip.idle+trip.overweight)/100;
        if (field==='F') return trip.date.split('-').reverse().join('.');
        return trip.values[field]??'';
      })),
    ];
    const widths=columns.map(column=>carrierPrintWidths[column.field]??Math.min(24,Math.max(10,column.label.length)));
    const totals=[];
    const total=fields.map((field,i)=>{
      if (field==='Y' || field==='idle-overweight') {
        totals.push(i);
        return trips.reduce((sum,trip)=>sum+(field==='Y' ? (trip.rate??0) : (trip.idle??0)+(trip.overweight??0)),0)/100;
      }
      return '';
    });
    const label=fields.findIndex(field=>field!=='Y' && field!=='idle-overweight');
    if (label>=0) total[label]='Итого';
    rows.push(total);
    downloadBlob(workbook(rows,widths,{fields,totals,headerRow:1,totalRow:rows.length-1,filled:true,
      charges:trips.map(trip=>trip.idle==null ? ['',''] : [trip.idle/100,trip.overweight/100])}),name);
  }

  window.VitrineTableExport = Object.freeze({download,downloadFile,downloadFilledCarrierRegister,downloadTripRegistry});
  if (!button || (!table && !button.dataset.carrierRegisterTemplate)) return;
  button.addEventListener('click', async () => {
    if (button.dataset.carrierRegisterTemplate) {
      button.disabled = true;
      try {
        const url = new URL(button.dataset.carrierRegisterTemplate, location.href);
        if (button.hasAttribute('data-carrier-register-visible')) {
          const visible = [...table.querySelectorAll('thead th[data-column]:not([hidden],[data-no-export])')];
          url.searchParams.set('visible', visible.map(column => column.dataset.column).join(','));
        }
        await downloadCarrierRegisterTemplate(url, button.dataset.vitrineExport);
      } catch (error) {
        window.PlanexNotifications.show({tone:'danger',message:error.message || 'Не удалось скачать Excel.'});
      } finally {
        button.disabled = false;
      }
      return;
    }
    const directory = document.body.hasAttribute('data-vitrine-catalog');
    const canExport = column => !column.hasAttribute('data-no-export');
    const columns = Array.from(table.querySelectorAll('thead th[data-column]:not([hidden])'))
      .filter(column => directory || canExport(column));
    const exportColumns = columns.filter(canExport).map(column => column.dataset.column);
    const heading = ['Строка', ...columns.map(column => column.querySelector('.vitrine-column-label').textContent.trim())];
    button.disabled = true;
    try {
      const rows = await window.VitrineRows.exportRows(exportColumns);
      const exportPositions = new Map(exportColumns.map((column,index) => [column,index + 1]));
      const sheetRows = exportColumns.length === columns.length ? rows : rows.map(row =>
        [row[0],...columns.map(column => row[exportPositions.get(column.dataset.column)] ?? '')]);
      download([heading,...sheetRows],button.dataset.vitrineExport);
    } catch (error) {
      window.PlanexNotifications.show({tone:'danger',message:error.message || 'Не удалось скачать Excel.'});
    } finally {
      button.disabled = false;
    }
  });
}, ['VitrineTableExport']);
