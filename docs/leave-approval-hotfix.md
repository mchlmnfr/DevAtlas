# Leaves batch approval hotfix - 2026-12-01.31

The existing batch approval controller calls `LeaveRequests::ApproveBatch()`. The older service file included in calendar patch 2026-11-12.28 omitted that method, causing the critical error on `POST /modules/leaves/api.php`. This hotfix restores the existing batch implementation and its request-version field while keeping Sunday-first calendar dates and current page-size preferences.

`ML` is now displayed as **Mandatory Leave** in the shared leave catalog and leave application selector. Its code, existing records, periods, hours and approval history are retained. There is no database migration or SQL update.

## Apply to WAMP

1. Download `patches/DevAtlas-leave-batch-mandatory-fix-2026-12-01.31.zip` from the private GitHub repository while signed in, using **Download raw**.
2. Extract it to a separate folder. Open PowerShell in that extracted folder.
3. Run:

   ```powershell
   powershell -NoProfile -ExecutionPolicy Bypass -File .\bin\Update-LeaveApprovalFix.ps1 -ProjectPath 'C:\wamp64\www\AnalystToolkit'
   ```

   The installer finds PHP on PATH or under the WAMP installation. If needed, supply `-PhpPath` with the actual PHP executable used by your installation. Add `-CheckOnly` to validate proposed changes without changing project files.

4. Restart Apache through WAMP, then reopen DevAtlas and press **Ctrl+F5**.

Run the included installer rather than copying an older complete Leaves controller or view over the installation. It adds the missing method, restores approval queue versions, adds the batch route only if absent, and updates the permission mapping and two labels in place. Installed calendar JS/CSS, the employee approval tree, existing controller actions, local leave types such as Birthday Leave, and other release history entries are retained.

If an earlier copy stopped at `Sort-Object` with `System.Object[]` and `System.Int32`, its release-history reader wrapped the Windows PowerShell JSON result in another array. That failure occurs before project writes. Use the corrected installer, or change `$history = @(ConvertFrom-Json -InputObject $originals['docs/releases.json'])` to `$history = ConvertFrom-Json -InputObject $originals['docs/releases.json']`, then rerun it. The corrected ZIP is available at the same download path.

Every edited PHP candidate is syntax-checked before any project file is changed. Original files are backed up beside the extracted installer under `bin/backups/leaves-<timestamp>-<id>`. An installation write failure restores files already written. Running the installer again makes no further changes when the fix is present.

## Approval behavior

- Select between one and 25 pending applications. Each selection includes the application's log ID and current version.
- One approval covers all working days in each selected application. Weekends and organization holidays remain excluded.
- The API requires POST, a valid CSRF token, and **Leaves View + Review**. Edit permission is not required to approve.
- Section boundaries and the Section Head self-approval exception remain in force.
- Duplicate application IDs, duplicate daily IDs from one application, missing applications, drafts, already approved applications, stale versions, changed working days and unauthorized selections are rejected.
- All selected applications are committed together. A failure rolls back statuses, reviewer information, timestamps and versions already changed within that batch.

## Source changes

The pull request updates:

```text
app/Controllers/LeavesController.php
app/Views/leaves/index.php
lib/DailyLogs.php
lib/LeaveRequests.php
lib/Permissions.php
docs/releases.json
```

It also includes the installer, its two payload files, this documentation and the expanded `tests/leaves.php` regression coverage. The downloadable ZIP contains the installer and payloads rather than full replacement PHP files, so local application customizations are preserved.

## Validation

Validation uses an isolated PostgreSQL/PHP installation with fictional accounts, never production leave records. It includes the leave workflow suite, the existing daily-log suite, PowerShell installer checks, real HTTP permission/CSRF/rollback checks, and the original employee-tree batch approval interface. Installer checks cover preflight-only operation, repeat installation, backups, failure before writes, custom leave types, existing calendar assets, newer local release entries, CRLF and UTF-8 content. PowerShell execution is tested with PowerShell 7 on Linux using a PHP syntax-check bridge; Windows PowerShell 5.1 compatibility is maintained in the script syntax, but your WAMP machine is not remotely modified or tested.

`pwsh -NoProfile -File tests/leave-hotfix-history.ps1` reproduces the original error and exercises the actual installer history block with both enumerated and non-enumerated JSON output. It checks multiple, single, empty and already installed histories, newer local releases, metadata preservation and flat JSON serialization without requiring PHP or a database.
