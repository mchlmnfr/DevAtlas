# Central DB: offline report management

Central DB lives under **Data Management → Central DB**. It designs master reports, logical tables, target types, inert SQL metadata and many-to-many source dependencies. PostgreSQL stores draft configurations and immutable versions. SQL Server remains authoritative for every RPT, RTC, RCC, SBD, STC and SCC identifier. No SQLSRV extension, Microsoft SQL Server credentials, ODBC configuration or network route is needed by this module.

This revision supersedes the handoff's online connection milestones. It does not change the employee Reports module, load business rows, execute transformations, clean up sample records, rerun historical installation phases, reset the identifier ledger or allocate permanent codes in PHP. No sample spreadsheet or reference bundle is shipped as application data. Optional user-supplied Excel definitions are previewed only and require explicit review before applying to unsaved forms.

## Installation / upgrade

Back up the application and its PostgreSQL database. PHP 8.1+ and existing DevAtlas PostgreSQL configuration are required, including mbstring, SimpleXML/libxml and the existing CodeIgniter dependencies. There are no new Composer packages.

For a normal repository checkout:

```powershell
Set-Location 'C:\wamp64\www\AnalystToolkit'
& 'C:\wamp64\bin\php\php8.2.0\php.exe' .\bin\install-centraldb.php
```

Replace the example PHP executable with your installed PHP 8.1+ version. The installer applies `database/migration_20261201_centraldb_offline.sql` to PostgreSQL only, using the same `toolkit` application schema convention as other migrations. It creates no SQL Server objects. For an affected-files patch ZIP, extract it to a separate folder and run:

```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File 'C:\path\to\patch\bin\Update-CentralDb.ps1' `
    -ProjectPath 'C:\wamp64\www\AnalystToolkit'
