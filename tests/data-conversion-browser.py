"""Run against a disposable Data Conversion fixture with the synthetic analyst account."""
import io
import os
import tempfile
import zipfile
from pathlib import Path
from playwright.sync_api import sync_playwright, expect

BASE = os.environ.get('DATA_CONVERSION_TEST_BASE', '').rstrip('/')
if not BASE:
    raise SystemExit('Set DATA_CONVERSION_TEST_BASE to a disposable fixture URL.')
checks = []
errors = []

def check(value, label):
    assert value, label
    checks.append(label)
    print('PASS ' + label, flush=True)

def workbook():
    data = io.BytesIO()
    with zipfile.ZipFile(data, 'w') as z:
        z.writestr('[Content_Types].xml', '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="xml" ContentType="application/xml"/></Types>')
        z.writestr('xl/workbook.xml', '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Department A" sheetId="1" r:id="rId1"/></sheets></workbook>')
        z.writestr('xl/_rels/workbook.xml.rels', '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/></Relationships>')
        z.writestr('xl/worksheets/sheet1.xml', '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData><row r="1"><c r="A1" t="inlineStr"><is><t>ReportName</t></is></c><c r="B1" t="inlineStr"><is><t>Department</t></is></c></row><row r="2"><c r="A2" t="inlineStr"><is><t>Synthetic browser report</t></is></c><c r="B2" t="inlineStr"><is><t>Testing</t></is></c></row></sheetData></worksheet>')
    return data.getvalue()

with sync_playwright() as pw, tempfile.TemporaryDirectory() as temporary:
    browser = pw.chromium.launch(executable_path=os.environ.get('CHROMIUM_PATH', '/usr/bin/chromium'), args=['--no-sandbox'])
    context = browser.new_context(viewport={'width':1440, 'height':1000}, reduced_motion='reduce')
    page = context.new_page()
    page.on('pageerror', lambda error: errors.append(str(error)))
    page.add_locator_handler(page.locator('#updatesDialog[open]'), lambda: page.locator('#updatesDone').click())
    page.goto(BASE + '/login')
    page.locator('#loginEmployeeId').fill('leaveemployee')
    page.locator('#loginPassword').fill('LeaveFixture123!')
    page.locator('#loginForm').evaluate('(form)=>form.requestSubmit()')
    page.wait_for_url(lambda url: '/login' not in url)
    page.goto(BASE + '/modules/dataconversion/')
    page.wait_for_function('window.ExperienceBoot?.ready')
    expect(page.locator('#conversionValidate')).to_be_enabled()
    check('ReportCode is optional' in page.locator('#conversionReportHelp').inner_text(), 'Upload help explains optional codes')
    template = page.request.get(BASE + '/modules/dataconversion/api.php?action=template')
    check(template.status == 200 and 'ReportCode' not in template.text().splitlines()[0], 'Template needs no ReportCode column')
    page.locator('#conversionSource').set_input_files({'name':'reports.xlsx', 'mimeType':'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'buffer':workbook()})
    page.locator('#conversionValidate').click()
    expect(page.locator('#conversionResult')).to_be_visible()
    expect(page.locator('#conversionDownload')).to_be_enabled()
    check(page.locator('#conversionRows').inner_text() == '1', 'Code-free Excel validates through the authenticated upload')
    check(page.locator('#conversionTableBody').inner_text().count('Assigned in SQL Server') == 2, 'Preview leaves both authoritative identifiers to SQL Server')
    page.locator('#conversionSheet').select_option('Department A')
    expect(page.locator('#conversionDownload')).to_be_enabled()
    check(page.locator('#conversionRows').inner_text() == '1', 'Worksheet selection accepts the same code-free workbook')
    with page.expect_download() as download:
        page.locator('#conversionDownload').click()
    path = Path(temporary) / 'report.sql'
    download.value.save_as(path)
    sql = path.read_text()
    insert = next(line for line in sql.splitlines() if 'INSERT INTO dbo.consol_data' in line)
    check('[ReportCode]' not in insert and '[TableName]' not in insert, 'Downloaded INSERT omits trigger-managed identifiers')
    check('is_instead_of_trigger=1' in sql and 'COMMIT TRANSACTION' in sql, 'Download contains trigger preflight and transaction verification')
    page.locator('#conversionClear').click()
    expect(page.locator('#conversionResult')).to_be_hidden()
    page.locator('#conversionSource').set_input_files({'name':'provided.csv', 'mimeType':'text/csv', 'buffer':b'ReportCode,ReportName\r\nRPT-2026-023,Synthetic provided code\r\n'})
    page.locator('#conversionValidate').click()
    expect(page.locator('#conversionDownload')).to_be_enabled()
    check('RPT-2026-023' in page.locator('#conversionTableBody').inner_text(), 'Existing supplied-code uploads still validate')
    check(not errors, 'No browser JavaScript errors')
    browser.close()
print(str(len(checks)) + ' assertions passed')
