# Data Management / Data Conversion

This patch integrates `centraldb_consol_importer_noduplicates` into DevAtlas. It adds the **Data Management → Data Conversion** sidebar entry, CodeIgniter routes, session authentication, role permissions, upload validation, previews and SQL downloads.

## Install on WAMP

1. Back up the matching existing files, then copy the patch's `app`, `assets`, `bin`, `database`, `docs`, `lib` and `modules` folders into `C:\wamp64\www\AnalystToolkit`, preserving their paths. The ZIP contains only added or changed files.
2. From the project directory, run the installer using the WAMP PHP executable (or `php` if the correct PHP version is on PATH):

   ```powershell
   Set-Location 'C:\wamp64\www\AnalystToolkit'
   php .\bin\install-data-conversion.php
   ```

   The installer registers View, Create and Export permissions in DevAtlas's PostgreSQL database. It is safe to run again and preserves existing grants. Its migration has a descriptive date-based filename, so it does not replace a local `migration_032` or any Birthday Leave customization.
3. Sign in as an Administrator. Open **Data Management → Data Conversion**, or visit `http://localhost/AnalystToolkit/modules/dataconversion/`. Use Ctrl+F5 after copying the patch. The shared asset helper also changes the JS/CSS cache key when their contents change.
4. In **Roles & Permissions**, grant **View**, **Create** and **Export** to the roles that should use the converter. Other roles start without access. View is required before Create or Export applies.

PHP 8.1+ is required by DevAtlas. Excel uploads also need `zip`, `XMLReader` and `SimpleXML`; enable them in WAMP's active PHP configuration if missing, then restart Apache. No new Composer dependency is needed.

The module accepts up to 25 MB per file and shows the effective PHP upload limit on screen. To use the full limit, configure `upload_max_filesize = 25M` and `post_max_size = 64M` in the active Apache PHP configuration, then restart Apache. PHP memory and request time limits still apply. The private CodeIgniter `writable` directory must remain writable by Apache and protected from direct HTTP access; DevAtlas already supplies its deny rule.

## Use

### Report consolidation

Upload UTF-8 CSV or `.xlsx` for `central_db.dbo.consol_data`. Download the CSV template from the module for an example with fictional data.

- Required header: `ReportName`. `ReportCode` may be omitted entirely or left blank. The CSV template has no ReportCode column.
- Optional headers: `SMFCode`, `Recipient`, `Department`, `GroupCode`, `Frequency`, `Schedule`, `Fields`, `SourceSystem`, `Remarks`.
- The workbook's aliases, including `Report_Code`, `SMF Numbers`, `Data Extract Files (name of report)`, `Group` and `Source`, map to the database column names.
- When supplied, `ReportCode` must match `RPT-0000-000`. Duplicate nonblank codes in the selected source records are rejected; multiple blank codes are allowed. `ReportName` is limited to 500 characters and the supplied optional column lengths are checked.
- Input `TableName` and `InsertedAt` values are excluded. For code-free rows, both ReportCode and TableName are omitted from the INSERT: the existing SQL Server automatic-code trigger assigns them. The preview shows “Assigned in SQL Server.” For supplied codes, TableName is derived (`RPT-2026-001` → `rpt_2026_001`); InsertedAt uses the destination default.
- Excel defaults to all report worksheets, excluding `Summary Count Per Dept`. After validation, choose one report worksheet or all report worksheets.
- The download uses SQL Server 2012-compatible transactions and one INSERT per record. Supplied-code rows skip an existing ReportCode **or** TableName. Code-free rows skip identical metadata across SMFCode, ReportName, Recipient, Department, GroupCode, Frequency, Schedule, Fields, SourceSystem and Remarks, with NULL-safe comparison under the destination collation. Matching only the name is insufficient; changed metadata inserts a new report, not an update. Repeated identical code-free records in the same file are also skipped.

Code-free rows require an enabled **INSTEAD OF INSERT** automatic-code trigger on `dbo.consol_data`, which must preserve the uploaded metadata and assign a valid ReportCode and mapped TableName. The script checks for an enabled INSERT trigger before writing, then verifies each inserted row and its assigned identifiers; an unrelated trigger cannot pass the post-insert checks without producing the expected row. Supplied codes must be honored by the existing trigger. Missing triggers, failed allocation or invalid mappings cause the transaction to roll back. No trigger name is assumed, and no triggers, tables or schemas are created or altered. No identifier is allocated in DevAtlas and no registration procedure is called.

