"""HTTP integration checks for the isolated document-bot copy.

Run against the loopback stand and its private dltk_v3_document_bot schema.
The stand keeps synthetic rows and audit events for acceptance.
"""
from __future__ import annotations

import argparse
import hashlib
from http.cookiejar import CookieJar
import json
from pathlib import Path
import re
from urllib.error import HTTPError
from urllib.request import HTTPCookieProcessor, ProxyHandler, Request, build_opener
import uuid

import pymysql


LOOKUP = '/api/integrations/vyvoz-documents/lookup'
MARKS = '/api/integrations/vyvoz-documents/marks'
DATABASE = 'dltk_v3_document_bot'


def request(opener, base, path, body=None, headers=None, status=200):
    headers = dict(headers or {})
    if body is not None:
        headers['Content-Type'] = 'application/json'
    payload = None if body is None else json.dumps(body, ensure_ascii=False).encode()
    try:
        response = opener.open(Request(base + path, payload, headers), timeout=15)
    except HTTPError as error:
        response = error
    with response:
        raw = response.read().decode()
        assert response.code == status, (path, response.code, raw)
    return json.loads(raw) if raw.startswith('{') else raw


def run(copy, http_port, db_port):
    base = f'http://127.0.0.1:{http_port}'
    bot = build_opener(ProxyHandler({}))
    human = build_opener(ProxyHandler({}), HTTPCookieProcessor(CookieJar()))
    key = (copy / 'client-key.private.txt').read_text(encoding='ascii').strip()
    headers = {'X-DLTK-Document-Bot-Key': key}
    with pymysql.connect(read_default_file=str(copy / 'db-admin.cnf'), host='127.0.0.1',
                         port=db_port, database=DATABASE, charset='utf8mb4', autocommit=True) as db, db.cursor() as sql:
        sql.execute('SELECT DATABASE(),@@port,@@datadir')
        schema, port, data = sql.fetchone()
        assert (schema, port, Path(data).resolve()) == (DATABASE, db_port, copy / 'mysql')
        sql.execute("SELECT id FROM table_definitions WHERE slug='vyvoz'")
        table = sql.fetchone()[0]
        sql.execute('SELECT MAX(row_num)+1 FROM records WHERE table_id=%s', (table,))
        next_row = sql.fetchone()[0]
        run_id = uuid.uuid4().hex
        container = f'ZZZU{int(run_id[:8], 16) % 10_000_000:07d}'
        lookup = {'container': container.lower()[:4] + ' - ' + container[4:]}

        def seed(status, day='04.12.26', archived=False, **extra):
            nonlocal next_row
            values = json.dumps({'A': status, 'H': container, 'F': day, 'D': 'Тестовый релиз',
                                 'O': 'Тестовый автомобиль', 'P': 'Тестовый водитель', **extra},
                                ensure_ascii=False)
            sql.execute('INSERT INTO records(table_id,row_num,values_json,baseline_json,archived)'
                        ' VALUES(%s,%s,%s,%s,%s)', (table, next_row, values, values, archived))
            trip = sql.lastrowid
            next_row += 1
            return trip

        first = seed('Сдан', AO='ручная отметка')
        second = seed('', day='05.12.26')
        legacy = seed('Сдан', AP='да', AR='08.12.2026')
        statuses = {seed(status): status for status in ('в пути', 'сдал', 'выгрузили', 'загружен',
                                                        'Выгружают', 'Срыв', 'Отмена')}
        grey = seed('Выгружают', tripManualGrey=True)
        archived = seed('Срыв', archived=True, tripManualGrey=True, AO='ручная отметка')
        deleted = [seed('в пути', archived=True), seed('в пути')]
        for trip in deleted:
            sql.execute("INSERT INTO workspace_meta (`key`,value) VALUES(%s,'true')",
                        (f'directory_deleted_record_{trip}',))
        request(bot, base, LOOKUP, lookup, status=401)
        request(bot, base, LOOKUP, lookup, {'X-DLTK-Document-Bot-Key': '0' * 64}, status=401)
        request(bot, base, '/api/workspace/bootstrap', headers=headers, status=401)

        def find():
            candidates = request(bot, base, LOOKUP, lookup, headers)['candidates']
            return {row['tripId']: row for row in candidates}

        def mark(trip, marks, selection=None):
            return {'container': container, 'tripId': trip, 'selection': selection or find()[trip]['selection'],
                    'requestId': str(uuid.uuid4()), 'marks': marks}

        candidates = find()
        assert set(candidates) == {first, second, legacy, grey, archived, *statuses}
        assert all(row['canMark'] is True for row in candidates.values())
        assert (candidates[first]['grey'], candidates[first]['archived']) == (False, False)
        assert (candidates[grey]['grey'], candidates[grey]['archived']) == (True, False)
        assert (candidates[archived]['grey'], candidates[archived]['archived']) == (True, True)
        for trip, status in statuses.items():
            assert candidates[trip]['status'].casefold() == status.casefold()
        assert candidates[second]['date'] == '2026-12-05'
        assert candidates[first]['release'] == 'Тестовый релиз'
        assert candidates[first]['driver'] == 'Тестовый водитель'
        assert candidates[first]['vehicle'] == 'Тестовый автомобиль'
        assert request(bot, base, LOOKUP, {'container': 'ZZZX0000000'}, headers)['candidates'] == []
        legacy_body = mark(legacy, {'AP': 'да', 'AR': '2026-12-08'}, candidates[legacy]['selection'])
        legacy_payload = json.dumps([container, legacy, legacy_body['selection'], {'AP': 'да', 'AR': '08.12.2026'}],
                                    ensure_ascii=False, separators=(',', ':'))
        legacy_receipt = {'tripId': legacy, 'marks': {'AP': 'saved', 'AR': 'saved'}}
        receipt = {'payload': hashlib.sha256(legacy_payload.encode()).hexdigest(), 'result': legacy_receipt}
        sql.execute("INSERT INTO request_deduplication (user_id,request_id,result) "
                    "SELECT id,%s,%s FROM users WHERE login='integration-vyvoz-documents'",
                    ('vyvoz-document-bot:' + legacy_body['requestId'], json.dumps(receipt)))
        assert request(bot, base, MARKS, legacy_body, headers) == legacy_receipt
        assert request(bot, base, MARKS, mark(legacy, {'AP': '2026-12-07'}), headers)['marks'] == {'AP': 'protected'}
        for trip in deleted:
            body = mark(trip, {'AO': '2026-12-06'}, candidates[first]['selection'])
            assert request(bot, base, MARKS, body, headers, 409)['error']['code'] == 'trip_not_eligible'
        for trip in (*statuses, grey):
            body = mark(trip, {'AO': '2026-12-06'}, candidates[trip]['selection'])
            assert request(bot, base, MARKS, body, headers)['marks'] == {'AO': 'saved'}
            sql.execute("SELECT after_value FROM change_history WHERE record_id=%s AND field_key='AO'", (trip,))
            assert [json.loads(row[0]) for row in sql.fetchall()] == ['06.12.2026']
        archive_body = mark(archived, {'AO': '2026-12-06', 'AP': '2026-12-07', 'AR': '2026-12-09'},
                            candidates[archived]['selection'])
        archive_receipt = request(bot, base, MARKS, archive_body, headers)
        assert archive_receipt['marks'] == {'AO': 'protected', 'AP': 'saved', 'AR': 'saved'}
        assert request(bot, base, MARKS, archive_body, headers) == archive_receipt
        sql.execute("SELECT field_key FROM change_history WHERE record_id=%s ORDER BY id", (archived,))
        assert sql.fetchall() == (('AP',), ('AR',))
        sql.execute("SELECT archived, values_json->>'$.tripManualGrey', values_json->>'$.AO',"
                    " values_json->>'$.AP', values_json->>'$.AR' FROM records WHERE id=%s", (archived,))
        assert sql.fetchone() == (1, 'true', 'ручная отметка', '07.12.2026', '09.12.2026')
        changing = next(iter(statuses))
        before_status_change = mark(changing, {'AP': '2026-12-07'})
        sql.execute("UPDATE records SET values_json=JSON_SET(values_json,'$.A','Выгружают') WHERE id=%s", (changing,))
        assert request(bot, base, MARKS, before_status_change, headers, 409)['error']['code'] == 'trip_changed'
        assert request(bot, base, MARKS, mark(changing, {'AP': '2026-12-07'}), headers)['marks'] == {'AP': 'saved'}

        for invalid, code in (({'H': container}, 'invalid_bot_marks'),
                              ({'AP': 'да'}, 'invalid_document_mark'),
                              ({'AP': '2026-12-07', 'AQ': '2026-02-29'}, 'invalid_document_mark'),
                              ({'AR': 'да'}, 'invalid_transfer_date'),
                              ({'AR': '2026-02-30'}, 'invalid_transfer_date'),
                              ({'AO': '2026-12-06', 'A': 'в пути'}, 'invalid_bot_marks')):
            assert request(bot, base, MARKS, mark(first, invalid), headers, 400)['error']['code'] == code
        sql.execute('SELECT COUNT(*) FROM change_history WHERE record_id=%s', (first,))
        assert sql.fetchone()[0] == 0

        body = mark(first, {'AO': '2026-12-06', 'AP': '2026-12-07', 'AQ': '2026-12-08', 'AR': '2026-12-08'},
                    candidates[first]['selection'])
        moved_row = next_row
        sql.execute('UPDATE records SET row_num=%s,updated_at=UTC_TIMESTAMP(6) WHERE id=%s', (moved_row, first))
        result = request(bot, base, MARKS, body, headers)
        assert result == {'tripId': first, 'marks': {'AO': 'protected', 'AP': 'saved', 'AQ': 'saved', 'AR': 'saved'}}
        assert request(bot, base, MARKS, body, headers) == result
        assert request(bot, base, MARKS, {**body, 'marks': {'AR': '2026-12-09'}}, headers, 409)['error']['code'] == 'request_id_conflict'
        second_date = request(bot, base, MARKS, mark(first, {'AR': '2026-12-09'}), headers)
        assert second_date['marks'] == {'AR': 'saved'}
        assert request(bot, base, MARKS, mark(first, {'AP': '2026-12-07'}), headers)['marks'] == {'AP': 'unchanged'}

        stale = mark(second, {'AQ': '2026-12-08', 'AP': '2026-12-07'})
        password, login = f'test-{run_id}', f'vyvoz-doc-qa-{run_id}'
        password_hash = hashlib.pbkdf2_hmac('sha256', password.encode(), run_id.encode(), 10000).hex()
        sql.execute('INSERT INTO users(login,name,password_hash,active) VALUES(%s,%s,%s,TRUE)',
                    (login, 'Проверка ручной отметки', f'pbkdf2_sha256$10000${run_id}${password_hash}'))
        human_id = sql.lastrowid
        sql.execute("INSERT INTO user_roles SELECT %s,id FROM roles WHERE code='logist'", (human_id,))
        login_page = request(human, base, '/login')
        csrf = re.search(r'name="csrf-token" content="([^"]+)"', login_page)[1]
        request(human, base, '/login', {'login': login, 'password': password}, {'Origin': base, 'X-CSRF-Token': csrf})
        history_page = request(human, base, '/vitrine?table=vyvoz')
        csrf = re.search(r'name="csrf-token" content="([^"]+)"', history_page)[1]
        sql.execute('SELECT row_num,baseline_json FROM records WHERE id=%s', (second,))
        row, baseline = sql.fetchone()
        manual = {'row': row, 'column': 'AP', 'value': 'ручная проверка', 'revision': 0, 'reset': False,
                  'baseHash': hashlib.sha256(baseline.encode()).hexdigest()}
        request(human, base, '/api/vitrine/cell?table=vyvoz', manual, {'Origin': base, 'X-CSRF-Token': csrf})
        sql.execute('SELECT row_num,baseline_json FROM records WHERE id=%s', (archived,))
        archive_row, archive_baseline = sql.fetchone()
        archive_attempt = {**manual, 'row': archive_row,
                           'baseHash': hashlib.sha256(archive_baseline.encode()).hexdigest(),
                           'documentBotRecordId': archived}
        request(human, base, '/api/vitrine/cell?table=vyvoz', archive_attempt,
                {'Origin': base, 'X-CSRF-Token': csrf}, 409)
        assert request(bot, base, MARKS, stale, headers, 409)['error']['code'] == 'trip_changed'
        assert request(bot, base, MARKS, mark(second, {'AP': '2026-12-07', 'AQ': '2026-12-08'}), headers)['marks'] == {
            'AP': 'protected', 'AQ': 'saved'}

        changed_h = mark(changing, {'AQ': '2026-12-08'})
        sql.execute("UPDATE records SET values_json=JSON_SET(values_json,'$.H','AAAU0000000'),"
                    "baseline_json=JSON_SET(baseline_json,'$.H','AAAU0000000') WHERE id=%s", (changing,))
        assert request(bot, base, MARKS, changed_h, headers, 409)['error']['code'] == 'trip_not_eligible'

        sql.execute("SELECT category,actor_name,field_key,after_value FROM change_history WHERE record_id=%s ORDER BY id", (first,))
        audit = sql.fetchall()
        assert [(category, field, json.loads(value)) for category, _, field, value in audit] == [
            ('cell', 'AP', '07.12.2026'), ('cell', 'AQ', '08.12.2026'),
            ('cell', 'AR', '08.12.2026'), ('cell', 'AR', '09.12.2026')]
        assert {name for _, name, _, _ in audit} == {'Бот документов Автовывоза'}
        sql.execute("SELECT COUNT(*) FROM outbox_events WHERE event_type='cell.changed' "
                    "AND payload->>'$.row'=%s AND payload->>'$.actorName'=%s", (moved_row, 'Бот документов Автовывоза'))
        assert sql.fetchone()[0] == 4
        sql.execute("SELECT JSON_UNQUOTE(JSON_EXTRACT(values_json,'$.AO')),JSON_UNQUOTE(JSON_EXTRACT(values_json,'$.AR')) "
                    'FROM records WHERE id=%s', (first,))
        assert sql.fetchone() == ('ручная отметка', '09.12.2026')
        print('PASS: date marks AO–AR, invalid dates and legacy replay, key scope, lookup, grey and archive '
              'writes, protected values, stale requests, audit and realtime outbox')
        print(f'Synthetic container for acceptance: {container}')


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('private_copy', type=Path)
    parser.add_argument('--http-port', type=int, default=33905)
    parser.add_argument('--db-port', type=int, default=33904)
    args = parser.parse_args()
    run(args.private_copy.resolve(), args.http_port, args.db_port)
