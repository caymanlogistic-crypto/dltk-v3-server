"""Extract a DLTK tariff workbook and import the resulting version into private MySQL."""

import argparse
from datetime import date
import hashlib
import json
from pathlib import Path
import re


PREFIX = 'terminal_tariff_offer_'
DATE_SUFFIX = re.compile(r'\s+с\s+(\d{1,2})\.(\d{1,2})(?:\.(\d{4}))?\s*$', re.I)
MODE_SUFFIX = re.compile(r'(?:\s*\((ВТТ|ГТД)\)|\s+(ВТТ|ГТД))$', re.I)


def text(value):
    return ' '.join(str(value).split()) if value is not None else ''


def normalize(value):
    return text(value).casefold().replace('ё', 'е')


def size_of(value):
    match = re.search(r'(?<!\d)(20|40|45)(?!\d)', text(value))
    return int(match[1]) if match else None


def tariff_status(value):
    if isinstance(value, (int, float)) and not isinstance(value, bool):
        return 'price', value
    raw = normalize(value)
    if raw in ('-', '—', '–'):
        return 'dash', None
    if raw in ('да', 'нет'):
        return ('available' if raw == 'да' else 'unavailable'), None
    if 'без изменения ставки' in raw:
        return 'same', None
    if 'свободно' in raw:
        return 'free_period', None
    if 'по согласованию' in raw:
        return 'approval', None
    if 'запрос' in raw:
        return 'request', None
    if '?' in raw:
        return 'uncertain', None
    match = re.fullmatch(r'(\d+(?:[.,]\d+)?)\s+(?:порожний|груж[её]ный|р\s*/\s*сутки|руб\.?\s*/\s*сутки)', raw)
    return ('price', float(match[1].replace(',', '.'))) if match else ('condition', None)


def levels(label, pattern):
    if not re.search(pattern, label, re.I):
        return None, None
    numbers = [int(number) for number in re.findall(r'\d+', label)]
    if not numbers:
        return None, None
    return numbers[0], None if 'далее' in label.lower() else numbers[-1]


def record(sheet, comments, row, column, service, unit='', size=None, container_type='',
           section='', stage='', mode='', shipment='', cargo='', condition='', kind='rate'):
    cell = sheet.cell(row, column)
    raw = cell.value
    if raw is None or text(raw) == '':
        formula = comments[cell.coordinate]
        if formula.data_type == 'f':
            raise ValueError(f'Formula without saved value: {sheet.title}!{cell.coordinate}')
        return None
    status, amount = tariff_status(raw)
    if kind == 'norm':
        status = 'norm' if status == 'price' else status
    raw_note = comments[cell.coordinate].comment
    note = raw_note.text if raw_note else ''
    if raw_note and note.startswith(raw_note.author + ':'):
        note = note.split('\n', 1)[-1]
    day_from, day_to = levels(condition.split(' · ', 1)[0], r'д(ень|ня|ней)|сут')
    percent_from, percent_to = levels(condition, '%')
    weight = re.search(r'до\s+(\d+(?:[,.]\d+)?)\s*тонн', condition, re.I)
    power = False if 'без подключения' in normalize(condition) else True if 'с подключением' in normalize(condition) else None
    return dict(service=service, unit=unit, size=size, containerType=container_type, section=section,
                stage=stage, mode=mode, shipment=shipment, cargo=cargo, condition=condition,
                dayFrom=day_from, dayTo=day_to, percentFrom=percent_from, percentTo=percent_to,
                weightMaxTons=float(weight[1].replace(',', '.')) if weight else None, powerConnected=power,
                kind=kind, status=status, amount=amount if kind == 'rate' else None,
                freeDays=amount if kind == 'norm' else None, raw=raw, note=text(note), cell=cell.coordinate)


def group(sheet, label, default_date, rows):
    match = DATE_SUFFIX.search(label)
    start = date(int(match[3] or default_date.year), int(match[2]), int(match[1])) if match else default_date
    label = label[:match.start()] if match else label
    return dict(sheet=sheet, label=label, key=sheet + ':' + normalize(label),
                effectiveFrom=start.isoformat(), rows=rows)


