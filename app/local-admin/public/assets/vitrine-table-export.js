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

  function worksheet(rows, widths) {
    const content = rows.map((row,index) =>
      '<row r="' + (index + 1) + '">' + row.map(value =>
        typeof value === 'number' ? '<c><v>' + value + '</v></c>' :
          '<c t="inlineStr"><is><t xml:space="preserve">' + xmlText(String(value)) + '</t></is></c>'
      ).join('') + '</row>'
    );
    const sizing = widths.length ? '<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews><cols>'
      + widths.map((width,index) => '<col min="' + (index + 1) + '" max="' + (index + 1) + '" width="' + width + '" customWidth="1"/>').join('') + '</cols>' : '';
    return '<worksheet xmlns="' + spreadsheet + '">' + sizing + '<sheetData>' + content.join('') + '</sheetData></worksheet>';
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

  function workbook(rows, widths) {
    const files = {
      '[Content_Types].xml': '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/></Types>',
      '_rels/.rels': '<Relationships xmlns="' + packageRelationships + '"><Relationship Id="rId1" Type="' + relationships + '/officeDocument" Target="xl/workbook.xml"/></Relationships>',
      'xl/workbook.xml': '<workbook xmlns="' + spreadsheet + '" xmlns:r="' + relationships + '"><sheets><sheet name="Таблица" sheetId="1" r:id="rId1"/></sheets></workbook>',
      'xl/_rels/workbook.xml.rels': '<Relationships xmlns="' + packageRelationships + '"><Relationship Id="rId1" Type="' + relationships + '/worksheet" Target="worksheets/sheet1.xml"/></Relationships>',
      'xl/worksheets/sheet1.xml': worksheet(rows, widths),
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
  window.VitrineTableExport = Object.freeze({download,downloadFile});
  if (!button || !table) return;
  button.addEventListener('click', async () => {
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