```

Use `-PhpPath 'C:\actual\php.exe'` if discovery cannot find PHP. The patch installer backs up changed files, validates PHP syntax, inserts shared integration blocks in place, preserves existing release entries and runs the PostgreSQL migration. It supports Windows PowerShell 5.1 and PowerShell 7. It never overwrites unrelated leave/calendar/approval files. Review its backup location. Restart Apache through WAMP and press Ctrl+F5 after installation if opcode/browser caching retains old assets. Do not copy full shared files over a customized installation; use the patch installer.

If an older ZIP fails at `Split-Path -Parent $PSScriptRoot` during parameter binding, use the corrected installer or pass `-PatchPath 'C:\full\path\to\extracted-patch'` explicitly. The corrected installer resolves its own folder in the script body, after parameter binding, so it also works from another working directory.

The migration is repeatable and preserves existing permission decisions. Administrators have initial access. All other roles start denied. Grant **View**, **Create**, **Edit**, **Export** and/or **Review** through Roles & Permissions. Role changes made later use the existing role matrix. No new module is exposed by default to personnel.

## Guided interface (release .34)

Workspace lists drafts and offers manual setup or an Excel starting point. The designer has four navigation steps: Select report, Define columns, Review & export, and Import result. Enter the ReportCode/name, continue to definitions (or apply a reviewed workbook preview), then use Review definitions to inspect types, nullability, transformations and dependencies before saving. Save retains the existing server validation and version controls.

The sidebar shows counts and the next action for the selected draft/version. Exported rollback SQL leads to its corresponding XML import; imported passing tests lead to explicit commit approval. Commit downloads lead to their result import, and confirmed imports lead back to the report library. Refresh status updates workflow evidence while preserving form entries. It does not refresh live SQL Server data. Readable evidence summaries distinguish prospective rollback codes from confirmed codes; technical record details remain expandable.

For an existing .33 installation, extract the .34 UI patch separately and run `powershell -NoProfile -ExecutionPolicy Bypass -File .\bin\Update-CentralDb.ps1 -ProjectPath 'C:\wamp64\www\AnalystToolkit' -PatchPath (Get-Location).Path -UiOnly` from its extracted folder. UI-only mode checks prerequisites, lints/stages the view, backs up modified files, replaces only the view/CSS/JavaScript and merges the release entry. It skips shared integration and database migrations. Existing role, version, approval and transaction policies are enforced by the same backend services. Restart Apache if needed and refresh the browser after applying the patch.

## Operating workflow

1. A reviewer with Export generates a read-only metadata export script from Report Inventory. An administrator runs it in SSMS against `central_db` using an account authorized to read the metadata tables and system catalogs. The serializable read transaction keeps its parent/child graph consistent but may temporarily block metadata writers; use an appropriate administrative window.
2. In SSMS, open the **final DevAtlasResult XML cell**, then Save As an XML file. Do not save the textual result grid, include headers, concatenate earlier result sets, paste error logs or import the SQL file itself. Large outputs can be truncated by SSMS display/export limits: save the full XML document and increase XML display limits if necessary. Imports are limited to 10 MB and 30,000 rows per collection; split/report a larger installation before adoption. DTDs, external entities, namespaces and malformed XML are rejected.
3. Under Imports & History, select that exact snapshot export, upload its XML, and attest that it reflects actual database metadata, not sample workbook data. Imported inventory is a dated read-only cache, never a production seed. An administrator must identify/exclude unapproved sample records in their working definitions; this module does not infer which existing reports are samples or delete them.
4. Create a report draft: enter an existing ReportCode (the default) or explicitly choose the separate new-master mode and supply a new report name. Configure logical tables, target columns and source dependencies. A source identity includes server, database, schema, table and column. Omitted server/database remain NULL, not implicit `dbo`. The metadata lookup consults imported snapshots and confirmed commit evidence. A typed code absent from that cache is unverified, not proven missing; it can still be saved as a draft candidate. SQL Server checks actual existence before any registration procedure is called, returns REPORT_NOT_FOUND with final importable XML and stops if missing. This never falls back to creating a master. Existing-master registration never overwrites master metadata.
5. Save. This creates a numeric local draft ID and immutable version, document fingerprint, actor and timestamp. Optimistic version checks prevent lost edits. Only owners or administrators edit a draft; reviewers can inspect drafts across authors. Other viewers cannot see private drafts. Drafts are retained for audit; no delete endpoint exists.
6. Generate a **rollback test** script. Physical synchronization is a separate unchecked option. Generation saves an immutable SQL export with a local UUID, version, fingerprint, SQL SHA-256 and actor. Its status stays **Generated · unconfirmed**. Scripts are downloadable again without regeneration.
7. An administrator reviews and executes the exact SQL in a **fresh SSMS window, SQLCMD mode OFF**, with no open transaction. Registration scripts use the supplied administrative batch's `dbo`/`db_owner` prerequisite. That privilege belongs to the human SSMS execution context; it is never placed in DevAtlas. Rollback tests really call the procedures (and optional DDL) inside a transaction, then roll back. They can acquire locks and produce diagnostics. Generated identifiers in these results are prospective, unreserved and never become authoritative registrations in DevAtlas.
8. A reviewer imports the final XML result against the selected export. The export UUID, local draft ID/version, fingerprint, mode, physical flag, database provenance, table/column ownership, names and source dependencies must match. Only `PREVIEW_PASS` confirms a rollback test. Failed tests are recorded separately. An identical repeated import is idempotent; conflicting evidence is rejected. To retest, generate a new rollback export.
9. A reviewer enters a reason, checks the explicit permanent-commit approval box and records approval for the exact version and synchronization option. A matching imported successful rollback test is required first. Approval records that test export and its SQL Server identity. The resulting commit script refuses another server; imported commit evidence must match the approved server too. Approval grants no permission to generate SQL by itself: Export is also required. Reviewers may approve their own drafts if their role has Review; no extra two-person policy is invented. Organizations wanting separation should assign Review and Export to appropriate roles.
10. Generate the approved **commit** script. Approval is consumed once. Its reviewer must still hold Review at generation time. A changed version, different physical flag, missing/used approval or stale test blocks generation. Repeated generation with the same request UUID returns the same artifact. Another unresolved/confirmed commit for that draft blocks further edits and commit generation; reconcile evidence and start a separate existing-master draft for subsequent additions. This prevents duplicate new-master registration after a lost response.
11. Execute a commit script **once** in SSMS. Import its final `COMMITTED` XML to mark that export confirmed. `FAILED` marks a failed execution. Missing/lost/ambiguous results stay unconfirmed; do not rerun a commit script to reconstruct evidence. Have a DBA reconcile SQL Server state and preserve the original export before taking further action. No automated override claims success.

Historical results may be imported against their original immutable version after a draft has changed. They update only that old export, never validate the current draft or authorize its commit. The UI identifies historical imports. Confirmed commit evidence retains server codes in an evidence object; PostgreSQL draft numbers remain distinct. Imported report inventory updates only through a new snapshot. Refreshing the page does not refresh SQL Server.

## Optional Excel preview

Manual entry is primary. In Report Designer, enter a ReportCode, expand Optional Excel import and choose a static `.xlsx` file (maximum 5 MB, 50 MB expanded, 250 ZIP entries, 5,000 rows and 24 columns). Preview is available to Create or Edit roles and requires POST/CSRF. No uploaded workbook is retained, no draft is saved and no SQL is executed. Check the review checkbox to apply a valid preview to the current unsaved table definitions, edit as needed, then save normally. Applying replaces table definitions; it never retargets another report or silently saves over a version.

Download the blank `Definitions` template for a flat row-per-source-dependency format. Headers: ReportCode, LogicalTable, TargetColumn, DataType, DataLength, Precision, Scale, Nullable, ColumnOrder, TransformationSQL, SourceServer, SourceDatabase, SourceSchema, SourceTable, SourceColumn, MappingRemarks. Repeat target fields consistently for multiple dependencies. Leave all source identity fields blank for an unmapped target; otherwise schema/table/column are required. Nullable accepts true/false, yes/no or 1/0. All numeric parameters are whole numbers. No example reports or identifiers are seeded in the template.

The importer also reads `Normalize_Tbl` sections: Report_tbl, Report_Column_tbl, Source_database_tbl, Source_tbl, Source_column_tbl and Report_vw (or Report_Column_Mapping_tbl). Header names resolve relationships; workbook codes are temporary references used only inside that file. SQL notes outside section header columns are ignored. It selects logical tables for the entered ReportCode, resolves their target/source mappings and rejects parent contradictions. Repeated identical dependencies are reused once with a warning. Ambiguous target names, conflicting definitions, orphaned selected mappings and comma-separated ambiguous source-column names block applying the preview. No types, formulas or missing dependencies are inferred. Formula cells, macros and external workbook links are rejected; paste values first. Only the first 200 issue details are displayed; additional errors still block application.

Optional source Server_Name/Database_Name can be supplied in the Normalize_Tbl source database block. Missing server/database names remain NULL with a warning; Schema_Name is interpreted according to its header. Imported definitions are not authoritative IDs, live inventory, execution results or proof of database existence. Do not upload the supplied example workbook as approved production definitions without resolving its inconsistencies and confirming the real metadata.

Run `php tests/central-db-excel.php` for isolated synthetic workbook regressions. Browser checks additionally exercise template download, preview, explicit apply, manual editing, typed ReportCode lookup and missing-master SQL guards.

## SQL contract and safety

`database/central_db/registration.sql.tpl` adapts the orchestration in the supplied `Central_DB_Register_Report_Metadata.sql`, rather than reinstalling any of its historical prerequisites. It uses the existing session/role/object guards, transaction-owned code lock, procedure output parameters, active-row/ownership checks, metadata conflict checks, explicit type configuration, mapping verification and final transaction-state verification. Original sample rows, reservations and historical baseline assertions are excluded.

Installed contracts expected on SQL Server 2012 / compatibility level 110:

| Operation | Existing SQL Server contract |
|---|---|
| New master | `dbo.usp_RegisterReport`, `@Code OUTPUT`, `@EmitResult=0` |
| Existing master validation | `dbo.usp_ValidateCode`, lookup in `dbo.consol_data` |
| Logical tables / target columns | `dbo.usp_RegisterReportTable`, `dbo.usp_RegisterReportColumn` |
| Type configuration | `dbo.usp_ConfigureReportColumnType`, `@ApplyToShared=0`, `@PreviewOnly=0` inside enclosing transaction |
| Source identity hierarchy | `dbo.usp_RegisterSourceDatabase`, `dbo.usp_RegisterSourceTable`, `dbo.usp_RegisterSourceColumn` |
| Dependency mapping | `dbo.usp_RegisterColumnMapping` |
| Optional physical synchronization | `dbo.usp_SyncReportColumns`, `@PreviewOnly=0`, `@Execution_ID OUTPUT`, inside enclosing transaction |
| Administrative prerequisites | `dbo.usp_CodeLock`, `dbo.ufn_Phase6B_FKGroup`, installed phases 3, 6A, 6B, 6C/6D |

The templates use SQL Server 2012 `THROW`, table variables, WHILE loops and `FOR XML PATH`. They do not use SQL JSON functions, `STRING_AGG`, `CREATE OR ALTER`, permanent local identifiers, direct metadata INSERT/UPDATE or client-supplied DDL. Unicode literals escape quotes; batch/SQLCMD command lines are rejected. SQL fragments are stored values, not executed statements. Never enable SQLCMD mode when executing downloaded scripts, as client-side substitution is outside SQL literal escaping.

Types follow the supplied contract: byte lengths for char/varchar/binary/varbinary; UTF-16 byte-pairs for nchar/nvarchar; MAX (-1) only for varchar/nvarchar/varbinary; decimal precision 1–38, scale 0–precision; float precision 1–53; time/datetime2/datetimeoffset scale 0–7. Column order is positive. Default nullability is true. Unconfigured types can be registered but block physical synchronization. Executable defaults, protected physical names (`DataID`, `InsertedAt`, `Report_Table_Code`), client-provided canonical codes and duplicate dependencies are rejected.

Names shared within one draft/master must have the same configured type and nullability. Local case folding is a precheck; SQL Server's actual collation and installed procedures remain authoritative. No cross-master merging is performed. The supplied synchronization procedure validates **all active definitions of the selected master**, including peers absent from this draft. It skips matching physical columns, adds missing columns, blocks conflicts/unconfigured peers and unsafe NOT NULL additions to populated tables, and performs no ALTER/DROP/rename. DevAtlas does not silently apply types to existing peers; an incompatible existing configuration fails for DBA review. Nullability, FK ownership and physical safety must also pass the installed server contract.

Server-returned identifiers are checked for prefix, format, nonzero suffix, ownership and relationship consistency. Imported XML is an **administrator attestation**, not a signature or independently verified database proof. UUID/fingerprint checks catch mismatches and stale files; a reviewer able to fabricate or edit evidence could falsify an attestation. Restrict Review, retain SQL/XML in your administrative evidence process and verify final outcomes in SSMS. DevAtlas never claims a live verification, distributed transaction, guaranteed server freshness or successful registration merely because it generated SQL.

## Storage, API and future integration

PostgreSQL tables: `centraldb_drafts`, `centraldb_versions`, `centraldb_approvals`, `centraldb_exports`, `centraldb_imports`. Foreign keys bind exports/approvals to immutable versions; SQL text, fingerprint, actors, decisions and imported payloads remain available for audit. Approval consumption, export creation and status imports are transactional. Per-draft row locks and export request advisory locks protect races. Back up these tables with the existing application DB. They contain business metadata; use existing database backup access controls.

The shared Audit module recognizes `centraldb`; browser/API requests are logged by existing middleware without storing document contents. Local workflow tables additionally record approval/import actors and timestamps. Imported errors may contain SQL Server object names, so evidence access follows draft ownership/Review rules. Snapshot inventory is shared only with Central DB View users.

Routes: `/modules/centraldb/`, `/modules/centraldb/api?action=...`, plus legacy `index.php`/`api.php` compatibility. Authentication, explicit action permissions, POST method checks and CSRF protect mutation/download endpoints.

| Permission | Actions |
|---|---|
| View | state, get_draft (owner/reviewer), get_version, evidence, local validate_report, lookup_report, excel_template |
| Create or Edit | preview_excel (preview only, POST/CSRF required) |
| Create | save_draft (new) |
| Edit | save_draft (existing, owner/admin) |
| Export | generate_sql, download |
| Export + Review | export_snapshot |
| Review | approve_commit, import_result |

`CentralDbRepository` depends on `CentralDbIntegration`, with `CentralDbOfflineIntegration` as the default injected transport. The interface supplies Registration, Snapshot and ReadResult contracts; Report Designer speaks the repository API, not a driver. A later direct adapter can supply the same normalized evidence/lifecycle, add explicit execution APIs and connection-specific authorization behind this boundary, and keep the designer and draft model. It must still consume all result sets, check outcomes and reconcile evidence; implementing a connection does not justify marking generated scripts executed. No dormant SQL Server connection is attempted today.

## Verification

```text
php tests/central-db.php
node --check assets/js/centraldb.js
php tests/route-urls.php
php tests/custom-roles.php
php tests/workspace-experience.php
```

The PHP suite creates/drops a random PostgreSQL schema, exercises migration repeatability, type contracts, source mapping, permissions, concurrency/version guards, approvals, exports, imports, rollback/commit separation, malformed XML and evidence replay. It uses synthetic identifiers only inside disposable fixtures. It does not call SQL Server.

Browser fixture: create a separate PostgreSQL database named exactly `centraldb_fixture`, configure a disposable DevAtlas PHP server to use it, apply `database/schema.sql`, then run `CDB_ALLOW_TEST_SEED=1 php tests/central-db-web-fixture.php` in that server environment. This opt-in seed refuses other database names. Run `CDB_TEST_BASE=http://127.0.0.1:18311/AnalystToolkit python tests/central-db-browser.py` with Playwright/Chromium installed. Browser tests cover real logins, design, save, download, access/method/CSRF checks, version history and responsive layout. Remove the fixture server/database after testing.

Installer checks: `python tests/central-db-installer.py` uses temporary synthetic installations with migrations skipped. Set `CDB_TEST_PWSH` and `CDB_TEST_PHP` if the executables are not on PATH. It checks in-place integration, retained customization, repeatability, flat release JSON, private backups and failure before writes. Windows PowerShell 5.1 compatibility is maintained in the script; this run used PowerShell 7 on Linux with PHP 8.3.

No live SQL Server 2012 instance was available for this implementation. Generated SQL follows the supplied procedure signatures and reference batch; an administrator must run a rollback export against the actual installed contracts before approving commit. Historical setup scripts and the private handoff bundle are intentionally not deployed.
