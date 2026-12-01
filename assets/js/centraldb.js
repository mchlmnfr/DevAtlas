/* Offline Central DB designer. All permanent codes come from imported SQL Server evidence. */
(() => {
    'use strict';
    const root = document.getElementById('centralDb');
    if (!root) return;
    const $ = id => document.getElementById(id);
    const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
    const token = () => document.querySelector('meta[name="csrf-token"]')?.content || '';
    const emptyColumn = () => ({name:'',data_type:null,data_length:null,numeric_precision:null,numeric_scale:null,is_nullable:true,column_order:null,transformation_sql:null,sources:[]});
    const emptyTable = () => ({name:'',columns:[emptyColumn()]});
    let state = null, draft = null, dirty = false, busy = false, approvalId = null, excelPreview = null, designerStep = 'report';
    const fields = {smf_code:100,recipient:20000,department:150,group_code:150,frequency:100,schedule:250,fields:20000,source_system:150,remarks:20000};
    const types = ['char','varchar','binary','varbinary','nchar','nvarchar','decimal','numeric','float','time','datetime2','datetimeoffset','bit','tinyint','smallint','int','bigint','money','smallmoney','real','date','datetime','smalldatetime','uniqueidentifier','xml'];
    const labels = {smf_code:'SMF code',recipient:'Recipient',department:'Department',group_code:'Group code',frequency:'Frequency',schedule:'Schedule',fields:'Fields',source_system:'Source system',remarks:'Remarks'};
    $('cdbMasterFields').innerHTML = Object.entries(fields).map(([key,max]) => `<label>${labels[key]}<input data-master="${key}" maxlength="${max}"></label>`).join('');
    function message(text, error = false) { $('cdbMessage').textContent = text; $('cdbMessage').dataset.error = String(error); }
    async function api(action, body, params = {}, download = false) {
        const query = new URLSearchParams({action,...params});
        const res = await fetch(root.dataset.api + '?' + query, {method:body ? 'POST':'GET',credentials:'same-origin',cache:'no-store',headers:body ? {'X-CSRF-Token':token(),...(body instanceof FormData ? {}:{'Content-Type':'application/json'})}:{},body:body ? (body instanceof FormData ? body:JSON.stringify(body)):undefined});
        if (download && res.ok && !(res.headers.get('content-type') || '').includes('json')) return res;
        if (!(res.headers.get('content-type') || '').includes('json')) throw new Error('Request failed. Check your session, PHP upload limits, and the Central DB migration.');
        const result = await res.json();
        if (!res.ok || result.error) throw new Error(result.error || 'Central DB request failed.');
        return result;
    }
    async function run(work) {
        if (busy) return;
        busy = true; root.setAttribute('aria-busy','true'); controls();
        try { await work(); } catch (e) { message(e.message,true); }
        finally { busy = false; root.setAttribute('aria-busy','false'); controls(); }
    }
    function tab(name) {
        root.querySelectorAll('[data-panel]').forEach(el => el.hidden = el.dataset.panel !== name);
        root.querySelectorAll('[data-tab]').forEach(el => {el.classList.toggle('active',el.dataset.tab === name); el.setAttribute('aria-current',el.dataset.tab === name ? 'page':'false');});
    }
    root.querySelectorAll('[data-tab]').forEach(b => b.addEventListener('click',() => tab(b.dataset.tab)));
    const snapshot = () => state?.snapshot?.payload?.data || {};
    function typeLabel(c) {
        if(!c.data_type) return 'Type not configured';
        const t=c.data_type;
        if(['char','varchar','nchar','nvarchar','binary','varbinary'].includes(t)) return `${t}(${c.data_length===-1?'MAX':c.data_length ?? '?'})`;
        if(['decimal','numeric'].includes(t)) return `${t}(${c.numeric_precision ?? '?'}, ${c.numeric_scale ?? '?'})`;
        if(t==='float') return `${t}(${c.numeric_precision ?? '?'})`;
        if(['time','datetime2','datetimeoffset'].includes(t)) return `${t}(${c.numeric_scale ?? '?'})`;
        return t;
    }
    function setStep(step) {
        designerStep=step;
        $('cdbReportSection').hidden=step!=='report';
        $('cdbDefinitionSection').hidden=step!=='definitions';
        $('cdbEditorCard').hidden=step==='review';
        $('cdbReviewPreview').hidden=step!=='review';
        $('cdbContinue').hidden=step!=='report';
        $('cdbReviewDraft').hidden=step!=='definitions';
        $('cdbExcel').hidden=step!=='report' || $('cdbMasterMode').value!=='existing';
        root.querySelectorAll('.cdb-progress [data-step]').forEach(b=>{b.classList.toggle('active',b.dataset.step===step);b.setAttribute('aria-current',b.dataset.step===step?'step':'false');});
        if(step==='review') renderReview();
    }
    function renderReview() {
        const d=collect();const name=d.report.existing_report_code || d.report.report_name || 'No report selected';
        $('cdbReviewContent').innerHTML=`<div class="cdb-review-master"><span class="cdb-eyebrow">SELECTED REPORT</span><strong>${esc(name)}</strong><small>${d.report.existing_report_code?'Existence is checked against consol_data when SQL runs in SSMS.':'A new master is created only when approved commit SQL is executed.'}</small></div>${d.tables.map(t=>`<details open><summary>${esc(t.name || 'Unnamed table')} <span class="cdb-tag">${t.columns.length} columns</span></summary>${t.columns.map(c=>`<div class="cdb-lineage"><strong>${esc(c.name || 'Unnamed column')}</strong><span class="cdb-tag">${esc(typeLabel(c))}</span><span class="cdb-tag">${c.is_nullable?'Nullable':'Required'}</span>${c.transformation_sql?`<p class="hint">Expression: <code>${esc(c.transformation_sql)}</code></p>`:''}${c.sources.map(s=>`<p><span class="cdb-branch" aria-hidden="true"></span>${esc([s.server,s.database,s.schema,s.table,s.column].filter(Boolean).join(' / '))}</p>`).join('') || '<p class="hint">No source dependencies</p>'}</div>`).join('')}</details>`).join('')}`;
    }
    function workflow() {
        const tables=[...$('cdbTables').querySelectorAll('[data-table]')];
        $('cdbDefinitionCounts').innerHTML=[[tables.length,'Tables'],[$('cdbTables').querySelectorAll('[data-column]').length,'Columns'],[$('cdbTables').querySelectorAll('[data-source]').length,'Dependencies']].map(([n,label])=>`<div><strong>${n}</strong><small>${label}</small></div>`).join('');
        $('cdbTables').querySelectorAll('[data-column]').forEach(c=>{
            const count=c.querySelectorAll('[data-source]').length;
            c.querySelector('.cdb-col-meta').textContent=(c.querySelector('[data-field="data_type"]').value || 'Type not configured')+' · '+count+' source dependencies';
            c.querySelector('[data-dependencies-title]').textContent='Source dependencies · '+count;
        });
        $('cdbSaveState').textContent=dirty?'Unsaved changes':draft?.draft_id?'Version '+draft.version:'New draft';
        const exports=(state?.exports || []).filter(e=>Number(e.draft_id)===Number(draft?.draft_id) && Number(e.draft_version)===Number(draft?.version));
        const commit=exports.find(e=>e.mode==='commit');
        const test=exports.find(e=>e.mode==='rollback' && e.synchronize===$('cdbSync').checked);
        let title='Start with your report',detail='Enter a ReportCode, then add your tables and columns.',action='Continue setup',target='report',id='';
        if(dirty){title='Changes need saving';detail='Review your definitions and save this version before exporting SQL.';action='Review changes';target='review';}
        else if(commit?.status==='committed'){title='Registration confirmed';detail='Matching commit evidence was imported. Refresh the metadata snapshot to update the report library.';action='Open report library';target='inventory';}
        else if(commit?.status==='generated'){title='Waiting for the commit result';detail='Run the downloaded commit SQL once in SSMS, then import its final XML result.';action='Import commit result';target='history';id=commit.export_id;}
        else if(test?.status==='test_passed'){title=approvalId?'Approved for commit':'Rollback test passed';detail=approvalId?'Generate the approved commit SQL, run it once in SSMS, then import the result.':'A reviewer can now approve commit generation for this version and synchronization option.';action='Review commit approval';target='review';}
        else if(test?.status==='generated'){title='Waiting for the test result';detail='Run the rollback SQL in SSMS. Open its final DevAtlasResult XML cell and save it as an XML file.';action='Import rollback result';target='history';id=test.export_id;}
        else if(test?.status==='failed' || commit?.status==='failed'){title='Execution needs attention';detail='Review the imported failure before correcting the draft or generating another test.';action='View execution history';target='history';}
        else if(draft?.draft_id){title='Ready for a rollback test';detail='Review the saved definitions and generate rollback SQL for SSMS.';action='Review & export';target='review';}
        $('cdbWorkflow').innerHTML=`<strong>${esc(title)}</strong><p>${esc(detail)}</p><button type="button" class="btn btn-sm" data-next="${target}" data-result-export="${id}">${action}</button>`;
    }
    function openResults(exportId='') {
        tab('history');
        const related=(state?.exports || []).filter(e=>Number(e.draft_id)===Number(draft?.draft_id) && Number(e.draft_version)===Number(draft?.version) && e.mode!=='snapshot');
        const chosen=exportId || related.find(e=>e.mode==='commit')?.export_id || related[0]?.export_id;
        if(chosen) $('cdbImportExport').value=chosen;
    }
    function controls() {
        const caps = state?.capabilities || {};
        const commitLocked=!!draft?.draft_id && (state?.exports || []).some(e=>Number(e.draft_id)===Number(draft.draft_id) && e.mode==='commit' && ['generated','committed'].includes(e.status));
        const canSave = (draft?.draft_id ? caps.edit && (Number(draft.owner_id)===state?.actor || state?.administrator):caps.create) && !commitLocked;
        $('cdbNew').disabled = !caps.create || busy; $('cdbStartExcel').disabled = !caps.create || busy;
        const document=collect();
        const reportReady=document.report.existing_report_code ? /^RPT-[0-9]{4}-[0-9]{3}$/.test(document.report.existing_report_code) : !!document.report.report_name?.trim();
        $('cdbSave').disabled = !canSave || busy || !reportReady || !document.tables.length || document.tables.some(t=>!t.name || t.columns.some(c=>!c.name));
        $('cdbAddTable').disabled = !canSave || busy;
        $('cdbRollback').disabled = !caps.export || !draft?.draft_id || dirty || busy || commitLocked;
        $('cdbCommit').disabled = !caps.export || !draft?.draft_id || dirty || !approvalId || busy || commitLocked;
        $('cdbApproval').hidden = !caps.review;
        $('cdbApprove').disabled = !caps.review || !draft?.draft_id || dirty || busy || commitLocked;
        $('cdbSnapshotExport').disabled = !caps.export || !caps.review || busy;
        $('cdbImportSubmit').disabled = !caps.review || busy;
        $('cdbExcelPreview').disabled = !canSave || busy;
        $('cdbExcelApply').disabled = !canSave || busy || !excelPreview?.valid || !$('cdbExcelConfirm').checked || $('cdbExisting').value !== excelPreview?.report_code;
        $('cdbDesigner').querySelectorAll('fieldset').forEach(f => f.disabled = !canSave || busy);
        workflow();
        root.querySelectorAll('.cdb-progress button,[data-next],[data-refresh-state],#cdbContinue,#cdbReviewDraft,#cdbValidate').forEach(b=>b.disabled=busy);
        $('cdbExcelFile').disabled=busy || !canSave;
        $('cdbExcelConfirm').disabled=busy || !canSave;
    }
    function changed() { dirty = true; approvalId = null; $('cdbApprovalState').textContent = 'Save your changes, rerun the rollback test, then request fresh approval.'; controls(); }
    $('cdbDesigner').addEventListener('input',e=>{if(!e.target.closest('#cdbExcel'))changed();});
    $('cdbDesigner').addEventListener('change',e=>{if(!e.target.closest('#cdbExcel'))changed();});
    $('cdbDesigner').addEventListener('submit',e => e.preventDefault());
    $('cdbSync').addEventListener('change',() => {approvalId=null; $('cdbApproveCheck').checked=false; $('cdbApprovalState').textContent='Approval must match the selected synchronization option.'; controls();});
    function masterMode() {
        const existing = $('cdbMasterMode').value === 'existing';
        $('cdbExcel').hidden = designerStep!=='report' || !existing; $('cdbLookup').hidden = !existing;
        $('cdbNameLabel').hidden = existing; $('cdbExistingLabel').hidden = !existing; $('cdbMasterDetails').hidden = existing; $('cdbName').required = !existing;
    }
    $('cdbMasterMode').addEventListener('change',masterMode);
    function input(key,label,value='',type='text',extra='') { return `<label>${label}<input data-field="${key}" type="${type}" value="${esc(value)}" ${extra}></label>`; }
    function tableMarkup(t,index) {
        return `<section class="cdb-table" data-table><div class="cdb-table-head">${input('name','Logical table name',t.name,'text','maxlength="128"')}<button type="button" class="btn btn-sm" data-command="remove-table">Remove table</button></div>
        <details><summary>Stored SQL metadata (optional)</summary><div class="cdb-fields">${['from_sql','join_sql','where_sql','group_by_sql','having_sql'].map(k=>`<label>${esc(k.replaceAll('_',' '))}<textarea data-field="${k}" rows="2" maxlength="20000">${esc(t[k])}</textarea></label>`).join('')}</div></details>
        <div data-columns>${(t.columns || []).map(columnMarkup).join('')}</div><button type="button" class="btn btn-sm" data-command="add-column">+ Add target column</button><span class="hint"> Logical table ${index+1}</span></section>`;
    }
    function columnMarkup(c,index) {
        return `<details class="cdb-column" data-column ${index===0 || !c.name?'open':''}><summary><span data-column-label>${esc(c.name || 'New target column')}</span> <span class="cdb-col-meta">${esc(c.data_type || 'Type not configured')} · ${(c.sources || []).length} source dependencies</span></summary><div class="cdb-fields">${input('name','Target column name',c.name,'text','maxlength="128"')}${input('column_order','Column order',c.column_order ?? '', 'number','min="1" max="2147483647" step="1"')}</div>
        <div class="cdb-type-fields"><label>Data type<select data-field="data_type"><option value="">Not configured</option>${types.map(v=>`<option ${c.data_type===v?'selected':''}>${v}</option>`).join('')}</select></label>${input('data_length','Length / -1 MAX',c.data_length ?? '', 'number','min="-1" max="8000" step="1"')}${input('numeric_precision','Precision',c.numeric_precision ?? '', 'number','min="1" max="53" step="1"')}${input('numeric_scale','Scale',c.numeric_scale ?? '', 'number','min="0" max="38" step="1"')}<label class="cdb-check"><input type="checkbox" data-field="is_nullable" ${c.is_nullable!==false?'checked':''}>Nullable</label></div>
        <p class="hint">Leave inapplicable parameters empty. NVARCHAR length is UTF-16 byte-pairs; VARCHAR length is bytes. Decimal: precision 1–38, scale 0–precision. Time types: scale 0–7.</p><label>Transformation expression (inert metadata)<textarea data-field="transformation_sql" rows="2" maxlength="20000">${esc(c.transformation_sql)}</textarea></label>
        <details><summary data-dependencies-title>Source dependencies · ${(c.sources || []).length}</summary><div data-sources>${(c.sources || []).map(sourceMarkup).join('')}</div><button type="button" class="btn btn-sm" data-command="add-source">+ Map source column</button></details><button type="button" class="btn btn-sm" data-command="remove-column">Remove target column</button></details>`;
    }
    function sourceMarkup(s = {}) {
        return `<div class="cdb-source" data-source><div class="cdb-fields">${input('server','Server (optional)',s.server,'text','maxlength="128"')}${input('database','Database (optional)',s.database,'text','maxlength="128"')}${input('schema','Schema',s.schema,'text','maxlength="128"')}${input('table','Source table',s.table,'text','maxlength="128"')}${input('column','Source column',s.column,'text','maxlength="128"')}${input('remarks','Mapping remarks (optional)',s.remarks,'text','maxlength="20000"')}</div><button type="button" class="btn btn-sm" data-command="remove-source">Remove dependency</button></div>`;
    }
    function collect() {
        const val = (el,key) => el.querySelector(`[data-field="${key}"]`)?.value || null;
        const report = {existing_report_code:null,report_name:null};
        if ($('cdbMasterMode').value === 'existing') report.existing_report_code = $('cdbExisting').value || null;
        else {report.report_name = $('cdbName').value; root.querySelectorAll('[data-master]').forEach(el=>report[el.dataset.master]=el.value || null);}
        const tables = [...$('cdbTables').querySelectorAll('[data-table]')].map(el => {
            const t = {};
            ['name','from_sql','join_sql','where_sql','group_by_sql','having_sql'].forEach(k=>t[k]=val(el,k));
            t.columns = [...el.querySelectorAll('[data-column]')].map(col => {
                const c = {};
                ['name','data_type','transformation_sql'].forEach(k=>c[k]=val(col,k));
                ['data_length','numeric_precision','numeric_scale','column_order'].forEach(k=>c[k]=val(col,k)===null ? null:Number(val(col,k)));
                c.is_nullable = col.querySelector('[data-field="is_nullable"]').checked;
                c.sources = [...col.querySelectorAll('[data-source]')].map(src=>Object.fromEntries(['server','database','schema','table','column','remarks'].map(k=>[k,val(src,k)])));
                return c;
            }); return t;
        }); return {report,tables};
    }
    $('cdbTables').addEventListener('click',e => {
        const b = e.target.closest('[data-command]'); if (!b || busy) return;
        const t = b.closest('[data-table]'), c = b.closest('[data-column]');
        const command = b.dataset.command;
        if (command === 'remove-table') t.remove();
        if (command === 'add-column') t.querySelector('[data-columns]').insertAdjacentHTML('beforeend',columnMarkup(emptyColumn(),t.querySelectorAll('[data-column]').length));
        if (command === 'remove-column') c.remove();
        if (command === 'add-source') c.querySelector('[data-sources]').insertAdjacentHTML('beforeend',sourceMarkup());
        if (command === 'remove-source') b.closest('[data-source]').remove();
        changed();
    });
    $('cdbTables').addEventListener('input',e => {if (e.target.dataset.field==='name') {const col=e.target.closest('[data-column]'); if (col) col.querySelector('[data-column-label]').textContent=e.target.value || 'New target column';}});
    $('cdbAddTable').addEventListener('click',() => { $('cdbTables').insertAdjacentHTML('beforeend',tableMarkup(emptyTable(),$('cdbTables').children.length)); changed(); });
    function renderDraft(r) {
        excelPreview=null; $('cdbExcelResult').textContent=''; $('cdbExcelConfirm').checked=false; $('cdbExcelFile').value='';
        $('cdbLookupStatus').textContent='SSMS checks the actual consol_data table before registration.';
        draft=r; dirty=false; approvalId=null; $('cdbApproveCheck').checked=false; $('cdbReason').value=''; $('cdbApprovalState').textContent='';
        const d=r?.document || {report:{},tables:[emptyTable()]};
        $('cdbDraftTitle').textContent = r?.draft_id ? `Draft #${r.draft_id} · ${r.title}`:'New report draft';
        $('cdbVersionLabel').textContent = r?.draft_id ? `Saved version ${r.version} · Draft #${r.draft_id}`:'Unsaved · no SQL Server identifier allocated';
        $('cdbMasterMode').value = !r || d.report.existing_report_code ? 'existing':'new'; $('cdbName').value=d.report.report_name || '';
        $('cdbExisting').value=d.report.existing_report_code || '';
        root.querySelectorAll('[data-master]').forEach(el=>el.value=d.report[el.dataset.master] || '');
        $('cdbTables').innerHTML=d.tables.map(tableMarkup).join(''); masterMode(); setStep(r?'definitions':'report');
        $('cdbVersions').innerHTML = r?.versions?.length ? `<div class="cdb-versions">${r.versions.map(v=>`<button type="button" class="btn btn-sm" data-version="${v.version}">Version ${v.version} · ${esc(v.saved_at.slice(0,10))}</button>`).join('')}</div>`:'Save a draft to start its history.';
        $('cdbVersionPreview').hidden=true;
        const approval = r?.approvals?.find(a=>Number(a.draft_version)===Number(r.version) && a.document_hash===r.document_hash && a.synchronize===$('cdbSync').checked && !a.consumed_at);
        if (approval) {approvalId=approval.approval_id; $('cdbApprovalState').textContent='An unused approval is recorded for this version and synchronization option.';}
        controls();
    }
    async function load() { state=await api('state'); renderState(); controls(); }
    function renderState() {
        const data=snapshot();
        $('cdbStats').innerHTML = [[state.drafts.length,'Local drafts'],[(data.reports || []).length,'Imported master reports'],[state.exports.filter(e=>e.status==='generated' && e.mode!=='snapshot').length,'Unconfirmed executions'],[state.exports.filter(e=>e.status==='committed').length,'Confirmed commits (recent history)']].map(([n,label])=>`<div class="cdb-stat"><strong>${n}</strong><small>${label}</small></div>`).join('');
        $('cdbDrafts').innerHTML = state.drafts.length ? state.drafts.map(d=>`<div class="cdb-draft-row"><div><strong>${esc(d.title)}</strong><small>Local #${d.draft_id} · version ${d.version} · ${esc(d.updated_at)}</small></div><button type="button" class="btn btn-sm" data-draft="${d.draft_id}">Open</button></div>`).join(''):'<p class="cdb-empty">No drafts yet. Start with your approved report definitions.</p>';
        $('cdbKnownMasters').innerHTML='<option value="">Choose an imported master</option>'+(data.reports || []).map(r=>`<option value="${esc(r.code)}">${esc(r.code)} · ${esc(r.name)}</option>`).join('');
        $('cdbSnapshotDate').textContent = state.snapshot ? `Snapshot imported ${state.snapshot.imported_at} · ${state.snapshot.payload.header.server}`:'No metadata snapshot imported.';
        inventory(); sources();
        $('cdbImportExport').innerHTML='<option value="">Select an export</option>'+state.exports.map(e=>`<option value="${esc(e.export_id)}">${e.mode} · ${e.draft_id ? '#'+e.draft_id+' v'+e.draft_version:'metadata snapshot'} · ${e.export_id.slice(0,8)} · ${e.status}</option>`).join('');
        $('cdbHistory').innerHTML=state.exports.length ? `<table><thead><tr><th>Export / draft</th><th>Mode</th><th>Status</th><th>Created / imported</th><th>Actions</th></tr></thead><tbody>${state.exports.map(e=>`<tr><td>${esc(e.export_id)}<small>${e.draft_id ? 'Local #'+e.draft_id+' · version '+e.draft_version:'Metadata discovery'}</small><small>Hash ${esc(e.document_hash.slice(0,12))}</small></td><td>${esc(e.mode)}${e.synchronize?'<small>Physical synchronization</small>':''}</td><td><span class="cdb-badge" data-status="${esc(e.status)}">${esc({generated:'Generated · unconfirmed',test_passed:'Rollback test passed',committed:'Commit confirmed',failed:'Execution failed',snapshot_imported:'Snapshot imported'}[e.status])}</span></td><td>${esc(e.created_at)}<small>${e.imported_at ? 'Imported '+esc(e.imported_at):'No execution evidence'}</small></td><td><div class="cdb-actions">${state.capabilities.export?`<button type="button" class="btn btn-sm" data-download="${e.export_id}">Download SQL</button>`:''}${e.imported_at?`<button type="button" class="btn btn-sm" data-evidence="${e.export_id}">Evidence</button>`:''}</div></td></tr>`).join('')}</tbody></table>`:'<p class="cdb-empty">No SQL exports. Scripts are never executed by DevAtlas.</p>';
    }
    function inventory() {
        const q=$('cdbInventorySearch').value.toLowerCase(); const rows=(snapshot().reports || []).filter(r=>(r.code+' '+r.name).toLowerCase().includes(q));
        $('cdbInventory').innerHTML=rows.length ? `<p class="hint">${rows.length} matching reports · showing up to 200.</p><table><thead><tr><th>Authoritative code</th><th>Master report</th><th>Physical destination</th><th>Logical definitions</th></tr></thead><tbody>${rows.slice(0,200).map(r=>`<tr><td>${esc(r.code)}</td><td>${esc(r.name)}<small>${esc(r.department)}</small></td><td>dbo.${esc(r.physical)}</td><td>${(snapshot().tables || []).filter(t=>t.report_code===r.code).length}</td></tr>`).join('')}</tbody></table>`:'<p class="cdb-empty">No imported reports match. Generate a metadata export script, execute it in SSMS, then import the XML.</p>';
    }
    $('cdbInventorySearch').addEventListener('input',inventory);
    function sources() {
        const d=snapshot();
        $('cdbSources').innerHTML=(d.databases || []).map(db=>`<details><summary>${esc(db.server || '(server unspecified)')} / ${esc(db.database || '(database unspecified)')} / ${esc(db.schema)} <span class="hint">${esc(db.code)}</span></summary>${(d.sources || []).filter(s=>s.database_code===db.code).map(s=>`<div class="cdb-lineage"><strong>${esc(s.name)}</strong> <small>${esc(s.code)}</small><p class="hint">${(d.source_columns || []).filter(c=>c.table_code===s.code).map(c=>esc(c.name)).join(' · ') || 'No registered columns'}</p></div>`).join('')}</details>`).join('') || '<p class="cdb-empty">Import a database metadata snapshot to view source identities and mappings.</p>';
        const selected=$('cdbLineageReport').value;
        $('cdbLineageReport').innerHTML='<option value="">Choose a report</option>'+(d.reports || []).map(r=>`<option value="${esc(r.code)}">${esc(r.code)} · ${esc(r.name)}</option>`).join(''); $('cdbLineageReport').value=selected; lineage();
    }
    function lineage() {
        const d=snapshot(), id=$('cdbLineageReport').value;
        const index=rows=>Object.fromEntries((rows || []).map(r=>[r.code,r])); const cols=index(d.source_columns), tables=index(d.sources), dbs=index(d.databases);
        $('cdbLineage').innerHTML=(d.tables || []).filter(t=>t.report_code===id).map(t=>`<details open><summary>${esc(t.name)} · ${esc(t.code)}</summary>${(d.columns || []).filter(c=>c.table_code===t.code).map(c=>`<div class="cdb-lineage"><strong>${esc(c.name)}</strong> <span class="hint">${esc(c.data_type || 'Type not configured')} · ${esc(c.code)}</span>${(d.mappings || []).filter(m=>m.rcc===c.code).map(m=>{const src=cols[m.scc],st=tables[src?.table_code],db=dbs[st?.database_code];return `<p><span class="cdb-branch" aria-hidden="true"></span>${esc(db?.server || '(unspecified)')} / ${esc(db?.database || '(unspecified)')} / ${esc(db?.schema)}.${esc(st?.name)}.${esc(src?.name)}</p>`;}).join('') || '<p class="hint">No source dependencies registered.</p>'}</div>`).join('')}</details>`).join('') || '<p class="cdb-empty">Select a report with imported logical definitions.</p>';
    }
    $('cdbLineageReport').addEventListener('change',lineage);
    function savedOptions() { if (!draft?.draft_id || dirty) throw new Error('Save your current draft before exporting or approving it.'); return {draft_id:Number(draft.draft_id),version:Number(draft.version),synchronize:$('cdbSync').checked}; }
    async function download(id) {
        const response=await api('download',{export_id:id},{},true); const blob=await response.blob(); const href=URL.createObjectURL(blob); const a=document.createElement('a'); a.href=href; a.download=`centraldb-${id}.sql`; a.click(); setTimeout(()=>URL.revokeObjectURL(href),10000);
    }
    $('cdbExisting').addEventListener('input',()=>{ $('cdbExisting').value=$('cdbExisting').value.toUpperCase(); $('cdbLookupStatus').textContent='Not verified live. Generate SQL to check the actual master table in SSMS.'; controls(); });
    $('cdbLookup').addEventListener('click',()=>run(async()=>{const r=await api('lookup_report',null,{report_code:$('cdbExisting').value}); $('cdbLookupStatus').textContent=(r.name ? r.name+' · ':'')+r.message;}));
    $('cdbExcelConfirm').addEventListener('change',controls);
    $('cdbExcelPreview').addEventListener('click',()=>run(async()=>{
        excelPreview=null; $('cdbExcelResult').textContent='Reading and validating workbook…'; $('cdbExcelConfirm').checked=false;
        const file=$('cdbExcelFile').files[0]; if (!file || file.size>5242880) throw new Error('Choose an .xlsx workbook up to 5 MB.');
        const body=new FormData();body.set('workbook',file);body.set('report_code',$('cdbExisting').value);
        const r=await api('preview_excel',body);excelPreview=r.preview;
        const c=excelPreview.counts;
        $('cdbExcelResult').innerHTML=`<p><strong>${excelPreview.valid?'Ready for review':'Corrections required'}</strong> · ${c.tables} logical tables · ${c.columns} target columns · ${c.mappings} mappings</p><ul>${excelPreview.issues.map(i=>`<li>${esc(i.severity)}${i.row?' · row '+i.row:''}: ${esc(i.message)}</li>`).join('')}</ul>`;
        message(excelPreview.notice);
    }));
    $('cdbExcelApply').addEventListener('click',()=>{
        if (!excelPreview?.valid || !$('cdbExcelConfirm').checked || excelPreview.report_code!==$('cdbExisting').value) return;
        $('cdbTables').innerHTML=excelPreview.document.tables.map(tableMarkup).join('');excelPreview=null;$('cdbExcelConfirm').checked=false;changed();setStep('definitions'); message('Reviewed definitions applied to unsaved forms. Edit as needed, then save a draft.');
    });
    function startDraft(excel=false) {
        if (dirty && !confirm('Discard unsaved draft changes?')) return;
        renderDraft(null); tab('designer');
        $('cdbExcel').open=excel;
        $('cdbExisting').focus();
        message(excel?'Enter your ReportCode, then preview the workbook.':'Enter your ReportCode to start the guided setup.');
    }
    $('cdbNew').addEventListener('click',()=>startDraft());
    $('cdbStartExcel').addEventListener('click',()=>startDraft(true));
    $('cdbContinue').addEventListener('click',()=>{
        if($('cdbMasterMode').value==='existing' && !/^RPT-[0-9]{4}-[0-9]{3}$/.test($('cdbExisting').value)) {message('Enter a ReportCode in RPT-YYYY-NNN format.',true);$('cdbExisting').focus();return;}
        if($('cdbMasterMode').value==='new' && !$('cdbName').value.trim()) {message('Enter the new report name.',true);$('cdbName').focus();return;}
        setStep('definitions');message('Add your output columns and source dependencies.');
    });
    $('cdbReviewDraft').addEventListener('click',()=>run(async()=>{await api('validate_report',{document:collect()});setStep('review');message('Definitions validated locally. Review and save this version.');}));
    $('cdbValidate').addEventListener('click',()=>run(async()=>{const r=await api('validate_report',{document:collect()}); message(r.notice);}));
    $('cdbSave').addEventListener('click',()=>run(async()=>{const r=await api('save_draft',{draft_id:Number(draft?.draft_id || 0),version:Number(draft?.version || 0),document:collect()}); await load(); const full=await api('get_draft',null,{draft_id:r.draft.draft_id}); renderDraft(full.draft); setStep('review'); message(`Draft #${r.draft.draft_id}, version ${r.draft.version} saved in PostgreSQL.`);}));
    $('cdbRollback').addEventListener('click',()=>run(async()=>{const r=await api('generate_sql',{...savedOptions(),mode:'rollback',request_id:crypto.randomUUID()}); await load(); await download(r.export.export_id); message('Rollback SQL generated. Execute in SSMS and import the final XML result; registration remains unconfirmed.');}));
    $('cdbApprove').addEventListener('click',()=>run(async()=>{if (!$('cdbApproveCheck').checked) throw new Error('Select the explicit commit approval checkbox.'); const r=await api('approve_commit',{...savedOptions(),reason:$('cdbReason').value,confirmation:'APPROVE COMMIT'}); approvalId=r.approval_id; $('cdbApprovalState').textContent='Explicit approval recorded for this version and synchronization option. No commit SQL has been generated yet.'; message('Approval recorded. Commit generation is now available.');}));
    $('cdbCommit').addEventListener('click',()=>run(async()=>{const r=await api('generate_sql',{...savedOptions(),mode:'commit',approval_id:approvalId,request_id:crypto.randomUUID()}); approvalId=null; await load(); await download(r.export.export_id); message('Approved commit SQL generated. Run once; then import its XML result. Downloading does not confirm registration.');}));
    $('cdbSnapshotExport').addEventListener('click',()=>run(async()=>{const r=await api('export_snapshot',{request_id:crypto.randomUUID()}); await load(); await download(r.export.export_id); tab('history'); $('cdbImportExport').value=r.export.export_id; message('Read-only metadata export SQL generated. Run in SSMS and save the final XML result.');}));
    $('cdbRefresh').addEventListener('click',()=>run(async()=>{await load(); message('Workspace refreshed. This does not refresh SQL Server metadata.');}));
    root.addEventListener('click',e => {
        const b=e.target.closest('button'); if (!b) return;
        if(b.hasAttribute('data-refresh-state')) run(async()=>{await load();message('Workflow status refreshed. Your form entries are preserved.');});
        if(b.dataset.step) setStep(b.dataset.step);
        if(b.hasAttribute('data-workflow-results')) openResults();
        if(b.dataset.next) {
            if(['report','definitions','review'].includes(b.dataset.next)) {tab('designer');setStep(b.dataset.next);if(b.dataset.next==='review' && state?.capabilities?.review && !dirty)$('cdbApproval').open=true;}
            else if(b.dataset.next==='history') openResults(b.dataset.resultExport);
            else tab(b.dataset.next);
        }
        if (b.dataset.draft) run(async()=>{if (dirty && !confirm('Discard unsaved draft changes?')) return; const r=await api('get_draft',null,{draft_id:b.dataset.draft}); renderDraft(r.draft); tab('designer'); message('Draft loaded.');});
        if (b.dataset.download) run(()=>download(b.dataset.download));
        if (b.dataset.evidence) run(async()=>{const r=await api('evidence',null,{export_id:b.dataset.evidence}); const h=r.evidence.payload.header, report=r.evidence.payload.data.report;
            const labels={PREVIEW_PASS:'Rollback test passed',COMMITTED:'Registration confirmed',REPORT_NOT_FOUND:'Report not found',FAILED:'Execution failed',SNAPSHOT:'Metadata snapshot imported'};
            $('cdbEvidenceSummary').innerHTML=`<div class="cdb-review-master"><span class="cdb-eyebrow">IMPORTED RESULT</span><strong>${esc(labels[h.status] || h.status)}</strong><p>${esc(h.error_message || (h.mode==='rollback'?'Test changes were rolled back. Prospective codes are not reserved.':'This status comes from the imported administrator execution record.'))}</p>${report?`<p>${h.mode==='rollback'?'Prospective code':'Report code'}: <strong>${esc(report.code)}</strong></p>`:''}<small>${esc(h.server)} · ${esc(h.recorded_at)}</small></div>`;
            $('cdbEvidence').textContent=JSON.stringify(r.evidence,null,2); $('cdbEvidence').hidden=false;$('cdbEvidenceDetails').hidden=false;});
        if (b.dataset.version && draft) run(async()=>{const r=await api('get_version',null,{draft_id:draft.draft_id,version:b.dataset.version}); $('cdbVersionPreview').textContent=JSON.stringify(r.version,null,2); $('cdbVersionPreview').hidden=false;});
    });
    $('cdbImport').addEventListener('submit',e=>{e.preventDefault(); run(async()=>{const file=$('cdbImportFile').files[0]; if (!file || file.size>10485760) throw new Error('Choose a result XML file up to 10 MB.'); const body=new FormData(); body.set('result',file); body.set('export_id',$('cdbImportExport').value); body.set('confirm_snapshot',$('cdbImportConfirm').checked?'1':'0'); const r=await api('import_result',body); await load(); $('cdbImportFile').value=''; $('cdbImportConfirm').checked=false; message(`Imported evidence: ${r.execution_status === 'REPORT_NOT_FOUND' ? 'Report does not exist in consol_data — no registration changes applied' : r.status}${r.historical?' for a historical draft version; current draft remains unconfirmed':''}.`);});});
    window.addEventListener('beforeunload',e=>{if (dirty) {e.preventDefault();e.returnValue='';}});
    renderDraft(null); run(async()=>{await load(); message('Offline workspace ready. SQL Server is never contacted by this module.');});
})();
