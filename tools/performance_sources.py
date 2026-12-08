"""Read low-frequency host, pool and MySQL signals for DLTK diagnostics."""

from configparser import ConfigParser, Error as ConfigError
from contextlib import closing
import ctypes
import json
import os
from pathlib import Path
import re
from secrets import token_hex
import shutil
import socket
import struct
import time

MAX_OBSERVATION_MS = 3600000


def pressure(path):
    result = {}
    for line in path.read_text().splitlines():
        fields = line.split()
        result[fields[0]] = float(fields[1].split('=', 1)[1])
    return result


def fpm_status(path):
    def record(kind, payload=b''):
        return struct.pack('!BBHHBB', 1, kind, 1, len(payload), 0, 0) + payload

    params = {'REQUEST_METHOD': 'GET', 'SCRIPT_NAME': '/dltk-status', 'SCRIPT_FILENAME': '/dltk-status',
              'QUERY_STRING': 'json'}
    encoded = b''.join(bytes((len(k), len(v))) + k.encode() + v.encode() for k, v in params.items())
    data = b''
    with socket.socket(socket.AF_UNIX, socket.SOCK_STREAM) as client:
        client.settimeout(0.25)
        client.connect(str(path))
        client.sendall(record(1, b'\x00\x01' + b'\x00' * 6) + record(4, encoded) + record(4) + record(5))
        with client.makefile('rb') as stream:
            for _ in range(32):
                header = stream.read(8)
                if len(header) != 8:
                    break
                _, kind, _, size, padding, _ = struct.unpack('!BBHHBB', header)
                if len(data) + size > 16384:
                    raise ValueError('FPM reply too large')
                body = stream.read(size)
                stream.read(padding)
                if kind == 6:
                    data += body
                if kind == 3:
                    break
    _, separator, body = data.partition(b'\r\n\r\n')
    values = json.loads(body if separator else data.split(b'\n\n', 1)[-1])
    fields = ('listen queue', 'active processes', 'idle processes', 'max children reached', 'slow requests', 'start time')
    status = {key: int(values[key]) for key in fields}
    if 'max listen queue' in values:
        status['max listen queue'] = int(values['max listen queue'])
    return status


