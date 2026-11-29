#!/usr/bin/env python3
"""Read-only PT-17 transfer integrity. No Laravel, DB, provider, ref update or source mutation.
PASS here never approves H9/Meta, commercial acceptance, spend, Git or production.
"""
from pathlib import Path
import hashlib
import json
import subprocess

HERE = Path(__file__).resolve().parent
ROOT = HERE.parents[2]
META = HERE / 'PT17-HANDOFF-CHECKPOINT.json'

def digest(path):
    h = hashlib.sha256()
    with path.open('rb') as f:
        for block in iter(lambda: f.read(1024 * 1024), b''):
            h.update(block)
    return h.hexdigest()

def git(*args):
    return subprocess.check_output(['git', *args], cwd=ROOT)

m = json.loads(META.read_text())
assert ROOT == Path(m['worktree']), 'Wrong worktree; do not restore or switch branches automatically.'
assert git('branch', '--show-current').decode().strip() == m['branch'], 'Branch changed.'
for ref, expected in m['references'].items():
    assert git('rev-parse', ref).decode().strip() == expected, f'Reference changed: {ref}; no automatic fetch/update.'
assert not git('diff', '--cached', '--name-only'), 'Staging changed after the handoff.'
for e in m['contentBindings']:
    p = ROOT / e['path']
    assert p.is_file() and p.stat().st_size == e['bytes'] and digest(p) == e['sha256'], e['path']
expected = set(m['original115Paths']) | set(m['handoffSupportPaths'])
actual = {row[3:].decode() for row in git('status', '--porcelain=v1', '-uall', '-z').split(b'\0') if row}
assert actual == expected, {'unexpected': sorted(actual - expected), 'missing': sorted(expected - actual)}
assert len(expected) == 119 and len(m['original115Paths']) == 115
checked = set()
for line in (HERE / 'PT17-HANDOFF.sha256').read_text().splitlines():
    sha, name = line.split(None, 1)
    name = name.strip().lstrip('*')
    assert digest(ROOT / name) == sha, name
    checked.add(name)
assert checked == expected - {'backend/docs/ultron-studio/PT17-HANDOFF.sha256'}
for e in m['guardsAndPreservedContracts']:
    assert digest(ROOT / e['path']) == e['sha256'], e['path']
for e in m['selectedEvidenceBindings']:
    assert digest(ROOT / e['path']) == e['sha256'], e['path']
checkpoint = Path(m['checkpointDirectory'])
assert checkpoint.is_dir(), 'External local checkpoint missing; do not reconstruct it over the existing tree.'
external_checked = []
for line in (checkpoint / 'SHA256SUMS').read_text().splitlines():
    sha, name = line.split(None, 1)
    name = name.strip().lstrip('*')
    assert Path(name).name == name, 'Unsafe external checkpoint checksum path.'
    assert digest(checkpoint / name) == sha, name
    external_checked.append(name)
required_external = {'PT17-CHECKPOINT.tar.gz', 'CONTENTS.json', 'CANDIDATES.json',
                     'PRE-HANDOFF-GIT.json', 'WORKTREES.txt', 'TRACKED-HEAD.diff',
                     'SECRET-SCAN-CANDIDATES.json', 'STRUCTURED-SECRET-SCAN.json',
                     'CHECKPOINT-VERIFICATION.json', 'prepare-candidates.py', 'build-handoff.py'}
assert set(external_checked) == required_external, 'Incomplete external checkpoint checksum manifest.'
receipt = json.loads((checkpoint / 'CHECKPOINT-VERIFICATION.json').read_text())
assert digest(checkpoint / 'PT17-CHECKPOINT.tar.gz') == receipt['archiveSha256']
assert (checkpoint / 'PT17-CHECKPOINT.tar.gz').stat().st_size == receipt['archiveBytes']
assert receipt['allOriginal115Included'] and receipt['archiveEveryMemberHashVerified']
assert receipt['paidCalls'] == receipt['productionWrites'] == receipt['gitMutations'] == 0
print(json.dumps({'status': 'PASS_HANDOFF_BYTES_ONLY', 'originalPackagePaths': 115,
                  'handoffSupportPaths': 4, 'exactDirtyPaths': 119, 'staged': 0,
                  'selectedEvidenceVerified': len(m['selectedEvidenceBindings']),
                  'externalCheckpointFilesVerified': external_checked,
                  'ValeraPolicy': '15 entries in 30 days; no unlimited access; owner decision in handoff request',
                  'H9': 'FAIL_PENDING_FORMAL_PROCESS', 'Meta': 'FAIL_PENDING_LEGITIMATE_COMMIT',
                  'commercialAcceptance': 'historical FAIL, not remeasured',
                  'paidCallsByVerifier': 0, 'writesByVerifier': 0}, ensure_ascii=False, indent=2))
