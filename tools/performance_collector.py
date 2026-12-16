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

from performance_overview import BUCKET_SECONDS, DAY_SECONDS, Overview, SECTIONS, actor_id
from performance_sources import ApacheSampler, DatabaseSampler, HostSampler, LiveHostSampler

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
SOURCES = {'server', 'browser', 'resource', 'ws', 'edge'}
OUTCOMES = {'ok', 'error', 'cancelled', 'timeout'}
FAILURES = {'revision_conflict', 'conflict', 'access', 'validation', 'timeout', 'server', 'client'}
STAGES = {'session', 'auth', 'handler', 'encode', 'cpu_php', 'db_connect', 'db_prepare', 'db_statement',
          'db_fetch', 'db_begin', 'db_commit', 'db_rollback', 'ttfb', 'download', 'wait', 'paint',
          'input', 'render', 'delivery', 'dispatch', 'paint_after', 'browser_script', 'browser_layout', 'edge_response_kib',
          'asset_kib', 'writer_wait', 'writer_hold', 'wire_kib', 'decoded_kib',
          'open_response', 'open_tab', 'open_session', 'open_assets', 'open_prepare', 'open_rows',
          'open_paint', 'open_after_response', 'open_row_count', 'open_cell_count'}
BUCKETS = (10, 25, 50, 75, 100, 150, 200, 300, 500, 700, 1000, 1500, 2000, 3500,
           5000, 8000, 12000, 20000, 40000, 60000, 120000, 180000)
