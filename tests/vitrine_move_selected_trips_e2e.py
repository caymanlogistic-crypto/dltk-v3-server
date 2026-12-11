"""Verify grouped trip moves on a loopback copy with synthetic QA95-TEST trips."""
import argparse
from html.parser import HTMLParser
from http.cookiejar import CookieJar
import json
import os
import re
from urllib.error import HTTPError
from urllib.parse import urlencode
from urllib.request import HTTPCookieProcessor, ProxyHandler, Request, build_opener
from uuid import uuid4


class TripRows(HTMLParser):
    def __init__(self):
        super().__init__()
        self.trips = {}

    def handle_starttag(self, tag, attributes):
        attrs = dict(attributes)
        if tag == 'tr' and 'data-row-token' in attrs and 'data-trip-date' in attrs:
            row = int(attrs['data-row-number'])
            self.trips[row] = (attrs['data-trip-date'], attrs['data-row-token'])


def verify(port, selection, target):
    base = f'http://127.0.0.1:{port}'
    view = {'table': 'vyvoz', 'tripView': 'main', 'q': 'QA95-TEST'}
    opener = build_opener(ProxyHandler({}), HTTPCookieProcessor(CookieJar()))
    csrf = ''

    def request(path, query=None, body=None, status=200):
        url = base + path + ('?' + urlencode(query) if query else '')
        headers = {'Content-Type': 'application/json', 'Origin': base, 'X-CSRF-Token': csrf}
        payload = json.dumps(body).encode() if body is not None else None
        try:
            response = opener.open(Request(url, payload, headers), timeout=15)
        except HTTPError as error:
            response = error
        with response:
            result = response.read().decode()
            assert response.code == status, (path, response.code, result)
            return json.loads(result) if response.headers.get_content_type() == 'application/json' else result

    def manifest():
        return request('/api/workspace/manifest', view)['rowIds']

    def history():
        return request('/api/workspace/undo', {'table': 'vyvoz'})

    def reverse(key, direction):
        return request('/api/workspace/undo', {'table': 'vyvoz'}, {'action': key, 'direction': direction})

    def move(payload, status=200):
        return request('/api/vitrine/cell', view | {'tripOrder': '1'}, payload, status)

    token = r'<meta name="csrf-token" content="([^"]+)"'
    csrf = re.search(token, request('/login')).group(1)
    request('/login', body={'login': 'qa.ticket95.logist', 'password': os.environ['DLTK_TEST_PASSWORD']})
    csrf = re.search(token, request('/vitrine', view)).group(1)
    before = manifest()
    assert set([*selection, target]) <= set(before), 'Only trips in the synthetic QA95-TEST filter may be changed'
    source_order = [row for row in before if row in selection]
    parser = TripRows()
    parser.feed(request('/api/vitrine/rows', view | {'ids': ','.join(map(str, [*selection, target]))})['html'])
    trips = parser.trips
    source_day, destination = trips[selection[0]][0], trips[target][0]
    assert source_day != destination and all(trips[row][0] == source_day for row in selection)
    assert history()['supported'], 'Enable the shared undo schema on the test database'
    head = history()['action']
    payload = {
        'source': selection[0], 'sourceDate': source_day, 'target': target, 'date': destination, 'after': True,
        'requestId': str(uuid4()), 'selection': [{'row': row, 'rowToken': trips[row][1]} for row in source_order],
    }

    stale = [dict(item) for item in payload['selection']]
    stale[-1]['rowToken'] = '0' * 64
    assert move(payload | {'selection': stale}, status=409)['error']['code'] == 'revision_conflict'
    assert manifest() == before and history()['action'] == head

    result = move(payload)
    remaining = [row for row in before if row not in selection]
    index = remaining.index(target) + 1
    expected = remaining[:index] + source_order + remaining[index:]
    action = history()['action']
    try:
        assert action and action != head
        assert result['rowIds'] == source_order and [cell['row'] for cell in result['dateCells']] == source_order, result
        for cell in result['dateCells']:
            assert cell['column'] == 'F', cell
        assert manifest() == expected
        assert move(payload) == result and history()['action'] == action
    finally:
        reverse(action, 'undo')
    assert manifest() == before
    reverse(history()['redo'], 'redo')
    try:
        assert manifest() == expected
    finally:
        reverse(history()['action'], 'undo')
    assert manifest() == before
    print('Group order, dates, stale selection, idempotency, undo and redo passed.')


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--port', type=int, required=True)
    parser.add_argument('--rows', type=int, nargs='+', required=True)
    parser.add_argument('--target', type=int, required=True)
    args = parser.parse_args()
    verify(args.port, args.rows, args.target)
