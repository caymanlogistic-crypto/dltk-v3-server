"""Regression checks for the one-site Debian publisher."""
import importlib.util
from pathlib import Path
import tempfile
import unittest
from unittest.mock import patch

ROOT=Path(__file__).resolve().parents[1]
spec=importlib.util.spec_from_file_location('debian_live',ROOT/'deploy/debian-live/release.py')
live=importlib.util.module_from_spec(spec)
spec.loader.exec_module(live)
BASE='1'*40
HEAD='2'*40


class CiLookup(unittest.TestCase):
    def setUp(self):
        self.op=live.Release.__new__(live.Release)
        self.op.cfg={'workflow':54}
        self.run=dict(head_sha=HEAD,head_branch='main',event='push',head_repository={'full_name':live.REPO},
                      repository={'full_name':live.REPO},path=live.FLOW,workflow_id=54,status='completed',
                      conclusion='success',id=54321,run_attempt=1,check_suite_id=66)
        self.check=dict(head_sha=HEAD,app={'slug':'github-actions'},name='verify',id=34,check_suite={'id':66},
                        url=live.API+'/check-runs/34',status='completed',conclusion='success',
                        details_url='https://github.com/'+live.REPO+'/actions/runs/54321/job/20')
        self.job=dict(head_branch='main',id=20,run_id=54321,run_attempt=1,head_sha=HEAD,status='completed',conclusion='success',
                      name='verify',check_run_url=self.check['url'])
        self.art=dict(name='lk-debian-'+HEAD+'-'+'e'*64,id=123,expired=False,size_in_bytes=16,
                      workflow_run={'id':54321,'head_sha':HEAD,'head_branch':'main'})
        self.index='/actions/workflows/lk-debian.yml/runs?branch=main&event=push&head_sha='+HEAD+'&per_page=5'
        self.suite='/commits/'+HEAD+'/check-runs?filter=all&per_page=100'
        self.direct='/actions/runs/54321'
        self.jobs=self.direct+'/attempts/1/jobs'
        self.files=self.direct+'/artifacts'
        self.requests=[]
        self.listing=[dict(total_count=0,workflow_runs=[]) for _ in range(2)]
        self.checks=[dict(total_count=1,check_runs=[dict(self.check)]) for _ in range(2)]
        self.fixed={self.direct:self.run,self.jobs:dict(total_count=1,jobs=[self.job]),
                    self.files:dict(total_count=1,artifacts=[self.art])}
        self.op.api=self.api
        self.expected=live.approved(self.run,HEAD,54,[self.art])

    def api(self,path):
        self.requests.append(path)
        if path==self.index: return self.listing.pop(0)
        if path==self.suite: return self.checks.pop(0)
        return self.fixed[path]

    def test_primary_path(self):
        self.listing=[dict(total_count=1,workflow_runs=[self.run])]
        self.assertEqual(self.op.proof(HEAD),self.expected)
        self.assertEqual(self.requests,[self.index,self.jobs,self.files])

    def test_confirmed_run_when_index_empty(self):
        self.assertEqual(self.op.proof(HEAD),self.expected)
        self.assertEqual(self.requests,[self.index,self.suite,self.direct,self.jobs,self.files,self.suite,self.index])

    def test_empty_missing_pending_changed(self):
        for status in ('queued','in_progress','waiting','requested','pending'):
            self.setUp()
            self.listing[0]={'total_count':1,'workflow_runs':[dict(self.run,status=status,run_attempt=2)]}
            self.assertIsNone(self.op.proof(HEAD))
            self.assertEqual(self.requests,[self.index])
        self.setUp()
        self.checks[0]=dict(total_count=0,check_runs=[])
        self.assertIsNone(self.op.proof(HEAD))
        self.assertNotIn(self.direct,self.requests)
        self.setUp()
        self.checks[0]['check_runs'][0].update(status='in_progress',conclusion=None)
        self.assertIsNone(self.op.proof(HEAD))
        self.assertNotIn(self.direct,self.requests)
        self.setUp()
        self.checks[1]['check_runs'][0].update(status='in_progress',conclusion=None)
        with self.assertRaises(live.ReleaseError): self.op.proof(HEAD)

    def test_ambiguous_malformed_or_changed_index(self):
        for index in (0,1):
            for bad in [dict(total_count=1,workflow_runs=[]),dict(total_count=0,workflow_runs=[self.run]),
                        dict(total_count=2,workflow_runs=[self.run,self.run]),dict(total_count='0',workflow_runs=[]),
                        dict(total_count=0,workflow_runs={})]:
                self.setUp()
                self.listing[index]=bad
                with self.assertRaises(live.ReleaseError):self.op.proof(HEAD)
                if index==0:self.assertEqual(self.requests,[self.index])
            for edit in ({'id':99},{'run_attempt':2},{'status':'queued'},{'head_sha':BASE},
                         {'event':'pull_request'},{'head_branch':'other'},{'conclusion':'cancelled'},{'workflow_id':7}):
                self.setUp()
                self.listing[index]=dict(total_count=1,workflow_runs=[self.run|edit])
                # A nonempty first listing is authoritative. Only a
                # second listing has an earlier run to compare against.
                if index == 0 and 'id' in edit:
                    self.fixed['/actions/runs/99/attempts/1/jobs']=self.fixed[self.jobs]
                if index == 0 and 'run_attempt' in edit:
                    self.fixed[self.direct+'/attempts/2/jobs']=self.fixed[self.jobs]
                if index == 0 and 'status' in edit:
                    self.assertIsNone(self.op.proof(HEAD))
                else:
                    with self.assertRaises(live.ReleaseError):
                        self.op.proof(HEAD)
        self.setUp()
        self.listing[1]=dict(total_count=1,workflow_runs=[self.run])
        self.assertEqual(self.op.proof(HEAD),self.expected)

    def test_no_guessing_from_untrusted_check(self):
        for edit in ({'name':'build'},{'conclusion':'failure'},{'head_sha':BASE},{'id':1},
                     {'url':'https://example.invalid/path'},{'details_url':self.check['details_url']+'?q=1'},
                     {'details_url':self.check['details_url'].replace('github.com/','github.com.invalid/')},
                     {'details_url':self.check['details_url'].replace('/runs/54321','/runs/0000')},
                     {'details_url':self.check['details_url'].replace(live.REPO,'other/test')}):
            self.setUp()
            self.checks[0]['check_runs']=[self.check|edit]
            with self.assertRaises(live.ReleaseError):self.op.proof(HEAD)
            self.assertNotIn(self.direct,self.requests)
        for total,items in [(2,[self.check,self.check]),(2,[self.check]),(100,[self.check]*100)]:
            self.setUp()
            self.checks[0]=dict(total_count=total,check_runs=items)
            with self.assertRaises(live.ReleaseError):self.op.proof(HEAD)
        self.setUp()
        self.checks[1]['check_runs'][0]['details_url']=self.check['details_url'].replace('54321','54322')
        with self.assertRaises(live.ReleaseError):self.op.proof(HEAD)

    def test_run_job_and_proof_rejections(self):
        for obj,edits in [
            ('run',[{'head_sha':BASE},{'event':'workflow_dispatch'},{'head_branch':'other'},
                    {'conclusion':'cancelled'},{'path':'other'},{'repository':dict(full_name='other')},
                    {'head_repository':dict(full_name='other')},{'workflow_id':7},{'check_suite_id':12},
                    {'id':12},{'run_attempt':2}]),
            ('job',[{'id':222},{'name':'build'},{'status':'queued'},{'conclusion':'failure'},{'head_sha':BASE},
                    {'check_run_url':live.API+'/check-runs/20'},{'run_id':1},{'run_attempt':2}]),
            ('art',[{'expired':True},{'size_in_bytes':0},{'name':'lk-debian-'+BASE+'-'+'e'*64},
                    {'workflow_run':{'id':9,'head_sha':HEAD}},{'workflow_run':{'id':54321,'head_sha':BASE}}])
        ]:
            for edit in edits:
                with self.subTest(obj=obj,fields=list(edit)):
                    self.setUp()
                    getattr(self,obj).update(edit)
                    with self.assertRaises(live.ReleaseError):self.op.proof(HEAD)
        for field in ('jobs','files'):
            self.setUp()
            self.fixed[getattr(self,field)]['total_count']=2
            with self.assertRaises(live.ReleaseError):self.op.proof(HEAD)

    def test_inconsistent_branch_and_missing_suite(self):
        for indexed in (False, True):
            for part in ('job', 'artifact'):
                with self.subTest(indexed=indexed, part=part):
                    self.setUp()
                    if indexed:
                        self.listing[0] = dict(total_count=1, workflow_runs=[self.run])
                    source = self.job if part == 'job' else self.art['workflow_run']
                    source['head_branch'] = 'other'
                    with self.assertRaises(live.ReleaseError):
                        self.op.proof(HEAD)
        for suite in (None, False, 0, '66', -2):
            self.setUp()
            self.run['check_suite_id'] = suite
            self.checks[0]['check_runs'][0]['check_suite'] = {'id': suite}
            with self.assertRaises(live.ReleaseError):
                self.op.proof(HEAD)

    def test_api_unavailable_does_not_authorise(self):
        for status in (403,429,500):
            def unavailable(_):
                raise OSError(status, 'GitHub unavailable')
            self.op.api=unavailable
            with self.assertRaises(OSError):self.op.proof(HEAD)
        self.assertEqual(self.requests,[])


