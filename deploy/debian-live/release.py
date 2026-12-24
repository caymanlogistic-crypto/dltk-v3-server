"""Pull the successful main archive for one LK service. Installed separately by the operator."""
import argparse
import ctypes
import hashlib
import io
import json
import os
from pathlib import Path, PurePosixPath
import re
import shutil
import subprocess
import tarfile
import tempfile
import time
from urllib.request import build_opener, ProxyHandler, Request

REPO = 'caymanlogistic-crypto/dltk-v3-server'
ORIGIN = 'https://github.com/' + REPO + '.git'
API = 'https://api.github.com/repos/' + REPO
FLOW = '.github/workflows/lk-debian.yml'
MARKER = 'app/local-admin/public/assets/deployment-version.json'
SHA = re.compile('[0-9a-f]{40}')
DIGEST = re.compile('[0-9a-f]{64}')


class ReleaseError(RuntimeError):
    pass


def check(ok, reason):
    if not ok:
        raise ReleaseError(reason)


def digest(data):
    return hashlib.sha256(data).hexdigest()


def sync_dir(path):
    fd = os.open(path, os.O_DIRECTORY)
    try:
        os.fsync(fd)
    finally:
        os.close(fd)


def save(path, data):
    fd, name = tempfile.mkstemp(dir=path.parent, prefix='.journal-')
    try:
        with os.fdopen(fd, 'w') as stream:
            json.dump(data, stream, sort_keys=True)
            stream.flush()
            os.fsync(stream.fileno())
        os.replace(name, path)
        sync_dir(path.parent)
    finally:
        Path(name).unlink(missing_ok=True)


def exchange(a, b):
    # Both names are always present, including during rollback.
    rename = ctypes.CDLL(None, use_errno=True).renameat2
    rename.argtypes = [ctypes.c_int, ctypes.c_char_p, ctypes.c_int, ctypes.c_char_p, ctypes.c_uint]
    rename.restype = ctypes.c_int
    if rename(-100, os.fsencode(a), -100, os.fsencode(b), 2):
        raise OSError(ctypes.get_errno(), 'Atomic code exchange failed')
    sync_dir(a.parent)


def identify(path):
    check(not path.is_symlink() and path.is_dir(), 'Active code directory changed')
    return json.loads((path / MARKER).read_bytes())['commit']


def manifest(root):
    contents = {}
    for path in root.rglob('*'):
        info = path.lstat()
        check(not path.is_symlink() and info.st_uid == 0 and not info.st_mode & 0o022,
              'Unexpected code ownership or link')
        if path.is_file():
            contents[path.relative_to(root).as_posix()] = digest(path.read_bytes())
        else:
            check(path.is_dir(), 'Unexpected release entry')
    return contents


def unpack(archive, directory, sha, group):
    files = {}
    with tarfile.open(fileobj=io.BytesIO(archive), mode='r:') as tar:
        for member in tar:
            path = PurePosixPath(member.name)
            check(not path.is_absolute() and '..' not in path.parts and member.name == path.as_posix()
                  and (member.isdir() or member.isfile()) and not member.mode & 0o7000,
                  'Unexpected archive member')
            dest = directory / path
            if member.isdir():
                dest.mkdir(mode=0o750)
            else:
                check(member.name != MARKER and member.size <= 32*1024*1024, 'Unexpected marker or size')
                content = tar.extractfile(member).read()
                with dest.open('xb') as f:
                    f.write(content)
                files[member.name] = digest(content)
    check('app/local-admin/public/index.php' in files and FLOW in files, 'Incomplete app archive')
    marker = json.dumps({'commit':sha, 'scope':'production'}).encode()
    (directory / MARKER).write_bytes(marker)
    files[MARKER] = digest(marker)
    for path in [directory, *directory.rglob('*')]:
        os.chown(path, 0, group)
        os.chmod(path, 0o750 if path.is_dir() else 0o640)
    check(manifest(directory) == files, 'Staged release content changed')
    return files