class HostSampler:
    def __init__(self, fpm_socket=None, directory=None):
        self.fpm_socket = fpm_socket
        self.directory = directory or Path.cwd()
        self.prev_cpu = {}
        self.prev_disk = {}
        self.prev_tcp = {}
        self.disk_nodes = None
        self.prev_fpm = {}
        self.prev_services = {}

    def sample(self):
        try:
            values = self.windows() if os.name == 'nt' else self.linux()
        except (OSError, ValueError, IndexError, AttributeError, KeyError):
            values = {'available': False}
        try:
            values['disk_free_mib'] = round(shutil.disk_usage(self.directory).free / 2**20)
        except OSError:
            pass
        return values

    def sample_fpm(self):
        if self.fpm_socket:
            try:
                status = fpm_status(self.fpm_socket)
                if self.prev_fpm.get('start time') == status['start time']:
                    for key, name in (('max children reached', 'limit_delta'), ('slow requests', 'slow_delta')):
                        status[name] = max(0, status[key] - self.prev_fpm[key])
                self.prev_fpm = status.copy()
                return status
            except (OSError, ValueError, IndexError, KeyError, TypeError, AttributeError):
                pass
        return None

    def quick(self):
        """Use the same host counters without reading disks, pressure or services."""
        try:
            return self.windows() if os.name == 'nt' else self.linux(quick=True)
        except (OSError, ValueError, IndexError, AttributeError, KeyError):
            return {'available': False}

    def linux(self, quick=False):
        current = {}
        values = {'platform': 'Linux', 'available': True}
        for line in Path('/proc/stat').read_text().splitlines():
            label, *fields = line.split()
            if label == 'procs_running':
                values['running'] = int(fields[0])
            if not label.startswith('cpu'):
                continue
            ticks = list(map(int, fields[:8]))
            current[label] = ticks
            if label not in self.prev_cpu:
                continue
            delta = [b - a for a, b in zip(self.prev_cpu[label], ticks)]
            total = sum(delta)
            if total <= 0:
                continue
            busy = round(100 * (total - delta[3] - delta[4] - delta[7]) / total, 1)
            if label == 'cpu':
                values['cpu_pct'] = busy
                values['io_wait_pct'] = round(100 * delta[4] / total, 1)
                values['steal_pct'] = round(100 * delta[7] / total, 1)
            else:
                values.setdefault('core_peak_pct', 0)
                values['core_peak_pct'] = max(values['core_peak_pct'], busy)
        self.prev_cpu = current
        memory = {}
        for line in Path('/proc/meminfo').read_text().splitlines():
            name, *fields = line.split()
            memory[name[:-1]] = int(fields[0])
        values['memory_available_mib'] = round(memory.get('MemAvailable', memory['MemFree']) / 1024)
        values['memory_total_mib'] = round(memory['MemTotal'] / 1024)
        if quick:
            return values
        values['swap_used_mib'] = round((memory['SwapTotal'] - memory['SwapFree']) / 1024)
        values['pressure'] = {}
        for name in ('cpu', 'io', 'memory'):
            try:
                values['pressure'][name] = pressure(Path('/proc/pressure') / name)
            except (OSError, ValueError, IndexError):
                pass
        self.disk_linux(values)
        self.service_usage(values)
        self.tcp_linux(values)
        return values

    def tcp_linux(self, values):
        names = {'Tcp': {'RetransSegs': 'retransmitted'}, 'TcpExt': {
            'ListenDrops': 'listen_drops', 'ListenOverflows': 'listen_overflows', 'TCPTimeouts': 'timeouts'}}
        counters = {}
        for path, group in (('/proc/net/snmp', 'Tcp'), ('/proc/net/netstat', 'TcpExt')):
            try:
                lines = [line.split()[1:] for line in Path(path).read_text().splitlines() if line.startswith(group + ':')]
                header, counts = lines
                fields = dict(zip(header, counts, strict=True))
                counters.update({target: int(fields[key]) for key, target in names[group].items() if key in fields})
            except (OSError, ValueError):
                continue
        if counters:
            values['tcp_delta'] = {key: value - self.prev_tcp[key] for key, value in counters.items()
                                   if key in self.prev_tcp and value >= self.prev_tcp[key]}
            self.prev_tcp = counters

    def disk_linux(self, values):
        if self.disk_nodes is None:
            self.disk_nodes = {p.name for p in Path('/sys/block').iterdir() if not p.name.startswith(('loop', 'ram'))}
        current = {}
        try:
            for line in Path('/proc/diskstats').read_text().splitlines():
                _, _, name, *fields = line.split()
                if name not in self.disk_nodes or len(fields) < 11:
                    continue
                count = int(fields[0]) + int(fields[4])
                ticks = int(fields[3]) + int(fields[7])
                current[name] = (count, ticks)
                if name in self.prev_disk:
                    last_count, last_ticks = self.prev_disk[name]
                    if count > last_count and ticks >= last_ticks:
                        delay = round((ticks - last_ticks) / (count - last_count), 1)
                        values['disk_delay_ms'] = max(delay, values.get('disk_delay_ms', 0))
        except (OSError, ValueError, IndexError):
            return
        self.prev_disk = current

    def service_usage(self, values):
        units = {'mysql':'mysql.service', 'php_shared':'php8.4-fpm.service', 'realtime':'dltk-v3-realtime.service'}
        now = time.monotonic()
        result = {}
        for label, name in units.items():
            group = Path('/sys/fs/cgroup/system.slice') / name
            try:
                cpu = dict(line.split() for line in (group / 'cpu.stat').read_text().splitlines())
                total = int(cpu['usage_usec'])
                capacity = int((group / 'memory.current').read_text())
                previous = self.prev_services.get(label)
                service = {'memory_mib': round(capacity / 2**20, 1)}
                if previous and total >= previous[1] and now > previous[0]:
                    service['cpu_pct'] = round((total - previous[1]) / (now - previous[0]) / 10000, 1)
                result[label] = service
                self.prev_services[label] = (now, total)
            except (OSError, KeyError, ValueError):
                self.prev_services.pop(label, None)
        values['services'] = result

    def windows(self):
        from ctypes import wintypes

        class MemoryStatus(ctypes.Structure):
            _fields_ = [('length', wintypes.DWORD), ('load', wintypes.DWORD),
                        *[(name, ctypes.c_uint64) for name in ('total', 'available', 'pagefile', 'pagefree',
                                                             'virtual', 'virtual_free', 'extended')]]

        kernel = ctypes.WinDLL('kernel32', use_last_error=True)
        counters = [wintypes.FILETIME() for _ in range(3)]
        values = {'platform': 'Windows', 'available': True}
        # GetSystemTimes is scoped to the calling processor group on multi-group hosts.
        if kernel.GetActiveProcessorGroupCount() == 1 and kernel.GetSystemTimes(*(ctypes.byref(counter) for counter in counters)):
            current = tuple(counter.dwHighDateTime * 2**32 + counter.dwLowDateTime for counter in counters)
            previous = self.prev_cpu.get('cpu')
            self.prev_cpu['cpu'] = current
            if previous:
                idle, kernel_ticks, user = (end - begin for begin, end in zip(previous, current))
                if kernel_ticks + user > 0:
                    values['cpu_pct'] = round(100 * (1 - idle / (kernel_ticks + user)), 1)
        memory = MemoryStatus()
        memory.length = ctypes.sizeof(memory)
        if kernel.GlobalMemoryStatusEx(ctypes.byref(memory)):
            values['memory_available_mib'] = round(memory.available / 2**20)
            values['memory_total_mib'] = round(memory.total / 2**20)
        return values


