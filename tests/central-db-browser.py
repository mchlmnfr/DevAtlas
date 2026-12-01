"""Run against the isolated centraldb_fixture PHP/PostgreSQL fixture, never production.
CDB_TEST_BASE=http://127.0.0.1:18311/AnalystToolkit python tests/central-db-browser.py
See docs/CENTRAL_DB.md for fixture setup. No Microsoft SQL Server is used.
"""
import os, json, uuid, io
from openpyxl import Workbook, load_workbook
import xml.etree.ElementTree as ET
from pathlib import Path
from playwright.sync_api import sync_playwright

BASE = os.environ.get('CDB_TEST_BASE', '').rstrip('/')
if not BASE:
    raise SystemExit('Set CDB_TEST_BASE to the isolated fixture; run central-db-web-fixture.php there first.')
checks, errors = [], []

def check(value, label):
    assert value, label
    checks.append(label)
    print('PASS ' + label, flush=True)

def login(browser, role):
    context = browser.new_context(viewport={'width':1440,'height':1000}, reduced_motion='reduce', timezone_id='Asia/Manila')
    page = context.new_page()
    page.on('pageerror', lambda e: errors.append(str(e)))
    page.add_locator_handler(page.locator('#updatesDialog[open]'), lambda: page.locator('#updatesDone').click())
    page.goto(BASE + '/login')
    page.locator('#loginEmployeeId').fill('central_' + role)
    page.locator('#loginPassword').fill('CentralFixture123!')
    page.locator('#loginForm').evaluate('(f)=>f.requestSubmit()')
    page.wait_for_url(lambda u: '/login' not in u)
    page.goto(BASE + '/modules/centraldb/')
    if role != 'denied':
        page.wait_for_function('window.ExperienceBoot?.ready')
    return context, page

def post(page, action, data, csrf=True):
    headers = {'X-CSRF-Token': page.locator('meta[name="csrf-token"]').get_attribute('content')} if csrf else {}
    return page.request.post(BASE + '/modules/centraldb/api?action=' + action, data=data, headers=headers)

def execution_xml(e, doc, status):
    x = ET.Element('centraldb', {k:str(v) for k,v in {'protocol':1,'kind':'execution','export_id':e['export_id'],'draft_id':e['draft_id'],'draft_version':e['draft_version'],'document_hash':e['document_hash'],'mode':e['mode'],'synchronize':int(e['synchronize']),'database':'central_db','server':'SYNTHETIC_BROWSER_SQL','recorded_at':'2026-12-01T10:00:00+08:00','status':status}.items()})
    ET.SubElement(x,'report',code='RPT-2026-501',physical='rpt_2026_501')
    ts, cs, ms = [ET.SubElement(x,k) for k in ['tables','columns','mappings']]
    n = 0
    for i,t in enumerate(doc['tables'],501):
        ET.SubElement(ts,'table',local_no=str(i-500),code=f'RTC-2026-{i}',name=t['name'])
        for c in t['columns']:
            n += 1
            attrs = {'local_no':str(n),'code':f'RCC-2026-{500+n}','table_code':f'RTC-2026-{i}','name':c['name'],'is_nullable':'1' if c['is_nullable'] else '0'}
            attrs.update({k:str(c[k]) for k in ['data_type','data_length','numeric_precision','numeric_scale'] if c[k] is not None})
            ET.SubElement(cs,'column',attrs)
            for s in c['sources']:
                ET.SubElement(ms,'mapping', {**{k:s[k] for k in ['server','database','schema','table','column'] if s[k] is not None},'column_no':str(n),'sbd':'SBD-2026-501','stc':'STC-2026-501','scc':'SCC-2026-501'})
    return ET.tostring(x,encoding='utf-8',xml_declaration=True)

def import_xml(page, e, content):
    page.locator('[data-tab="history"]').click()
    page.locator('#cdbImportExport').select_option(e['export_id'])
    page.locator('#cdbImportFile').set_input_files({'name':'synthetic-result.xml','mimeType':'application/xml','buffer':content})
    page.locator('#cdbImportConfirm').check()
    page.locator('#cdbImportSubmit').click()
    page.wait_for_function("document.querySelector('#cdbMessage').textContent.startsWith('Imported evidence:')")