def release_scope(old, new):
    changed = sorted(name for name in set(old) | set(new) if old.get(name) != new.get(name) and name != MARKER)
    review = [name for name in changed if name.endswith('.sql') or name.startswith(('config/', 'tools/'))
              or name == 'requirements.txt' or (name.startswith('deploy/') and not name.startswith('deploy/debian-live/'))]
    check(not review, 'Separate database or runtime review required')
    return changed


def approved(run, sha, flow_id, artifacts):
    check(run['head_sha'] == sha and run['head_branch'] == 'main' and run['event'] == 'push'
          and run['head_repository']['full_name'] == REPO and run['repository']['full_name'] == REPO
          and run['path'] == FLOW and run['workflow_id'] == flow_id and run['status'] == 'completed'
          and run['conclusion'] == 'success', 'Missing successful push on current main')
    check(len(artifacts) == 1, 'Expected one CI artifact')
    artifact = artifacts[0]
    prefix = 'lk-debian-' + sha + '-'
    check(not artifact['expired'] and artifact['name'].startswith(prefix)
          and DIGEST.fullmatch(artifact['name'][len(prefix):]) and artifact['size_in_bytes'] > 0
          and artifact['workflow_run']['id'] == run['id'] and artifact['workflow_run']['head_sha'] == sha,
          'Inconsistent archive proof')
    return {'run':run['id'], 'attempt':run['run_attempt'], 'artifact':artifact['id'],
            'sha256':artifact['name'][len(prefix):], 'sha':sha}