class LiveHostSampler:
    def __init__(self, write, sampler=HostSampler):
        self.write = write
        self.sampler = sampler
        self.host = None
        self.until = 0
        self.next = 0
        self.sequence = 0

    def watch(self, tick):
        self.until = tick + 3

    def deadline(self, tick, fallback):
        return min(self.next, fallback) if tick < self.until else fallback

    def update(self, tick, now):
        if tick >= self.until:
            self.host = None
            return
        if tick < self.next:
            return
        if self.host is None:
            self.host = self.sampler()
        values = self.host.quick()
        self.sequence += 1
        self.write({'timestamp': now, 'sequence': self.sequence, 'available': bool(values.get('available')),
                    **{name: values[name] for name in ('cpu_pct', 'memory_total_mib', 'memory_available_mib')
                       if name in values}})
        self.next = tick + 1


class DatabaseSampler:
    STATUS = ('Threads_running', 'Threads_connected', 'Uptime', 'Innodb_buffer_pool_reads',
              'Innodb_buffer_pool_read_requests', 'Innodb_data_reads', 'Innodb_data_writes',
              'Innodb_row_lock_waits', 'Innodb_row_lock_time', 'Innodb_row_lock_current_waits',
              'Created_tmp_disk_tables', 'Performance_schema_digest_lost')

    def __init__(self, app_config, profile):
        self.app_config = app_config
        self.profile = profile
        self.last = {}
        self.digests = {}
        self.last_poll = None
        self.digest_poll = None
        self.query_metrics = {}

    def sample(self):
        if self.profile is None:
            return {'available': False, 'reason': 'disabled'}
        try:
            import pymysql
        except ImportError:
            return {'available': False, 'reason': 'driver'}
        try:
            config = ConfigParser(interpolation=None)
            with self.profile.open(encoding='utf-8-sig') as file:
                config.read_file(file)
            credentials = config['client']
            options = dict(user=credentials['user'], password=credentials.get('password', ''), autocommit=True,
                           connect_timeout=1, read_timeout=1, write_timeout=1)
            if self.app_config.get('db_socket'):
                options['unix_socket'] = self.app_config['db_socket']
            else:
                options.update(host=self.app_config.get('db_host', '127.0.0.1'),
                               port=int(self.app_config.get('db_port', 3306)))
            with closing(pymysql.connect(**options)) as conn, conn.cursor() as cursor:
                return self.measure(cursor, pymysql.MySQLError)
        except (pymysql.MySQLError, OSError, ValueError, KeyError, ConfigError):
            self.last, self.digests, self.last_poll = {}, {}, None
            self.digest_poll, self.query_metrics = None, {}
            return {'available': False, 'reason': 'unavailable'}

    def measure(self, cursor, mysql_error):
        cursor.execute('SHOW GLOBAL STATUS WHERE Variable_name IN %s', (self.STATUS,))
        status = {name.lower(): int(value) for name, value in cursor.fetchall()}
        status['threads_running'] = max(0, status.get('threads_running', 0) - 1)
        now = time.monotonic()
        restarted = (status.get('uptime', 0) < self.last.get('uptime', 0))
        delta = {}
        if self.last and not restarted:
            for key, value in status.items():
                if key != 'innodb_row_lock_current_waits' and key.startswith(('innodb_', 'created_', 'performance_schema_')) and value >= self.last.get(key, value):
                    delta[key] = value - self.last[key]
        if restarted:
            self.digests = {}
            self.digest_poll = None
        result = {'available': True, 'status': status, 'delta': delta, 'restart': restarted}
        if self.last_poll is not None:
            result['interval_s'] = round(now - self.last_poll)
        self.last, self.last_poll = status, now

        if self.digest_poll is None or now - self.digest_poll >= 45:
            self.query_metrics = self.sample_digests(cursor, mysql_error)
            self.digest_poll = now
        result.update(self.query_metrics)
        if delta.get('performance_schema_digest_lost', 0) > 0:
            result['digest_overflow'] = True

        result['lock_waits'] = None
        try:
            cursor.execute("""SELECT /*+ MAX_EXECUTION_TIME(300) */ COUNT(*)
                FROM performance_schema.data_lock_waits w
                JOIN performance_schema.data_locks l
                    ON l.ENGINE = w.ENGINE AND l.ENGINE_LOCK_ID = w.REQUESTING_ENGINE_LOCK_ID
                WHERE l.OBJECT_SCHEMA = %s""", (self.app_config['db_name'],))
            result['lock_waits'] = int(cursor.fetchone()[0])
        except mysql_error:
            pass
        return result

    def sample_digests(self, cursor, mysql_error):
        try:
            cursor.execute("""SELECT /*+ MAX_EXECUTION_TIME(500) */ DIGEST, COUNT_STAR, SUM_TIMER_WAIT,
                    SUM_ROWS_EXAMINED, SUM_CREATED_TMP_DISK_TABLES
                FROM performance_schema.events_statements_summary_by_digest
                WHERE SCHEMA_NAME = %s AND DIGEST IS NOT NULL AND LAST_SEEN >= NOW() - INTERVAL 10 MINUTE
                ORDER BY LAST_SEEN DESC LIMIT 256""", (self.app_config['db_name'],))
            active = {digest: (calls, elapsed, examined, tmp) for digest, calls, elapsed, examined, tmp in cursor.fetchall()}
        except mysql_error:
            self.digests = {}
            return {'queries': None, 'queries_state': 'unavailable'}
        rows = []
        for digest, counters in active.items():
            if digest not in self.digests:
                continue
            calls, elapsed, examined, tmp = (current - last for current, last in zip(counters, self.digests[digest]))
            if calls > 0 and min(elapsed, examined, tmp) >= 0:
                rows.append({'id': digest[:12], 'count': calls, 'total_ms': round(elapsed / 1e9, 1),
                             'mean_ms': round(elapsed / calls / 1e9, 1), 'examined': examined, 'tmp_disk': tmp})
        state = 'ok' if self.digests else 'warming_up' if active else 'no_schema_digests'
        self.digests = active
        return {'queries': sorted(rows, key=lambda row: row['total_ms'], reverse=True)[:10],
                'queries_state': state, 'queries_warming_up': state == 'warming_up'}

