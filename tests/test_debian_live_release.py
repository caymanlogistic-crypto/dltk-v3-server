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


class ReleaseContract(unittest.TestCase):
    def test_exact_actions_proof(self):
        run=dict(head_sha=HEAD,head_branch='main',event='push',head_repository={'full_name':live.REPO},
                 repository={'full_name':live.REPO},path=live.FLOW,workflow_id=5,status='completed',
                 conclusion='success',id=8,run_attempt=1)
        artifact=dict(name='lk-debian-'+HEAD+'-'+'e'*64,id=123,expired=False,size_in_bytes=16,
                      workflow_run={'id':8,'head_sha':HEAD})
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