def main_or_hazard(sheet, comments, default_date, danger):
    header, sizes, end = (6, 7, 32) if danger else (1, 2, 43)
    processing = range(8, 12) if danger else range(3, 7)
    before_norm, before_end, after_norm, after_end = (13, 30, 32, 47) if danger else (8, 25, 27, 46)
    extra_start, extra_end = (49, 50) if danger else (52, 59)
    items = []
    label, rows = '', []
    for column in range(3, end + 1):
        heading = text(sheet.cell(header, column).value)
        if heading:
            if label:
                items.append(group(sheet.title, label, default_date, rows))
            label, rows = heading, []
        if not label:
            raise ValueError(f'Missing terminal heading in {sheet.title}')
        mode_hint = MODE_SUFFIX.search(label)
        hint = (mode_hint[1] or mode_hint[2]).upper() if mode_hint else ''
        size = size_of(sheet.cell(sizes, column).value)
        for row in [*processing, before_norm, *range(before_norm + 2, before_end + 1),
                    after_norm, *range(after_norm + 2, after_end + 1),
                    *([] if danger else range(48, 51)), *range(extra_start, extra_end + 1)]:
            label_service = text(sheet.cell(row, 1).value)
            unit = text(sheet.cell(row, 2).value)
            match = re.search(r'\b(ВТТ|ГТД)\b', label_service)
            mode = match[1] if match else hint
            shipment = 'Повагонная' if 'повагон' in label_service else ('Контейнерный поезд' if 'поезд' in label_service else '')
            cargo = 'Опасный груз' if danger else ('Гружёный' if row in processing else '')
            stage = condition = ''
            kind = 'rate'
            if before_norm <= row <= before_end or after_norm <= row <= after_end:
                stage = 'До окончания ТО' if row <= before_end else 'После окончания ТО'
                mode = 'ВТТ' if row <= before_end else 'ГТД'
                if row in (before_norm, after_norm):
                    label_service = 'Нормативный срок хранения'
                    kind = 'norm'
                else:
                    condition = label_service
                    label_service = 'Хранение контейнера'
                unit = 'сутки'
            elif not danger and 48 <= row <= 50:
                label_service, _, condition = label_service.partition(' - ')
            section = ('Обработка' if row in processing else 'Хранение' if stage else
                       'Досмотр' if not danger and 48 <= row <= 50 else 'Дополнительные услуги')
            entry = record(sheet, comments, row, column, label_service, unit, size, section=section,
                           stage=stage, mode=mode, shipment=shipment, cargo=cargo, condition=condition, kind=kind)
            if entry:
                rows.append(entry)
    items.append(group(sheet.title, label, default_date, rows))
    return items


def dry_terminals(sheet, comments, default_date):
    items, label, rows = [], '', []
    for column in range(3, 23):
        heading = text(sheet.cell(7, column).value)
        if heading:
            if label:
                items.append(group(sheet.title, label, default_date, rows))
            label, rows = heading, []
        size = size_of(sheet.cell(8, column).value)
        for row in (10, 11, 12, 14, 15, 16, *range(18, 26)):
            service = text(sheet.cell(row, 1).value)
            unit = text(sheet.cell(row, 2).value)
            cargo = 'Гружёный' if row < 13 else ('Порожний' if row < 17 else '')
            kind = 'norm' if row in (10, 14) else 'rate'
            condition = ''
            if row <= 12:
                condition = text(sheet.cell(9, column).value or (sheet['Q9'].value if column == 18 else ''))
            if row in (11, 15):
                condition = ' · '.join(filter(None, (service, condition)))
                service = 'Хранение контейнера'
            raw = text(sheet.cell(row, column).value)
            if 'порожн' in normalize(raw):
                cargo = 'Порожний'
            entry = record(sheet, comments, row, column, service, unit, size, section='Хранение' if row < 17 else 'Дополнительные услуги',
                           cargo=cargo, condition=condition, kind=kind)
            if entry:
                rows.append(entry)
    items.append(group(sheet.title, label, default_date, rows))
    return items