class Release:
    def __init__(self, config, state):
        self.cfg = config
        self.state = state
        self.active = Path(config['active'])
        self.gitdir = Path(config['git'])
        self.history = state / 'current.json'
        self.pending = state / 'pending.json'
        import pwd
        self.user = pwd.getpwnam(config['reader'])
        check(self.user.pw_uid != 0 and self.active.resolve(strict=True) == self.active
              and self.active.name == 'code' and self.active.parent.stat().st_uid == 0
              and not self.active.parent.stat().st_mode & 0o022, 'Invalid live path or reader')

    def git(self, *args, timeout=30):
        result = subprocess.run(['/usr/bin/git', '-c', 'credential.helper=', '-c', 'core.hooksPath=/dev/null',
                                 '-c', 'core.autocrlf=false', '-c', 'core.eol=lf', '-c', 'tar.umask=0002',
                                 '--git-dir='+str(self.gitdir), *args],
                                user=self.user.pw_uid, group=self.user.pw_gid, extra_groups=[],
                                env={'PATH':'/usr/bin:/bin', 'GIT_CONFIG_NOSYSTEM':'1', 'HOME':'/nonexistent',
                                     'GIT_TERMINAL_PROMPT':'0','LC_ALL':'C'},
                                cwd='/', timeout=timeout, capture_output=True, check=True)
        return result.stdout

    def head(self):
        head, ref = self.git('ls-remote','--exit-code',ORIGIN,'refs/heads/main',timeout=12).decode().split()
        check(ref == 'refs/heads/main' and SHA.fullmatch(head), 'Invalid remote branch tip')
        return head

    def api(self, path):
        req = Request(API + path, headers={'User-Agent':'LK-Debian-release','Accept':'application/vnd.github+json',
                                          'Cache-Control':'no-cache'})
        with build_opener(ProxyHandler({})).open(req, timeout=13) as reply:
            check(reply.status == 200 and reply.geturl() == req.full_url, 'Unexpected Actions API origin')
            return json.loads(reply.read(2_000_000))

    def proof(self, target):
        runs = self.api('/actions/workflows/lk-debian.yml/runs?branch=main&event=push&head_sha='+target+'&per_page=5')
        if not runs['workflow_runs']:
            return None
        check(len(runs['workflow_runs']) == 1, 'Ambiguous CI identity')
        run = runs['workflow_runs'][0]
        if run['status'] != 'completed':
            return None
        check(run['conclusion'] == 'success', 'CI failed on main')
        jobs=self.api('/actions/runs/'+str(run['id'])+'/attempts/'+str(run['run_attempt'])+'/jobs')
        check(jobs['total_count']==1 and [j['name'] for j in jobs['jobs']]==['verify']
              and jobs['jobs'][0]['conclusion']=='success' and jobs['jobs'][0]['head_sha']==target,
              'Unexpected CI job')
        items = self.api('/actions/runs/'+str(run['id'])+'/artifacts')
        check(items['total_count'] == 1, 'Unexpected artifact count')
        return approved(run, target, self.cfg['workflow'], items['artifacts'])

    def archive(self, sha):
        data = self.git('archive','--format=tar',sha, timeout=55)
        check(len(data) <= 128*1024*1024, 'Release size limit')
        return data

    def tree(self, sha):
        return self.git('rev-parse',sha+'^{tree}').decode().strip()

    def validate(self, expected, fingerprint):
        check(identify(self.active) == expected and manifest(self.active) == fingerprint, 'Active tree drift')
        subprocess.run([self.cfg['probe'], expected], check=True, timeout=28, stdout=subprocess.DEVNULL)

    def rollback(self, pending):
        check(SHA.fullmatch(pending['sha']) and SHA.fullmatch(pending['base']), 'Invalid journal identity')
        slot = self.active.parent / ('previous-' + pending['sha'])
        pair = identify(self.active), identify(slot)
        if pair == (pending['sha'],pending['base']):
            check(manifest(slot)==pending['oldFiles'], 'Rollback directory drift')
            exchange(self.active, slot)
        else:
            check(pair == (pending['base'],pending['sha']), 'Concurrent release detected')
        self.validate(pending['base'],pending['oldFiles'])
        save(self.state / ('reverted-'+pending['sha']+'.json'), pending | {'phase':'reverted'})
        self.pending.unlink()
        sync_dir(self.state)

    def recover(self):
        if not self.pending.exists():
            return
        pending = json.loads(self.pending.read_bytes())
        current = json.loads(self.history.read_bytes())
        if current['sha'] == pending['sha']:
            self.validate(current['sha'],current['files'])
            self.pending.unlink()
            sync_dir(self.state)
        else:
            check(current['sha']==pending['base'], 'Newer version owns the live directory')
            self.rollback(pending)

    def publish(self, target, rehearsal=False):
        prior = json.loads(self.history.read_bytes())
        base = prior['sha']
        if target == base:
            return 'already-active'
        check(self.head()==target, 'Main changed before fetch')
        self.git('fetch','--no-tags','--no-recurse-submodules',ORIGIN,'refs/heads/main:refs/remotes/live/main',timeout=100)
        check(self.git('rev-parse','refs/remotes/live/main').decode().strip()==target,'Fetched another commit')
        self.git('merge-base','--is-ancestor',base,target)
        check(self.tree(base)==prior['tree'], 'Baseline tree mismatch')
        expected_parent=self.cfg['original_main'] if base==self.cfg['baseline'] else base
        chain=self.git('rev-list','--first-parent',target).decode().splitlines()
        check(expected_parent in chain, 'A different main release must be reconciled first')
        check(len(self.git('rev-list','--parents','-1',target).split())==3,'Expected a two-parent PR merge')
        check(not self.git('diff','--name-only',base,target,'--','.gitattributes'),
              'Archive rules require separate review')
        check(digest(self.git('show', target+':'+FLOW)) == self.cfg['workflow_digest'], 'Workflow policy changed')
        if rehearsal:
            check(base==self.cfg['baseline'], 'Rehearsal permitted only on the migration baseline')
        evidence = self.proof(target)
        if evidence is None:
            return 'waiting-for-ci'
        archive = self.archive(target)
        check(digest(archive)==evidence['sha256'], 'Actions archive differs from fetched SHA')
        slot = self.active.parent / ('previous-'+target)
        # Keep partially built trees distinct from the rollback slot.
        stage=Path(tempfile.mkdtemp(prefix='.lk-stage-',dir=self.active.parent))
        try:
            files=unpack(archive,stage,target,self.active.stat().st_gid)
            changed=release_scope(prior['files'],files)
            if rehearsal or base==self.cfg['baseline']:
                check(all(p.startswith(('docs/','.github/','deploy/debian-live/','tests/')) for p in changed),
                      'Initial trial must keep identical application code')
            self.validate(base,prior['files'])
            check(self.head()==target, 'Main advanced before switch')
            pending=evidence | {'oldFiles':prior['files'],'base':base,'tree':self.tree(target),'prepared':int(time.time())}
            if slot.exists() or slot.is_symlink():
                check(identify(slot)==target and manifest(slot)==files, 'Unexpected occupied release slot')
                # A crash can land after staging but before creation of the intent journal.
                slot.rename(slot.with_name(slot.name + '.retained-' + str(time.time_ns())))
            stage.rename(slot)
            save(self.pending,pending)
        finally:
            if stage.exists():
                shutil.rmtree(stage)
        try:
            exchange(self.active,slot)
            self.validate(target,files)
            if rehearsal:
                self.rollback(pending)
                return 'rehearsal-rolled-back'
            check(self.head()==target,'Main advanced during health check')
            receipt=evidence | {'files':files,'base':base,'tree':pending['tree'],'time':int(time.time()),'phase':'finished'}
            save(self.state/('finished-'+target+'.json'),receipt)
            save(self.history, receipt)
        except BaseException:
            self.recover()
            raise
        self.pending.unlink()
        sync_dir(self.state)
        return 'finished'

    def poll(self):
        self.recover()
        state=json.loads(self.history.read_bytes())
        check(identify(self.active)==state['sha'], 'Manual code change requires review')
        current=self.head()
        if current==state['sha']:
            return 'already-active'
        if (self.state/('reverted-'+current+'.json')).exists():
            return 'rollback-hold'
        stamp=self.state/'next-probe.json'
        if stamp.exists() and json.loads(stamp.read_bytes())['after']>time.time():
            return 'waiting-for-ci'
        save(stamp,{'after':time.time()+75})
        status=self.publish(current)
        if status=='waiting-for-ci':
            save(stamp,{'after':time.time()+20})
        return status