def snapshot_xml(e):
    x = ET.Element('centraldb',protocol='1',kind='snapshot',export_id=e['export_id'],document_hash=e['document_hash'],mode='snapshot',status='SNAPSHOT',database='central_db',server='SYNTHETIC_BROWSER_SQL',recorded_at='2026-12-01T10:00:00+08:00')
    data = {
        'reports':('report',{'code':'RPT-2026-601','name':'Synthetic <img src=x onerror=window.fixtureXss=1>','physical':'rpt_2026_601'}),
        'tables':('table',{'code':'RTC-2026-601','name':'SYNTHETIC_LOGICAL','report_code':'RPT-2026-601','active':'1'}),
        'columns':('column',{'code':'RCC-2026-601','name':'SYNTHETIC_TARGET','table_code':'RTC-2026-601','data_type':'int','is_nullable':'1','active':'1'}),
        'databases':('database',{'code':'SBD-2026-601','server':'SYNTHETIC_SERVER','database':'SYNTHETIC_DB','schema':'dbo','active':'1'}),
        'sources':('source',{'code':'STC-2026-601','name':'SYNTHETIC_SOURCE','database_code':'SBD-2026-601','active':'1'}),
        'source_columns':('source_column',{'code':'SCC-2026-601','name':'SYNTHETIC_INPUT','table_code':'STC-2026-601','active':'1'}),
        'mappings':('mapping',{'rcc':'RCC-2026-601','scc':'SCC-2026-601'}),
        'physical_columns':('physical_column',{'report_code':'RPT-2026-601','name':'DataID','data_type':'bigint'})
    }
    for key,(tag,attrs) in data.items(): ET.SubElement(ET.SubElement(x,key),tag,attrs)
    return ET.tostring(x,encoding='utf-8',xml_declaration=True)

