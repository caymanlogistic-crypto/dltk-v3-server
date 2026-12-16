from io import BytesIO
from pathlib import Path
import json
from shutil import which
import struct
import subprocess
import sys
import tempfile
import time
import unittest
from unittest.mock import patch

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'tools'))
from performance_collector import OPERATIONS, PoolWindow, Store, clean, packet_from_wire, percentile
from performance_sources import ApacheSampler, LiveHostSampler, fpm_status
from performance_wire import RealtimeDiagnostics

NOW = 1_800_000_000


def event(source='server', request_id='f'*24, operation='load_rows', elapsed=800, **fields):
    return dict(source=source, op=operation, id=request_id, ms=elapsed, **fields)


class DiagnosticsTest(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.store = Store(Path(self.temp.name) / 'metrics.sqlite3')
        self.addCleanup(self.temp.cleanup)
        self.addCleanup(self.store.db.close)

    @unittest.skipUnless(which('php'), 'PHP CLI is needed to exercise SQL redaction')
    def test_slow_sql_redacts_literals_and_ignores_ambiguous_sql(self):
        source = Path(__file__).resolve().parents[1] / 'app/local-admin/src/DiagnosticsSql.php'
        queries = [
            "SELECT id, `status` FROM records /* private trace */ WHERE id=12345 AND name='private''name' "
            'AND tag=:secret AND state="secret" AND score>=.5e+2 -- private note\nAND key_hash=0x9acd',
            "INSERT INTO cell_versions (id, value) VALUES (9, 'text');",
            "SELECT 'quote\\'secret'",
            'SELECT name FROM records /* nested /* note */ private */',
            'SELECT id FROM records; SELECT name FROM users',
            'SET PASSWORD = "private"',
        ]
        code = ('require $argv[1]; $data=json_decode(stream_get_contents(STDIN),true); '
                'echo json_encode(array_map("diagnostics_sql_template",$data), JSON_THROW_ON_ERROR);')
        output = subprocess.run(['php', '-r', code, str(source)], input=json.dumps(queries),
                                capture_output=True, check=True, text=True)
        self.assertEqual([
            'SELECT id, `status` FROM records WHERE id=? AND name=? AND tag=? AND state=? AND score>=? AND key_hash=?',
            'INSERT INTO cell_versions (id, value) VALUES (?, ?)', None, None, None, None,
        ], json.loads(output.stdout))

    def test_slow_sql_by_period_keeps_rank_without_global_mysql_digests(self):
        sample = dict(id='b'*16, stage='db_statement', ms=90, template='SELECT id FROM records WHERE id=?',
                      file='WorkspaceVitrine.php', line=123)
        self.store.record(event(request_id='a'*24, elapsed=100, slow_sql=[sample]), NOW, 'abc')
        self.store.record(event(request_id='b'*24, elapsed=150, slow_sql=[dict(sample, ms=120)]), NOW, 'abc')
        self.store.record(event(request_id='c'*24, elapsed=600, slow_sql=[dict(sample, ms=500)]), NOW-7200, 'old')
        self.store.record(event(request_id='d'*24, elapsed=700, operation='analytics_summary',
                                slow_sql=[dict(sample, ms=200)]), NOW, 'abc')
        self.store.flush(NOW, None)
        report = self.store.report(NOW, 'abc', True, {'database': {'queries_state':'no_schema_digests'}})
        rows = report['slowSql']
        self.assertEqual([('load_rows', 210), ('analytics_summary', 200)],
                         [(row['op'], row['total_ms']) for row in rows['hour']])
        self.assertEqual((2, 105, 120), tuple(rows['hour'][0][key] for key in ('hits', 'mean_ms', 'max_ms')))
        self.assertEqual(710, rows['day'][0]['total_ms'])
        self.assertEqual(sample['template'], rows['day'][0]['template'])
        self.assertEqual((sample['file'], sample['line']), (rows['day'][0]['file'], rows['day'][0]['line']))
        self.assertTrue(all('slow_sql' not in trace.get('server', {}) for trace in report['dayDetails']))
        self.assertNotIn('slow_sql', clean(event(source='browser', operation='interaction', slow_sql=[sample])))
        self.assertNotIn('slow_sql', clean(event(slow_sql=[dict(sample, template="SELECT 'private'")])))

    def test_slow_sql_limits_leave_incident_storage_available(self):
        sample = dict(id='b'*16, stage='db_statement', ms=80, template='SELECT id FROM records',
                      file='Workspace.php', line=321)
        with patch('performance_collector.SQL_MINUTE_LIMIT', 2):
            for i in range(8):
                self.store.record(event(request_id=f"{1000+i:024x}", elapsed=100, slow_sql=[sample]), NOW, 'abc')
        self.store.record(event(request_id='d'*24, elapsed=600, status=503), NOW, 'abc')
        self.store.flush(NOW, None)
        self.assertEqual(6, self.store.counters['sql_samples_limited'])
        self.assertEqual(2, self.store.slow_sql(NOW)[0]['hits'])
        self.assertTrue(any(trace.get('server', {}).get('status') == 503 for trace in self.store.detail_traces(NOW)))
        self.store.flush(NOW+86401, None, cleanup=True)
        self.assertEqual([], self.store.slow_sql(NOW))

    def test_overview_compares_only_authenticated_equivalent_samples_and_keeps_details_private(self):
        for i in range(12):
            self.store.record(event(request_id=f"{i:024x}", elapsed=1800, actor=11, section='trips'), NOW, 'abc')
            self.store.record(event(request_id=f"{i+100:024x}", elapsed=230, actor=12, section='trips'), NOW, 'abc')
            self.store.record(event(request_id=f"{i+200:024x}", elapsed=2100, actor=13, section='directory'), NOW, 'abc')
            self.store.accept({'source':'client_batch','session':'a'*24,'actor':12,'events':[
                event(source='resource', request_id=f"{i:024x}", elapsed=9000, actor=11, section='trips')
            ]}, NOW, 'abc')
        self.store.record(event(request_id='e'*24, elapsed=10000, actor=14, section='tariffs'), NOW, 'abc')
        for i in range(10):
            self.store.record(event(request_id=f"{i+800:024x}", elapsed=10000, actor=14, section='tariffs', status=302), NOW, 'abc')
        self.store.flush(NOW, None, cleanup=True)
        report = self.store.report(NOW, 'abc', True, {})
        overview = report['overview']['hour']
        self.assertEqual([(11, 'server', 'trips')], [(p['actor'], p['source'], p['section']) for p in overview['people']])
        self.assertEqual({'trips','directory'}, {area['section'] for area in overview['sections']})
        self.assertEqual({'trips','directory'}, {item['section'] for item in overview['actions']})
        self.assertTrue(overview['personal_comparable'])
        self.assertNotIn('"actor"', self.store.db.execute('SELECT GROUP_CONCAT(event) FROM detail').fetchone()[0])
        self.assertEqual(0, self.store.db.execute("SELECT COUNT(*) FROM overview WHERE source='resource'").fetchone()[0])
        self.store.expire(NOW+90000)
        self.assertEqual(0, self.store.db.execute("SELECT COUNT(*) FROM overview").fetchone()[0])

    def test_overview_requires_individually_comparable_peers(self):
        for actor, count, elapsed in ((11,10,1800),(12,9,230),(13,1,230)):
            for i in range(count):
                self.store.record(event(request_id=f"{actor*100+i:024x}", elapsed=elapsed, actor=actor,
                                        section='terminal_expenses'), NOW, 'abc')
        self.store.flush(NOW, None)
        overview = self.store.report(NOW, 'abc', True, {})['overview']['hour']
        self.assertFalse(overview['personal_comparable'])
        self.assertEqual([], overview['people'])
        self.store.record(event(request_id='e'*24, elapsed=230, actor=12,
                                section='terminal_expenses'), NOW, 'abc')
        self.store.flush(NOW, None)
        overview = self.store.report(NOW, 'abc', True, {})['overview']['hour']
        self.assertTrue(overview['personal_comparable'])
        self.assertEqual([11], [row['actor'] for row in overview['people']])

    def test_overview_compares_guaranteed_bucket_bounds(self):
        for actor, elapsed in ((11,351),(12,299)):
            for i in range(10):
                self.store.record(event(request_id=f"{actor*100+i:024x}", operation='save_cell', elapsed=elapsed,
                                        actor=actor, section='trips'), NOW, 'abc')
        self.store.flush(NOW, None)
        overview = self.store.report(NOW, 'abc', True, {})['overview']['hour']
        self.assertTrue(overview['personal_comparable'])
        self.assertEqual([], overview['people'])

    def test_live_sampler_has_one_clock_and_stops_without_a_viewer(self):
        produced = []
        sampler = LiveHostSampler(produced.append, lambda: type('Probe', (), {'quick': lambda s: {
            'available':True, 'cpu_pct':27, 'memory_total_mib':8192, 'memory_available_mib':4096,
            'filesystem':'ignore'}})())
        sampler.update(10, NOW)
        sampler.watch(10)
        sampler.update(10, NOW)
        sampler.watch(10.2)
        sampler.update(10.2, NOW)
        sampler.update(11, NOW+1)
        sampler.update(13.5, NOW+4)
        sampler.update(18, NOW+8)
        self.assertEqual([1, 2], [row['sequence'] for row in produced])
        self.assertEqual({'available','cpu_pct','memory_total_mib','memory_available_mib','sequence','timestamp'}, set(produced[0]))
        self.assertIsNone(sampler.host)

    def test_live_sampler_does_not_catch_up_after_a_late_sample(self):
        produced = []
        sampler = LiveHostSampler(produced.append, lambda: type('Probe', (), {'quick': lambda s: {
            'available':True, 'cpu_pct':27}})())
        sampler.watch(0.1)
        sampler.update(0.1, NOW)
        sampler.update(1.99, NOW+1)
        sampler.update(2.10, NOW+1)
        self.assertEqual([NOW,NOW+1], [row['timestamp'] for row in produced])
        self.assertEqual(2.99, sampler.deadline(2.10, 4))
        sampler.watch(2.35)
        sampler.update(3.0, NOW+2)
        self.assertEqual([NOW,NOW+1,NOW+2], [row['timestamp'] for row in produced])

    @unittest.skipUnless(which('php'), 'PHP required to run the dashboard status contract')
    def test_host_summary_needs_sustained_measured_pressure(self):
        def samples(cpu, memory=(50, 50, 50), times=(0, 15, 30), linux_disk=False):
            rows = []
            for busy, used, age in zip(cpu, memory, times):
                host = dict(available=True, cpu_pct=busy, memory_total_mib=100, memory_available_mib=100-used)
                if linux_disk:
                    host.update(platform='Linux', disk_delay_ms=80, pressure={'io':{'some':40,'full':31}})
                rows.append([NOW-age, {'host':host}])
            return rows

        scenarios = [samples((24, 21, 42)), samples((84, 87, 90)), samples((94, 65, 20), (98, 99, 97)),
                     samples((99, 14, 18)), samples((80, 80, 80), times=(40, 55, 70)),
                     samples((None, None, None)), samples((20, 20, 20), linux_disk=True)]
        helper = Path(__file__).resolve().parents[1] / 'app/local-admin/src/DiagnosticsOverview.php'
        code = ("require $argv[1]; $input=json_decode(stream_get_contents(STDIN),true); "
                "echo json_encode(array_map(fn($history) => diagnostics_host_overview($history,true,1800000000),$input));")
        result = subprocess.run(['php','-r',code,str(helper)], input=json.dumps(scenarios), capture_output=True,
                                text=True, check=True)
        states = json.loads(result.stdout)
        self.assertEqual(['success','warning','error','success','info','info','error'], [s['tone'] for s in states])
        self.assertIn('ОЗУ', states[2]['fact'])
        self.assertIn('диск', states[-1]['fact'])

    @unittest.skipUnless(which('php'), 'PHP required to run the diagnostics scope contract')
    def test_scope_keeps_three_views_separate_and_falls_back_to_common(self):
        helper = Path(__file__).resolve().parents[1] / 'app/local-admin/src/Diagnostics.php'
        code = ("function runtime_config(){return ['APP_URL'=>'https://qa.example.test'];} "
                "function configured_origin($url){$p=parse_url($url);return $p['scheme'].'://'.$p['host'];} "
                "function app_url_path($path){return '/dltk-v3'.$path;} require $argv[1]; "
                "$select=new ReflectionMethod(DiagnosticsRequest::class,'section'); "
                "foreach(json_decode(stream_get_contents(STDIN),true) as [$path,$query,$ref]) {"
                "$_GET=$query; $_SERVER['HTTP_REFERER']=$ref; $_SERVER['REQUEST_METHOD']=($query['post']??false)?'POST':'GET'; "
                "$sections[]=$select->invoke(null,$path); } "
                "echo json_encode($sections);")
        page = 'https://qa.example.test/dltk-v3/vitrine?table=vyvoz&tripView='
        target = '/api/vitrine/cell'
        cases = [
            [target,{},page+'main'], [target,{},page+'terminal-expenses'],
            [target,{},page+'counterparty-settlements'], [target,{},''],
            [target,{},page.replace('qa.example','bad.example')+'terminal-expenses'],
            [target,{},page.replace('/dltk-v3','')+'terminal-expenses'],
            [target,{'tripView':'main'},page+'counterparty-settlements'],
            ['/vitrine',{},''],
            ['/api/workspace/undo',{},page+'terminal-expenses'],
            ['/api/workspace/undo',{'post':True},page+'terminal-expenses'],
        ]
        result = subprocess.run(['php','-r',code,str(helper)], input=json.dumps(cases), capture_output=True,
                                text=True, check=True)
        self.assertEqual(['trips','terminal_expenses','settlements','trips_common','trips_common','trips_common',
                          'trips','trips',None,'terminal_expenses'], json.loads(result.stdout))

    def test_wire_requires_key_and_valid_json(self):
        self.assertIsNone(packet_from_wire(b'wrong\n{}', b'key'))
        self.assertIsNone(packet_from_wire(b'key\n[' + b'-'*9000, b'key'))
        self.assertIsNone(packet_from_wire(b'key\nnot json', b'key'))
        self.assertEqual({'ms':1}, packet_from_wire(b'key\n{"ms":1}', b'key'))

    def test_payload_is_allowlisted_even_for_trusted_channels(self):
        clean_event = clean(event(status=200, stages={'db_statement':27, 'SELECT arbitrary payload':20},
                                  query='private string', url='/private', user='person', value='secret'))
        self.assertEqual({'db_statement':27}, clean_event['stages'])
        self.assertEqual({'source','id','op','ms','outcome','stages','status'}, set(clean_event))
        self.assertIsNone(clean(event(operation='customer-name')))
        self.assertIsNone(clean(event(elapsed=float('inf'))))
        self.assertIsNone(clean(event(elapsed=True)))
        self.assertIsNone(clean(event(source={})))

    def test_failure_category_is_safe_and_does_not_change_existing_error_counts(self):
        classified = clean(event(status=409, outcome='error', failure='revision_conflict',
                                 stages={'writer_wait':30, 'writer_hold':50}))
        self.assertEqual('revision_conflict', classified['failure'])
        self.assertEqual({'writer_wait':30, 'writer_hold':50}, classified['stages'])
        self.assertNotIn('failure', clean(event(status=503, failure='private server message')))

    def test_grid_opening_links_to_the_same_request_and_counts_only_complete_slow_phases(self):
        phases = dict(open_response=250, open_tab=10, open_session=25, open_assets=1200,
                      open_rows=90, open_paint=16, open_row_count=22, open_cell_count=484)
        for i in range(3):
            request_id = f"{i:024x}"
            self.store.record(event(request_id=request_id, operation='open_grid', actor=11,
                                    section='trips', elapsed=100), NOW, 'abc')
            self.store.accept({'source':'client_batch','session':'a'*24,'actor':11,'events':[
                event(source='browser', request_id=request_id, operation='grid_interactive',
                      opening_kind='grid_interactive', grid_section='trips', script_group='startup',
                      elapsed=1600, stages=phases if i < 2 else {'open_response': 200})
            ]}, NOW+30, 'abc')
        self.store.record(event(source='browser', request_id='e'*24, operation='grid_view_switch',
                                opening_kind='grid_view_switch', elapsed=500,
                                stages=dict(open_response=100, open_prepare=20, open_rows=250, open_paint=16)), NOW, 'abc')
        self.store.flush(NOW+30, None)
        report = self.store.report(NOW+30, 'abc', True, {})
        self.assertEqual({'grid_interactive': {'stage':'open_assets','count':2,'compared':2}},
                         report['openingStages']['day'])
        linked = [trace for trace in report['dayDetails'] if 'server' in trace and 'browser' in trace]
        self.assertEqual(3, len(linked))
        self.assertTrue(all(trace['recorded'] == NOW for trace in linked))
        self.assertTrue(all('actor' not in trace['browser'] for trace in linked))
        self.assertTrue(any(trace['browser']['stages'].get('open_cell_count') == 484 for trace in linked))

    def test_grid_and_rejection_context_is_allowlisted_and_hidden_is_not_an_error(self):
        opening = clean(event(source='browser', operation='grid_open_incomplete',
                              opening_kind='grid_reload', opening_result='hidden', script_group='arbitrary.js',
                              grid_section='tampered', outcome='error', message='private text'))
        self.assertEqual('cancelled', opening['outcome'])
        self.assertEqual('grid_reload', opening['opening_kind'])
        self.assertNotIn('script_group', opening)
        self.assertNotIn('grid_section', opening)
        self.assertNotIn('message', opening)
        self.assertIsNone(clean(event(source='browser', operation='grid_open_incomplete', opening_result='arbitrary')))
        rejection = clean(event(operation='save_cell', status=400, failure='validation', reason='invalid_cargo-value',
                                field='AH', input_kind='paste', value='private text', row=123))
        self.assertEqual(('invalid_cargo-value','AH','paste'),
                         (rejection['reason'],rejection['field'],rejection['input_kind']))
        self.assertFalse({'value','row'} & rejection.keys())
        range_rejection = clean(event(operation='save_range', status=400, failure='validation',
                                      reason='cargo-value_out_of_range', field='AH', input_kind='paste'))
        self.assertEqual('cargo-value_out_of_range', range_rejection['reason'])
        self.assertEqual('AH', range_rejection['field'])
        unavailable_column = clean(event(operation='save_cell', status=404, failure='client',
                                         reason='invalid_column', field='QQQ'))
        self.assertNotIn('field', unavailable_column)
        door_column = clean(event(operation='save_cell', status=409, failure='conflict',
                                  reason='row_not_visible', field='U2'))
        self.assertEqual('U2', door_column['field'])
        analytics = clean(event(operation='analytics_trip', status=404, failure='client',
                                reason='trip_cancelled', field='AH'))
        self.assertEqual('trip_cancelled', analytics['reason'])
        self.assertNotIn('field', analytics)

    def test_browser_event_without_phases_is_collected_from_older_packet_shape(self):
        sample=clean(event(source='browser',operation='grid_interactive',elapsed=650,stages=[]))
        self.assertEqual('grid_interactive', sample['op'])
        self.assertEqual({}, sample['stages'])

    def test_detail_quota_keeps_an_operation_and_its_correlated_samples(self):
        rare = 'f'*24
        self.store.record(event(request_id=rare, operation='save_cell', elapsed=800,
                                outcome='error', status=409, failure='revision_conflict'), NOW, 'abc')
        self.store.record(event(request_id=rare, source='resource', operation=None, elapsed=1000),
                          NOW+1, 'abc')
        for i in range(90):
            self.store.record(event(request_id=f"{i+1:024x}", operation='load_rows', elapsed=1000),
                              NOW+2+i, 'abc')
        self.store.flush(NOW+100, None)
        details = self.store.report(NOW+100, 'abc', True, {})['details']
        selected, = (trace for trace in details if trace.get('server',{}).get('id')==rare)
        self.assertEqual('revision_conflict', selected['server']['failure'])
        self.assertEqual(1000, selected['resource']['ms'])

    def test_day_details_keep_only_sources_inside_the_window(self):
        cutoff = NOW - 86400
        self.store.remember_detail(clean(event(elapsed=1000)), cutoff-1, 'abc')
        self.store.remember_detail(clean(event(source='resource', elapsed=1000)), cutoff+1, 'abc')
        self.store.flush(NOW, None)

        trace, = self.store.report(NOW, 'abc', True, {})['dayDetails']
        self.assertNotIn('server', trace)
        self.assertEqual(cutoff+1, trace['recorded'])
        self.assertIn('resource', trace)

    def test_histogram_counts_fast_and_slow_with_details_separate(self):
        for i in range(60):
            self.store.record(event(request_id=f"{i+65536:024x}", elapsed=450), NOW, 'abc')
        self.store.record(event(elapsed=900, outcome='error'), NOW, 'abc')
        self.store.flush(NOW, None, cleanup=True)
        summary, = self.store.summary(NOW - 900, 'abc')
        self.assertEqual((61,500,500,1,1,400),
                         tuple(summary[key] for key in ('count','p50','p95','slow','errors','excess')))
        n, = self.store.db.execute('SELECT COUNT(*) FROM detail').fetchone()
        self.assertLess(n, 61)
        self.assertEqual(25, percentile({10:1,25:10,50:1}, .9))

    def test_correlated_resource_arrives_before_server_and_is_deduplicated(self):
        resource = event(source='resource', operation=None, elapsed=400, stages={'ttfb':300,'paint':950,'paint_after':550})
        self.store.accept({'source':'client_batch','session':'a'*24,'events':[resource, resource]}, NOW, 'abc')
        self.store.record(event(elapsed=300, outcome='error', status=503, stages={'db_prepare':20}), NOW+1, 'abc')
        self.store.flush(NOW+1, None)
        report = self.store.report(NOW+1, 'abc', True, {})
        sections = {row['source']: row['count'] for row in report['summary']}
        self.assertEqual({'server':1,'resource':1,'visible':1}, sections)
        self.assertEqual(1, report['counts']['duplicates'])
        detail, = report['details']
        self.assertEqual(503, detail['server']['status'])
        self.assertEqual(400, detail['resource']['ms'])
        self.assertEqual(950, detail['visible']['ms'])

    def test_unmatched_and_rate_limited_are_visible_as_collection_health(self):
        client = lambda items: {'source':'client_batch','session':'a'*24,'events':items}
        for batch in range(5):
            self.store.accept(client([event(source='resource', request_id=f'{batch*100+i:024x}')
                                       for i in range(24)]), NOW, 'abc')
        self.store.flush(NOW+21, None)
        self.assertEqual(24, self.store.counters['limited'])
        self.assertEqual(96, self.store.counters['unlinked'])

    def test_hour_uses_current_release_and_keeps_previous_for_comparison(self):
        self.store.record(event(), NOW, 'old')
        self.store.flush(NOW, None)
        self.store.record(event(request_id='a'*24, operation='save_date'), NOW+900, 'new')
        self.store.flush(NOW+900, None)
        result = self.store.report(NOW+901, 'new', True, {})
        self.assertEqual('save_date', result['summary'][0]['op'])
        self.assertEqual('old', result['comparison']['release'])
        self.assertEqual('load_rows', result['comparison']['day'][0]['op'])

    def test_day_combines_reports_across_releases_from_existing_storage(self):
        report_time = NOW + 17
        cutoff = report_time - 86400
        releases = [('too-old', NOW - 86401), ('first', cutoff), ('second', NOW - 1800), ('current', NOW)]
        for index, (release, stamp) in enumerate(releases):
            for actor, elapsed in ((11, 1800), (12, 230)):
                for sample in range(4):
                    request_id = f'{index * 100 + actor * 4 + sample:024x}'
                    self.store.record(event(request_id=request_id, elapsed=elapsed, actor=actor, section='trips'),
                                      stamp, release)
            self.store.flush(stamp, None)

        reopened = Store(Path(self.temp.name) / 'metrics.sqlite3')
        self.addCleanup(reopened.db.close)
        reopened.expire(report_time)
        result = reopened.report(report_time, 'current', True, {})
        hour, = result['summary']
        day, = result['day']
        self.assertEqual((8, 24), (hour['count'], day['count']))
        self.assertEqual((300, 2000, 12), (day['p50'], day['p95'], day['slow']))
        self.assertEqual({NOW}, {trace['recorded'] for trace in result['details']})
        self.assertEqual({cutoff, NOW - 1800, NOW}, {trace['recorded'] for trace in result['dayDetails']})
        self.assertFalse(result['overview']['hour']['comparable'])
        action, = result['overview']['day']['actions']
        person, = result['overview']['day']['people']
        self.assertEqual((24, 12, 2000), (action['count'], action['slow'], action['tail']))
        self.assertEqual((11, 12), (person['actor'], person['count']))
        self.assertEqual('second', result['comparison']['release'])

    def test_removed_operation_remains_in_daily_technical_report(self):
        with patch.dict(OPERATIONS, {'retired': ['Retired operation', 500]}):
            for actor, elapsed in ((11, 1800), (12, 230)):
                for sample in range(10):
                    self.store.record(event(request_id=f'{actor * 100 + sample:024x}', operation='retired',
                                            elapsed=elapsed, actor=actor, section='trips'), NOW, 'previous')
            self.store.flush(NOW, None)

        result = self.store.report(NOW + 900, 'current', True, {})
        operation, = result['day']
        self.assertEqual(('retired', 20), (operation['op'], operation['count']))
        self.assertFalse(result['overview']['day']['comparable'])
        self.assertEqual([], result['overview']['day']['people'])

    def test_delayed_browser_flush_keeps_server_timestamp_for_host_correlation(self):
        self.store.record(event(elapsed=100), NOW, 'abc')
        self.store.record(event(source='resource', operation=None, elapsed=800), NOW+28, 'abc')
        self.store.flush(NOW+29, None)
        trace, = self.store.report(NOW+29, 'abc', True, {})['details']
        self.assertEqual(NOW, trace['recorded'])
        self.assertEqual('server', trace['recorded_source'])

    def test_quota_does_not_prevent_expiry(self):
        page_count = self.store.db.execute('PRAGMA page_count').fetchone()[0]
        self.store.db.execute(f'PRAGMA max_page_count={page_count+3}')
        self.store.db.execute('INSERT INTO host VALUES(?,?)', (NOW-90000, 'x'*8500))
        self.store.db.commit()
        self.assertTrue(self.store.flush(NOW, {'blob':'a'*9400}, cleanup=True))
        self.assertEqual([(NOW,)], self.store.db.execute('SELECT recorded FROM host').fetchall())

    def test_db_failure_preserves_fail_open_contract(self):
        self.store.record(event(), NOW, 'abc')
        self.store.db.execute('DROP TABLE histogram')
        self.assertFalse(self.store.flush(NOW, None))
        self.assertEqual(1, self.store.counters['storage_dropped'])
        self.assertEqual(0, len(self.store.hist))

    def test_apache_status_and_matched_id_without_request_arguments(self):
        path = Path(self.temp.name) / 'apache.log'
        path.write_text('')
        sampler = ApacheSampler(path, {'load_rows'})
        self.assertEqual([], sampler.read())
        now = int(time.time())
        identifier = 'a'*24
        with path.open('a') as log:
            log.write(f'{now * 1_000_000 + 271}\t902733\t200\t40311\tdltk;desc="{identifier}.load_rows"\n')
            log.write(f'{now}\t3800\t504\t0\t-\n')
            log.write('full request with private arguments\n')
        rows = sampler.read()
        self.assertEqual(2, len(rows))
        self.assertEqual((identifier,'load_rows',902.7), tuple(rows[0][0][key] for key in ('id','op','ms')))
        self.assertEqual(now * 1_000_000 + 271, rows[0][0]['apache_start_us'])
        self.assertEqual(now, rows[0][1])
        self.assertEqual('edge_error', rows[1][0]['op'])
        self.assertEqual('timeout', rows[1][0]['outcome'])
        self.assertEqual(1, sampler.discarded)

    def test_long_apache_response_keeps_send_phase_and_200_abort(self):
        path = Path(self.temp.name) / 'apache.log'
        path.touch()
        sampler = ApacheSampler(path, {'load_rows'})
        sampler.read()
        identifier = 'a' * 24
        start = (NOW - 300) * 1_000_000
        path.write_text(f'{start}\t300352000\t200\t1024\tdltk;desc="{identifier}.load_rows"'
                        '\t280000\t500\tX\tgzip\t8192\t1024\n')
        with patch('performance_sources.time.time', return_value=NOW):
            (edge, completed), = sampler.read()
        self.assertEqual(NOW, completed)
        self.assertEqual(300352, edge['ms'])
        self.assertEqual(('error', 'connection_aborted', 'gzip'),
                         (edge['outcome'], edge['failure'], edge['encoding']))
        self.assertEqual({'edge_response_kib': 1.0, 'edge_ttfb': 280.0, 'edge_send': 300072.0,
                          'edge_wire_kib': 0.5, 'edge_original_kib': 8.0, 'edge_compressed_kib': 1.0}, edge['stages'])
        self.store.record(event(request_id=identifier, elapsed=185, php_start_us=start + 1100), NOW - 300, 'abc')
        self.store.record(edge, completed, 'abc')
        self.store.flush(NOW, None)
        (trace,) = self.store.report(NOW, 'abc', True, {})['details']
        self.assertEqual(1.1, trace['edge']['stages']['apache_to_php'])
        self.assertEqual(185, trace['server']['ms'])

    def test_client_network_failure_survives_without_server_and_filters_details(self):
        invalid = event(source='client_http', operation='save_cell', elapsed=32, failure='network')
        self.assertIsNone(clean(invalid))
        msg = event(source='client_http', operation='trip_services_open', elapsed=40, failure='network',
                    trigger='dialog', private_url='/private?record=123')
        self.store.accept({'source':'client_batch', 'session':'b'*24, 'actor':3, 'events':[msg]}, NOW, 'abc')
        self.store.flush(NOW, None)
        (trace,) = self.store.report(NOW, 'abc', True, {})['details']
        client = trace['client_http']
        self.assertEqual(('network','dialog','error'), (client['failure'],client['trigger'],client['outcome']))
        self.assertNotIn('server', trace)
        self.assertNotIn('private_url', client)
        self.assertNotIn('actor', client)

    def test_report_render_and_resource_pair_even_before_php_and_compare_local_phase(self):
        for actor, paint in ((21, 850), (22, 30)):
            for attempt in range(12):
                identifier = f'{actor * 100 + attempt:024x}'
                browser = [event(source='resource', request_id=identifier, operation=None, elapsed=210,
                                 stages={'wait':20,'ttfb':100,'download':90}),
                           event(source='client_paint', request_id=identifier, operation=None, elapsed=210+paint,
                                 stages={'paint_after':paint})]
                self.store.accept({'source':'client_batch','session':'b'*24,'actor':actor,'events':browser},NOW,'abc')
                self.store.record(event(request_id=identifier, operation='analytics_summary', elapsed=120,
                                        actor=actor, section='reports'),NOW+1,'abc')
        self.store.flush(NOW+1, None)
        report = self.store.report(NOW+1, 'abc', True, {})
        self.assertEqual({'resource':24,'server':24,'visible':24}, {row['source']:row['count'] for row in report['summary']})
        (person,) = report['overview']['hour']['people']
        self.assertEqual((21,'client_render','analytics_summary'), (person['actor'],person['source'],person['op']))

    def test_fpm_window_and_selected_period_keep_short_peaks(self):
        pool = PoolWindow()
        pool.record({'listen queue': 3, 'active processes': 8, 'limit_delta': 2})
        pool.record({'listen queue': 0, 'active processes': 2})
        values = pool.snapshot()
        self.assertEqual((0,3,1,2), tuple(values[key] for key in ('listen queue','peak_queue','queued_samples','limit_delta')))
        self.assertIsNone(pool.snapshot())
        self.store.flush(NOW - 7200, {'host':{'fpm':values,'memory_available_mib':100}})
        self.store.flush(NOW, {'host':{'fpm':{'peak_queue':0},'memory_available_mib':120}})
        peaks = self.store.system_peaks(NOW)
        self.assertEqual((0,3,100), (peaks['hour']['php_queue'], peaks['day']['php_queue'], peaks['day']['memory_mib']))

    def test_apache_detail_measures_time_before_php_in_either_arrival_order(self):
        for index, edge_first in enumerate((True, False)):
            identifier = f'{index:024x}'
            server = event(request_id=identifier, elapsed=100, php_start_us=NOW * 1_000_000 + 750_000)
            apache = event(source='edge', request_id=identifier, elapsed=900, apache_start_us=NOW * 1_000_000)
            for sample in ((apache, server) if edge_first else (server, apache)):
                self.store.record(sample, NOW, 'abc')
        self.store.flush(NOW, None)
        traces = self.store.report(NOW, 'abc', True, {})['dayDetails']
        self.assertEqual(2, len(traces))
        for trace in traces:
            self.assertEqual(750, trace['edge']['stages']['apache_to_php'])
            self.assertNotIn('apache_start_us', trace['edge'])
            self.assertNotIn('php_start_us', trace['server'])

    def test_device_profile_is_kept_on_paired_browser_measurements(self):
        identifier = 'a'*24
        self.store.record(event(request_id=identifier, elapsed=100, actor=11, section='directory'), NOW, 'abc')
        batch = {'source': 'client_batch', 'actor': 11, 'session': 'b'*24,
                 'device': {'os':'Windows', 'cores':8, 'memory':128, 'userAgent':'private'},
                 'events': [event(source='resource', request_id=identifier, operation=None, elapsed=800)]}
        self.store.accept(batch, NOW, 'abc')
        self.store.flush(NOW, None)
        report = self.store.report(NOW, 'abc', True, {})
        trace, = report['dayDetails']
        self.assertEqual({'os':'Windows', 'cores':8}, trace['resource']['device'])
        self.assertEqual([{'os':'Windows', 'cores':8, 'lastSeen':NOW}], report['deviceProfiles'])
        self.assertEqual([], self.store.report(NOW + 86401, 'abc', True, {})['deviceProfiles'])
        self.assertNotIn('actor', trace['resource'])
        self.assertNotIn('device', trace['server'])

    @patch('performance_sources.socket.socket')
    def test_fpm_keeps_only_small_numeric_status(self, make_socket):
        socket = make_socket.return_value.__enter__.return_value
        payload = (b'Content-Type: application/json\r\n\r\n{"listen queue":3,"active processes":8,'
                   b'"idle processes":0,"max children reached":12,"slow requests":1,"start time":60,"max listen queue":7,'
                   b'"ignored request URI":"/query?private"}')
        header = struct.pack('!BBHHBB', 1, 6, 1, len(payload), 0, 0)
        end = struct.pack('!BBHHBB', 1, 3, 1, 0, 0, 0)
        socket.makefile.return_value.__enter__.return_value = BytesIO(header + payload + end)
        with patch('performance_sources.socket.AF_UNIX', 1, create=True):
            result = fpm_status(Path('private.sock'))
        self.assertEqual(3, result['listen queue'])
        self.assertEqual(7, result['max listen queue'])
        self.assertEqual(7, len(result))
        request = socket.sendall.call_args.args[0]
        self.assertIn(b'/dltk-status', request)
        self.assertNotIn(b'full', request)

    def test_websocket_emitter_can_be_disabled(self):
        self.assertIsNone(RealtimeDiagnostics.from_config({'diagnostics_enabled':'0'}))
        self.assertIsNone(RealtimeDiagnostics.from_config({'diagnostics_enabled':'1','diagnostics_port':'invalid'}))


if __name__ == '__main__':
    unittest.main()