Run the downloaded script in a fresh SSMS session with SQLCMD mode off, using an account permitted to insert and inspect the trigger metadata. Successful execution commits the import, then returns inserted/skipped counts and assigned identifiers for inserted records; skipped rows have no asserted identity. The converter does not execute or confirm SQL Server registration. Review the script before execution. SQLCMD command lines and standalone GO lines inside metadata are rejected; ordinary embedded line breaks are preserved.

### Existing SQL Server table

Choose a `schema.table` and upload CSV. Supported delimiters: comma, semicolon, tab and pipe. The schema defaults to `dbo` if omitted.

Optionally download the read-only schema export query, run it in the destination SQL Server database, export its results to UTF-8 CSV with headers, and upload that snapshot. It checks that the table and columns exist and excludes identity/computed inserts. The snapshot is not a data-type validator.

Generic conversion excludes `ReportCode` and `TableName`, preserves nonblank text, converts blank values to NULL, escapes Unicode string literals, and creates transaction-wrapped INSERT batches of 500 rows. Generic tables need their own unique keys or trigger rules for duplicate prevention; the converter cannot infer those keys.

### Preview, downloads and temporary files

Only the first five records appear in the preview, with long values shortened for display. Downloads retain complete values, including embedded line breaks. Excel formula cells use saved cached values and are never evaluated. Recalculate and save the workbook in Excel if a formula has no saved value. Excel serial dates are not reformatted; use the intended textual values in the source. Legacy `.xls` files are not supported.

Limits: 100,000 data records, 1,024 columns, 100 worksheets, 200,000 populated Excel cells, 80 MB total uncompressed XLSX content, 16 MB per workbook component and 128 MB generated SQL. Workbooks with XML entities, external worksheet references, invalid cell addresses or malformed content are rejected.

Sources and generated SQL stay under private `writable/data-conversion/<random-job-id>/`. Access belongs to the signed-in session and expires one hour after the upload. Clear upload removes the current files; replacement removes the prior upload. Expired files are removed when accessed, and older abandoned folders are pruned during later uploads. Previews and uploaded records are not written to application or audit logs.

DevAtlas generates the script for you to review and run in SQL Server. Conversion does not connect to the destination database or execute generated SQL.

## Optional ReportCode update — 2026-12-02.36

For an existing Data Conversion installation, extract the affected-files ZIP into a separate folder, open PowerShell in that extracted folder, and run:

```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File .\bin\Update-DataConversion.ps1 -ProjectPath 'C:\wamp64\www\AnalystToolkit' -PatchPath (Get-Location).Path
```

If PHP is not discovered on PATH or in WAMP, add `-PhpPath 'C:\wamp64\bin\php\<your-version>\php.exe'` using the actual installed path. The updater validates PHP syntax before applying files, backs up replaced files under private `writable/backups`, merges this release into the existing flat release history and restores replaced files if copying fails. It preserves other module assets and requires no database migration. Run it from the extracted patch folder, not the application root. Restart Apache through WAMP and press Ctrl+F5 afterward.

Changed application files: `app/Controllers/DataconversionController.php`, `app/Views/dataconversion/index.php`, `assets/js/data-conversion.js`, `lib/DataConversion.php`, `lib/DataConversion/consol.php`, `lib/DataConversion/lib.php`, this document and the new What's New entry. The ZIP includes the updater, its release payload and regression tests. Existing generic conversion is unchanged. The retired Central DB module remains removed; report consolidation is part of Data Conversion.

## Regression checks

Run `php tests/data-conversion.php` with PHP 8.1+, zip, XMLReader and SimpleXML. This exercises CSV/XLSX parsing and SQL-generation contracts without contacting SQL Server. `tests/data-conversion-browser.py` uses Playwright and a disposable DevAtlas fixture with the synthetic analyst account; configure `DATA_CONVERSION_TEST_BASE`. `tests/data-conversion-installer.py` exercises the PowerShell updater with temporary project copies. Configure `DATA_CONVERSION_TEST_PWSH` and `DATA_CONVERSION_TEST_PHP` when executables are not on PATH.

The generated script was not executed against a live SQL Server in these offline checks. The destination's actual trigger implementation remains an execution prerequisite.
