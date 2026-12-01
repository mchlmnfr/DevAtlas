"""Nonproduction PowerShell installer checks. Requires pwsh/PowerShell and PHP 8.1+.
Use CDB_TEST_PWSH / CDB_TEST_PHP to select executables. All migrations are skipped.
"""
import os, json, shutil, subprocess, tempfile
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
PWSH = os.environ.get('CDB_TEST_PWSH') or shutil.which('pwsh') or shutil.which('powershell')
PHP = os.environ.get('CDB_TEST_PHP') or shutil.which('php')
if not PWSH or not PHP: raise SystemExit('PowerShell and PHP required; set CDB_TEST_PWSH/CDB_TEST_PHP.')
checks = []
def check(v, label):
    assert v, label
    checks.append(label)
    print('PASS '+label,flush=True)

def fixture(base):
    files = {
        'app/Config/Routes.php':"<?php\n// Keep custom route\n",
        'lib/Permissions.php':"""<?php
class FixturePermissions {
public static function Capabilities() { return ['dataconversion' => ['view','create','export'],'leaves'=>['view','review']]; }
public static function Operation($module,$action,$body=[]) {
        if ($module === 'dataconversion') { return 'view'; }
}
}
// Preserve custom BL and leave review mappings.
""",
        'lib/Audit.php':"""<?php
class FixtureAudit {
public static function Modules() { return ['dataconversion' => 'Data Conversion']; }
public static function Input($data) {
$allowed=['reviewer_user_id','log_id'];
        if (in_array(self::$context['module'], ['permissions','usermgmt'],true)) {}
}
}
""",
        'app/Views/layouts/header.php':"""<?php if (Permissions::Can('diagrams') || Permissions::Can('dataconversion')): ?>
<div class="nav-heading">Data Management</div>
                        <?php if (Permissions::Can('dataconversion')): ?>
<span>Existing custom converter navigation</span>
<?php endif; endif; ?>
""",
        'docs/releases.json':json.dumps([{'id':'local-custom-release','order':100,'date':'2026-12-02','title':'Preserve local feature','changes':['Local custom release']}]),
        'assets/js/leaves.js':'// Customized calendar MUST survive unchanged\n',
        'app/Controllers/LeavesController.php':'<?php // custom employee approval tree\n'
    }
    for name,text in files.items():
        p=base/name;p.parent.mkdir(parents=True,exist_ok=True);p.write_text(text,encoding='utf-8')
    return files

def run(base, explicit_patch=True):
    command=[PWSH,'-NoProfile','-File',str(ROOT/'bin/Update-CentralDb.ps1'),'-ProjectPath',str(base),'-PhpPath',PHP,'-SkipMigration']
    if explicit_patch: command += ['-PatchPath',str(ROOT)]
    return subprocess.run(command,cwd=base.parent,capture_output=True,text=True)

with tempfile.TemporaryDirectory(prefix='centraldb-installer-') as work:
    project=Path(work)/'project'; originals=fixture(project)
    r=run(project,explicit_patch=False); check(r.returncode==0,'Installer discovers its patch folder without -PatchPath, from another working directory: '+r.stderr[-1000:])
    check('centraldb' in (project/'lib/Permissions.php').read_text(),'Capabilities and explicit action mapping inserted')
    check('CentraldbController::Index' in (project/'app/Config/Routes.php').read_text(),'Both route conventions added')
    for name in ['assets/js/leaves.js','app/Controllers/LeavesController.php']:
        check((project/name).read_text()==originals[name],'Unrelated installed customization preserved: '+name)
    records=json.loads((project/'docs/releases.json').read_text(encoding='utf-8-sig'))
    check(records[0]['id']=='local-custom-release' and sum(x['id']=='2026-12-01.33' for x in records)==1,'Flat release history preserved and newest local release retained')
    check((project/'database/central_db/.htaccess').read_text().strip()=='Require all denied','SQL templates remain private')
    after={str(p.relative_to(project)):p.read_bytes() for p in project.rglob('*') if p.is_file() and 'backups' not in p.parts}
    r=run(project);check(r.returncode==0,'Installer reruns without error: '+r.stderr[-1000:])
    check(all((project/name).read_bytes()==data for name,data in after.items()),'Installer is idempotent')
    r=run(project,explicit_patch=False)
    check(r.returncode==0 and all((project/name).read_bytes()==data for name,data in after.items()),'Default patch-folder discovery also supports repeat installation')
    backups=list((project/'writable/backups').glob('centraldb-*'))
    check(len(backups)==1 and (backups[0]/'lib/Permissions.php').read_text()==originals['lib/Permissions.php'],'Original shared files backed up outside public paths')
    bad=Path(work)/'malformed-history';fixture(bad);(bad/'docs/releases.json').write_text('[[{"order":[1,2]}]]')
    r=run(bad);check(r.returncode!=0 and (bad/'lib/Permissions.php').read_text()==originals['lib/Permissions.php'],'Nested PowerShell release arrays fail safely before writes')
    bad=Path(work)/'bad-php';fixture(bad);(bad/'lib/Audit.php').write_text('<?php if (')
    r=run(bad);check(r.returncode!=0 and (bad/'app/Config/Routes.php').read_text()==originals['app/Config/Routes.php'],'Syntax preflight failure leaves shared files untouched')
print(str(len(checks))+' assertions passed')
