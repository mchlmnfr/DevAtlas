# LWAP and Central DB retirement — 2026-12-02.35

Adds `LWAP — Leave without Pay` and removes the Central DB module introduced by the .32–.34 patches. Data Conversion is a separate existing module and remains available.

## Apply to WAMP

Extract the patch to a separate folder. From that extracted folder run:

```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File .\bin\Update-Lwap-RetireCentralDb.ps1 -ProjectPath 'C:\wamp64\www\AnalystToolkit'
```

Pass `-PhpPath 'C:\actual\php.exe'` if discovery picks the wrong PHP executable. Use the PHP 8.1+ executable configured for DevAtlas. The script resolves its payload in the script body, avoiding the former Windows PowerShell parameter-default problem. It backs up changed/deleted files under the private `writable/backups` folder, stages and lints PHP before applying changes, and invokes the PostgreSQL migration. If file application or migration fails, it restores the original application files. The migration is transactional. Restart Apache through WAMP and press Ctrl+F5 afterward.

The ZIP contains installer payloads and the new migration, not full replacements for customized DailyLogs, Leaves, Permissions, Audit, navigation or routes. The updater adds LWAP to existing leave arrays in place and removes recognized Central DB integration blocks. Unrecognized integration is reported before writing files. It preserves custom options such as BL and does not replace calendar JavaScript/CSS, batch approval code or employee-tree controllers/helpers. The listed module files are removed only after backup. Empty module-specific folders are removed so Apache can use its normal route fallback; nonempty unlisted folders are retained. Running the updater again is a no-op apart from repeatable database checks.

`-SkipMigration` is intended for installer regression fixtures only. LWAP cannot be used on a narrow/old database schema until `php bin/install-lwap-retire-centraldb.php` succeeds. A normal installation applies the migration automatically.

## Leave behavior

LWAP uses existing AM/PM (4-hour), whole-day (8-hour), working-day range, overlap, department/section access, return/review and batch approval rules. It appears in the calendar and report data through the existing shared catalog. This change adds an unpaid leave classification; it does not introduce payroll calculations or change salary deduction policies.

The migration widens `daily_logs.leave_type` to four characters only if the installed character column is narrower. Wider/text columns are retained. It extends checks that reference only the leave-code column to allow LWAP, preserving their existing code definitions, including custom BL entries. Checks involving other fields remain intact. Existing requests, hours, identifiers, approval states and dates are unchanged. Fresh installations use the updated schema; both existing leave/daily-log installers apply the new migration.

## Retired module

Central DB routes, navigation, capability catalog, controllers, views, services, assets, installers, templates and its old source patch archives are removed. Existing `centraldb` grants are removed by the migration. Former PostgreSQL draft/version/export/import tables and historical audit events are retained as records; this updater does not DROP them or contact SQL Server. Historical release entries describe earlier deliveries, while .35 records retirement. Removal backups are private to the application writable area. The separate Data Dictionary, ERD Generator and Data Conversion modules are preserved.

## Validation

`php tests/lwap.php` uses a disposable PostgreSQL schema to test a legacy two-character code column, custom BL preservation, migration repeatability, LWAP ranges/half days, calendar, batch approval, reports and rejection of unknown codes. `tests/lwap-installer.py` requires PowerShell and PHP, accepts `LWAP_TEST_PWSH`/`LWAP_TEST_PHP`, and tests a temporary prior-module integration with actual employee-tree assets; migrations are skipped for this file-only fixture. `tests/lwap-browser.py` accepts `LWAP_TEST_BASE` pointing to an isolated server with the synthetic leaveemployee account (password LeaveFixture123!, assigned a section and Leaves View/Create access). Never point browser fixtures at production.

Validated: 12 LWAP database/workflow assertions, 9 updater assertions, 9 browser assertions, 97 existing leave assertions, 38 route assertions, 45 role assertions and 77 workspace checks. Changed PHP files passed syntax checks. Windows PowerShell-compatible syntax was exercised using PowerShell 7 on Linux; native Windows PowerShell execution was not available in this environment.
