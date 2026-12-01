<?php
/** Install PostgreSQL draft storage only; never connects to SQL Server. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__.'/../config/Database.php';
require_once __DIR__.'/../lib/MigrationRunner.php';
set_exception_handler(static function(Throwable $e): void { fwrite(STDERR,"Central DB migration failed: ".$e->getMessage()."\n"); exit(1); });
MigrationRunner::Run(Database::GetConnection('app'),__DIR__.'/../database/migration_20261201_centraldb_offline.sql');
echo "Central DB PostgreSQL draft storage installed. SQL Server has not been contacted.\n";
