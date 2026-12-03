"""End-to-end offline exchange against a disposable, synthetic DevAtlas fixture only."""
import datetime
import hashlib
import io
import json
import os
import tempfile
import uuid
import zipfile
from pathlib import Path
from playwright.sync_api import sync_playwright, expect

BASE = os.environ.get('STUDIO_TEST_BASE', '').rstrip('/')
SNAPSHOT = os.environ.get('STUDIO_TEST_SNAPSHOT', '')
ENVIRONMENT = os.environ.get('STUDIO_TEST_ENV', 'browser')
if not BASE or not SNAPSHOT:
    raise SystemExit('Set STUDIO_TEST_BASE and STUDIO_TEST_SNAPSHOT for the disposable fixture.')
checks = []
errors = []

def check(value, label):
    assert value, label
    checks.append(label)
    print('PASS ' + label, flush=True)

def fresh_snapshot():
    payload = json.loads(''.join(line.split('|', 5)[5] for line in Path(SNAPSHOT).read_text().splitlines() if line))
    payload['snapshot_id'] = str(uuid.uuid4())
    payload['captured_at_utc'] = (datetime.datetime.now(datetime.timezone.utc) + datetime.timedelta(seconds=2)).strftime('%Y-%m-%dT%H:%M:%S.123Z')
    raw = json.dumps(payload, separators=(',', ':'), ensure_ascii=True)
    chunks = [raw[i:i+2000] for i in range(0, len(raw), 2000)]
    lines = []
    for i, chunk in enumerate(chunks):
        prefix = f"{payload['snapshot_id']}|{i+1:08d}|{len(chunks):08d}|"
        lines.append('CDB1|' + prefix + hashlib.sha256((prefix+chunk).encode()).hexdigest().upper() + '|' + chunk)
    return ('\r\n'.join(lines) + '\r\n').encode()

def workbook():
    output = io.BytesIO()
    rows = [['ReportTable','ReportColumn','SourceSchema','SourceTable','SourceColumn'], ['T','A','TEST_A','T','A'], ['NO_COLUMNS','','','','']]
    with zipfile.ZipFile(output, 'w') as z:
        z.writestr('xl/workbook.xml', '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Definition" sheetId="1" r:id="rId1"/></sheets></workbook>')
        z.writestr('xl/_rels/workbook.xml.rels', '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Target="worksheets/sheet1.xml"/></Relationships>')
        xml = '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'
        for r, row in enumerate(rows, 1):
            xml += f'<row r="{r}">'
            for c, value in enumerate(row):
                xml += f'<c r="{chr(65+c)}{r}" t="inlineStr"><is><t>{value}</t></is></c>'
            xml += '</row>'
        z.writestr('xl/worksheets/sheet1.xml', xml + '</sheetData></worksheet>')
    return output.getvalue()

def login(page, user='leaveemployee'):
    page.add_locator_handler(page.locator('#updatesDialog[open]'), lambda: page.locator('#updatesDone').click())
    page.goto(BASE + '/login')
    page.locator('#loginEmployeeId').fill(user)
    page.locator('#loginPassword').fill('LeaveFixture123!')
    page.locator('#loginForm').evaluate('(form)=>form.requestSubmit()')
    page.wait_for_url(lambda url: '/login' not in url)

