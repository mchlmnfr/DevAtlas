"""Exercise the in-place updater against a previous module installation and custom leaves."""
from pathlib import Path
from zipfile import ZipFile
import subprocess,os,json,tempfile,shutil
ROOT=Path(__file__).resolve().parents[1]
PWSH=os.environ.get('LWAP_TEST_PWSH') or shutil.which('pwsh') or shutil.which('powershell')
PHP=os.environ.get('LWAP_TEST_PHP') or shutil.which('php')
if not PWSH or not PHP:raise SystemExit('Set LWAP_TEST_PWSH and LWAP_TEST_PHP.')
checks=[]
def check(v,label):
    assert v,label
    checks.append(label);print('PASS '+label,flush=True)
def run(project):
    return subprocess.run([PWSH,'-NoProfile','-File',str(ROOT/'bin/Update-Lwap-RetireCentralDb.ps1'),'-ProjectPath',str(project),'-PhpPath',PHP,'-SkipMigration'],capture_output=True,text=True)
with tempfile.TemporaryDirectory(prefix='lwap-installer-') as folder:
    p=Path(folder)/'project'
    shared=['lib/DailyLogs.php','app/Views/leaves/index.php','app/Config/Routes.php','lib/Permissions.php','lib/Audit.php','app/Views/layouts/header.php','docs/releases.json']
    for name in shared:
        f=p/name;f.parent.mkdir(parents=True,exist_ok=True);f.write_bytes((ROOT/name).read_bytes())
    removed=json.loads((ROOT/'bin/retire-centraldb-lwap/removed-files.json').read_text())
    for name in removed:
        f=p/name;f.parent.mkdir(parents=True,exist_ok=True);f.write_text('<?php // retired module fixture\n' if name.endswith('.php') else 'retired module fixture\n')
    # Recreate the former integration from the removal contract; no deleted implementation is needed.
    blocks=json.loads((ROOT/'bin/retire-centraldb-lwap/blocks.json').read_text())
    for name in ['lib/DailyLogs.php','app/Views/leaves/index.php']:
        f=p/name;f.write_text(f.read_text().replace(",'LWAP' => 'Leave without Pay'",''))
    f=p/'lib/Permissions.php';text=f.read_text().replace("'dataconversion' => [","'centraldb' => ['view','create','edit','export','review'],'dataconversion' => [",1)
    text=text.replace("        if ($module === 'dataconversion')",blocks['lib/Permissions.php'][0]+"        if ($module === 'dataconversion')",1);f.write_text(text)
    f=p/'lib/Audit.php';text=f.read_text().replace("'dataconversion' => 'Data Conversion'","'centraldb' => 'Central DB','dataconversion' => 'Data Conversion'",1)
    text=text.replace("        if (in_array(self::$context['module'], ['permissions','usermgmt']",blocks['lib/Audit.php'][0]+"        if (in_array(self::$context['module'], ['permissions','usermgmt']",1);f.write_text(text)
    f=p/'app/Views/layouts/header.php';text=f.read_text().replace("Permissions::Can('diagrams') || Permissions::Can('dataconversion'))","Permissions::Can('diagrams') || Permissions::Can('dataconversion') || Permissions::Can('centraldb'))",1)
    text=text.replace("                        <?php if (Permissions::Can('dataconversion')): ?>",blocks['app/Views/layouts/header.php'][0]+"                        <?php if (Permissions::Can('dataconversion')): ?>",1);f.write_text(text)
    f=p/'app/Config/Routes.php';f.write_text(f.read_text()+"\n$routes->match(['GET','POST'], 'modules/centraldb', 'CentraldbController::Index');\n")
    # Install the actual employee-tree JavaScript, not the simpler source version.
    with ZipFile(ROOT/'patches/DevAtlas_Leave_Employee_Tree_Patch.zip') as z:
        for name in ['assets/js/leaves.js','assets/css/leaves.css','lib/LeaveApprovalTree.php','app/Controllers/LeavesController.php']:
            f=p/name;f.parent.mkdir(parents=True,exist_ok=True);f.write_bytes(z.read(name))
    keep={n:(p/n).read_bytes() for n in ['assets/js/leaves.js','assets/css/leaves.css','lib/LeaveApprovalTree.php','app/Controllers/LeavesController.php']}
    for name in ['lib/DailyLogs.php','app/Views/leaves/index.php']:
        f=p/name;f.write_text(f.read_text().replace("'UT' => 'Undertime'","'UT' => 'Undertime','BL' => 'Birthday Leave'"))
    r=run(p);check(r.returncode==0,'Updater applies to the installed module with employee-tree customizations: '+r.stderr[-1500:])
    check(all(not (p/n).exists() for n in removed),'Only listed Central DB implementation files are removed')
    check(not (p/'modules/centraldb').exists(),'Empty retired module directory is removed for Apache route fallback')
    check(all("'LWAP' => 'Leave without Pay'" in (p/n).read_text() and "'BL' => 'Birthday Leave'" in (p/n).read_text() for n in ['lib/DailyLogs.php','app/Views/leaves/index.php']),'LWAP added while custom Birthday Leave survives')
    check(all((p/n).read_bytes()==b for n,b in keep.items()),'Calendar, approvals JavaScript, tree helper and controller preserved byte-for-byte')
    check(all('centraldb' not in (p/n).read_text().lower() for n in ['app/Config/Routes.php','lib/Permissions.php','lib/Audit.php','app/Views/layouts/header.php']),'No active route, permission or navigation references remain')
    records=json.loads((p/'docs/releases.json').read_text(encoding='utf-8-sig'))
    check(records[0]['id']=='2026-12-02.35','Removal and leave changes are recorded in What’s New')
    saved={n:(p/n).read_bytes() for n in shared};r=run(p)
    check(r.returncode==0 and all((p/n).read_bytes()==b for n,b in saved.items()),'Repeated application is idempotent')
    backups=list((p/'writable/backups').glob('lwap-retire-centraldb-*'))
    check(len(backups)==1 and (backups[0]/'lib/CentralDbRepository.php').is_file(),'Removed source files are backed up in the private writable folder')
print(str(len(checks))+' assertions passed')