class ApacheSampler:
    """Tail a DLTK-only access log containing numeric fields and one timing header."""

    HEADER = re.compile(rb'dltk;desc=.{1,2}([0-9a-f]{24})\.([a-z_]+)')
    MAX_READ = 64 * 1024

    def __init__(self, path, operations):
        self.path = path
        self.operations = operations
        self.signature = None
        self.offset = 0
        self.buffer = b''
        self.available = False
        self.discarded = 0

    def read(self):
        if self.path is None:
            return []
        try:
            with self.path.open('rb') as file:
                stat = os.fstat(file.fileno())
                signature = stat.st_dev, stat.st_ino
                if signature != self.signature or stat.st_size < self.offset:
                    self.offset = stat.st_size if self.signature is None else 0
                    self.signature = signature
                    self.buffer = b''
                if stat.st_size - self.offset > 4 * self.MAX_READ:
                    self.offset = stat.st_size - self.MAX_READ
                    self.buffer = b''
                    file.seek(self.offset)
                    self.offset += len(file.readline(self.MAX_READ))
                    self.discarded += 1
                file.seek(self.offset)
                raw = file.read(self.MAX_READ)
                self.offset += len(raw)
            self.available = True
        except OSError:
            self.available = False
            return []
        lines = (self.buffer + raw).split(b'\n')
        self.buffer = lines.pop()
        if len(self.buffer) > 1024:
            self.buffer = b''
            self.discarded += 1
        events = []
        for line in lines:
            line = line.removesuffix(b'\r')
            if len(line) > 1024:
                self.discarded += 1
                continue
            try:
                fields = line.split(b'\t')
                if len(fields) not in (5, 11):
                    raise ValueError('Unrecognized Apache log format')
                stamp, microseconds, status, size, header = fields[:5]
                stamp, micros, status, size = map(int, (stamp, microseconds, status, size))
                start_us = stamp if stamp >= 10**14 else None
                started = start_us / 1_000_000 if start_us is not None else stamp
                completed = int(started + micros / 1_000_000) if start_us is not None else stamp
                if abs(time.time() - completed) > 300 or micros < 0 or not 100 <= status <= 599:
                    continue
                stages = {'edge_response_kib':round(max(0, size)/1024, 1)}
                aborted = False
                encoding = None
                if len(fields) == 11:
                    first, sent, connection, content_encoding, original, compressed = fields[5:]
                    aborted = connection == b'X'
                    if content_encoding in (b'gzip', b'br', b'zstd', b'identity'):
                        encoding = content_encoding.decode('ascii')
                    if first.isdigit() and int(first) <= micros:
                        stages['edge_ttfb'] = round(int(first) / 1000, 1)
                        stages['edge_send'] = round((micros - int(first)) / 1000, 1)
                    for key, value in (('edge_wire_kib', sent), ('edge_original_kib', original), ('edge_compressed_kib', compressed)):
                        if value.isdigit():
                            stages[key] = round(int(value) / 1024, 1)
                tag = self.HEADER.search(header)
                if tag:
                    request_id, operation = (field.decode('ascii') for field in tag.groups())
                    if operation not in self.operations:
                        continue
                elif status >= 500 or aborted:
                    request_id, operation = token_hex(12), 'edge_error'
                else:
                    continue
                event = dict(source='edge', id=request_id, op=operation, ms=min(MAX_OBSERVATION_MS, round(micros/1000, 1)),
                    outcome='timeout' if status == 504 else ('error' if status >= 400 or aborted else 'ok'),
                    status=status, stages=stages)
                if micros > MAX_OBSERVATION_MS * 1000:
                    event['duration_capped'] = True
                if aborted:
                    event['failure'] = 'connection_aborted'
                if encoding:
                    event['encoding'] = encoding
                if tag and start_us is not None:
                    event['apache_start_us'] = start_us
                events.append((event, completed))
            except ValueError:
                self.discarded += 1
        return events
