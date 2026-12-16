"""Collect bounded DLTK telemetry independently of application requests."""

import argparse
from collections import Counter, OrderedDict, defaultdict
from concurrent.futures import ThreadPoolExecutor
from configparser import ConfigParser
from contextlib import closing
import hmac
import json
import math
import os
from pathlib import Path
import re
import socket
import sqlite3
import time

from performance_overview import BUCKET_SECONDS, DAY_SECONDS, PERSON_PHASES, Overview, SECTIONS, actor_id
from performance_sources import MAX_OBSERVATION_MS, ApacheSampler, DatabaseSampler, HostSampler, LiveHostSampler

OPERATIONS = json.loads((Path(__file__).resolve().parents[1] / 'config/diagnostics-operations.json').read_text(encoding='utf-8'))
CONTEXT = json.loads((Path(__file__).resolve().parents[1] / 'config/diagnostics-context.json').read_text(encoding='utf-8'))
GRID_STAGES = {
    'grid_interactive': ('open_response', 'open_tab', 'open_session', 'open_assets', 'open_rows', 'open_paint'),
    'grid_reload': ('open_response', 'open_tab', 'open_session', 'open_assets', 'open_rows', 'open_paint'),
    'grid_view_switch': ('open_response', 'open_prepare', 'open_rows', 'open_paint'),
}
GRID_SECTIONS = {'trips','terminal_expenses','settlements'}
ID = re.compile(r'[0-9a-f]{24}\Z')
VERSION = re.compile(r'[0-9a-f]{7,40}\Z')
SOURCES = {'server', 'browser', 'resource', 'ws', 'edge', 'client_http', 'client_paint'}
PAIRED_CLIENT_SOURCES = ('resource', 'client_paint')
OUTCOMES = {'ok', 'error', 'cancelled', 'timeout'}
FAILURES = {'revision_conflict', 'conflict', 'access', 'validation', 'timeout', 'server', 'client'}
CLIENT_HTTP_OPERATIONS = {'load_rows', 'trip_services_open'}
CLIENT_HTTP_FAILURES = {'network', 'body', 'invalid_response', 'cancelled', 'http'}
CLIENT_HTTP_TRIGGERS = {'grid', 'calendar', 'prefetch', 'keyboard', 'export', 'dialog'}
ENCODINGS = {'gzip', 'br', 'zstd', 'identity'}
STAGES = {'session', 'auth', 'handler', 'encode', 'cpu_php', 'db_connect', 'db_prepare', 'db_statement',
          'db_fetch', 'db_begin', 'db_commit', 'db_rollback', 'ttfb', 'download', 'wait', 'paint',
          'input', 'render', 'delivery', 'dispatch', 'paint_after', 'browser_script', 'browser_layout', 'edge_response_kib',
          'asset_kib', 'writer_wait', 'writer_hold', 'apache_to_php', 'edge_ttfb', 'edge_send',
          'edge_wire_kib', 'edge_original_kib', 'edge_compressed_kib', 'wire_kib', 'encoded_kib',
          'decoded_kib', 'body_read',
          'open_response', 'open_tab', 'open_session', 'open_assets', 'open_prepare', 'open_rows',
          'open_paint', 'open_after_response', 'open_row_count', 'open_cell_count'}
BUCKETS = (10, 25, 50, 75, 100, 150, 200, 300, 500, 700, 1000, 1500, 2000, 3500,
           5000, 8000, 12000, 20000, 40000, 60000, 120000, 180000, 240000, 300000,
           600000, 1200000, MAX_OBSERVATION_MS)
HISTORY_DAYS = 30
DETAIL_DAYS = 7
MAX_DETAILS = 10000
MAX_RECENT = 4096
MAX_CORRELATED = 8192
MAX_DATAGRAM = 8192
MAX_DATABASE_BYTES = 108 * 1024 * 1024
MAX_REPORT_BYTES = 1024 * 1024
DETAIL_GROUP_LIMITS = {'http': 180, 'browser': 100, 'ws': 75}
SQL_MINUTE_LIMIT = 180
SQL_HISTORY_LIMIT = 6000
SQL_STAGES = {'db_prepare', 'db_statement', 'db_fetch'}
SQL_SAMPLE_ID = re.compile(r'[0-9a-f]{16}\Z')
SQL_SAMPLE_FILE = re.compile(r'[A-Za-z][A-Za-z0-9_]{0,80}\.php\Z')
SQL_TEMPLATE = re.compile(r'[A-Za-z0-9_` !%&()*+,.:/<=>?^|~-]{1,800}\Z')


def detail_group(source):
    if source in ('browser', 'ws'):
        return source
    return 'http'
DEVICE_OS = {'Windows', 'macOS', 'Linux', 'ChromeOS', 'Android', 'iOS'}


def device_profile(value):
    if not isinstance(value, dict):
        return {}
    profile = {}
    os_family = value.get('os')
    if isinstance(os_family, str) and os_family in DEVICE_OS:
        profile['os'] = os_family
    for field, buckets in (('cores', (2, 4, 8, 16, 32)), ('memory', (2, 4, 8, 16))):
        number = value.get(field)
        if type(number) is int and number in buckets:
            profile[field] = number
    return profile


def read_config(path, section):
    config = ConfigParser(interpolation=None)
    with path.open(encoding='utf-8-sig') as file:
        config.read_file(file)
    return {key: value.strip('"').strip("'") for key, value in config[section].items()}


def duration(value):
    return round(value, 1) if type(value) in (float, int) and 0 <= value <= BUCKETS[-1] else None


