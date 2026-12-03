<?php
/** PostgreSQL-only module installation; never executes the reference SQL Server scripts. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
session_set_save_handler(static fn()=>true, static fn()=>true, static fn()=>'', static fn()=>true, static fn()=>true, static fn()=>0);
require_once __DIR__.'/../config/Database.php';
require_once __DIR__.'/../lib/MigrationRunner.php';
try {
    MigrationRunner::Run(Database::GetConnection('app'), __DIR__.'/../database/migration_20261203_central_db_studio.sql');
    echo "Central DB Studio installed under Data Management. Grant access through Roles & Permissions. No MSSQL connection was used.\n";
} catch (Throwable $error) {
    fwrite(STDERR, "Central DB Studio installation failed. Confirm PostgreSQL settings and migration prerequisites.\n");
    exit(1);
}
