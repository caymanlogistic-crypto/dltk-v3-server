"""Bounded summaries of comparable DLTK actions."""

from collections import Counter, defaultdict
import math

SECTIONS = {'trips', 'terminal_expenses', 'settlements', 'directory', 'tariffs'}
MEASUREMENTS = ('visible', 'resource', 'server')
MIN_SAMPLES = 10
MAX_PENDING = 1024
MAX_STORED = 24000


def actor_id(value):
    return value if type(value) is int and 0 < value <= 2**63 - 1 else None


def percentile_ceiling(buckets, count, fraction):
    target = math.ceil(count * fraction)
    seen = 0
    for ceiling, hits in sorted(buckets.items()):
        seen += hits
        if seen >= target:
            return ceiling
    return None


class Overview:
    def __init__(self, db):
        self.db = db
        self.pending = {}
        db.execute("""CREATE TABLE IF NOT EXISTS overview(
            minute INTEGER, release TEXT, section TEXT, op TEXT, source TEXT,
            actor INTEGER, ceiling INTEGER, hits INTEGER, slow INTEGER,
            PRIMARY KEY(minute,release,section,op,source,actor,ceiling)) WITHOUT ROWID""")

    def record(self, event, now, release, ceiling, slow):
        actor, section, source = (event.get(key) for key in ('actor', 'section', 'source'))
        if not actor or section not in SECTIONS or source not in MEASUREMENTS or event['outcome'] != 'ok':
            return
        minute = now // 900 * 900
        key = (minute, release, section, event['op'], source, actor, ceiling)
        if key in self.pending or len(self.pending) < MAX_PENDING:
            row = self.pending.setdefault(key, [0, 0])
            row[0] += 1
            row[1] += int(slow)

    def flush(self):
        self.db.executemany("""INSERT INTO overview VALUES(?,?,?,?,?,?,?,?,?)
            ON CONFLICT DO UPDATE SET hits=hits+excluded.hits, slow=slow+excluded.slow""",
            ((*key, *hits) for key, hits in self.pending.items()))

    def expire(self, now):
        self.db.execute('DELETE FROM overview WHERE minute < ?', (now - 86400,))
        self.db.execute("""DELETE FROM overview WHERE (minute,release,section,op,source,actor,ceiling) IN
            (SELECT minute,release,section,op,source,actor,ceiling FROM overview
             ORDER BY minute DESC,release,section,op,source,actor,ceiling LIMIT -1 OFFSET ?)""", (MAX_STORED,))

    def trim(self):
        self.db.execute('DELETE FROM overview WHERE minute IN (SELECT MIN(minute) FROM overview)')

    def report(self, since, release, operations):
        by_group = defaultdict(dict)
        for section, op, source, actor, ceiling, hits, slow in self.db.execute("""SELECT section,op,source,actor,
            ceiling,SUM(hits),SUM(slow) FROM overview WHERE minute>=? AND release=?
            GROUP BY section,op,source,actor,ceiling""", (since, release)):
            person = by_group[section, op, source].setdefault(actor, [Counter(), 0, 0])
            person[0][ceiling] += hits
            person[1] += hits
            person[2] += slow

        actions = []
        people = {}
        sections = defaultdict(Counter)
        picked = set()
        for (section, op, source), actors in sorted(by_group.items(),
                key=lambda entry: (entry[0][:2], MEASUREMENTS.index(entry[0][2]))):
            overall = Counter()
            count = 0
            slow = 0
            for buckets, person_count, person_slow in actors.values():
                overall.update(buckets)
                count += person_count
                slow += person_slow
            group = (section, op)
            if count >= MIN_SAMPLES and group not in picked:
                picked.add(group)
                sections[section].update(count=count, slow=slow)
                if slow >= 3:
                    actions.append(dict(section=section, op=op, source=source, count=count, slow=slow,
                                        tail=percentile_ceiling(overall, count, .9)))

            threshold = operations[op][1]
            for actor, (buckets, own_count, own_slow) in actors.items():
                peer_count = count - own_count
                if own_count < MIN_SAMPLES or peer_count < MIN_SAMPLES or own_slow < 3:
                    continue
                typical = percentile_ceiling(buckets, own_count, .5)
                peers = percentile_ceiling(overall - buckets, peer_count, .5)
                if typical <= threshold or typical < max(peers * 1.5, peers + 100):
                    continue
                rank = (typical - peers, typical)
                if actor not in people or rank > people[actor][0]:
                    people[actor] = (rank, dict(actor=actor, section=section, op=op, source=source,
                        typical=typical, peers=peers, count=own_count))
        actions.sort(key=lambda row: (-row['tail'], -row['slow'], row['section'], row['op']))
        areas = [dict(section=section, **stats) for section, stats in sections.items() if stats['slow']]
        areas.sort(key=lambda row: (-row['slow'], -(row['slow'] / row['count']), row['section']))
        ranked = sorted(people.values(), key=lambda entry: entry[0], reverse=True)
        return dict(actions=actions[:4], sections=areas[:3], people=[row for _, row in ranked[:4]],
                    comparable=bool(picked),
                    personal_comparable=any(sum(sample[1] >= MIN_SAMPLES for sample in actors.values()) >= 2
                                            for actors in by_group.values()))
