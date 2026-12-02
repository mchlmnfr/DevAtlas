"""Run against an isolated leave fixture, using LWAP_TEST_BASE; never production."""
import os
from playwright.sync_api import sync_playwright
BASE=os.environ.get('LWAP_TEST_BASE','').rstrip('/')
if not BASE:raise SystemExit('Set LWAP_TEST_BASE to the disposable leave fixture URL.')
checks=[];errors=[]
def check(v,label):
    assert v,label
    checks.append(label);print('PASS '+label,flush=True)
with sync_playwright() as pw:
    browser=pw.chromium.launch(executable_path=os.environ.get('CHROMIUM_PATH','/usr/bin/chromium'),args=['--no-sandbox'])
    context=browser.new_context(viewport={'width':1440,'height':1000},reduced_motion='reduce',timezone_id='Asia/Manila')
    p=context.new_page();p.on('pageerror',lambda e:errors.append(str(e)))
    p.add_locator_handler(p.locator('#updatesDialog[open]'),lambda:p.locator('#updatesDone').click())
    p.goto(BASE+'/login');p.locator('#loginEmployeeId').fill('leaveemployee');p.locator('#loginPassword').fill('LeaveFixture123!');p.locator('#loginForm').evaluate('(f)=>f.requestSubmit()');p.wait_for_url(lambda u:'/login' not in u)
    p.goto(BASE+'/modules/leaves/');p.wait_for_function('window.ExperienceBoot?.ready')
    check(p.locator('a[href*="modules/centraldb"]').count()==0,'Central DB is absent from navigation')
    p.locator('#leaveAdd').click();p.locator('#leaveType').select_option('LWAP')
    check(p.locator('#leaveType option:checked').inner_text()=='LWAP — Leave without Pay','Filing selector shows the requested LWAP label')
    csrf=p.locator('meta[name="csrf-token"]').get_attribute('content')
    r=p.request.post(BASE+'/modules/leaves/api.php?action=save_leave',data={'date_from':'2026-12-07','date_to':'2026-12-08','leave_type':'LWAP','leave_period':'WHOLE','status':'Submitted','remarks':'Synthetic LWAP fixture'},headers={'X-CSRF-Token':csrf})
    check(r.status==200,'LWAP submits through the authenticated leave API: '+r.text()[:100])
    row=p.request.get(BASE+'/modules/leaves/api.php?action=get_leave&log_id='+str(r.json()['log_id'])).json()
    check(row['leave_type']=='LWAP' and row['working_days']==2 and row['total_hours']==16,'The API preserves the four-character code and range hours')
    for url in ['/modules/centraldb/','/modules/centraldb/index.php','/modules/centraldb/api','/modules/centraldb/api.php']:
        check(p.request.get(BASE+url).status==404,'Former Central DB endpoint is unavailable: '+url)
    check(not errors,'No browser JavaScript errors')
    browser.close()
print(str(len(checks))+' assertions passed')
