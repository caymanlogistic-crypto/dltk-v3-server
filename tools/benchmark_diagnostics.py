"""Measure HTTP overhead of diagnostics on one dedicated loopback DLTK copy."""

import argparse
from concurrent.futures import ThreadPoolExecutor
import json
import math
import os
from pathlib import Path
import re
import statistics
import time

from benchmark import Session, is_loopback, meta_value, password_from_file, validate_base
from performance_collector import read_config

FLAG = re.compile(rb'(?m)^DIAGNOSTICS_ENABLED[ \t]*=[ \t]*"[01]"[ \t]*\r?$')


def change_flag(path, original, enabled):
    value = b'DIAGNOSTICS_ENABLED = "1"' if enabled else b'DIAGNOSTICS_ENABLED = "0"'
    updated, count = FLAG.subn(value, original)
    if count != 1:
        raise ValueError('Exactly one private DIAGNOSTICS_ENABLED entry is required')
    write_config(path, updated)


def write_config(path, data):
    temporary = path.with_suffix('.benchmark.tmp')
    temporary.write_bytes(data)
    if os.name != 'nt':
        temporary.chmod(path.stat().st_mode & 0o777)
    os.replace(temporary, path)


def auth(index, base, login, password):
    session = Session(index, base, password, True)
    page, _ = session.request('/login', 'login page')
    session.csrf = meta_value(page.decode('utf-8'), 'csrf-token')
    reply, _ = session.request('/login', 'login', {'login': login, 'password': password})
    if not json.loads(reply).get('redirect'):
        raise ValueError('Test login did not complete')
    return session


def measure(session, routes):
    return {name: session.request(path, name)[1]['total_ms'] for name, path in routes.items()}


def percentile(values, fraction):
    ordered = sorted(values)
    return ordered[max(0, math.ceil(len(values) * fraction) - 1)]


def summarize(arms, duration, operations):
    output = {}
    for enabled in (False, True):
        table = {}
        for op in operations:
            values = [sample[op] for sample in arms[enabled]]
            table[op] = dict(n=len(values), p50=round(statistics.median(values), 2),
                             p95=round(percentile(values, .95), 2))
        output['on' if enabled else 'off'] = {
            'operations': table, 'operations_per_s': round(len(operations)*len(arms[enabled])/duration[enabled], 3),
        }
    output['comparisons'] = {}
    for op in operations:
        before = output['off']['operations'][op]['p95']
        after = output['on']['operations'][op]['p95']
        budget = max(5, before * .02)
        output['comparisons'][op] = dict(p95_delta_ms=round(after-before, 2), budget_ms=round(budget, 2),
                                         passed=after-before <= budget)
    output['throughput_delta_percent'] = round(
        100*(output['on']['operations_per_s']/output['off']['operations_per_s']-1), 2)
    return output


def run(args, base, original):
    password = password_from_file(args.password_file)
    sessions = []
    # Spread the warm-up sign-ins across dedicated QA users so normal rate limits apply.
    for index in range(args.workers):
        sessions.append(auth(index, base, args.login[index % len(args.login)], password))
    actor = sessions[0]
    page, _ = actor.request('/vitrine?table=vyvoz', 'fixture check')
    ids = json.loads(meta_value(page.decode('utf-8'), 'vitrine-row-manifest'))
    if len(ids) < 20 or not all(type(value) is int and value > 0 for value in ids[:20]):
        raise ValueError('A test copy with at least 20 active fixture rows is required')
    routes = {
        'open_grid':'/vitrine?table=vyvoz',
        'load_rows':'/api/vitrine/rows?table=vyvoz&ids='+','.join(map(str, ids[:20])),
        'load_manifest':'/api/workspace/manifest?table=vyvoz',
        'search_rows':'/api/workspace/manifest?table=vyvoz&q=DLTK-DIAGNOSTICS-SYNTHETIC-NO-MATCH',
    }
    if args.operation:
        routes = {name: routes[name] for name in args.operation}
    arms, duration = {False: [], True: []}, {False: 0.0, True: 0.0}
    with ThreadPoolExecutor(max_workers=args.workers) as pool:
        for index in range(args.pairs):
            order = (False, True) if index % 2 == 0 else (True, False)
            for enabled in order:
                change_flag(args.config, original, enabled)
                # Same pre-warm in each arm. The subsequent block includes HTTP queueing at this concurrency.
                measure(actor, routes)
                start = time.perf_counter()
                arms[enabled].extend(pool.map(lambda session: measure(session, routes), sessions))
                duration[enabled] += time.perf_counter() - start
    return {'environment':'dedicated loopback PHP/MySQL application',
            'pairs':args.pairs, 'sessions':args.workers, **summarize(arms, duration, routes)}


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--base-url', required=True)
    parser.add_argument('--config', required=True, type=Path)
    parser.add_argument('--password-file', required=True, type=Path)
    parser.add_argument('--login', required=True, action='append')
    parser.add_argument('--workers', type=int, default=3)
    parser.add_argument('--pairs', type=int, default=12)
    parser.add_argument('--operation', action='append', choices=('open_grid','load_rows','load_manifest','search_rows'))
    parser.add_argument('--output', type=Path)
    parser.add_argument('--isolated', action='store_true', help='Confirm the private config belongs to the dedicated QA copy')
    args = parser.parse_args()
    base = validate_base(args.base_url)
    if not args.isolated or not is_loopback(base) or not 1 <= args.workers <= 15 or not 4 <= args.pairs <= 30:
        parser.error('A dedicated loopback copy, 1–15 sessions and 4–30 pairs are required')
    config = read_config(args.config, 'workspace')
    if config['app_url'].rstrip('/') + config.get('app_base_path', '') != base or Path(config['private_dir']).resolve() != args.config.parent.resolve():
        parser.error('The supplied runtime file must belong to this isolated application')
    original = args.config.read_bytes()
    try:
        report = run(args, base, original)
    finally:
        if args.config.read_bytes() != original:
            write_config(args.config, original)
    result = json.dumps(report, indent=2)
    if args.output:
        args.output.write_text(result, encoding='utf-8')
    print(result)


if __name__ == '__main__':
    main()
