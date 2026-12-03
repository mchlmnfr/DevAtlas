"""Run the WAMP updater against temporary customized project copies. No live database."""
import hashlib
import json
import os
import shutil
import subprocess
import tempfile
from pathlib import Path

ROOT=Path(__file__).resolve().parents[1]
PWSH=os.environ.get('STUDIO_TEST_PWSH') or shutil.which('pwsh') or shutil.which('powershell')
PHP=os.environ.get('STUDIO_TEST_PHP') or shutil.which('php')
if not PWSH or not PHP: raise SystemExit('Set STUDIO_TEST_PWSH and STUDIO_TEST_PHP.')
checks=[]
def check(value,label):
    assert value,label
    checks.append(label);print('PASS '+label,flush=True)
def run(project,patch,skip=True,default=False):
    command=[PWSH,'-NoProfile','-File',str(patch/'bin/Update-CentralDbStudio.ps1'),'-ProjectPath',str(project),'-PhpPath',PHP]
    if not default: command+=['-PatchPath',str(patch)]
    if skip: command+=['-SkipMigration']
    return subprocess.run(command,capture_output=True,text=True)
manifest=json.loads((ROOT/'bin/central-db-studio-patch/files.json').read_text())
shared=['lib/Permissions.php','lib/Audit.php','app/Config/Routes.php','app/Views/layouts/header.php','docs/releases.json']
prerequisites=['lib/Auth.php','lib/MigrationRunner.php','lib/DataConversion/lib.php','lib/DataConversion/xlsx.php']
def project_fixture(project):
    for name in shared+prerequisites:
        f=project/name;f.parent.mkdir(parents=True,exist_ok=True)
        data=subprocess.check_output(['git','show','74d86b69cff19b94e425465ac576e97b575a9d47:'+name])
        f.write_bytes(data)
    # Preserve actual installed customizations in shared and untouched module files.
    f=project/'app/Views/layouts/header.php';f.write_text(f.read_text()+'\n<!-- Installed custom navigation -->\n')
    for name in ['assets/js/leaves.js','assets/css/leaves.css','lib/LeaveApprovalTree.php','assets/js/data-conversion.js']:
        f=project/name;f.parent.mkdir(parents=True,exist_ok=True);f.write_text('custom installed file '+name)
    f=project/'docs/releases.json';data=json.loads(f.read_text());data.insert(0,{'id':'custom-future','order':100,'title':'Preserve my release'});f.write_text(json.dumps(data))
with tempfile.TemporaryDirectory(prefix='studio-installer-') as temporary:
    base=Path(temporary);patch=base/'patch';project=base/'project'
    for name in [e['path'] for e in manifest]+['bin/Update-CentralDbStudio.ps1','bin/central-db-studio-patch/files.json','bin/central-db-studio-patch/integrations.json','bin/central-db-studio-patch/release.json']:
        f=patch/name;f.parent.mkdir(parents=True,exist_ok=True);shutil.copy2(ROOT/name,f)
    project_fixture(project)
    originals={name:(project/name).read_bytes() for name in shared}
    preserved={name:f.read_bytes() for name in ['assets/js/leaves.js','assets/css/leaves.css','lib/LeaveApprovalTree.php','assets/js/data-conversion.js'] if (f:=project/name).is_file()}
    result=run(project,patch)
    check(result.returncode==0,'Updater installs the module: '+result.stderr[-1200:])
    check(all((project/e['path']).read_text(encoding='utf-8-sig')==(ROOT/e['path']).read_text(encoding='utf-8-sig') for e in manifest),'All module files installed accurately')
    check('Installed custom navigation' in (project/'app/Views/layouts/header.php').read_text() and all((project/n).read_bytes()==data for n,data in preserved.items()),'Custom navigation, calendar, approval tree and converter assets are preserved')
    check(all('centraldbstudio' in (project/n).read_text() for n in shared[:-1]),'Routes, permissions, audit and Data Management navigation are integrated')
    records=json.loads((project/'docs/releases.json').read_text())
    check(records[0]['id']=='custom-future' and sum(e['id']=='2026-12-03.37' for e in records)==1,'Release history merges without losing installed entries')
    backups=list((project/'writable/backups').glob('central-db-studio-*'))
    check(len(backups)==1 and all((backups[0]/name).read_bytes()==data for name,data in originals.items()),'Shared originals are backed up privately')
    saved={name:(project/name).read_bytes() for name in shared}
    result=run(project,patch,default=True)
    check(result.returncode==0 and all((project/name).read_bytes()==data for name,data in saved.items()) and len(list((project/'writable/backups').glob('central-db-studio-*')))==1,'Repeated install is idempotent and default PatchPath resolves correctly')
    bad=patch/'lib/CentralDbStudio/Definition.php';original=bad.read_bytes();bad.write_text('<?php broken syntax here')
    result=run(project,patch)
    check(result.returncode!=0 and 'integrity' in result.stderr.lower() and all((project/n).read_bytes()==data for n,data in saved.items()),'Altered payload is rejected before writes')
    altered=json.loads((patch/'bin/central-db-studio-patch/files.json').read_text())
    for entry in altered:
        if entry['path']=='lib/CentralDbStudio/Definition.php': entry['sha256']=hashlib.sha256(bad.read_bytes()).hexdigest()
    (patch/'bin/central-db-studio-patch/files.json').write_text(json.dumps(altered))
    result=run(project,patch)
    check(result.returncode!=0 and 'syntax' in result.stderr.lower() and all((project/n).read_bytes()==data for n,data in saved.items()),'Failed PHP lint changes no installed files')
    bad.write_bytes(original);shutil.copy2(ROOT/'bin/central-db-studio-patch/files.json',patch/'bin/central-db-studio-patch/files.json')
    failure=base/'migration-failure';project_fixture(failure);before={n:(failure/n).read_bytes() for n in shared}
    result=run(failure,patch,skip=False)
    check(result.returncode!=0 and all((failure/n).read_bytes()==data for n,data in before.items()) and not (failure/'modules/centraldbstudio').exists(),'Migration failure restores shared files and removes newly created module paths')
    custom=base/'unknown-layout';project_fixture(custom);f=custom/'app/Views/layouts/header.php';f.write_text('Unrecognized custom header');before=(custom/'lib/Permissions.php').read_bytes()
    result=run(custom,patch)
    check(result.returncode!=0 and (custom/'lib/Permissions.php').read_bytes()==before and not (custom/'lib/CentralDbStudio.php').exists(),'Unknown shared integration layout is rejected before any changes')
print(str(len(checks))+' assertions passed')