def main():
    import fcntl
    parser=argparse.ArgumentParser()
    parser.add_argument('action',choices=['poll','recover','rehearse','activate','baseline'])
    parser.add_argument('target',nargs='?')
    args=parser.parse_args()
    state=Path('/var/lib/dltk-lk-live-release')
    check(os.geteuid()==0 and state.resolve(strict=True)==state and state.stat().st_uid==0
          and state.stat().st_mode & 0o077==0, 'Release state is not private')
    cfg=json.loads((state/'config.json').read_bytes())
    lk=Release(cfg,state)
    with (state/'operator.lock').open('a') as lock:
        fcntl.flock(lock,fcntl.LOCK_EX|fcntl.LOCK_NB)
        lk.recover()
        if args.action=='baseline':
            check(not lk.history.exists() and args.target==cfg['baseline'] and identify(lk.active)==args.target,
                  'Unexpected bootstrap version')
            lk.validate(args.target,manifest(lk.active))
            save(lk.history,{'sha':args.target,'files':manifest(lk.active),'tree':cfg['tree'],'phase':'baseline'})
            result='baseline-ready'
        elif args.action=='recover':
            result='recovered'
        elif args.action=='poll':
            check(args.target is None and (state/'enabled').read_text().strip()=='debian-live','Automatic polling is gated')
            result=lk.poll()
        else:
            check(args.target and SHA.fullmatch(args.target),'Expected a full target commit')
            result=lk.publish(args.target,args.action=='rehearse')
        print(json.dumps({'phase':result,'active':identify(lk.active)}),flush=True)


if __name__=='__main__':
    main()