def clean(packet):
    if not isinstance(packet, dict):
        return None
    source, request_id, operation = (packet.get(key) for key in ('source', 'id', 'op'))
    elapsed = duration(packet.get('ms'))
    if (not isinstance(source, str) or source not in SOURCES or elapsed is None
            or not isinstance(request_id, str) or not ID.fullmatch(request_id)):
        return None
    if source not in PAIRED_CLIENT_SOURCES and (not isinstance(operation, str) or operation not in OPERATIONS):
        return None
    if source == 'client_http' and operation not in CLIENT_HTTP_OPERATIONS:
        return None
    stages = packet.get('stages', {})
    if stages == []:
        stages = {}
    if not isinstance(stages, dict):
        return None
    stages = {name: value for name, raw in stages.items() if name in STAGES and (value := duration(raw)) is not None}
    outcome = packet.get('outcome')
    if not isinstance(outcome, str) or outcome not in OUTCOMES:
        outcome = 'ok'
    if source == 'browser' and operation not in ('request_incomplete', 'grid_open_incomplete'):
        outcome = 'ok'
    result = dict(source=source, id=request_id, op=operation, ms=elapsed, outcome=outcome, stages=stages)
    if source == 'browser' and (operation in GRID_STAGES or operation == 'grid_open_incomplete'):
        for name, allowed in (('opening_kind', CONTEXT['openingKinds']), ('script_group', CONTEXT['scriptGroups']),
                              ('grid_section', GRID_SECTIONS)):
            value = packet.get(name)
            if isinstance(value, str) and value in allowed:
                result[name] = value
        if operation == 'grid_open_incomplete':
            end = packet.get('opening_result')
            if not isinstance(end, str) or end not in CONTEXT['openingResults']:
                return None
            result.update(opening_result=end, outcome={'failed': 'error', 'timeout': 'timeout'}.get(end, 'cancelled'))
    failure = packet.get('failure')
    if source == 'server' and isinstance(failure, str) and failure in FAILURES:
        result['failure'] = failure
        if operation in ('analytics_trip', 'save_cell', 'save_date', 'save_range'):
            reason = packet.get('reason')
            if isinstance(reason, str) and reason in CONTEXT['reasons']:
                result['reason'] = reason
            if operation != 'analytics_trip':
                field = packet.get('field')
                if reason != 'invalid_column' and isinstance(field, str) and re.fullmatch(r'(?:[A-Z]{1,3}|U2)', field):
                    result['field'] = field
                input_kind = packet.get('input_kind')
                if isinstance(input_kind, str) and input_kind in CONTEXT['inputKinds']:
                    result['input_kind'] = input_kind
    if source == 'server' and (samples := clean_sql_samples(packet.get('slow_sql'), elapsed)):
        result['slow_sql'] = samples
    if source == 'client_http':
        if isinstance(failure, str) and failure in CLIENT_HTTP_FAILURES:
            result.update(failure=failure, outcome='cancelled' if failure == 'cancelled' else 'error')
        else:
            result['outcome'] = 'ok'
        trigger = packet.get('trigger')
        if isinstance(trigger, str) and trigger in CLIENT_HTTP_TRIGGERS:
            result['trigger'] = trigger
    if source == 'edge':
        if failure == 'connection_aborted':
            result.update(failure=failure, outcome='timeout' if outcome == 'timeout' else 'error')
        encoding = packet.get('encoding')
        if isinstance(encoding, str) and encoding in ENCODINGS:
            result['encoding'] = encoding
        if packet.get('duration_capped') is True:
            result['duration_capped'] = True
    for name in ('status', 'sql_count'):
        value = packet.get(name)
        if type(value) is int and 0 <= value <= 100000:
            result[name] = value
    return result


def clean_sql_samples(raw, elapsed):
    if not isinstance(raw, list):
        return []
    samples = []
    for row in raw[:3]:
        if not isinstance(row, dict):
            continue
        fingerprint, stage, template, file, line = (row.get(key) for key in ('id', 'stage', 'template', 'file', 'line'))
        ms = duration(row.get('ms'))
        if (ms is None or not 50 <= ms <= elapsed or not isinstance(stage, str) or stage not in SQL_STAGES
                or not isinstance(fingerprint, str) or not SQL_SAMPLE_ID.fullmatch(fingerprint)
                or not isinstance(file, str) or not SQL_SAMPLE_FILE.fullmatch(file)
                or type(line) is not int or not 1 <= line <= 100000
                or not isinstance(template, str) or not SQL_TEMPLATE.fullmatch(template)
                or not re.match(r'^(?:SELECT|WITH|INSERT|UPDATE|DELETE|REPLACE)\b', template, re.I)
                or '/*' in template or '-- ' in template):
            continue
        samples.append(dict(id=fingerprint, stage=stage, ms=ms, template=template, file=file, line=line,
                            truncated=row.get('truncated') is True))
    return samples


def percentile(buckets, fraction):
    total = sum(buckets.values())
    if not total:
        return None
    target = math.ceil(total * fraction)
    count = 0
    for limit, hits in sorted(buckets.items()):
        count += hits
        if count >= target:
            return limit
    return None