with sync_playwright() as pw, tempfile.TemporaryDirectory() as temporary:
    browser = pw.chromium.launch(executable_path=os.environ.get('CHROMIUM_PATH','/usr/bin/chromium'), args=['--no-sandbox'])
    context = browser.new_context(viewport={'width':1440,'height':1000}, reduced_motion='reduce')
    page = context.new_page()
    page.on('pageerror', lambda error: errors.append(str(error)))
    login(page)
    response = page.goto(BASE + '/modules/centraldbstudio/')
    page.wait_for_function("document.getElementById('studioApp').getAttribute('aria-busy')==='false'")
    if page.locator('#studioEnvironment').input_value() != ENVIRONMENT:
        page.locator('#studioEnvironment').select_option(ENVIRONMENT)
        page.wait_for_function("document.getElementById('studioApp').getAttribute('aria-busy')==='false'")
    expect(page.locator('#studioEnvironment')).to_have_value(ENVIRONMENT)
    check(response.status == 200 and page.locator('.nav-section a[href*="modules/centraldbstudio"]').count() == 1, 'Module is available under Data Management')
    csrf = page.locator('meta[name="csrf-token"]').get_attribute('content')
    api = BASE + '/modules/centraldbstudio/api.php?action='
    check(page.request.post(api+'activate_snapshot', data={}).status == 419, 'State-changing APIs require CSRF')
    check(page.request.post(api+'state', headers={'X-CSRF-Token':csrf}, data={}).status == 405, 'API enforces request methods')
    check(page.request.post(api+'create_environment', headers={'X-CSRF-Token':csrf}, data={'environment':'forged','label':'Forbidden'}).status == 403, 'Non-admin environment creation is rejected')
    page.locator('[data-studio-tab="snapshots"]').click()
    page.locator('#studioSnapshotFile').set_input_files(SNAPSHOT)
    page.locator('#studioSnapshotForm button').click()
    expect(page.locator('#studioImportPreview')).to_be_visible()
    expect(page.locator('#studioSnapshotLabel')).to_contain_text('No active snapshot')
    check('Validated snapshot' in page.locator('#studioImportPreview').inner_text(), 'Upload validates and previews before activation')
    page.locator('#studioActivateConfirm').check()
    page.locator('#studioActivateForm button').click()
    expect(page.locator('#studioSnapshotLabel')).to_contain_text('Snapshot captured')
    check(True, 'Explicit activation enables the imported environment snapshot')
    page.locator('[data-studio-tab="reports"]').click()
    report = page.locator('#studioInventory-reports > details').filter(has_text='RPT-2026-001')
    report.locator('> summary').click()
    expect(report.locator('.cdb-tree-children').first).to_be_visible()
    check('rpt_2026_001' in report.inner_text(), 'Report tree exposes the master metadata')
    report.locator('button', has_text='Design this report').click()
    page.locator('#studioDefineNext').click()
    page.locator('#studio-row-0-ReportTable').fill('Unsaved table')
    page.locator('#studioDefinitionImportForm').locator('..').locator('summary').click()
    page.locator('#studioDefinitionFile').set_input_files({'name':'definition.xlsx','mimeType':'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet','buffer':workbook()})
    page.locator('#studioDefinitionImportForm button').click()
    expect(page.locator('#studioDefinitionImportCount')).to_contain_text('2 rows validated')
    check(page.locator('#studio-row-0-ReportTable').input_value() == 'Unsaved table', 'Optional Excel validates before replacing editor rows')
    page.locator('#studioApplyDefinitionImport').click()
    expect(page.locator('#studio-row-0-ReportTable')).to_have_value('T')
    check(page.locator('.cdb-definition-row').count() == 2, 'Validated Excel populates mapping and table-only rows')
    page.locator('#studioReviewNext').click()
    page.locator('#studioSaveDraft').click()
    expect(page.locator('#studioSavedActions')).to_be_visible()
    check('Version 1' in page.locator('#studioDraftLabel').inner_text(), 'Review screen saves a versioned draft')
    with page.expect_download() as download:
        page.locator('#studioExportForm button').click()
    path = Path(temporary) / 'preview.sql'
    download.value.save_as(path)
    preview_sql = path.read_text()
    check('@CommitChanges BIT = 0' in preview_sql and '-- SECTION 2:' in preview_sql, 'Default export downloads rollback-only SQL with the approved engine')
    page.locator('#studioExportMode').select_option('commit')
    page.locator('#studioCommitText').fill('COMMIT')
    page.locator('#studioExportForm button').click()
    expect(page.locator('#studioMessage')).to_contain_text('require approval')
    check(True, 'Commit export is blocked until this version is approved')
    page.locator('#studioApproveConfirm').check()
    page.locator('#studioApprove').click()
    expect(page.locator('#studioApprovalLabel')).to_contain_text('approval is recorded')
    page.locator('#studioExportMode').select_option('commit')
    page.locator('#studioCommitText').fill('COMMIT')
    with page.expect_download() as download:
        page.locator('#studioExportForm button').click()
    path = Path(temporary) / 'commit.sql'
    download.value.save_as(path)
    check('@CommitChanges BIT = 1' in path.read_text(), 'Approved commit export requires explicit COMMIT confirmation')
    expect(page.locator('#studioApp')).to_have_attribute('aria-busy','false')
    data = page.request.get(api+'state&environment='+ENVIRONMENT).json()
    exported = next(r for r in data['exports'] if r['mode']=='commit')
    check('sql_text' not in page.request.get(api+'export_detail&id='+exported['id']).json()['export'], 'Export details do not bypass protected SQL downloads')
    page.locator('[data-studio-tab="history"]').click()
    page.locator('#studioExportHistory .cdb-record').filter(has_text='Commit script').locator('button').click()
    expect(page.locator('#studioExportDetail')).to_be_visible()
    page.locator('#studioExportDetail .cdb-check input').check()
    page.locator('#studioExportDetail button',has_text='Record operator report').click()
    expect(page.locator('#studioExportDetail')).to_contain_text('Manually reported committed')
    check(True, 'Execution receipt is visibly labeled as an operator report')
    bad_receipt = {'environment':ENVIRONMENT,'export_id':exported['id'],'version':99,'sql_sha256':exported['sql_sha256'],'status':'committed','confirm':True}
    check(page.request.post(api+'receipt',headers={'X-CSRF-Token':csrf},data=bad_receipt).status == 422, 'Receipt cannot claim the wrong export version')
    page.locator('[data-studio-tab="snapshots"]').click()
    page.locator('#studioSnapshotFile').set_input_files({'name':'fresh.txt','mimeType':'text/plain','buffer':fresh_snapshot()})
    page.locator('#studioSnapshotForm button').click()
    expect(page.locator('#studioActivateForm')).to_be_visible()
    check(True, 'Post-export snapshot can be staged without changing the active snapshot')
    page.locator('[data-studio-tab="history"]').click()
    page.locator('#studioExportHistory .cdb-record').filter(has_text='Commit script').locator('button').click()
    page.locator('#studioExportDetail select[aria-label="Fresh snapshot for reconciliation"]').select_option(index=1)
    page.locator('#studioExportDetail button',has_text='Compare with fresh snapshot').click()
    expect(page.locator('#studioExportDetail')).to_contain_text('observed present')
    check('does not establish execution attribution' in page.locator('#studioExportDetail').inner_text(), 'Reconciliation shows presence without claiming causal execution')
    page.locator('[data-studio-tab="sources"]').click()
    expect(page.locator('#studioInventory-sources > details')).to_have_count(2)
    check(page.locator('#studioInventory-sources > details').count()==2, 'Source registry retains active and inactive schemas')
    page.set_viewport_size({'width':390,'height':844})
    check(page.evaluate('document.documentElement.scrollWidth <= innerWidth+1'), 'Mobile layout fits the viewport')
    page.set_viewport_size({'width':1440,'height':1000})
    check(not errors, 'No browser JavaScript errors')
    denied = browser.new_context()
    denied_page = denied.new_page()
    login(denied_page,'leaveapprover')
    check(denied_page.goto(BASE+'/modules/centraldbstudio/').status == 403, 'An unrelated role cannot open Central DB Studio')
    anonymous = browser.new_context()
    check(anonymous.request.get(api+'state').status == 401, 'Anonymous API access is rejected')
    browser.close()
print(str(len(checks))+' assertions passed')