def module_rates(sheet, comments, default_date):
    rows = []
    for row in range(7, 17):
        service = text(sheet.cell(row, 2).value)
        for column, size, container_type in ((3, 20, '20DC / 20HC'), (4, 40, '40HC / 40PW / 40DC')):
            condition = ''
            if row in (15, 16):
                condition, service_label = service, 'Хранение порожних платформ'
            else:
                service_label = service
            if row == 14:
                condition = text(sheet.cell(row, column).value)
            energy = 'С подключением к питанию' if row == 9 else ('Без подключения к питанию' if row == 10 else '')
            condition = ' · '.join(filter(None,(condition, energy)))
            entry = record(sheet, comments, row, column, service_label,
                           'сутки' if row in (9, 10, 13, 14, 15, 16) else '', size, container_type,
                           section='Контейнеры и оборудование', condition=condition)
            if entry:
                rows.append(entry)
    for row in (21, 23, 24, 25, *range(27, 36), *range(37, 45)):
        service = text(sheet.cell(row if row != 31 else 30, 2).value)
        unit = text(sheet.cell(row, 3).value)
        condition = text(sheet['B22'].value) if row == 21 else ('До 5 дней' if 37 <= row <= 41 else '')
        if 37 <= row <= 41:
            service = 'Хранение на СВХ · ' + service.lstrip('- ')
        entry = record(sheet, comments, row, 4, service, unit, size_of(service + ' ' + unit),
                       section='СВХ' if row >= 27 else 'Дополнительные услуги', condition=condition)
        if entry:
            rows.append(entry)
    return group(sheet.title, 'Модуль · Трансстройфинанс', default_date, rows)


def collect(file, default_date, previous):
    from openpyxl import load_workbook

    cached = load_workbook(file, data_only=True)
    original = load_workbook(file, data_only=False)
    groups = main_or_hazard(cached['Терминалы'], original['Терминалы'], default_date, False)
    notes = [{'sheet':'Терминалы','cell':'A61','text':text(cached['Терминалы']['A61'].value)}]
    if previous:
        groups = [item for item in groups if normalize(item['label']) in ('ховрино','селятино')]
    else:
        groups.extend(dry_terminals(cached['ТЛЦ сухие'], original['ТЛЦ сухие'], default_date))
        groups.append(module_rates(cached['Модуль'], original['Модуль'], default_date))
        groups.extend(main_or_hazard(cached['ОПАСКА'], original['ОПАСКА'], default_date, True))
        notes.extend({'sheet':'ОПАСКА','cell':address,'text':text(cached['ОПАСКА'][address].value)}
                     for address in ('A5','AH6','AH7','AH8','AH9') if cached['ОПАСКА'][address].value)
        if cached['НДС']['B4'].value is None:
            raise ValueError('Missing VAT factor in НДС!B4')
    factor = cached['НДС']['B4'].value if 'НДС' in cached else 1.22
    return dict(version=1, file=file.name, hash=hashlib.sha256(file.read_bytes()).hexdigest(),
                effectiveFrom=default_date.isoformat(), currency='RUB', vat=round((factor-1)*100, 4),
                vatIncluded=True, groups=groups, notes=notes)


def matrix_storage(section, service, kind):
    heading = normalize(section)
    if any(marker in heading for marker in ('до окончания то', 'до окончания таможенного оформления', 'до завершения')):
        stage = 'before_clearance'
    elif any(marker in heading for marker in ('после окончания то', 'после окончания таможенного оформления',
                                             'после завершения')):
        stage = 'after_clearance'
    else:
        return None
    if kind == 'norm':
        return dict(stage=stage, kind='free_days')
    start, end = levels(service, r'д(ень|ня|ней)|сут')
    if start is None or start < 1 or end is not None and end < start:
        raise ValueError(f'Invalid storage tariff days: {service}')
    return dict(stage=stage, kind='daily_rate', dayFrom=start, dayTo=end)


