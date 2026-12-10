"""Verify carrier removal on a loopback copy with an assigned QA93 trip.

The fixture must have a carrier, tractor, trailer, driver with documents,
positive expense and margin, and shared undo enabled. Undo restores the fixture.
"""
import argparse
from http.cookiejar import CookieJar
import json
import os
import re
from urllib.error import HTTPError
from urllib.parse import urlencode
from urllib.request import HTTPCookieProcessor, ProxyHandler, Request, build_opener
from uuid import uuid4


def verify(port, row, trip):
    base = f'http://127.0.0.1:{port}'
    view = {'table': 'vyvoz', 'tripView': 'main'}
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

    def transport():
        return request('/api/vitrine/rows', view | {'tripTransportRow': row})

    def write(payload, status=200):
        return request('/api/vitrine/cell', view, payload, status)

    undo_query = {'table': 'vyvoz'}
    login_page = request('/login')
    csrf = re.search(r'<meta name="csrf-token" content="([^"]+)"', login_page).group(1)
    request('/login', body={'login': 'qa.ticket93.logist', 'password': os.environ['DLTK_TEST_PASSWORD']})
    page = request('/vitrine', view | {'q': trip})
    csrf = re.search(r'<meta name="csrf-token" content="([^"]+)"', page).group(1)
    row_html = request('/api/vitrine/rows', view | {'ids': row})['html']
    assert trip in row_html, 'Test writes are allowed only on the synthetic row passed at launch'
    assert re.fullmatch(r'QA93-[A-Z-]+', trip), 'Provide a QA93 fixture'
    original = transport()
    assert original['carrierId'] and original['driverId'] and original['expenseSaved']
    assert original['tractor'] and original['trailer']
    history = request('/api/workspace/undo', undo_query)
    assert history['supported'], 'Enable the shared undo schema on the test database'

    payload = {
        'action': 'saveTripTransport', 'row': row, 'baseHash': original['baseHash'], 'transportChanged': True,
        'vehicleRevision': original['vehicleRevision'], 'carrierRevision': original['carrierRevision'],
        'carrierId': 0, 'tractor': '', 'trailer': '', 'requestId': uuid4().hex,
    }
    challenge = write(payload, 409)['error']
    assert challenge['code'] == 'trip_carrier_expense_confirmation', challenge
    details = challenge['details']
    assert all(details[key] for key in ('removeCarrier', 'allTransport', 'driver', 'expense')), details
    assert transport() == original
    assert request('/api/workspace/undo', undo_query)['action'] == history['action']

    confirmed = payload | {'carrierExpenseConfirmation': details['token']}
    result = write(confirmed)
    try:
        patches = {patch['column']: patch['value'] for patch in result['patches']}
        assert all(patches[key] == '' for key in ('S', 'O', 'P', 'Q', 'Y', 'Z')), patches
        assert 'X' not in patches and result['fleetDocumentValue'] == ''
        removed = transport()
        assert not any(removed[key] for key in ('carrierId', 'driverId', 'vehicle', 'expenseSaved')), removed
        assert write(payload) == result
    finally:
        action = request('/api/workspace/undo', undo_query)['action']
        assert action and action != history['action']
        request('/api/workspace/undo', undo_query, {'action': action})
    restored = transport()
    for key in ('carrierId', 'driverId', 'vehicle', 'expenseSaved', 'fieldStatuses'):
        assert restored[key] == original[key], (key, restored[key], original[key])
    print('Carrier removal, confirmation, related fields, retry, and shared undo passed.')


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--port', type=int, required=True)
    parser.add_argument('--row', type=int, required=True)
    parser.add_argument('--trip', required=True)
    args = parser.parse_args()
    verify(args.port, args.row, args.trip)
