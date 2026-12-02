<?php
/** Apply the PostgreSQL leave-code upgrade and retire former module grants. */
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
session_set_save_handler(static fn()=>true,static fn()=>true,static fn()=>'',static fn()=>true,static fn()=>true,static fn()=>0);
require_once __DIR__.'/../config/Database.php';
require_once __DIR__.'/../lib/MigrationRunner.php';
set_exception_handler(static function(Throwable $e):void {fwrite(STDERR,'LWAP upgrade failed: '.$e->getMessage()."\n");exit(1);});
MigrationRunner::Run(Database::GetConnection('app'),__DIR__.'/../database/migration_20261202_lwap_retire_centraldb.sql');
echo "LWAP enabled. Former Central DB grants removed; stored records retained.\n";