def collect_matrix(file, default_date):
    """Read a complete tariff matrix with terminal, customs mode and size headings."""
    from openpyxl import load_workbook
    from base64 import b64encode

    book = load_workbook(file, data_only=True)
    if book.sheetnames != ['Терминалы']:
        raise ValueError('Expected a single Терминалы worksheet')
    sheet = book.active
    original = load_workbook(file).active
    if normalize(sheet['A1'].value) != 'вид услуги' or normalize(sheet['A4'].value) != 'тип контейнера':
        raise ValueError('Unrecognized terminal matrix header')

    columns = {}
    layout_columns = {}
    groups = {}
    terminal = mode = ''
    for column in range(3, sheet.max_column + 1):
        title = text(sheet.cell(1, column).value)
        if title:
            terminal, mode = title, ''
        mode_title = text(sheet.cell(3, column).value).upper()
        if mode_title:
            if mode_title not in ('ГТД', 'ВТТ'):
                raise ValueError(f'Unknown customs mode in {sheet.cell(3, column).coordinate}')
            mode = mode_title
        size = size_of(sheet.cell(4, column).value)
        if not size and not title and not mode_title:
            continue
        if not terminal or not size:
            raise ValueError(f'Missing terminal or container size in {sheet.cell(4, column).coordinate}')
        label = f'{terminal} ({mode})' if mode else terminal
        group_columns = groups.setdefault(label, {})
        if size in group_columns:
            raise ValueError(f'Duplicate container size in {label}: {size}')
        group_columns[size] = column
        columns[column] = (label, size)
        suffix = MODE_SUFFIX.search(label)
        customs_mode = (suffix[1] or suffix[2]).upper() if suffix else 'Общий'
        layout_columns[column] = dict(label=label, size=size, mode=customs_mode)

    rows_by_group = {label: [] for label in groups}
    notes = []
    services = {}
    section = ''
    for index in range(5, sheet.max_row + 1):
        service = text(sheet.cell(index, 1).value)
        unit = text(sheet.cell(index, 2).value)
        filled = {col: sheet.cell(index, col).value for col in columns
                  if sheet.cell(index, col).value is not None or original.cell(index, col).data_type == 'f'}
        if not service:
            if filled:
                raise ValueError(f'Rates without a service in row {index}')
            continue
        if not filled:
            if service.startswith('*'):
                notes.append(dict(sheet=sheet.title, cell=f'A{index}', text=service))
            else:
                section = service
            continue
        if (normalize(service) == 'проведение таможенного досмотра'
                and all(type(value) is int and value == columns[col][1] for col, value in filled.items())):
            section = service
            continue
        kind = 'norm' if normalize(service) == 'срок хранения' else 'rate'
        storage = matrix_storage(section, service, kind)
        services[index] = dict(service=service, unit=unit, sourceSection=section, storage=storage)
        for column in filled:
            label, size = columns[column]
            item = record(sheet, original, index, column, service, unit, size, kind=kind)
            if item:
                item['sourceSection'] = section
                if storage:
                    item['storage'] = storage
                rows_by_group[label].append(item)
    if not columns or not any(rows_by_group.values()):
        raise ValueError('Terminal matrix contains no tariff entries')
    workbook_bytes = file.read_bytes()
    structure = {}
    for row in range(1, sheet.max_row + 1):
        for column in range(1, max(columns) + 1):
            if row in services and column in columns:
                continue
            value = text(sheet.cell(row, column).value)
            if value:
                structure.setdefault(row, {})[column] = value
    return dict(version=1, complete=True, file=file.name, hash=hashlib.sha256(workbook_bytes).hexdigest(),
                effectiveFrom=default_date.isoformat(), currency='RUB',
                groups=[group(sheet.title, label, default_date, rows_by_group[label]) for label in groups],
                notes=notes, matrix=dict(columns=layout_columns, services=services, structure=structure,
                                         workbook=b64encode(workbook_bytes).decode('ascii')))