with sync_playwright() as pw:
    browser = pw.chromium.launch(executable_path=os.environ.get('CHROMIUM_PATH','/usr/bin/chromium'), args=['--no-sandbox'])
    ac, p = login(browser,'author')
    p.wait_for_function("document.querySelector('#cdbMessage')?.textContent.includes('Offline workspace ready')")
    check(p.locator('.nav-section:has-text("Data Management") a:has-text("Central DB")').count() == 1,'Central DB appears under Data Management')
    check(p.locator('#cdbApproval').is_hidden(),'Author cannot approve commit')
    p.locator('#cdbStartExcel').click()
    check(p.locator('#cdbExcel').evaluate('(e)=>e.open'),'Excel quick start opens the guided report and import stage')
    check(p.locator('#cdbMasterMode').input_value()=='existing','Manual workflow defaults to an existing ReportCode')
    p.locator('#cdbExisting').fill('RPT-2026-999')
    p.locator('#cdbLookup').click()
    p.wait_for_function("document.querySelector('#cdbLookupStatus').textContent.includes('Not verified')")
    check('does not exist' not in p.locator('#cdbLookupStatus').inner_text().split('stop if')[0],'Offline cache absence is not presented as live nonexistence')
    if not p.locator('#cdbExcel').evaluate('(e)=>e.open'): p.locator('#cdbExcel > summary').click()
    baseline_count=len(p.request.get(BASE+'/modules/centraldb/api?action=state').json()['drafts'])
    template=p.request.get(BASE+'/modules/centraldb/api?action=excel_template')
    check(template.status==200 and load_workbook(io.BytesIO(template.body()))['Definitions'].max_row==1,'Blank Excel template has headers and no production sample rows')
    wb=Workbook();ws=wb.active;ws.title='Definitions'
    ws.append(['ReportCode','LogicalTable','TargetColumn','DataType','SourceSchema','SourceTable','SourceColumn'])
    ws.append(['RPT-2026-999','SYNTHETIC_IMPORT','SYNTHETIC_VALUE','int','dbo','SYNTHETIC_SOURCE','SYNTHETIC_INPUT'])
    buffer=io.BytesIO();wb.save(buffer)
    p.locator('#cdbExcelFile').set_input_files({'name':'synthetic.xlsx','mimeType':'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet','buffer':buffer.getvalue()})
    p.locator('#cdbExcelPreview').click()
    p.wait_for_function("document.querySelector('#cdbExcelResult').textContent.includes('Ready for review')")
    check(p.locator('#cdbExcelApply').is_disabled(),'Excel preview requires explicit review before applying')
    check(len(p.request.get(BASE+'/modules/centraldb/api?action=state').json()['drafts'])==baseline_count,'Workbook preview does not save a draft')
    p.locator('#cdbExcelConfirm').check();p.locator('#cdbExcelApply').click()
    check(p.locator('[data-table] > .cdb-table-head [data-field="name"]').input_value()=='SYNTHETIC_IMPORT','Reviewed Excel definitions populate editable manual forms')
    p.locator('#cdbSave').click()
    p.wait_for_function("document.querySelector('#cdbMessage').textContent.includes('saved in PostgreSQL')")
    with p.expect_download() as event:p.locator('#cdbRollback').click()
    sql=Path(event.value.path()).read_text()
    check(sql.index("N'REPORT_NOT_FOUND'")<sql.index('BEGIN TRANSACTION;'),'Existing-report SQL stops missing masters before registration')
    p.wait_for_function("document.querySelector('#centralDb').getAttribute('aria-busy')==='false'")
    p.locator('[data-tab="overview"]').click()
    p.locator('#cdbNew').click()
    name = 'Synthetic browser ' + uuid.uuid4().hex[:8]
    p.locator('#cdbMasterMode').select_option('new')
    p.locator('#cdbName').fill(name)
    p.locator('#cdbContinue').click()
    p.locator('[data-table] > .cdb-table-head [data-field="name"]').fill('SYNTHETIC_LOGICAL')
    col = p.locator('[data-column]').first
    col.locator(':scope > .cdb-fields [data-field="name"]').fill('SYNTHETIC_COLUMN')
    col.locator('[data-field="data_type"]').select_option('nvarchar')
    col.locator('[data-field="data_length"]').fill('100')
    col.locator('[data-dependencies-title]').click()
    col.locator('[data-command="add-source"]').click()
    source = col.locator('[data-source]')
    for key, value in {'server':'SYNTHETIC_SERVER','database':'SYNTHETIC_DB','schema':'dbo','table':'SYNTHETIC_SOURCE','column':'SYNTHETIC_INPUT'}.items():
        source.locator('[data-field="'+key+'"]').fill(value)
    p.locator('#cdbValidate').click()
    p.wait_for_function("document.querySelector('#cdbMessage').textContent.includes('Local validation only')")
    check(p.locator('#cdbMessage').get_attribute('data-error') == 'false','Designer type and source metadata validate')
    p.locator('#cdbReviewDraft').click()
    p.locator('#cdbReviewPreview').wait_for(state='visible')
    check('nvarchar(100)' in p.locator('#cdbReviewContent').inner_text(),'Review screen shows configured types and source dependencies')
    p.locator('#cdbSave').click()
    p.wait_for_function("document.querySelector('#cdbMessage').textContent.includes('saved in PostgreSQL')")
    check(p.locator('#cdbVersionLabel').inner_text().startswith('Saved version 1'),'Designer saves immutable draft version')
    check(p.locator('#cdbCommit').is_disabled(),'Commit export requires approval')
    with p.expect_download() as event:
        p.locator('#cdbRollback').click()
    download = event.value
    sql = Path(download.path()).read_text()
    check('@CommitChanges bit=0' in sql and 'DevAtlasResult' in sql,'Rollback SQL downloads with evidence protocol')
    p.wait_for_function("document.querySelector('#centralDb').getAttribute('aria-busy')==='false'")
    state = p.request.get(BASE + '/modules/centraldb/api?action=state').json()
    export = next(e for e in state['exports'] if e['mode']=='rollback' and e['status']=='generated')
    draft_id, version = export['draft_id'], export['draft_version']
    check('Waiting for the test result' in p.locator('#cdbWorkflow').inner_text(),'Workflow identifies the pending rollback result')
    p.locator('#cdbWorkflow [data-next="history"]').click()
    check(p.locator('#cdbImportExport').input_value()==export['export_id'],'Next action opens results with the corresponding export selected')
    check(post(p,'approve_commit',{'draft_id':draft_id,'version':version,'reason':'Synthetic test approval','confirmation':'APPROVE COMMIT'}).status == 403,'Server denies author commit approval')
    check(post(p,'generate_sql',{'draft_id':draft_id,'version':version,'request_id':str(uuid.uuid4())},False).status == 419,'POST exports require CSRF')
    check(p.request.get(BASE + '/modules/centraldb/api?action=generate_sql').status == 405,'GET cannot generate SQL')
    p.locator('[data-tab="history"]').click()
    check('Generated · unconfirmed' in p.locator('#cdbHistory').inner_text(),'Generated scripts remain unconfirmed in history')
    p.locator('[data-tab="designer"]').click()
    p.locator('.cdb-progress [data-step="report"]').click()
    p.locator('#cdbName').fill(name + ' v2')
    check(p.locator('#cdbRollback').is_disabled(),'Unsaved changes block export')
    p.locator('[data-refresh-state]').click()
    p.wait_for_function("document.querySelector('#cdbMessage').textContent.includes('Workflow status refreshed')")
    check(p.locator('#cdbName').input_value()==name+' v2','Refreshing workflow status preserves unsaved form entries')
    p.locator('#cdbSave').click()
    p.wait_for_function("document.querySelector('#cdbVersionLabel').textContent.startsWith('Saved version 2')")
    check(p.locator('[data-version="1"]').count()==1,'Prior versions remain available')
    p.locator('.cdb-history-details > summary').click()
    p.locator('[data-version="1"]').click()
    p.locator('#cdbVersionPreview').wait_for(state='visible')
    check(name in p.locator('#cdbVersionPreview').inner_text(),'Historical document can be inspected without overwriting current draft')
    p.set_viewport_size({'width':390,'height':844})
    check(p.evaluate('document.documentElement.scrollWidth <= innerWidth + 1'),'Mobile designer avoids horizontal page overflow')
    rc, r = login(browser,'reviewer')
    r.wait_for_function("document.querySelector('#cdbMessage')?.textContent.includes('Offline workspace ready')")
    r.locator('[data-draft="'+str(draft_id)+'"]').click()
    r.locator('.cdb-progress [data-step="review"]').click()
    r.locator('#cdbApproval > summary').click()
    r.locator('#cdbApprove').wait_for(state='visible')
    check(r.locator('#cdbSave').is_disabled(),'Reviewer inspects another owner draft without edit control')
    check(post(r,'approve_commit',{'draft_id':draft_id,'version':2,'reason':'Synthetic test approval','confirmation':'APPROVE COMMIT'}).status==409,'Reviewer cannot approve without matching successful rollback evidence')
    with r.expect_download(): r.locator('#cdbRollback').click()
    r.wait_for_function("document.querySelector('#centralDb').getAttribute('aria-busy')==='false'")
    state2 = r.request.get(BASE + '/modules/centraldb/api?action=state').json()
    test_export = next(e for e in state2['exports'] if int(e['draft_id'] or 0)==int(draft_id) and int(e['draft_version'] or 0)==2)
    saved = r.request.get(BASE + '/modules/centraldb/api?action=get_draft&draft_id='+str(draft_id)).json()['draft']['document']
    import_xml(r,test_export,execution_xml(test_export,saved,'PREVIEW_PASS'))
    check('test_passed' in r.locator('#cdbMessage').inner_text(),'Reviewer imports matching rollback evidence through upload UI')
    r.locator('[data-tab="designer"]').click()
    r.locator('#cdbReason').fill('Synthetic browser review of tested metadata')
    r.locator('#cdbApproveCheck').check()
    r.locator('#cdbApprove').click()
    r.wait_for_function("document.querySelector('#cdbApprovalState').textContent.includes('Explicit approval recorded')")
    check(r.locator('#cdbCommit').is_enabled(),'Explicit version-bound approval enables commit generation')
    with r.expect_download() as event: r.locator('#cdbCommit').click()
    check('@CommitChanges bit=1' in Path(event.value.path()).read_text(),'Approved commit SQL downloads through reviewer workflow')
    r.wait_for_function("document.querySelector('#centralDb').getAttribute('aria-busy')==='false'")
    state3 = r.request.get(BASE + '/modules/centraldb/api?action=state').json()
    commit_export = next(e for e in state3['exports'] if int(e['draft_id'] or 0)==int(draft_id) and e['mode']=='commit')
    check(commit_export['status']=='generated','Commit download still has no confirmed execution')
    check(r.locator('#cdbRollback').is_disabled(),'Outstanding commit prevents another test export in the UI')
    import_xml(r,commit_export,execution_xml(commit_export,saved,'COMMITTED'))
    check('committed' in r.locator('#cdbMessage').inner_text(),'Only matching imported commit result confirms registration')
    r.locator('[data-evidence="'+commit_export['export_id']+'"]').click()
    r.wait_for_function("document.querySelector('#cdbEvidenceSummary').textContent.includes('Registration confirmed')")
    check('Report code' in r.locator('#cdbEvidenceSummary').inner_text(),'Execution evidence has a readable outcome and authoritative report code')
    r.locator('[data-tab="inventory"]').click()
    with r.expect_download() as event:
        r.locator('#cdbSnapshotExport').click()
    check('SET TRANSACTION ISOLATION LEVEL SERIALIZABLE' in Path(event.value.path()).read_text(),'Metadata snapshot script is downloadable and read-only')
    r.wait_for_function("document.querySelector('#centralDb').getAttribute('aria-busy')==='false'")
    snap_state = r.request.get(BASE+'/modules/centraldb/api?action=state').json()
    snap_export = next(e for e in snap_state['exports'] if e['mode']=='snapshot')
    import_xml(r,snap_export,snapshot_xml(snap_export))
    r.locator('[data-tab="inventory"]').click()
    check('RPT-2026-601' in r.locator('#cdbInventory').inner_text(),'Imported snapshot populates report inventory')
    check(not r.evaluate('window.fixtureXss') and r.locator('#cdbInventory img').count()==0,'Imported metadata renders as text, preventing XSS')
    r.locator('[data-tab="sources"]').click()
    r.locator('#cdbLineageReport').select_option('RPT-2026-601')
    check('SYNTHETIC_INPUT' in r.locator('#cdbLineage').inner_text(),'Source dependency lineage is visible from imported metadata')
    if os.environ.get('CDB_TEST_OUTPUT'):
        out=Path(os.environ['CDB_TEST_OUTPUT']);out.mkdir(parents=True,exist_ok=True)
        r.screenshot(path=str(out/'centraldb-lineage.png'),full_page=True)
        p.evaluate('window.scrollTo(0,0)')
        p.screenshot(path=str(out/'centraldb-designer-mobile.png'),full_page=True)
        p.set_viewport_size({'width':1440,'height':1000})
        p.evaluate('window.scrollTo(0,0)')
        p.screenshot(path=str(out/'centraldb-review-desktop.png'),full_page=True)
        p.evaluate("document.documentElement.dataset.theme='dark'")
        p.screenshot(path=str(out/'centraldb-review-dark.png'),full_page=True)
    dc, d = login(browser,'denied')
    check(d.request.get(BASE+'/modules/centraldb/api?action=state').status==403,'Roles without module access are rejected')
    check(not errors,'No browser JavaScript errors: '+json.dumps(errors))
    browser.close()
print(str(len(checks)) + ' assertions passed')
