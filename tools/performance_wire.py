"""Nonblocking, best-effort telemetry for the DLTK WebSocket process."""

import json
import re
import secrets
import socket


class RealtimeDiagnostics:
    @classmethod
    def from_config(cls, config):
        if config.get('diagnostics_enabled') != '1':
            return None
        key = config.get('diagnostics_key', '')
        try:
            port = int(config.get('diagnostics_port', 0))
            if re.fullmatch(r'[0-9a-f]{48}', key) and 1024 <= port <= 65535:
                return cls(key, port)
        except (OSError, ValueError):
            pass
        return None

    def __init__(self, key, port):
        self.socket = socket.socket(socket.AF_INET, socket.SOCK_DGRAM)
        self.socket.setblocking(False)
        self.key = key.encode('ascii') + b'\n'
        self.address = ('127.0.0.1', port)

    @staticmethod
    def new_id():
        return secrets.token_hex(12)

    def record(self, operation, elapsed, outcome='ok', trace=None, stages=None):
        data = dict(source='ws', id=trace or self.new_id(), op=operation,
                    ms=round(elapsed, 2), outcome=outcome, stages=stages or {})
        try:
            self.socket.sendto(self.key + json.dumps(data, separators=(',', ':')).encode('ascii'), self.address)
        except OSError:
            pass