HISTORY_DAYS = 30
DETAIL_DAYS = 7
MAX_DETAILS = 10000
MAX_RECENT = 4096
MAX_DATAGRAM = 8192
MAX_DATABASE_BYTES = 108 * 1024 * 1024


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
    if source != 'resource' and (not isinstance(operation, str) or operation not in OPERATIONS):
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
    for name in ('status', 'sql_count'):
        value = packet.get(name)
        if type(value) is int and 0 <= value <= 100000:
            result[name] = value
    return result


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
            CREATE TABLE IF NOT EXISTS host(
                recorded INTEGER PRIMARY KEY, sample TEXT);
            CREATE TABLE IF NOT EXISTS releases(
                release TEXT PRIMARY KEY, last_seen INTEGER NOT NULL);
        """)
        self.overview = Overview(self.db, BUCKETS)
        self.hist = defaultdict(Counter)
        self.opening_stages = Counter()
        self.opening_examples = OrderedDict()
        self.details = {}
        self.recent = OrderedDict()
        self.pending = OrderedDict()
        self.browser_seen = OrderedDict()
        self.limits = OrderedDict()
        self.counters = Counter()
        self.detail_window = None
        self.detail_budget = 0

    def _remember(self, cache, key, value):
        cache[key] = value
        cache.move_to_end(key)
        if len(cache) > MAX_RECENT:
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
        for item in items:
            if isinstance(item, dict) and item.get('source') in ('browser', 'resource'):
                self.record(item, now, release, actor=actor_id(packet.get('actor')))

    def record(self, packet, now, release, actor=None):
        event = clean(packet)
        if event is None:
            self.counters['invalid'] += 1
            return
        source, request_id = event['source'], event['id']
        if source == 'server':
            section = packet.get('section')
            if (200 <= event.get('status', 200) < 300 and isinstance(section, str)
                    and section in SECTIONS and (server_actor := actor_id(packet.get('actor')))):
                event.update(section=section, actor=server_actor)
        if source == 'resource' and actor:
            event['actor'] = actor
        if source in ('browser', 'resource'):
            seen = (source, request_id)
            if seen in self.browser_seen:
                self.counters['duplicates'] += 1
                return
            self._remember(self.browser_seen, seen, now)
        if source in ('server', 'ws'):
            self._remember(self.recent, request_id, (now, release, event))
        if source == 'resource':
            match = self.recent.get(request_id)
            if match is None:
                if len(self.pending) >= MAX_RECENT:
                    self.pending.popitem(last=False)
                    self.counters['unlinked'] += 1
                self.pending[request_id] = (now, event)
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
        self.aggregate(event, now, release)
        if source == 'server' and (waiting := self.pending.pop(request_id, None)):
            self.link(waiting[1], event, now, release)

    def link(self, event, server, now, release):
        actor = event.pop('actor', None)
        if actor is not None and actor == server.get('actor'):
            event.update(actor=actor, section=server.get('section'))
        event.update(op=server['op'], outcome=server['outcome'])
        retain = self.aggregate(event, now, release)
        first_paint = event['stages'].get('paint')
        if first_paint is not None:
            retain = self.aggregate(dict(event, source='visible', ms=first_paint), now, release) or retain
        if retain:
            self.remember_detail(server, now, release)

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

    def remember_detail(self, event, now, release, priority=True):
        window = now // 60
        if window != self.detail_window:
            self.detail_window, self.detail_budget = window, 0
        key = (event['id'], event['source'])
        if key in self.details:
            return True
        if self.detail_budget >= (150 if priority else 30):
            self.counters['details_limited'] += 1
            return False
        detail = {name: value for name, value in event.items() if name not in ('actor', 'section')}
        self.details[key] = (now, release, json.dumps(detail, separators=(',', ':')))
        self.detail_budget += 1
        return True

    def prune_recent(self, now):
        for cache, get_timestamp, ttl in ((self.pending, lambda item: item[0], 20),
                                           (self.recent, lambda item: item[0], 120),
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
            self.db.execute('DELETE FROM detail WHERE recorded < ?', (now - DETAIL_DAYS * 86400,))
            self.db.execute("""DELETE FROM detail WHERE (id,source) IN
                (SELECT id,source FROM detail ORDER BY recorded DESC,id,source LIMIT -1 OFFSET ?)""", (MAX_DETAILS,))

    def trim_for_quota(self):
        with self.db:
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
                releases = {key[1] for key in self.hist}
                self.db.executemany('INSERT OR REPLACE INTO releases VALUES(?,?)', ((release, now) for release in releases))
                if snapshot:
                    self.db.execute('INSERT OR REPLACE INTO host VALUES(?,?)', (now, json.dumps(snapshot)))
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
            row.update(p50=percentile(buckets, .5), p95=percentile(buckets, .95))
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
                        THEN json_extract(event,'$.op') END), MAX(json_extract(event,'$.op'))) AS operation
                FROM detail WHERE recorded>=? AND (? IS NULL OR release=?) GROUP BY release,id
            ), ranked AS (
                SELECT release,id,
                    ROW_NUMBER() OVER (ORDER BY newest DESC,id) AS overall,
                    ROW_NUMBER() OVER (PARTITION BY operation ORDER BY newest DESC,id) AS within_operation
                FROM candidates
            )
            SELECT d.release,d.id,d.source,d.recorded,d.event
            FROM ranked r JOIN detail d ON d.id=r.id AND d.release=r.release
            WHERE d.recorded>=? AND (r.overall<=40 OR r.within_operation<=8)
            ORDER BY d.recorded DESC,d.id,d.source""", (since, release, release, since))
        details = {}
        for event_release, request_id, source, recorded, raw in latest:
            trace = details.setdefault((event_release, request_id), {'recorded': recorded})
            trace[source] = json.loads(raw)
            if source in ('server', 'ws', 'edge') and ('recorded_source' not in trace or source != 'edge'):
                trace.update(recorded=recorded, recorded_source=source)
        return sorted(details.values(), key=lambda detail: detail['recorded'], reverse=True)

    def report(self, now, release, health, system):
        bucket = now // BUCKET_SECONDS * BUCKET_SECONDS
        hour_since, day_since = bucket - 3600, bucket - DAY_SECONDS
        system_history = self.db.execute("SELECT recorded,sample FROM host ORDER BY recorded DESC LIMIT 40")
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
            'details': self.detail_traces(now - 3600, release),
            'dayDetails': self.detail_traces(now - DAY_SECONDS),
            'system': system, 'comparison':comparison,
            'history': [[stamp, json.loads(raw)] for stamp, raw in system_history],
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
        temporary.write_text(json.dumps(data, ensure_ascii=False, separators=(',', ':')), encoding='utf-8')
        os.replace(temporary, path)
    except OSError:
        return False
    return True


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
    future = None
    next_flush = next_host = next_db = next_cleanup = 0.0
    with (socket.socket(socket.AF_INET, socket.SOCK_DGRAM) as receiver, closing(store.db),
          ThreadPoolExecutor(max_workers=1, thread_name_prefix='diagnostics-db') as sampler):
        receiver.bind(('127.0.0.1', port))
        if hasattr(socket, 'SIO_UDP_CONNRESET'):
            receiver.ioctl(socket.SIO_UDP_CONNRESET, False)
        while True:
            tick = time.monotonic()
            now = int(time.time())
            live.update(tick, now)
            if future is not None and future.done():
                db_data = future.result()
                future = None
            if tick >= next_db and future is None:
                future = sampler.submit(db.sample)
                next_db = tick + 45
            snapshot = None
            if tick >= next_host:
                host_data = host.sample()
                snapshot = {'host': host_data, 'database': {k: v for k, v in db_data.items() if k != 'queries'}}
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


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--config', type=Path, required=True)
    parser.add_argument('--database-read-config', type=Path)
    parser.add_argument('--release', default='unknown')
    parser.add_argument('--fpm-status-socket', type=Path)
    parser.add_argument('--apache-timing-log', type=Path)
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