class Store:
    def __init__(self, path):
        self.db = sqlite3.connect(path, timeout=0.1)
        page_size = self.db.execute('PRAGMA page_size').fetchone()[0]
        self.db.execute('PRAGMA journal_mode=DELETE')
        self.db.execute(f'PRAGMA max_page_count={MAX_DATABASE_BYTES // page_size}')
        self.db.executescript("""
            CREATE TABLE IF NOT EXISTS histogram(
                minute INTEGER, release TEXT, source TEXT, op TEXT, ceiling INTEGER,
                hits INTEGER, errors INTEGER, slow INTEGER, excess REAL, total REAL,
                PRIMARY KEY(minute,release,source,op,ceiling)) WITHOUT ROWID;
            CREATE TABLE IF NOT EXISTS opening_stages(
                minute INTEGER, release TEXT, op TEXT, stage TEXT, hits INTEGER NOT NULL,
                PRIMARY KEY(minute,release,op,stage)) WITHOUT ROWID;
            CREATE TABLE IF NOT EXISTS detail(
                id TEXT, source TEXT, recorded INTEGER, release TEXT, event TEXT,
                PRIMARY KEY(id,source)) WITHOUT ROWID;
            CREATE INDEX IF NOT EXISTS detail_recorded ON detail(recorded);
            CREATE TABLE IF NOT EXISTS slow_sql_call(
                request_id TEXT, position INTEGER, recorded INTEGER, release TEXT, op TEXT,
                fingerprint TEXT, stage TEXT, template TEXT, file TEXT, line INTEGER,
                truncated INTEGER, ms REAL, PRIMARY KEY(request_id,position));
            CREATE INDEX IF NOT EXISTS slow_sql_recorded ON slow_sql_call(recorded);
            CREATE TABLE IF NOT EXISTS host(
                recorded INTEGER PRIMARY KEY, sample TEXT);
            CREATE TABLE IF NOT EXISTS releases(
                release TEXT PRIMARY KEY, last_seen INTEGER NOT NULL);
            CREATE TABLE IF NOT EXISTS browser_devices(
                profile TEXT PRIMARY KEY, last_seen INTEGER NOT NULL);
        """)
        self.overview = Overview(self.db, BUCKETS)
        self.hist = defaultdict(Counter)
        self.opening_stages = Counter()
        self.opening_examples = OrderedDict()
        self.details = {}
        self.sql_calls = {}
        self.sql_minute = None
        self.sql_minute_count = 0
        self.devices = {}
        self.recent = OrderedDict()
        self.pending = OrderedDict()
        self.pending_edge = OrderedDict()
        self.browser_seen = OrderedDict()
        self.limits = OrderedDict()
        self.counters = Counter()
        self.detail_window = None
        self.detail_budget = Counter()
        self.peak_cache = None

    def _remember(self, cache, key, value, limit=MAX_RECENT):
        cache[key] = value
        cache.move_to_end(key)
        if len(cache) > limit:
            cache.popitem(last=False)

    def accept(self, packet, now, release):
        if not isinstance(packet, dict):
            self.counters['invalid'] += 1
            return
        if packet.get('source') != 'client_batch':
            self.record(packet, now, release)
            return
        session, items = packet.get('session'), packet.get('events')
        if (not isinstance(session, str) or not ID.fullmatch(session) or not isinstance(items, list)
                or len(items) > 24 or not items):
            self.counters['invalid'] += 1
            return
        window = now // 30
        old_window, count = self.limits.get(session, (None, 0))
        count = count if old_window == window else 0
        if count + len(items) > 96:
            self.counters['limited'] += len(items)
            return
        self._remember(self.limits, session, (window, count + len(items)))
        actor = actor_id(packet.get('actor'))
        device = device_profile(packet.get('device')) if actor else {}
        for item in items:
            if isinstance(item, dict) and item.get('source') in ('browser', 'resource', 'client_http', 'client_paint'):
                self.record(item, now, release, actor=actor, device=device)
        if device:
            self.devices[json.dumps(device, sort_keys=True, separators=(',', ':'))] = now

    def record(self, packet, now, release, actor=None, device=None):
        event = clean(packet)
        if event is None:
            self.counters['invalid'] += 1
            return
        source, request_id = event['source'], event['id']
        if source == 'server':
            if samples := event.pop('slow_sql', None):
                self.remember_sql(request_id, event['op'], now, release, samples)
            start_us = packet.get('php_start_us')
            if type(start_us) is int and abs(start_us - now * 1_000_000) <= MAX_OBSERVATION_MS * 1000:
                event['php_start_us'] = start_us
            section = packet.get('section')
            if (200 <= event.get('status', 200) < 300 and isinstance(section, str)
                    and section in SECTIONS and (server_actor := actor_id(packet.get('actor')))):
                event.update(section=section, actor=server_actor)
        if source in PAIRED_CLIENT_SOURCES and actor:
            event['actor'] = actor
        if source in ('browser', 'resource', 'client_http', 'client_paint'):
            if device:
                event['device'] = device
            seen = (source, request_id)
            if seen in self.browser_seen:
                self.counters['duplicates'] += 1
                return
            self._remember(self.browser_seen, seen, now)
        if source in ('server', 'ws'):
            self._remember(self.recent, request_id, (now, release, event), MAX_CORRELATED)
        if source == 'edge' and type(packet.get('apache_start_us')) is int:
            match = self.recent.get(request_id)
            start = packet['apache_start_us']
            if match is not None and match[2]['source'] == 'server':
                self.link_edge(event, start, now, match[1], match[2], match[0])
            else:
                if len(self.pending_edge) >= MAX_RECENT:
                    _, (seen, tag, waiting, _) = self.pending_edge.popitem(last=False)
                    self.aggregate(waiting, seen, tag)
                self.pending_edge[request_id] = (now, release, event, start)
            return
        if source in PAIRED_CLIENT_SOURCES:
            match = self.recent.get(request_id)
            if match is None:
                if len(self.pending) >= MAX_RECENT:
                    self.pending.popitem(last=False)
                    self.counters['unlinked'] += 1
                self.pending[source, request_id] = (now, event)
                return
            recorded, release, server = match
            self.link(event, server, recorded, release)
            return
        if source == 'browser' and (event['op'] in GRID_STAGES or event['op'] == 'grid_open_incomplete'):
            linked = self.recent.get(request_id)
            if linked and linked[2]['source'] == 'server' and linked[2]['op'] == 'open_grid' and actor == linked[2].get('actor'):
                recorded, linked_release, server = linked
                if actor and server.get('section'):
                    event.update(actor=actor, section=server['section'])
                if self.aggregate(event, recorded, linked_release):
                    self.remember_detail(server, recorded, linked_release)
                return
        paired = self.recent.get(request_id) if source == 'browser' and event['op'] == 'live_apply' else None
        if paired and paired[2]['source'] == 'ws':
            recorded, release, delivery = paired
            if self.aggregate(event, recorded, release):
                self.remember_detail(delivery, recorded, release)
            return
        retained = self.aggregate(event, now, release)
        if source == 'client_http' and retained and (match := self.recent.get(request_id)) and match[2]['source'] == 'server':
            self.remember_detail(match[2], match[0], match[1])
        if source == 'server':
            for kind in PAIRED_CLIENT_SOURCES:
                if waiting := self.pending.pop((kind, request_id), None):
                    self.link(waiting[1], event, now, release)
        if source == 'server' and (waiting_edge := self.pending_edge.pop(request_id, None)):
            self.link_edge(waiting_edge[2], waiting_edge[3], waiting_edge[0], release, event, now)

    def link(self, event, server, now, release):
        painted_report = event['source'] == 'client_paint'
        if painted_report and not (server['op'].startswith('analytics_') and server['op'] != 'analytics_open'):
            self.counters['invalid'] += 1
            return
        actor = event.pop('actor', None)
        if painted_report and (not actor or actor != server.get('actor')):
            self.counters['unlinked'] += 1
            return
        if actor is not None and actor == server.get('actor'):
            event.update(actor=actor, section=server.get('section'))
            if event['section'] and server['outcome'] == 'ok' and not painted_report:
                self.record_person_phases(event, server, now, release)
            if event['section'] and server['outcome'] == 'ok' and painted_report and server['ms'] <= 350:
                if (paint := event['stages'].get('paint_after')) is not None:
                    self.record_person_phase(event, server, 'client_render', paint, now, release)
        elif server.get('actor') is not None:
            event.pop('device', None)
        event.update(op=server['op'], outcome=server['outcome'])
        if painted_report:
            event['source'] = 'visible'
        retain = self.aggregate(event, now, release)
        first_paint = event['stages'].get('paint')
        if not painted_report and first_paint is not None:
            retain = self.aggregate(dict(event, source='visible', ms=first_paint), now, release) or retain
        if retain:
            self.remember_detail(server, now, release)

    def record_person_phases(self, browser, server, now, release):
        steps = browser['stages']
        download = steps.get('download')
        paint = steps.get('paint_after')
        if download is None or 'ttfb' not in steps or 'wait' not in steps:
            return
        if server['ms'] > 350 or steps['wait'] > 150:
            return
        phases = {'client_download': download}
        if paint is not None and download <= 200 and steps['ttfb'] <= 500:
            phases['client_render'] = paint
        for source, elapsed in phases.items():
            self.record_person_phase(browser, server, source, elapsed, now, release)

    def record_person_phase(self, browser, server, source, elapsed, now, release):
        ceiling = next(limit for limit in BUCKETS if elapsed <= limit)
        sample = dict(browser, op=server['op'], source=source, outcome='ok')
        self.overview.record(sample, now, release, ceiling, elapsed > PERSON_PHASES[source])

    def link_edge(self, event, apache_start_us, recorded, release, server, server_recorded):
        if event['op'] == server['op'] and 'php_start_us' in server:
            elapsed = (server['php_start_us'] - apache_start_us) / 1000
            if 0 <= elapsed <= event['ms'] + 0.1:
                event['stages']['apache_to_php'] = round(elapsed, 1)
        if self.aggregate(event, recorded, release):
            self.remember_detail(server, server_recorded, release)

    def aggregate(self, event, now, release):
        source, operation, elapsed = (event[key] for key in ('source', 'op', 'ms'))
        threshold = OPERATIONS[operation][1]
        ceiling = next(limit for limit in BUCKETS if elapsed <= limit)
        excess = max(0, elapsed - threshold)
        bad = event['outcome'] in ('error', 'timeout')
        key = (now // BUCKET_SECONDS * BUCKET_SECONDS, release, source, operation, ceiling)
        self.hist[key].update(hits=1, errors=int(bad), slow=int(excess > 0), excess=excess, total=elapsed)
        self.overview.record(event, now, release, ceiling, excess > 0)
        if source == 'browser' and operation in GRID_STAGES and excess > 0:
            stages = event['stages']
            required = GRID_STAGES[operation]
            if all(stage in stages for stage in required):
                largest = max(required, key=stages.__getitem__)
                self.opening_stages[key[:2] + (operation, largest)] += 1
        self.counters['received'] += 1
        sampled = int(event['id'][-4:], 16) < 655
        opening_example = False
        if source == 'browser' and operation in GRID_STAGES and event.get('opening_kind') == operation:
            example_key = (release, operation)
            minute = now // 60
            if self.opening_examples.get(example_key) != minute:
                self._remember(self.opening_examples, example_key, minute)
                opening_example = True
        keep = bad or excess > 0 or sampled or opening_example or operation == 'grid_open_incomplete'
        return keep and self.remember_detail(event, now, release, priority=bad or excess > 0 or operation == 'grid_open_incomplete')

    def remember_sql(self, request_id, operation, now, release, samples):
        minute = now // 60
        if self.sql_minute != minute:
            self.sql_minute = minute
            self.sql_minute_count = 0
        for position, row in enumerate(samples):
            if self.sql_minute_count >= SQL_MINUTE_LIMIT:
                self.counters['sql_samples_limited'] += 1
                continue
            self.sql_calls[request_id, position] = (now, release, operation, row['id'], row['stage'],
                row['template'], row['file'], row['line'], row['truncated'], row['ms'])
            self.sql_minute_count += 1

    def remember_detail(self, event, now, release, priority=True):
        window = now // 60
        if self.detail_window is None or window > self.detail_window:
            self.detail_window = window
            self.detail_budget.clear()
        key = (event['id'], event['source'])
        if key in self.details:
            return True
        group = detail_group(event['source'])
        if self.detail_budget[group] >= (DETAIL_GROUP_LIMITS[group] if priority else 30):
            self.counters['details_limited'] += 1
            return False
        detail = {name: value for name, value in event.items() if name not in ('actor', 'section', 'php_start_us')}
        self.details[key] = (now, release, json.dumps(detail, separators=(',', ':')))
        self.detail_budget[group] += 1
        return True

    def prune_recent(self, now):
        for request_id, (seen, release, edge, _) in list(self.pending_edge.items()):
            if seen < now - 5:
                self.pending_edge.pop(request_id)
                self.aggregate(edge, seen, release)
        for cache, get_timestamp, ttl in ((self.pending, lambda item: item[0], 20),
                                           (self.recent, lambda item: item[0], 600),
                                           (self.browser_seen, lambda item: item, 300)):
            while cache and get_timestamp(next(iter(cache.values()))) < now - ttl:
                cache.popitem(last=False)
                if cache is self.pending:
                    self.counters['unlinked'] += 1

    def expire(self, now):
        with self.db:
            self.overview.expire(now)
            self.db.execute('DELETE FROM histogram WHERE minute < ?', (now - HISTORY_DAYS * 86400,))
            self.db.execute('DELETE FROM opening_stages WHERE minute < ?', (now - HISTORY_DAYS * 86400,))
            self.db.execute('DELETE FROM releases WHERE last_seen < ?', (now - HISTORY_DAYS * 86400,))
            self.db.execute('DELETE FROM host WHERE recorded < ?', (now - 86400,))
            self.db.execute('DELETE FROM browser_devices WHERE last_seen < ?', (now - DAY_SECONDS,))
            self.db.execute('DELETE FROM detail WHERE recorded < ?', (now - DETAIL_DAYS * 86400,))
            self.db.execute("""DELETE FROM detail WHERE (id,source) IN (
                WITH lanes AS (
                    SELECT id,source,recorded,
                      CASE source WHEN 'browser' THEN 'browser' WHEN 'ws' THEN 'ws' ELSE 'http' END AS lane
                    FROM detail
                ), ranked AS (
                    SELECT *, ROW_NUMBER() OVER (PARTITION BY lane ORDER BY recorded DESC,id,source) AS place
                    FROM lanes
                )
                SELECT id,source FROM ranked
                ORDER BY (place<=CASE lane WHEN 'http' THEN 3500 WHEN 'ws' THEN 1000 ELSE 1000 END) DESC,
                         recorded DESC,id,source LIMIT -1 OFFSET ?
            )""", (MAX_DETAILS,))

    def trim_for_quota(self):
        with self.db:
            trimmed_sql = self.db.execute("""DELETE FROM slow_sql_call WHERE rowid IN
                (SELECT rowid FROM slow_sql_call ORDER BY recorded LIMIT 512)""").rowcount
            if trimmed_sql:
                self.counters['sql_samples_purged'] += trimmed_sql
                return
            trimmed = self.db.execute("""DELETE FROM detail WHERE (id,source) IN
                (SELECT id,source FROM detail ORDER BY recorded LIMIT 512)""").rowcount
            self.counters['details_purged'] += trimmed
            if trimmed == 0:
                self.overview.trim()
                self.db.execute('DELETE FROM opening_stages WHERE minute IN '
                                '(SELECT DISTINCT minute FROM opening_stages ORDER BY minute LIMIT 4)')
                deleted = self.db.execute("""DELETE FROM histogram WHERE minute IN
                    (SELECT DISTINCT minute FROM histogram ORDER BY minute LIMIT 4)""").rowcount
                self.counters['histogram_buckets_purged'] += deleted

    def flush_sql(self, now, cleanup):
        if not self.sql_calls and not cleanup:
            return
        try:
            with self.db:
                if cleanup:
                    self.db.execute('DELETE FROM slow_sql_call WHERE recorded < ?', (now - DAY_SECONDS,))
                self.db.executemany('INSERT OR IGNORE INTO slow_sql_call VALUES(?,?,?,?,?,?,?,?,?,?,?,?)',
                                    ((*key, *row) for key, row in self.sql_calls.items()))
                self.db.execute("""DELETE FROM slow_sql_call WHERE rowid IN (
                    SELECT rowid FROM slow_sql_call ORDER BY recorded DESC,rowid DESC LIMIT -1 OFFSET ?
                    )""", (SQL_HISTORY_LIMIT,))
        except sqlite3.Error:
            self.counters['sql_storage_errors'] += 1
            self.counters['sql_samples_dropped'] += len(self.sql_calls)

    def flush(self, now, snapshot, cleanup=False):
        self.prune_recent(now)
        if cleanup:
            try:
                self.expire(now)
            except sqlite3.Error:
                self.counters['cleanup_errors'] += 1
        try:
            with self.db:
                self.db.executemany("""
                    INSERT INTO histogram VALUES(?,?,?,?,?,?,?,?,?,?)
                    ON CONFLICT DO UPDATE SET hits=hits+excluded.hits, errors=errors+excluded.errors,
                    slow=slow+excluded.slow, excess=excess+excluded.excess, total=total+excluded.total
                """, ((*key, *(values[name] for name in ('hits','errors','slow','excess','total')))
                      for key, values in self.hist.items()))
                self.overview.flush()
                self.db.executemany(
                    'INSERT INTO opening_stages VALUES(?,?,?,?,?) '
                    'ON CONFLICT DO UPDATE SET hits=hits+excluded.hits',
                    ((*key, count) for key, count in self.opening_stages.items()))
                self.db.executemany('INSERT OR IGNORE INTO detail VALUES(?,?,?,?,?)',
                                    ((*key, *row) for key, row in self.details.items()))
                self.db.executemany('''INSERT INTO browser_devices VALUES(?,?)
                    ON CONFLICT DO UPDATE SET last_seen=MAX(browser_devices.last_seen, excluded.last_seen)''',
                                    self.devices.items())
                releases = {key[1] for key in self.hist}
                self.db.executemany('INSERT OR REPLACE INTO releases VALUES(?,?)', ((release, now) for release in releases))
                if snapshot:
                    self.db.execute('INSERT OR REPLACE INTO host VALUES(?,?)', (now, json.dumps(snapshot)))
                    self.peak_cache = None
            self.flush_sql(now, cleanup)
            return True
        except sqlite3.Error as error:
            self.counters['storage_errors'] += 1
            self.counters['storage_dropped'] += sum(value['hits'] for value in self.hist.values())
            if getattr(error, 'sqlite_errorcode', None) == sqlite3.SQLITE_FULL:
                try:
                    self.trim_for_quota()
                except sqlite3.Error:
                    self.counters['cleanup_errors'] += 1
            return False
        finally:
            self.hist.clear()
            self.opening_stages.clear()
            self.details.clear()
            self.sql_calls.clear()
            self.devices.clear()
            self.overview.pending.clear()

    def summary(self, since, release=None):
        grouped = {}
        query = """SELECT source,op,ceiling,SUM(hits),SUM(errors),SUM(slow),SUM(excess),SUM(total)
                   FROM histogram WHERE minute>=? AND (? IS NULL OR release=?) GROUP BY source,op,ceiling"""
        for source, op, ceiling, hits, errors, slow, excess, elapsed in self.db.execute(query, (since, release, release)):
            row = grouped.setdefault((op, source), dict(op=op, source=source, buckets=Counter(),
                count=0, errors=0, slow=0, excess=0, total=0))
            row['buckets'][ceiling] += hits
            row['count'] += hits
            row['errors'] += errors
            row['slow'] += slow
            row['excess'] += round(excess)
            row['total'] += round(elapsed)
        for row in grouped.values():
            buckets = row.pop('buckets')
            row.update(p50=percentile(buckets, .5), p95=percentile(buckets, .95), p99=percentile(buckets, .99))
        return sorted(grouped.values(), key=lambda row: (-row['excess'], -row['errors'], -row['total']))

    def opening_summary(self, since, release):
        leaders = {}
        for op, stage, count in self.db.execute(
                'SELECT op,stage,SUM(hits) AS count FROM opening_stages WHERE minute>=? '
                'AND (? IS NULL OR release=?) GROUP BY op,stage ORDER BY op,count DESC,stage',
                (since, release, release)):
            row = leaders.setdefault(op, {'stage': stage, 'count': count, 'compared': 0})
            row['compared'] += count
        return leaders

    def detail_traces(self, since, release=None):
        latest = self.db.execute("""WITH candidates AS (
                SELECT release,id,MAX(recorded) AS newest,
                    COALESCE(MAX(CASE WHEN source='browser' AND json_extract(event,'$.opening_kind') IS NOT NULL
                        THEN json_extract(event,'$.op') END), MAX(json_extract(event,'$.op'))) AS operation,
                    MAX(json_extract(event,'$.ms')) AS longest,
                    MAX(CASE WHEN json_extract(event,'$.failure') IN ('network','body','connection_aborted')
                                  OR json_extract(event,'$.status')>=500 THEN 1 ELSE 0 END) AS failure
                FROM detail WHERE recorded>=? AND (? IS NULL OR release=?) GROUP BY release,id
            ), ranked AS (
                SELECT release,id,failure,longest,
                    ROW_NUMBER() OVER (ORDER BY newest DESC,id) AS overall,
                    ROW_NUMBER() OVER (PARTITION BY operation ORDER BY newest DESC,id) AS within_operation,
                    ROW_NUMBER() OVER (ORDER BY failure DESC,longest DESC,newest DESC,id) AS critical
                FROM candidates
            )
            SELECT d.release,d.id,d.source,d.recorded,d.event
            FROM ranked r JOIN detail d ON d.id=r.id AND d.release=r.release
            WHERE d.recorded>=? AND (r.overall<=40 OR r.within_operation<=8
                                OR (r.critical<=30 AND (r.failure=1 OR r.longest>=12000)))
            ORDER BY d.recorded DESC,d.id,d.source""", (since, release, release, since))
        details = {}
        for event_release, request_id, source, recorded, raw in latest:
            trace = details.setdefault((event_release, request_id), {'recorded': recorded})
            trace[source] = json.loads(raw)
            if source in ('server', 'ws', 'edge') and ('recorded_source' not in trace or source != 'edge'):
                trace.update(recorded=recorded, recorded_source=source)
        return sorted(details.values(), key=lambda detail: detail['recorded'], reverse=True)

    def slow_sql(self, since, release=None):
        rows = self.db.execute("""
            SELECT fingerprint,op,stage,template,file,line,truncated,COUNT(*),ROUND(SUM(ms),1),ROUND(AVG(ms),1),
                   MAX(ms),MAX(recorded)
            FROM slow_sql_call WHERE recorded>=? AND (? IS NULL OR release=?)
            GROUP BY fingerprint,op,stage,template,file,line,truncated
            ORDER BY SUM(ms) DESC, MAX(ms) DESC, fingerprint LIMIT 12
            """, (since, release, release))
        return [dict(id=id, op=op, stage=stage, template=template, file=file, line=line, truncated=bool(truncated),
                     hits=hits, total_ms=total, mean_ms=mean, max_ms=maximum, latest=latest)
                for id, op, stage, template, file, line, truncated, hits, total, mean, maximum, latest in rows]

    def system_peaks(self, now):
        if self.peak_cache is not None and self.peak_cache[0] == now // 15:
            return self.peak_cache[1]
        fields = {'cpu_pct': ('MAX', '$.host.cpu_pct'), 'disk_ms': ('MAX', '$.host.disk_delay_ms'),
                  'php_queue': ('MAX', '$.host.fpm.peak_queue'), 'mysql_locks': ('MAX', '$.database.lock_waits'),
                  'memory_mib': ('MIN', '$.host.memory_available_mib'), 'disk_free_mib': ('MIN', '$.host.disk_free_mib'),
                  'tcp_retransmits': ('MAX', '$.host.tcp_delta.retransmitted')}
        columns = ','.join(f"{aggregate}(json_extract(sample,'{path}'))" for aggregate, path in fields.values())
        peaks = {period: dict(zip(fields, self.db.execute(
            f'SELECT {columns} FROM host WHERE recorded>=? AND recorded<=?', (now - window, now)).fetchone()))
            for period, window in (('hour', 3600), ('day', DAY_SECONDS))}
        self.peak_cache = (now // 15, peaks)
        return peaks

    def report(self, now, release, health, system):
        bucket = now // BUCKET_SECONDS * BUCKET_SECONDS
        hour_since, day_since = bucket - 3600, bucket - DAY_SECONDS
        latest = self.detail_traces(now - 3600, release)
        daily = self.detail_traces(now - DAY_SECONDS)
        samples = dict(self.db.execute("SELECT recorded,sample FROM host ORDER BY recorded DESC LIMIT 40"))
        incidents = (trace for trace in daily if 'recorded_source' in trace and any(
            trace.get(source, {}).get('ms', 0) >= 5000 or trace.get(source, {}).get('outcome') in ('error','timeout')
            for source in ('edge', 'server', 'ws', 'client_http')))
        for trace in list(incidents)[:24]:
            stamp = trace['recorded']
            near = self.db.execute("""SELECT recorded,sample FROM host WHERE recorded BETWEEN ? AND ?
                ORDER BY ABS(recorded-?) LIMIT 1""", (stamp - 15, stamp + 15, stamp)).fetchone()
            if near:
                samples.setdefault(*near)
        devices = self.db.execute('SELECT profile,last_seen FROM browser_devices WHERE last_seen>=? ORDER BY last_seen DESC,profile',
                                  (now - DAY_SECONDS,))
        previous = self.db.execute('SELECT release,last_seen FROM releases WHERE release<>? ORDER BY last_seen DESC LIMIT 1',
                                   (release,)).fetchone()
        comparison = None
        if previous:
            older_release, last_seen = previous
            comparison = {'release':older_release, 'end':last_seen,
                          'day':self.summary(last_seen // BUCKET_SECONDS * BUCKET_SECONDS - DAY_SECONDS, older_release)}
        return {
            'version': 1, 'release': release, 'timestamp': now, 'healthy': health, 'counts': dict(self.counters),
            'summary': self.summary(hour_since, release),
            'day': self.summary(day_since),
            'openingStages': {'hour': self.opening_summary(hour_since, release),
                              'day': self.opening_summary(day_since, None)},
            'overview': {'hour': self.overview.report(hour_since, release, OPERATIONS),
                         'day': self.overview.report(day_since, None, OPERATIONS)},
            'details': latest,
            'dayDetails': daily,
            'slowSql': {'hour': self.slow_sql(now - 3600, release), 'day': self.slow_sql(now - DAY_SECONDS)},
            'deviceProfiles': [dict(json.loads(profile), lastSeen=seen) for profile, seen in devices],
            'system': system, 'systemPeaks':self.system_peaks(now), 'comparison':comparison,
            'history': [[stamp, json.loads(samples[stamp])] for stamp in sorted(samples, reverse=True)],
        }


def packet_from_wire(raw, key):
    credential, separator, body = raw.partition(b'\n')
    if len(raw) > MAX_DATAGRAM or not separator or not hmac.compare_digest(credential, key):
        return None
    try:
        return json.loads(body)
    except (UnicodeError, ValueError, RecursionError):
        return None


def write_report(path, data):
    temporary = path.with_suffix('.tmp')
    try:
        serialized = json.dumps(data, ensure_ascii=False, separators=(',', ':')).encode()
        if len(serialized) > MAX_REPORT_BYTES:
            data = dict(data, details=data.get('details', [])[:70], dayDetails=data.get('dayDetails', [])[:100],
                        history=data.get('history', [])[:25], truncated=True)
            serialized = json.dumps(data, ensure_ascii=False, separators=(',', ':')).encode()
            if len(serialized) > MAX_REPORT_BYTES:
                data.update(details=[], dayDetails=[], history=[])
                serialized = json.dumps(data, ensure_ascii=False, separators=(',', ':')).encode()
                if len(serialized) > MAX_REPORT_BYTES:
                    return False
        temporary.write_bytes(serialized)
        os.replace(temporary, path)
    except OSError:
        return False
    return True


class PoolWindow:
    def __init__(self):
        self.values = Counter()
        self.latest = None

    def record(self, status):
        self.latest = status
        if status is None:
            self.values['unavailable_samples'] += 1
            return
        queue = status['listen queue']
        self.values['samples'] += 1
        self.values['queued_samples'] += int(queue > 0)
        self.values['peak_queue'] = max(self.values['peak_queue'], queue)
        self.values['peak_active'] = max(self.values['peak_active'], status['active processes'])
        self.values['limit_delta'] += status.get('limit_delta', 0)
        self.values['slow_delta'] += status.get('slow_delta', 0)

    def snapshot(self):
        if not self.values:
            return None
        result = dict(self.latest or {}, **dict(self.values), available=self.latest is not None)
        self.values.clear()
        return result


def collect(config, database_file, release, fpm_socket=None, apache_log=None):
    if config.get('diagnostics_enabled') != '1':
        raise ValueError('Diagnostics is disabled in runtime.ini')
    key = config.get('diagnostics_key', '')
    port = int(config.get('diagnostics_port', 0))
    if not re.fullmatch(r'[0-9a-f]{48}', key) or not 1024 <= port <= 65535:
        raise ValueError('Missing valid diagnostics port or key')
    key = key.encode('ascii')
    folder = Path(config['private_dir']) / 'diagnostics'
    folder.mkdir(mode=0o750, exist_ok=True)
    store = Store(folder / 'metrics.sqlite3')
    host, db = HostSampler(fpm_socket, folder), DatabaseSampler(config, database_file)
    edge = ApacheSampler(apache_log, set(OPERATIONS))
    live = LiveHostSampler(lambda sample: write_report(folder / 'live.json', sample))
    host_data, db_data = {}, {}
    pool = PoolWindow()
    db_future = pool_future = None
    next_flush = next_host = next_db = next_pool = next_cleanup = 0.0
    with (socket.socket(socket.AF_INET, socket.SOCK_DGRAM) as receiver, closing(store.db),
          ThreadPoolExecutor(max_workers=2, thread_name_prefix='diagnostics-source') as sampler):
        receiver.setsockopt(socket.SOL_SOCKET, socket.SO_RCVBUF, 256 * 1024)
        receiver.bind(('127.0.0.1', port))
        if hasattr(socket, 'SIO_UDP_CONNRESET'):
            receiver.ioctl(socket.SIO_UDP_CONNRESET, False)
        while True:
            tick = time.monotonic()
            now = int(time.time())
            live.update(tick, now)
            if db_future is not None and db_future.done():
                db_data = dict(db_future.result(), recorded=now)
                db_future = None
            if tick >= next_db and db_future is None:
                db_future = sampler.submit(db.sample)
                next_db = tick + 10
            if pool_future is not None and pool_future.done():
                pool.record(pool_future.result())
                pool_future = None
            if fpm_socket is not None and tick >= next_pool and pool_future is None:
                pool_future = sampler.submit(host.sample_fpm)
                next_pool = tick + 1
            snapshot = None
            if tick >= next_host:
                host_data = host.sample()
                host_data['fpm'] = pool.snapshot()
                snapshot = {'host': host_data, 'database': db_data}
                next_host = tick + 15
            if tick >= next_flush:
                for event, recorded in edge.read():
                    store.record(event, recorded, release)
                cleanup = tick >= next_cleanup
                healthy = store.flush(now, snapshot, cleanup=cleanup)
                if cleanup:
                    next_cleanup = tick + 120
                next_flush = tick + 5
                try:
                    report = store.report(now, release, healthy, {'host': host_data, 'database': db_data,
                            'apache': {'available': edge.available, 'discarded_lines': edge.discarded}})
                    if not write_report(folder / 'report.json', report):
                        store.counters['report_errors'] += 1
                except sqlite3.Error:
                    store.counters['storage_errors'] += 1
            elapsed = time.monotonic()
            receiver.settimeout(min(0.5, max(0.001, live.deadline(elapsed, next_flush) - elapsed)))
            try:
                raw = receiver.recv(MAX_DATAGRAM + 1)
            except (TimeoutError, ConnectionResetError):
                continue
            packet = packet_from_wire(raw, key)
            if packet == {'source':'live_watch'}:
                live.watch(time.monotonic())
            elif packet is not None:
                store.accept(packet, now, release)
            else:
                store.counters['wire_rejected'] += 1


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--config', type=Path, required=True)
    parser.add_argument('--database-read-config', type=Path, default=os.getenv('DLTK_DIAGNOSTICS_DB_READ_CONFIG') or None)
    parser.add_argument('--release', default='unknown')
    parser.add_argument('--fpm-status-socket', type=Path, default=os.getenv('DLTK_DIAGNOSTICS_FPM_STATUS_SOCKET') or None)
    parser.add_argument('--apache-timing-log', type=Path, default=os.getenv('DLTK_DIAGNOSTICS_APACHE_TIMING_LOG') or None)
    args = parser.parse_args()
    if args.release != 'unknown' and not VERSION.fullmatch(args.release):
        parser.error('release must be the hexadecimal Git SHA')
    try:
        collect(read_config(args.config, 'workspace'), args.database_read_config, args.release,
                args.fpm_status_socket, args.apache_timing_log)
    except KeyboardInterrupt:
        pass


if __name__ == '__main__':
    main()
