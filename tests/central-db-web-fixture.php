<?php
/** Explicit opt-in disposable browser accounts; never run against an application database. */
if (PHP_SAPI!=='cli' || getenv('CDB_ALLOW_TEST_SEED')!=='1') exit(1);
require_once __DIR__.'/../config/Database.php';
$db=Database::GetConnection('app');
if (Database::Scalar($db->query('SELECT current_database()'))!=='centraldb_fixture') throw new RuntimeException('Browser seed requires the disposable centraldb_fixture database.');
$db->query(file_get_contents(__DIR__.'/../database/migration_20261201_centraldb_offline.sql'));
$db->query('UPDATE system_settings SET password_expiry_days=0,smtp_host=NULL');
foreach (['author','reviewer','denied'] as $role) {
    $key='cdb_test_'.$role;
    $db->query('INSERT INTO app_roles(role_key,role_name) VALUES(?,?) ON CONFLICT(role_key) DO NOTHING',[$key,'Central DB test '.$role]);
    foreach(['view','create','edit','export','review'] as $p) $db->query('INSERT INTO role_permissions(role_key,module,permission,is_allowed) VALUES(?,?,?,?) ON CONFLICT(role_key,module,permission) DO UPDATE SET is_allowed=EXCLUDED.is_allowed',[$key,'centraldb',$p,$role==='reviewer' || ($role==='author' && $p!=='review')]);
    $db->query("INSERT INTO users(employee_id,password_hash,first_name,last_name,role_key,must_change_password,password_changed_at) VALUES(?,?,?,'Fixture',?,FALSE,NOW()) ON CONFLICT(employee_id) DO UPDATE SET password_hash=EXCLUDED.password_hash,must_change_password=FALSE,password_changed_at=NOW()",['central_'.$role,password_hash('CentralFixture123!',PASSWORD_BCRYPT),'Central '.$role,$key]);
}
echo "Disposable Central DB browser accounts ready.\n";
