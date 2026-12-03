/* Central DB Studio: authenticated offline snapshots and versioned report definitions. */
(() => {
    'use strict';
    const root = document.getElementById('studioApp');
    if (!root) return;
    const $ = id => document.getElementById(id);
    const can = action => root.dataset['can' + action[0].toUpperCase() + action.slice(1)] === '1';
    const fields = ['ReportTable', 'ReportColumn', 'SourceSchema', 'SourceTable', 'SourceColumn'];
    const labels = ['Report table', 'Report column', 'Source schema', 'Source table', 'Source column'];
    let state = null, environment = '', pendingSnapshot = null, selectedReport = null;
    let draft = null, rows = [blank()], stagedRows = null, dirty = false, busy = false, editorPage = 0, reviewPage = 0;
    let inventoryPages = { reports: 1, sources: 1 };
    const text = value => value == null ? '—' : String(value).replace(/\u0000/g, '\\u0000');
    const date = value => value ? new Date(value).toLocaleString() : '—';
    function age(value) { const minutes = Math.floor((Date.now() - new Date(value).getTime()) / 60000); return minutes < 0 ? 'capture clock ahead' : minutes < 60 ? `${minutes} minutes old` : minutes < 1440 ? `${Math.floor(minutes / 60)} hours old` : `${Math.floor(minutes / 1440)} days old`; }
    function blank() { return Object.fromEntries(fields.map(field => [field, ''])); }
    function el(tag, value, className) { const n = document.createElement(tag); if (value != null) n.textContent = text(value); if (className) n.className = className; return n; }
    function button(label, action, disabled = false) { const b = el('button', label, 'btn'); b.type = 'button'; b.disabled = disabled; b.addEventListener('click', () => run(action)); return b; }
    function notice(message, success = false) { $('studioMessage').textContent = message; $('studioMessage').hidden = !message; $('studioMessage').dataset.success = String(success); }
    async function request(action, data, query = {}, download = false) {
        const url = new URL(root.dataset.api, location.origin); url.searchParams.set('action', action);
        Object.entries(query).forEach(([key, value]) => { if (value != null) url.searchParams.set(key, String(value)); });
        const response = await fetch(url, { credentials: 'same-origin', method: data ? 'POST' : 'GET',
            headers: data ? { 'X-CSRF-Token': document.querySelector('meta[name="csrf-token"]')?.content || '', ...(data instanceof FormData ? {} : { 'Content-Type': 'application/json' }) } : {},
            body: data ? (data instanceof FormData ? data : JSON.stringify(data)) : undefined });
        const type = response.headers.get('content-type') || '';
        if (download && response.ok && !type.includes('json')) return response.blob();
        if (!type.includes('json')) throw new Error('The server could not process this request. Check your session and PHP upload limits.');
        const result = await response.json(); if (!response.ok || result.error) throw new Error(result.error || 'Operation failed.'); return result;
    }
    async function run(action) {
        if (busy) return;
        busy = true; root.setAttribute('aria-busy', 'true'); $('studioBusy').hidden = false; notice('');
        try { await action(); } catch (error) { notice(error.message); }
        finally { busy = false; root.setAttribute('aria-busy', 'false'); $('studioBusy').hidden = true; }
    }
    function enforcePermissions() {
        ['create', 'review', 'export'].forEach(action => root.querySelectorAll('[data-studio-' + action + ']').forEach(n => {
            if (n.tagName === 'A') { if (!can(action)) n.hidden = true; } else n.disabled = !can(action);
        }));
    }
    async function discard() {
        if (!dirty) return true;
        const dialog = $('studioDiscardDialog'); dialog.returnValue = '';
        return new Promise(resolve => { dialog.addEventListener('close', () => resolve(dialog.returnValue === 'discard'), { once: true }); dialog.showModal(); });
    }
    async function refresh() {
        state = await request('state', null, { environment: environment || null });
        environment = state.environment?.environment_key || '';
        $('studioEnvironment').replaceChildren(...state.environments.map(e => new Option(e.label, e.environment_key)));
        if (!state.environments.length) $('studioEnvironment').add(new Option('Ask an administrator to add an environment', ''));
        $('studioEnvironment').value = environment;
        const active = state.snapshots.find(s => s.id === state.environment?.current_snapshot_id);
        const knownEnvironment = state.environments.find(e => e.environment_key === environment);
        $('studioSnapshotLabel').textContent = active || knownEnvironment?.captured_at
            ? `${knownEnvironment.label} · Snapshot captured ${date(active?.captured_at || knownEnvironment.captured_at)} (${age(active?.captured_at || knownEnvironment.captured_at)}) · Imported metadata, not a live connection`
            : 'No active snapshot. Import and review metadata to begin.';
        const metrics = $('studioOverview'); metrics.replaceChildren();
        [['Recent snapshot imports', state.snapshots.length], ['Recent drafts', state.drafts.length], ['Recent SQL exports', state.exports.length]].forEach(([label, count]) => { const box = el('div', null, 'cdb-metric'); box.append(el('strong', count), el('span', label)); metrics.append(box); });
        $('studioDraftList').replaceChildren(new Option('Choose a draft', ''), ...state.drafts.map(d => new Option(`${d.report_code} · v${d.current_version} · ${date(d.updated_at)}`, d.id)));
        if (draft) $('studioDraftList').value = draft.draft.id;
        renderSnapshotHistory(); renderHistory(); enforcePermissions();
        if (draft) renderReview();
    }
    async function tab(name) {
        root.querySelectorAll('[data-studio-tab]').forEach(n => n.setAttribute('aria-pressed', String(n.dataset.studioTab === name)));
        root.querySelectorAll('.cdb-panel').forEach(n => { n.hidden = n.id !== 'studioPanel-' + name; });
        if (name === 'reports' || name === 'sources') await browse(name);
    }
    root.querySelectorAll('[data-studio-tab]').forEach(n => n.addEventListener('click', () => run(() => tab(n.dataset.studioTab))));
    $('studioEnvironment').addEventListener('change', event => run(async () => {
        const next = event.target.value;
        if (!(await discard())) { event.target.value = environment; return; }
        environment = next; resetDraft(); pendingSnapshot = null; $('studioImportPreview').hidden = true; $('studioActivateForm').hidden = true;
        $('studioExportDetail').hidden = true; inventoryPages = { reports: 1, sources: 1 }; await refresh(); await tab('overview');
    }));
    $('studioEnvironmentForm')?.addEventListener('submit', event => { event.preventDefault(); run(async () => {
        const data = Object.fromEntries(new FormData(event.target)); const result = await request('create_environment', data);
        environment = result.environment_key; await refresh(); notice('Environment added. Import its first snapshot.', true); event.target.reset();
    }); });
    function countsTable(counts) {
        if (typeof counts === 'string') counts = JSON.parse(counts);
        const dl = el('dl', null, 'cdb-keyvalue'); Object.entries(counts).forEach(([key, value]) => dl.append(el('dt', key), el('dd', value))); return dl;
    }
    function snapshotPreview(snapshot) {
        pendingSnapshot = snapshot;
        const box = $('studioImportPreview'); box.replaceChildren(el('h4', 'Validated snapshot'), el('p', `Snapshot ${snapshot.snapshot_uuid} · Captured ${date(snapshot.captured_at)}`), countsTable(snapshot.counts || snapshot.counts_json));
        if (snapshot.preview?.length) box.append(table(['ReportCode', 'Report name'], snapshot.preview.map(r => [r.ReportCode, r.ReportName])));
        box.append(el('p', 'Review the selected environment before activation. This file does not establish the identity of the exporting server.'));
        box.hidden = false; $('studioActivateForm').hidden = false; $('studioActivateConfirm').checked = false; $('studioAllowOlder').checked = false;
    }
    $('studioSnapshotForm').addEventListener('submit', event => { event.preventDefault(); run(async () => {
        if (!environment) throw new Error('Select or add an environment first.');
        const data = new FormData(event.target); data.set('environment', environment);
        const result = await request('import_snapshot', data); await refresh(); snapshotPreview(result);
        notice(result.already_imported ? 'This snapshot is already stored. Review it before activation.' : 'Snapshot validated and stored for review. It is not active yet.', true);
    }); });
    function renderSnapshotHistory() {
        const box = $('studioSnapshotHistory'); box.replaceChildren();
        state.snapshots.forEach(s => {
            const record = el('div', null, 'cdb-record'); record.append(el('strong', s.id === state.environment.current_snapshot_id ? 'Active snapshot' : 'Stored snapshot'), el('p', `Captured ${date(s.captured_at)} · Imported ${date(s.imported_at)}`), el('small', s.snapshot_uuid));
            record.append(button('Review snapshot', async () => { snapshotPreview({ ...s, expected_current_id: state.environment.current_snapshot_id }); })); box.append(record);
        });
    }
    $('studioActivateForm').addEventListener('submit', event => { event.preventDefault(); run(async () => {
        if (!pendingSnapshot) return;
        await request('activate_snapshot', { environment, snapshot_id: pendingSnapshot.id, expected_current_id: pendingSnapshot.expected_current_id, confirm: $('studioActivateConfirm').checked, allow_older: $('studioAllowOlder').checked });
        await refresh(); $('studioActivateForm').hidden = true; notice('Snapshot activated. Existing drafts must be reviewed and saved against it before further exports.', true);
    }); });
    function tag(label, inactive = false) { return el('span', label, 'cdb-tag' + (inactive ? ' cdb-tag-inactive' : '')); }
    function table(headers, records) {
        const wrap = el('div', null, 'cdb-table-wrap'), t = el('table', null, 'cdb-table'), head = el('thead'), tr = el('tr'), body = el('tbody');
        wrap.dataset.expUi = 'true'; // All definition fields remain visible during review; no generic column-hiding controls.
        headers.forEach(label => { const th = el('th', label); th.scope = 'col'; tr.append(th); }); head.append(tr);
        records.forEach(row => { const tr = el('tr'); row.forEach(value => tr.append(el('td', value))); body.append(tr); });
        t.append(head, body); wrap.append(t); return wrap;
    }
    async function browse(kind) {
        const box = $('studioInventory-' + kind); box.replaceChildren();
        if (!state.environment?.current_snapshot_id) { box.append(el('p', 'Import and activate a metadata snapshot first.')); return; }
        const result = await request('browse', null, { environment, kind, search: $('studioSearch-' + kind).value, page: inventoryPages[kind] });
        result.items.forEach(record => {
            const details = el('details'), code = kind === 'reports' ? record.ReportCode : record.Source_DB_Code;
            const summary = el('summary', `${code} · ${kind === 'reports' ? record.ReportName : record.Schema_Name}`);
            details.append(summary); if (kind === 'sources') details.append(tag(record.Is_Active ? 'Active' : 'Inactive', !record.Is_Active));
            let loaded = false;
            details.addEventListener('toggle', () => { if (details.open && !loaded) run(async () => {
                const tree = await request('tree', null, { environment, kind, code }); details.append(renderTree(kind, tree)); loaded = true;
            }); }); box.append(details);
        });
        $('studioPage-' + kind).textContent = `Page ${result.page} · ${result.total} records`;
        root.querySelectorAll('[data-studio-page="' + kind + '"]').forEach(n => { n.disabled = Number(n.dataset.direction) < 0 ? result.page <= 1 : result.page * 50 >= result.total; });
    }
    function renderTree(kind, tree) {
        const box = el('div', null, 'cdb-tree-children');
        if (kind === 'reports') {
            const metadata = el('dl', null, 'cdb-keyvalue'); Object.entries(tree.master).forEach(([key, value]) => metadata.append(el('dt', key), el('dd', value))); box.append(metadata);
            box.append(button('Design this report', async () => { if (!(await discard())) return; resetDraft(); selectedReport = tree.master; $('studioReportCode').value = tree.master.ReportCode; showReport(); await tab('designer'); }, !can('create')));
        }
        tree.tables.forEach(item => {
            const report = kind === 'reports', id = item[report ? 'Report_Table_Code' : 'Source_Table_Code'];
            const node = el('details'), summary = el('summary', `${item[report ? 'Table_Name' : 'Source_Table_Name']} · ${id}`); node.append(summary, tag(item.Is_Active ? 'Active' : 'Inactive', !item.Is_Active));
            const children = el('div', null, 'cdb-tree-children');
            tree.columns.filter(c => c[report ? 'Report_Table_Code' : 'Source_Table_Code'] === id).forEach(column => {
                const line = el('div', null, 'cdb-record'), cid = column[report ? 'Report_Column_Code' : 'Source_Column_Code'];
                line.append(el('strong', `${column[report ? 'Report_Column_Name' : 'Source_Column_Name']} · ${cid}`), tag(column.Is_Active ? 'Active' : 'Inactive', !column.Is_Active));
                if (report) {
                    const mappings = tree.mappings.filter(m => m.Report_Column_Code === cid);
                    mappings.forEach(mapping => line.append(el('p', mapping.path.join(' → ')), tag(mapping.Is_Active && mapping.source_active && column.Is_Active && item.Is_Active ? 'Active mapping' : 'Inactive mapping / ancestor', !(mapping.Is_Active && mapping.source_active && column.Is_Active && item.Is_Active))));
                    if (!mappings.length) line.append(el('p', 'No source mappings registered.'));
                }
                children.append(line);
            });
            if (!children.childNodes.length) children.append(el('p', 'No columns registered.')); node.append(children); box.append(node);
        });
        if (!tree.tables.length) box.append(el('p', 'No logical tables registered.'));
        return box;
    }
    root.querySelectorAll('[data-studio-search]').forEach(form => form.addEventListener('submit', event => { event.preventDefault(); run(async () => { inventoryPages[form.dataset.studioSearch] = 1; await browse(form.dataset.studioSearch); }); }));
    root.querySelectorAll('[data-studio-page]').forEach(n => n.addEventListener('click', () => run(async () => { inventoryPages[n.dataset.studioPage] += Number(n.dataset.direction); await browse(n.dataset.studioPage); })));
    function step(number) {
        root.querySelectorAll('[data-studio-step]').forEach(n => { n.hidden = Number(n.dataset.studioStep) !== number; });
        $('studioDesignerSteps').querySelectorAll('li').forEach((n, i) => { if (i + 1 === number) n.setAttribute('aria-current', 'step'); else n.removeAttribute('aria-current'); });
    }
    function resetDraft() {
        draft = null; selectedReport = null; rows = [blank()]; stagedRows = null; dirty = false; editorPage = reviewPage = 0;
        $('studioDefinitionImportPreview').hidden = true; $('studioDefinitionFile').value = '';
        $('studioReportCode').value = ''; $('studioReportCode').disabled = false; $('studioDraftList').value = '';
        $('studioVersionList').replaceChildren(new Option('Current version', '')); $('studioDraftLabel').textContent = 'New draft';
        $('studioSavedActions').hidden = true; $('studioExportResult').replaceChildren(); $('studioExportMode').value = 'preview'; $('studioCommitRow').hidden = true;
        showReport(); renderRows(); step(1);
    }
    function editable() { return draft ? Number(draft.version.version) === Number(draft.draft.current_version) && can('edit') : can('create'); }
    function changed() { dirty = true; $('studioSavedActions').hidden = true; }
    function showReport() {
        $('studioSelectedReport').textContent = selectedReport ? `${selectedReport.ReportCode} · ${selectedReport.ReportName}` : 'Find a report to begin.';
        $('studioDefineNext').disabled = !selectedReport;
    }
    $('studioReportForm').addEventListener('submit', event => { event.preventDefault(); run(async () => {
        const tree = await request('tree', null, { environment, kind: 'reports', code: $('studioReportCode').value }); selectedReport = tree.master; showReport();
    }); });
    $('studioReportCode').addEventListener('input', () => { selectedReport = null; changed(); showReport(); });
    $('studioDefineNext').addEventListener('click', () => { renderRows(); step(2); });
    root.querySelectorAll('[data-studio-back]').forEach(n => n.addEventListener('click', () => { if (busy) return; step(Number(n.dataset.studioBack)); }));
    $('studioNewDraft').addEventListener('click', () => run(async () => { if (await discard()) resetDraft(); }));
    function renderRows() {
        const box = $('studioDefinitionRows'); box.replaceChildren(); const permitted = editable();
        const page = el('div', null, 'cdb-actions'); page.append(button('Previous rows', async () => { editorPage--; renderRows(); }, editorPage === 0), el('span', `${rows.length} rows · Page ${editorPage + 1}`), button('Next rows', async () => { editorPage++; renderRows(); }, (editorPage + 1) * 25 >= rows.length)); box.append(page);
        rows.slice(editorPage * 25, editorPage * 25 + 25).forEach((row, offset) => {
            const i = editorPage * 25 + offset, card = el('article', null, 'cdb-definition-row'), header = el('header');
            header.append(el('strong', 'Definition row ' + (i + 1)), button('Remove', async () => { rows.splice(i, 1); if (!rows.length) rows.push(blank()); editorPage = Math.min(editorPage, Math.floor((rows.length - 1) / 25)); changed(); renderRows(); }, !permitted));
            const names = el('div', null, 'cdb-fields'), sources = el('div', null, 'cdb-source-fields');
            fields.forEach((field, index) => {
                const wrapper = el('div', null, 'form-row'), id = `studio-row-${i}-${field}`, label = el('label', labels[index]), input = el('input');
                label.htmlFor = id; input.id = id; input.value = row[field] || ''; input.disabled = !permitted; input.required = field === 'ReportTable';
                input.addEventListener('input', () => { row[field] = input.value; changed(); }); wrapper.append(label, input); (index < 2 ? names : sources).append(wrapper);
            }); card.append(header, names, sources); box.append(card);
        });
        $('studioAddRow').disabled = !permitted || rows.length >= 5000;
    }
    $('studioAddRow').addEventListener('click', () => { if (busy || !editable()) return; rows.push(blank()); editorPage = Math.floor((rows.length - 1) / 25); changed(); renderRows(); });
    function renderReview() {
        const box = $('studioDefinitionReview'); box.replaceChildren(el('h4', `${selectedReport?.ReportCode || $('studioReportCode').value} · ${rows.length} definition rows`));
        box.append(table(labels, rows.slice(reviewPage * 100, reviewPage * 100 + 100).map(row => fields.map(field => row[field] || '—'))));
        if (rows.length > 100) { const pager = el('div', null, 'cdb-actions'); pager.append(button('Previous review rows', async () => { reviewPage--; renderReview(); }, reviewPage === 0), el('span', 'Page ' + (reviewPage + 1)), button('Next review rows', async () => { reviewPage++; renderReview(); }, (reviewPage + 1) * 100 >= rows.length)); box.append(pager); }
        if (draft?.definition.baseline_observation) box.append(el('p', 'At saved snapshot: ' + draft.definition.baseline_observation.status.replaceAll('_', ' ')));
        $('studioSaveDraft').disabled = !editable();
        $('studioSaveDraft').textContent = draft ? 'Save as new version' : 'Save reviewed version';
        const staleSnapshot = draft && draft.version.baseline_snapshot_id !== state.environment.current_snapshot_id;
        if (staleSnapshot) box.append(el('p', 'The active snapshot changed. Review these rows and save a new version before approval or export.'));
        $('studioSavedActions').hidden = !draft || dirty || staleSnapshot || Number(draft.version.version) !== Number(draft.draft.current_version);
    }
    $('studioReviewNext').addEventListener('click', () => { if (busy) return; reviewPage = 0; renderReview(); step(3); });
    async function loadDraft(id, version) {
        draft = await request('draft', null, { id, version }); rows = draft.definition.rows.map(row => Object.fromEntries(fields.map(field => [field, row[field] || ''])));
        selectedReport = { ReportCode: draft.draft.report_code, ReportName: 'Saved report definition' }; dirty = false; editorPage = reviewPage = 0;
        $('studioReportCode').value = draft.draft.report_code; $('studioReportCode').disabled = true; $('studioDraftList').value = id;
        $('studioDraftLabel').textContent = `Draft ${id} · Version ${draft.version.version} of ${draft.draft.current_version}`;
        $('studioVersionList').replaceChildren(...draft.versions.map(v => new Option(`Version ${v.version} · ${date(v.created_at)}`, v.version))); $('studioVersionList').value = String(draft.version.version);
        const approvals = draft.approvals.filter(a => Number(a.version) === Number(draft.version.version) && a.snapshot_id === state.environment.current_snapshot_id);
        $('studioApprovalLabel').textContent = approvals.length ? 'An approval is recorded for this version and snapshot. Authority is checked again when exporting.' : 'Commit export needs approval for this exact version and active snapshot.';
        $('studioApproveConfirm').checked = false; $('studioCommitText').value = ''; $('studioExportMode').value = 'preview'; $('studioCommitRow').hidden = true;
        showReport(); renderRows(); renderReview(); step(3);
    }
    $('studioDraftList').addEventListener('change', event => run(async () => { if (!event.target.value) return; if (!(await discard())) { event.target.value = draft?.draft.id || ''; return; } await loadDraft(event.target.value); }));
    $('studioVersionList').addEventListener('change', event => run(async () => { if (!draft) return; if (await discard()) await loadDraft(draft.draft.id, event.target.value); else event.target.value = String(draft.version.version); }));
    $('studioSaveDraft').addEventListener('click', () => run(async () => {
        const result = await request('save_draft', { id: draft?.draft.id || null, expected_version: draft ? Number(draft.version.version) : null, environment, report_code: $('studioReportCode').value, rows });
        dirty = false; await refresh(); await loadDraft(result.id); notice('Version ' + result.version + ' saved against the active snapshot.', true);
    }));
    $('studioDefinitionImportForm').addEventListener('submit', event => { event.preventDefault(); run(async () => {
        if (!editable()) throw new Error('This version is read-only.'); const data = new FormData(); const file = $('studioDefinitionFile').files[0]; if (!file) return; data.set('definition', file);
        const result = await request('definition_import', data); stagedRows = result.rows; $('studioDefinitionImportCount').textContent = `${stagedRows.length} rows validated. Applying them replaces the current editor rows.`; $('studioDefinitionImportPreview').hidden = false;
    }); });
    $('studioApplyDefinitionImport').addEventListener('click', () => { if (busy || !editable() || !stagedRows) return; rows = stagedRows; stagedRows = null; editorPage = 0; changed(); renderRows(); $('studioDefinitionImportPreview').hidden = true; });
    $('studioCancelDefinitionImport').addEventListener('click', () => { stagedRows = null; $('studioDefinitionImportPreview').hidden = true; });
    $('studioApprove').addEventListener('click', () => run(async () => {
        await request('approve', { draft_id: draft.draft.id, version: Number(draft.version.version), confirm: $('studioApproveConfirm').checked }); await loadDraft(draft.draft.id); notice('Commit-mode export approved for this saved version and snapshot.', true);
    }));
    $('studioExportMode').addEventListener('change', () => { $('studioCommitRow').hidden = $('studioExportMode').value !== 'commit'; $('studioCommitText').value = ''; });
    async function download(id) {
        const blob = await request('download', { id }, {}, true), url = URL.createObjectURL(blob), a = el('a');
        a.href = url; a.download = 'central-db-' + id + '.sql'; document.body.append(a); a.click(); a.remove(); setTimeout(() => URL.revokeObjectURL(url), 60000);
    }
    $('studioExportForm').addEventListener('submit', event => { event.preventDefault(); run(async () => {
        if (!draft || dirty) throw new Error('Save and review your current version first.');
        const result = await request('export', { draft_id: draft.draft.id, version: Number(draft.version.version), mode: $('studioExportMode').value, confirmation: $('studioCommitText').value });
        $('studioExportResult').textContent = `Exported ${result.mode} SQL · ${result.id}. Execution has not been confirmed.`;
        await refresh(); await download(result.id); notice('SQL downloaded. Review and execute it manually in the correct SSMS environment.', true);
    }); });
    function renderHistory() {
        const box = $('studioExportHistory'); box.replaceChildren();
        state.exports.forEach(record => {
            const card = el('div', null, 'cdb-record'); card.append(el('strong', `${record.report_code} · ${record.mode === 'commit' ? 'Commit script' : 'Rollback-only preview'} · Version ${record.version}`), el('p', `Exported ${date(record.exported_at)} · ${record.id}`));
            if (record.manual_report) card.append(tag('Manually reported ' + record.manual_report));
            card.append(button('View export & observations', () => exportDetail(record.id))); box.append(card);
        });
    }
    async function exportDetail(id) {
        const result = await request('export_detail', null, { id }), record = result.export, box = $('studioExportDetail');
        box.replaceChildren(el('h4', record.report_code + ' · Export ' + record.id), el('p', `${record.environment_key} · Version ${record.version} · ${record.mode} · Exported ${date(record.exported_at)}`), el('p', 'SQL SHA-256: ' + record.sql_sha256), button('Download recorded SQL', () => download(record.id), !can('export'))); box.hidden = false;
        if (record.mode === 'commit' && can('review')) {
            const form = el('form', null, 'cdb-export-form'), status = el('select'), execution = el('input'), check = el('input'), label = el('label', null, 'cdb-check');
            status.setAttribute('aria-label', 'Manually reported execution status'); status.add(new Option('Manually reported committed', 'committed')); status.add(new Option('Manually reported failed', 'failed'));
            execution.placeholder = 'Execution_ID from SSMS (optional)'; execution.setAttribute('aria-label', 'Execution ID from SSMS'); check.type = 'checkbox'; check.required = true;
            label.append(check, el('span', 'I attest this report applies to the displayed export, version and SQL digest. It is a manual report, not automatic verification.'));
            const submit = el('button', 'Record operator report', 'btn'); form.append(status, execution, label, submit);
            form.addEventListener('submit', event => { event.preventDefault(); run(async () => { await request('receipt', { export_id: record.id, version: Number(record.version), sql_sha256: record.sql_sha256, environment: record.environment_key, status: status.value, execution_uuid: execution.value, confirm: check.checked }); await refresh(); await exportDetail(id); notice('Operator report recorded separately from snapshot observations.', true); }); }); box.append(form);
        }
        result.receipts.forEach(receipt => box.append(el('p', `Manually reported ${receipt.reported_status} · ${date(receipt.recorded_at)} · Actor ${receipt.recorded_by || 'deleted account'}`)));
        if (can('review')) {
            const form = el('form', null, 'cdb-inline-form'), select = el('select'); select.setAttribute('aria-label', 'Fresh snapshot for reconciliation');
            const candidates = state.snapshots.filter(s => new Date(s.captured_at) >= new Date(record.exported_at)); select.add(new Option('Choose a snapshot captured after export', '')); candidates.forEach(s => select.add(new Option(`${date(s.captured_at)} · ${s.snapshot_uuid}`, s.id))); select.required = true;
            const submit = el('button', 'Compare with fresh snapshot', 'btn'); submit.disabled = !candidates.length;
            form.append(select, submit); form.addEventListener('submit', event => { event.preventDefault(); run(async () => { await request('reconcile', { export_id: id, snapshot_id: select.value }); await exportDetail(id); notice('Snapshot comparison recorded. This observation does not prove which script caused the changes.', true); }); }); box.append(form);
            if (!candidates.length) box.append(el('p', 'Import a fresh snapshot captured after this export to compare the requested metadata.'));
        }
        result.reconciliations.forEach(item => {
            const observation = JSON.parse(item.result_text); box.append(el('h4', observation.status.replaceAll('_', ' ') + ' · ' + date(item.recorded_at)), el('p', observation.comparison), table(['Row', 'Observed state', 'Present before export', 'Registered codes'], observation.rows.map(r => [r.row, r.status.replaceAll('_', ' '), r.present_at_export ? 'Yes' : 'No', Object.values(r.codes).filter(Boolean).join(' / ')])));
        });
    }
    window.addEventListener('beforeunload', event => { if (dirty) { event.preventDefault(); event.returnValue = ''; } });
    enforcePermissions(); resetDraft(); run(refresh);
})();
