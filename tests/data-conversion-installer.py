"""Exercise the affected-files updater with temporary project copies; no database used."""
import json
import os
import shutil
import subprocess
import tempfile
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
PWSH = os.environ.get('DATA_CONVERSION_TEST_PWSH') or shutil.which('pwsh') or shutil.which('powershell')
PHP = os.environ.get('DATA_CONVERSION_TEST_PHP') or shutil.which('php')
if not PWSH or not PHP:
    raise SystemExit('Set DATA_CONVERSION_TEST_PWSH and DATA_CONVERSION_TEST_PHP.')
FILES = ['app/Controllers/DataconversionController.php', 'app/Views/dataconversion/index.php',
         'assets/js/data-conversion.js', 'lib/DataConversion.php', 'lib/DataConversion/consol.php',
         'lib/DataConversion/lib.php', 'docs/data-conversion.md']
checks = []

def check(value, label):
    assert value, label
    checks.append(label)
    print('PASS ' + label, flush=True)

def run(project, patch, default_path=False):
    command = [PWSH, '-NoProfile', '-File', str(patch / 'bin/Update-DataConversion.ps1'),
               '-ProjectPath', str(project), '-PhpPath', PHP]
    if not default_path:
        command += ['-PatchPath', str(patch)]
    return subprocess.run(command, capture_output=True, text=True)

with tempfile.TemporaryDirectory(prefix='conversion-installer-') as folder:
    base = Path(folder)
    project = base / 'project'
    patch = base / 'patch'
    for name in FILES + ['bin/Update-DataConversion.ps1', 'bin/data-conversion-patch/release.json']:
        target = patch / name
        target.parent.mkdir(parents=True, exist_ok=True)
        shutil.copy2(ROOT / name, target)
    for name in FILES + ['lib/DataConversion/xlsx.php', 'modules/dataconversion/index.php']:
        target = project / name
        target.parent.mkdir(parents=True, exist_ok=True)
        # A valid older file is backed up before being replaced.
        target.write_bytes((ROOT / name).read_bytes() + b'\n')
    sentinel = project / 'assets/js/leaves.js'
    sentinel.parent.mkdir(parents=True, exist_ok=True)
    sentinel.write_text('custom installed calendar')
    history = project / 'docs/releases.json'
    records = [{'id':'custom-newer', 'order':100, 'title':'Keep my release'}, {'id':'old', 'order':1}]
    history.write_text(json.dumps(records))
    result = run(project, patch)
    check(result.returncode == 0, 'Updater succeeds: ' + result.stderr[-1000:])
    check(all((project / name).read_bytes() == (ROOT / name).read_bytes() for name in FILES), 'Only affected application files are copied accurately')
    check(sentinel.read_text() == 'custom installed calendar', 'Other module customizations are untouched')
    saved = json.loads(history.read_text())
    check([entry['id'] for entry in saved] == ['custom-newer', '2026-12-02.36', 'old'], 'Flat release history is merged without discarding installed entries')
    backups = list((project / 'writable/backups').glob('data-conversion-*'))
    check(len(backups) == 1 and (backups[0] / 'lib/DataConversion/consol.php').read_bytes().endswith(b'\n\n'), 'Replaced source is backed up privately')
    before = {name:(project / name).read_bytes() for name in FILES + ['docs/releases.json']}
    result = run(project, patch)
    check(result.returncode == 0 and all((project / name).read_bytes() == data for name, data in before.items())
          and len(list((project / 'writable/backups').glob('data-conversion-*'))) == 1, 'Repeat application is idempotent')
    result = run(project, patch, default_path=True)
    check(result.returncode == 0, 'Default patch path resolves from the script body: ' + result.stderr[-1000:])
    (patch / 'lib/DataConversion/consol.php').write_text('<?php invalid syntax here')
    result = run(project, patch)
    check(result.returncode != 0 and all((project / name).read_bytes() == data for name, data in before.items()), 'Failed PHP lint changes no installed files')
    shutil.copy2(ROOT / 'lib/DataConversion/consol.php', patch / 'lib/DataConversion/consol.php')
    history.write_text(json.dumps([[{'id':'nested', 'order':99}]]))
    result = run(project, patch)
    check(result.returncode != 0 and all((project / name).read_bytes() == data for name, data in before.items() if name != 'docs/releases.json'), 'Malformed nested release history is rejected before file writes')
print(str(len(checks)) + ' assertions passed')