def write_offer(data, mysql_config, port, database):
    import pymysql

    terminal_matches = {
        'силикатная': 'силикатная ппжт', 'люберцы': 'тлц люберцы',
        'тлк чехов': 'тлц чехов', 'кт усады': 'усады',
        'орехво-зуево': 'орехово-зуево',
    }
    if data.get('complete'):
        terminal_matches['раменское'] = 'транс бизнес раменское'
    key = PREFIX + data['hash']
    with pymysql.connect(read_default_file=str(mysql_config), host='127.0.0.1', port=port,
                         database=database, charset='utf8mb4') as db, db.cursor() as cursor:
        cursor.execute('SELECT @@port, @@datadir, DATABASE()')
        actual_port, directory, actual_db = cursor.fetchone()
        if actual_port != port or actual_db != database or Path(directory).resolve() != mysql_config.parent / 'mysql':
            raise RuntimeError('Import target does not match the private local MySQL instance')
        cursor.execute("SELECT `value` FROM workspace_meta WHERE `key`='marker' FOR UPDATE")
        if cursor.fetchone() is None:
            raise RuntimeError('Missing workspace marker')
        cursor.execute('SELECT c.id,e.id,e.name FROM catalogs c JOIN catalog_entries e ON e.catalog_id=c.id WHERE c.kind=%s AND e.active=1', ('terminals-main',))
        terminals = cursor.fetchall()
        if len({item[0] for item in terminals}) != 1:
            raise RuntimeError('Target catalog not found')
        by_name = {}
        for _, entry_id, name in terminals:
            by_name.setdefault(normalize(name), []).append(entry_id)
        data['catalogId'] = terminals[0][0]
        for item in data['groups']:
            label = normalize(MODE_SUFFIX.sub('', item['label']))
            candidates = by_name.get(terminal_matches.get(label, label), [])
            if len(candidates) > 1:
                raise RuntimeError(f'Ambiguous target terminal for tariff group: {item["label"]}')
            item['terminalId'] = candidates[0] if candidates else None
        cursor.execute('SELECT `value` FROM workspace_meta WHERE `key`=%s',(key,))
        existing = cursor.fetchone()
        if existing:
            old = json.loads(existing[0])
            if data.get('matrix') and not old.get('matrix') and old.get('complete'):
                plain_groups = [
                    {**group, 'rows': [{k: v for k, v in row.items() if k != 'storage'} for row in group['rows']]}
                    for group in data['groups']
                ]
                if old['effectiveFrom'] != data['effectiveFrom'] or old['groups'] != plain_groups:
                    raise RuntimeError('Saved matrix differs from source prices or terminal mappings')
                old.update(groups=data['groups'], matrix=data['matrix'])
                cursor.execute('UPDATE workspace_meta SET `value`=%s WHERE `key`=%s',
                               (json.dumps(old,ensure_ascii=False,allow_nan=False),key))
                db.commit()
                print('Added matrix template and storage intervals to the saved edition')
                return
            if (old.get('effectiveFrom') != data['effectiveFrom'] or old.get('groups') != data['groups']
                    or bool(old.get('complete')) != bool(data.get('complete'))):
                raise RuntimeError('Workbook already imported with a different interpretation')
            print('Already imported')
            return
        cursor.execute('SELECT COALESCE(MAX(JSON_EXTRACT(`value`,\'$.sequence\')+0),0) FROM workspace_meta WHERE LEFT(`key`,%s)=%s',
                       (len(PREFIX),PREFIX))
        data['sequence'] = int(cursor.fetchone()[0]) + 1
        counts = {'groups':len(data['groups']),'rows':sum(len(item['rows']) for item in data['groups']),
                  'matched':sum(item['terminalId'] is not None for item in data['groups'])}
        cursor.execute('''INSERT INTO change_history
            (actor_name,column_label,after_value,action,category,operation_id)
            VALUES(%s,%s,%s,'import','catalog',%s)''',
            ('Импорт тарифов (локально)','Тарифы терминалов',json.dumps({**counts,'file':data['file'],
             'effectiveFrom':data['effectiveFrom'],'complete':bool(data.get('complete'))},ensure_ascii=False),data['hash']))
        if data.get('complete'):
            data['auditVersion'] = cursor.lastrowid
        cursor.execute('INSERT INTO workspace_meta(`key`,`value`) VALUES(%s,%s)',(key,json.dumps(data,ensure_ascii=False,allow_nan=False)))
        db.commit()
        print(json.dumps(counts))


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    modes = parser.add_subparsers(dest='action',required=True)
    extract = modes.add_parser('extract')
    extract.add_argument('workbook',type=Path)
    extract.add_argument('output',type=Path)
    extract.add_argument('--from-date',type=date.fromisoformat,required=True)
    layout = extract.add_mutually_exclusive_group()
    layout.add_argument('--previous-hovrino-selyatino',action='store_true')
    layout.add_argument('--complete-matrix',action='store_true')
    store = modes.add_parser('store')
    store.add_argument('data',type=Path)
    store.add_argument('--config',type=Path,required=True)
    store.add_argument('--port',type=int,required=True)
    store.add_argument('--database',required=True)
    args = parser.parse_args()
    if args.action == 'extract':
        data = (collect_matrix(args.workbook,args.from_date) if args.complete_matrix
                else collect(args.workbook,args.from_date,args.previous_hovrino_selyatino))
        args.output.write_text(json.dumps(data,ensure_ascii=False,allow_nan=False),encoding='utf-8')
        print(json.dumps({'groups':len(data['groups']),'rows':sum(len(item['rows']) for item in data['groups'])}))
    else:
        write_offer(json.loads(args.data.read_text(encoding='utf-8')),args.config.resolve(),args.port,args.database)


if __name__ == '__main__':
    main()