class ReleaseContract(unittest.TestCase):
    def test_exact_actions_proof(self):
        run=dict(head_sha=HEAD,head_branch='main',event='push',head_repository={'full_name':live.REPO},
                 repository={'full_name':live.REPO},path=live.FLOW,workflow_id=5,status='completed',
                 conclusion='success',id=8,run_attempt=1)
        artifact=dict(name='lk-debian-'+HEAD+'-'+'e'*64,id=123,expired=False,size_in_bytes=16,
                      workflow_run={'id':8,'head_sha':HEAD,'head_branch':'main'})
        self.assertEqual(live.approved(run,HEAD,5,[artifact])['sha256'],'e'*64)
        for override in ({'head_sha':BASE},{'event':'workflow_dispatch'},{'head_branch':'review'},
                         {'conclusion':'failure'},{'workflow_id':1},{'path':'check.yml'}):
            with self.assertRaises(live.ReleaseError):
                live.approved(run|override,HEAD,5,[artifact])
        for bad in ([artifact,artifact],[],[artifact|{'expired':True}],[artifact|{'workflow_run':{'id':7,'head_sha':HEAD}}]):
            with self.assertRaises(live.ReleaseError):
                live.approved(run,HEAD,5,bad)

    def test_migrations_and_dependencies_require_review(self):
        for file in ('deploy/migration.sql','deploy/release.py','requirements.txt','config/runtime.ini','tools/workspace_realtime.py'):
            for before,after in (({}, {file:'b'}),({file:'a'},{}),({file:'a'},{file:'b'})):
                with self.assertRaises(live.ReleaseError):
                    live.release_scope(before,after)
        self.assertEqual(live.release_scope({'app/a':'a'},{'app/a':'b'}),['app/a'])

    def test_current_or_reverted_head_is_held(self):
        with tempfile.TemporaryDirectory() as tmp:
            root=Path(tmp)
            op=live.Release.__new__(live.Release)
            op.state=root
            op.history=root/'current.json'
            op.pending=root/'pending.json'
            op.active=root/'code'
            op.history.write_text('{"sha":"'+BASE+'"}')
            op.head=lambda:BASE
            with patch.object(live,'identify',return_value=BASE):
                self.assertEqual(op.poll(),'already-active')
                op.head=lambda:HEAD
                (root/('reverted-'+HEAD+'.json')).write_text('{}')
                self.assertEqual(op.poll(),'rollback-hold')
            with patch.object(live,'identify',return_value=HEAD), self.assertRaises(live.ReleaseError):
                op.poll()

    @patch.object(live,'sync_dir')
    def test_recover_at_each_exchange_boundary(self, _sync):
        for swapped,finished in ((False,False),(True,False),(True,True)):
            with self.subTest(swapped=swapped,finished=finished), tempfile.TemporaryDirectory() as tmp:
                root=Path(tmp)
                op=live.Release.__new__(live.Release)
                op.state=root
                op.active=root/'code'
                slot=root/('previous-'+HEAD)
                op.history=root/'current.json'
                op.pending=root/'pending.json'
                live.save(op.pending,{'base':BASE,'sha':HEAD,'oldFiles':{}})
                live.save(op.history,{'sha':HEAD if finished else BASE,'files':{}})
                active={op.active:HEAD if swapped else BASE,slot:BASE if swapped else HEAD}
                def exchange(a,b):
                    active[a],active[b]=active[b],active[a]
                op.validate=lambda sha,files:self.assertEqual(active[op.active],sha)
                with patch.object(live,'identify',side_effect=active.get), patch.object(live,'manifest',return_value={}),patch.object(live,'exchange',side_effect=exchange):
                    op.recover()
                    self.assertFalse(op.pending.exists())
                    self.assertEqual(active[op.active],HEAD if finished else BASE)
                    op.recover()

    def test_retry_after_crash_before_intent(self):
        with tempfile.TemporaryDirectory() as tmp:
            root=Path(tmp)
            op=live.Release.__new__(live.Release)
            op.state=root
            op.history=root/'current.json'
            op.pending=root/'pending.json'
            op.active=root/'code'
            op.active.mkdir()
            slot=root/('previous-'+HEAD)
            slot.mkdir()
            (slot/'proof').write_text('known')
            op.history.write_text('{"sha":"'+BASE+'","tree":"tree","files":{}}')
            op.cfg={'baseline':BASE,'original_main':BASE,'workflow_digest':live.digest(b'flow')}
            op.head=lambda:HEAD
            op.tree=lambda sha:'tree'
            op.proof=lambda sha:{'sha':sha,'sha256':live.digest(b'archive')}
            op.archive=lambda sha:b'archive'
            op.validate=lambda *args:None
            op.git=lambda *args,**kwargs:BASE.encode() if '--first-parent' in args else {'rev-parse':HEAD.encode(),'rev-list':(HEAD+' '+BASE+' '+BASE+'\n').encode(),
                                            'show':b'flow'}.get(args[0],b'')
            target={'docs/change.md':'new'}
            def fingerprint(path):
                return target if (path/'proof').read_text()=='known' else {'unexpected':'file'}
            with patch.object(live,'unpack',return_value=target),patch.object(live,'exchange') as switch,patch.object(live,'identify',return_value=HEAD),patch.object(live,'manifest',side_effect=fingerprint),patch.object(live,'sync_dir'):
                (slot/'proof').write_text('foreign')
                with self.assertRaises(live.ReleaseError):
                    op.publish(HEAD)
                switch.assert_not_called()
                (slot/'proof').write_text('known')
                self.assertEqual(op.publish(HEAD),'finished')
                switch.assert_called_once_with(op.active,slot)
                self.assertEqual(len(list(root.glob('previous-*.retained-*'))),1)

    def test_foreign_transition_stops_recovery(self):
        with tempfile.TemporaryDirectory() as tmp:
            root=Path(tmp)
            op=live.Release.__new__(live.Release)
            op.active=root/'code'
            with patch.object(live,'identify',return_value='3'*40),patch.object(live,'exchange') as switch:
                with self.assertRaises(live.ReleaseError):
                    op.rollback({'sha':HEAD,'base':BASE})
                switch.assert_not_called()

    def test_workflow_only_builds(self):
        flow=(ROOT/live.FLOW).read_text()
        self.assertIn('branches: [main]',flow)
        self.assertIn('contents: read',flow)
        self.assertIn('lk-debian-',flow)
        for entry in ('secrets.', 'deploy_pair:', 'recover_pair:', 'ssh ', 'sudo -S', 'self-hosted'):
            self.assertNotIn(entry,flow)
        self.assertFalse((ROOT/'.github/workflows/check.yml').exists())
