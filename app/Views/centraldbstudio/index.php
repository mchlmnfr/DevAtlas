<?php /** Data Management / Central DB Studio offline workspace. */ ?>
<?= view('layouts/header',get_defined_vars()) ?>
<div id="studioApp" class="ws-workspace cdb-studio"
     data-api="<?= H(RouteUrls::Url(APP_BASE_URL.'/modules/centraldbstudio/api.php')) ?>"
     <?php foreach(['create','edit','review','export'] as $permission): ?>data-can-<?= $permission ?>="<?= Permissions::Can('centraldbstudio',$permission)?'1':'0' ?>" <?php endforeach; ?>>
    <section class="ws-card cdb-intro">
        <div><div class="ws-eyebrow">DATA MANAGEMENT / CENTRAL DB STUDIO</div><h2>Your report metadata workspace.</h2><p>Import a snapshot, design a definition and prepare reviewed SQL for SSMS.</p></div>
        <div class="form-row"><label for="studioEnvironment">Environment</label><select id="studioEnvironment"><option value="">Choose an environment</option></select><small>Environment labels are selected by your administrator.</small></div>
    </section>
    <div class="cdb-snapshot-bar" id="studioSnapshotLabel">No active snapshot</div>
    <div id="studioMessage" class="cdb-message" role="alert" hidden></div>
    <div id="studioBusy" role="status" aria-live="polite" hidden>Loading Central DB Studio…</div>
    <nav class="cdb-tabs" aria-label="Central DB Studio sections">
        <?php foreach(['overview'=>'Overview','snapshots'=>'Snapshots','reports'=>'Report Inventory','sources'=>'Source Registry','designer'=>'Report Designer','history'=>'Export History'] as $key=>$label): ?>
        <button type="button" class="btn" data-studio-tab="<?= $key ?>" aria-controls="studioPanel-<?= $key ?>" aria-pressed="<?= $key==='overview'?'true':'false' ?>"><?= $label ?></button>
        <?php endforeach; ?>
    </nav>
    <section id="studioPanel-overview" class="cdb-panel ws-card">
        <h3>Offline metadata exchange</h3><p>SQL Server remains the authority for registered metadata. DevAtlas stores snapshots and drafts in PostgreSQL.</p>
        <ol class="cdb-flow"><li><strong>01 / Import</strong><span>Export metadata through SSMS and review the snapshot here.</span></li><li><strong>02 / Design</strong><span>Select an existing report, define columns and map sources.</span></li><li><strong>03 / Review</strong><span>Download rollback-only SQL, or request approval for commit mode.</span></li><li><strong>04 / Observe</strong><span>Run SQL in SSMS, import a fresh snapshot and compare.</span></li></ol>
        <div id="studioOverview" class="cdb-metrics"></div>
        <p>New master reports can be registered separately through <a href="<?= H(RouteUrls::Url(APP_BASE_URL.'/modules/dataconversion/')) ?>">Data Conversion</a>. This designer works with existing ReportCodes.</p>
        <?php if(Permissions::IsAdmin()): ?>
        <details class="cdb-admin"><summary>Add an environment</summary><form id="studioEnvironmentForm" class="cdb-inline-form"><div class="form-row"><label for="studioEnvironmentKey">Key</label><input id="studioEnvironmentKey" name="environment" pattern="[a-z][a-z0-9_-]{0,39}" maxlength="40" placeholder="test" required></div><div class="form-row"><label for="studioEnvironmentName">Display name</label><input id="studioEnvironmentName" name="label" maxlength="80" placeholder="Test environment" required></div><button class="btn btn-primary">Add environment</button></form></details>
        <?php endif; ?>
    </section>
    <section id="studioPanel-snapshots" class="cdb-panel ws-card" hidden>
        <h3>Import a snapshot</h3><p>Download the metadata export query, run it in a fresh SSMS window and save its single result column without headers as a text file.</p>
        <div class="cdb-actions"><a class="btn" data-studio-export href="<?= H(RouteUrls::Url(APP_BASE_URL.'/modules/centraldbstudio/api.php?action=export_query')) ?>">Download export SQL</a><a class="btn" data-studio-export href="<?= H(RouteUrls::Url(APP_BASE_URL.'/modules/centraldbstudio/api.php?action=review_query')) ?>">Optional review query</a></div>
        <details><summary>SSMS export instructions</summary><p>Use Results to Grid → copy the data cells, without headers → paste into a UTF-8 text file. Every line starts with CDB1|. For Results to Text, disable headers and set maximum column width to at least 2200. The optional review query produces separate result sets and cannot be imported.</p><p>The export reads metadata only. It uses shared table locks for consistency; run it during a quiet period. Checksums detect file corruption, not the identity of the exporting server.</p></details>
        <form id="studioSnapshotForm" class="cdb-inline-form"><div class="form-row"><label for="studioSnapshotFile">Snapshot text file</label><input id="studioSnapshotFile" type="file" name="snapshot" accept=".txt" required data-studio-create><small>Maximum 40 MiB file, 16 MiB assembled payload and 50,000 metadata rows. PHP upload/post limits also apply.</small></div><button class="btn btn-primary" data-studio-create>Validate &amp; preview</button></form>
        <div id="studioImportPreview" class="cdb-review" hidden></div>
        <form id="studioActivateForm" hidden><label class="cdb-check"><input type="checkbox" id="studioActivateConfirm" required data-studio-review> I reviewed this snapshot and its selected environment.</label><label class="cdb-check"><input type="checkbox" id="studioAllowOlder" data-studio-review> Allow activation of an older or equally dated snapshot.</label><button class="btn btn-primary" data-studio-review>Activate reviewed snapshot</button></form>
        <h3>Snapshot history</h3><div id="studioSnapshotHistory" class="cdb-list"></div>
    </section>
    <?php foreach(['reports'=>'Report Inventory','sources'=>'Source Registry'] as $kind=>$label): ?>
    <section id="studioPanel-<?= $kind ?>" class="cdb-panel ws-card" hidden>
        <h3><?= $label ?></h3><form class="cdb-search" data-studio-search="<?= $kind ?>"><label class="sr-only" for="studioSearch-<?= $kind ?>">Search <?= $label ?></label><input type="search" id="studioSearch-<?= $kind ?>" placeholder="<?= $kind==='reports'?'ReportCode, report name or metadata':'Source schema name or code' ?>" maxlength="200"><button class="btn">Search</button></form>
        <p class="hint">Expand a record to inspect its metadata. Inactive and unmapped records remain visible. Names describe registry metadata, not physical database columns.</p>
        <div id="studioInventory-<?= $kind ?>" class="cdb-list"></div><div class="cdb-actions"><button class="btn" data-studio-page="<?= $kind ?>" data-direction="-1">Previous</button><span id="studioPage-<?= $kind ?>"></span><button class="btn" data-studio-page="<?= $kind ?>" data-direction="1">Next</button></div>
    </section>
    <?php endforeach; ?>
    <section id="studioPanel-designer" class="cdb-panel ws-card" hidden>
        <div class="cdb-heading"><div><h3>Report Designer</h3><p id="studioDraftLabel">New draft</p></div><button id="studioNewDraft" class="btn" type="button" data-studio-create>New draft</button></div>
        <div class="cdb-inline-form"><div class="form-row"><label for="studioDraftList">Saved drafts</label><select id="studioDraftList"><option value="">Choose a draft</option></select></div><div class="form-row"><label for="studioVersionList">Version history</label><select id="studioVersionList"><option value="">Current version</option></select></div></div>
        <ol class="cdb-designer-steps" id="studioDesignerSteps"><li aria-current="step">1. Select report</li><li>2. Define &amp; map</li><li>3. Review &amp; export</li></ol>
        <div data-studio-step="1"><form id="studioReportForm" class="cdb-inline-form"><div class="form-row"><label for="studioReportCode">Existing ReportCode</label><input id="studioReportCode" placeholder="RPT-2026-001" maxlength="12" pattern="RPT-[0-9]{4}-[0-9]{3}" required></div><button class="btn">Find in snapshot</button></form><div id="studioSelectedReport" class="cdb-review">Find a report to begin.</div><button id="studioDefineNext" class="btn btn-primary" type="button" disabled>Continue to definition</button></div>
        <div data-studio-step="2" hidden><p>Add one row for each source dependency. Leave source fields blank for an unmapped column. Leave the column and sources blank for a logical table only.</p>
            <div id="studioDefinitionRows"></div><button class="btn" type="button" id="studioAddRow">Add definition row</button>
            <details><summary>Optional Excel / CSV input</summary><p>Use exactly these headers: ReportTable, ReportColumn, SourceSchema, SourceTable, SourceColumn. Excel files must have one worksheet. Uploads are draft input; they do not create authoritative snapshots.</p><a href="<?= H(RouteUrls::Url(APP_BASE_URL.'/modules/centraldbstudio/api.php?action=template')) ?>">Download CSV header template</a><form id="studioDefinitionImportForm" class="cdb-inline-form"><input id="studioDefinitionFile" type="file" accept=".csv,.xlsx" required data-studio-create aria-label="Definition Excel or CSV file"><button class="btn" data-studio-create>Validate input</button></form><div id="studioDefinitionImportPreview" hidden><p id="studioDefinitionImportCount"></p><button class="btn" id="studioApplyDefinitionImport" type="button" data-studio-create>Replace editor rows with validated input</button><button class="btn" id="studioCancelDefinitionImport" type="button">Cancel</button></div></details>
            <div class="cdb-actions"><button class="btn" type="button" data-studio-back="1">Back</button><button class="btn btn-primary" type="button" id="studioReviewNext">Review definition</button></div>
        </div>
        <div data-studio-step="3" hidden>
            <div id="studioDefinitionReview"></div><div class="cdb-actions"><button class="btn" type="button" data-studio-back="2">Back to definition</button><button class="btn btn-primary" id="studioSaveDraft" type="button">Save reviewed version</button></div>
            <div id="studioSavedActions" hidden><p id="studioApprovalLabel"></p><label class="cdb-check"><input type="checkbox" id="studioApproveConfirm" data-studio-review> I reviewed this exact saved version and approve commit-mode SQL generation.</label><button class="btn" id="studioApprove" type="button" data-studio-review>Approve this version</button>
                <form id="studioExportForm" class="cdb-export-form"><div class="form-row"><label for="studioExportMode">SQL mode</label><select id="studioExportMode" data-studio-export><option value="preview">Rollback-only preview</option><option value="commit">Commit changes — approval required</option></select></div><div class="form-row" id="studioCommitRow" hidden><label for="studioCommitText">Type COMMIT to confirm</label><input id="studioCommitText" autocomplete="off" data-studio-export></div><button class="btn btn-primary" data-studio-export>Generate &amp; download SQL</button></form>
                <p class="hint">Preview identifiers are provisional. Generating or downloading SQL does not execute it.</p><div id="studioExportResult" role="status"></div>
            </div>
        </div>
    </section>
    <section id="studioPanel-history" class="cdb-panel ws-card" hidden><h3>Export History</h3><p>Exports, operator reports and snapshot observations are recorded separately.</p><div id="studioExportHistory" class="cdb-list"></div><div id="studioExportDetail" class="cdb-review" hidden></div></section>
    <dialog id="studioDiscardDialog" class="cdb-dialog"><form method="dialog"><h3>Discard unsaved changes?</h3><p>Your unsaved editor rows will be replaced.</p><div class="cdb-actions"><button class="btn" value="cancel">Keep editing</button><button class="btn btn-primary" value="discard">Discard changes</button></div></form></dialog>
    <p class="cdb-footer">Offline exchange · No MSSQL connection · SQL Server identifiers are never allocated in DevAtlas</p>
</div>
<?= view('layouts/footer',get_defined_vars()) ?>
