<?php
/** Disposable PostgreSQL regression coverage for LWAP and preserved custom leave codes. */
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
session_set_save_handler(static fn()=>true,static fn()=>true,static fn()=>'',static fn()=>true,static fn()=>true,static fn()=>0);
require_once __DIR__.'/../lib/LeaveRequests.php';
require_once __DIR__.'/../lib/DailyLogReports.php';
require_once __DIR__.'/../lib/DailyLogsWorkbook.php';
$db=Database::GetConnection('app');$schema='lwap_fixture_'.bin2hex(random_bytes(5));$checks=0;
function LwCheck(bool $v,string $why):void{global $checks;$checks++;if(!$v)throw new RuntimeException($why);}
try{
    $sql=str_replace('toolkit',$schema,file_get_contents(__DIR__.'/../database/schema.sql'));
    $sql=str_replace("leave_type VARCHAR(4) CHECK (leave_type IN ('VL','SL','ML','EL','UT','LWAP'))","leave_type VARCHAR(2) CHECK (leave_type IN ('VL','SL','ML','EL','UT','BL'))",$sql);
    $db->query($sql);$db->query('SET search_path TO "'.$schema.'",public');
    $g=Database::Scalar($db->query("INSERT INTO org_groups(group_name) VALUES('LWAP fixture') RETURNING group_id"));
    $d=Database::Scalar($db->query("INSERT INTO org_divisions(group_id,division_name) VALUES(?,'Fixture') RETURNING division_id",[$g]));
    $dep=Database::Scalar($db->query("INSERT INTO org_departments(division_id,department_name) VALUES(?,'Fixture') RETURNING department_id",[$d]));
    $unit=Database::Scalar($db->query("INSERT INTO org_units(department_id,unit_name) VALUES(?,'Fixture') RETURNING unit_id",[$dep]));
    $author=(int)Database::Scalar($db->query("INSERT INTO users(employee_id,password_hash,first_name,last_name,role_key,unit_id) VALUES('lwap_author','fixture','LWAP','Author','analyst',?) RETURNING user_id",[$unit]));
    $head=(int)Database::Scalar($db->query("INSERT INTO users(employee_id,password_hash,first_name,last_name,role_key,unit_id) VALUES('lwap_head','fixture','LWAP','Head','section_head',?) RETURNING user_id",[$unit]));
    $legacy=(int)Database::Scalar($db->query("INSERT INTO daily_logs(user_id,activity_date,entry_kind,leave_type,leave_period,duration_hours,status) VALUES(?,'2026-10-20','leave','BL','WHOLE',8,'Reviewed') RETURNING log_id",[$author]));
    $db->query("CREATE TABLE centraldb_evidence_fixture(id integer PRIMARY KEY,note text); INSERT INTO centraldb_evidence_fixture VALUES(1,'retained')");
    $db->query("INSERT INTO role_permissions(role_key,module,permission,is_allowed) VALUES('analyst','centraldb','view',TRUE)");
    $migration=str_replace('toolkit',$schema,file_get_contents(__DIR__.'/../database/migration_20261202_lwap_retire_centraldb.sql'));
    $db->query($migration);$db->query($migration);
    LwCheck(Database::Scalar($db->query("SELECT leave_type FROM daily_logs WHERE log_id=?",[$legacy]))==='BL','Custom Birthday Leave and old approval preserved.');
    LwCheck((int)Database::Scalar($db->query("SELECT count(*) FROM role_permissions WHERE module='centraldb'"))===0,'Former module grants removed.');
    LwCheck(Database::Scalar($db->query('SELECT note FROM centraldb_evidence_fixture WHERE id=1'))==='retained','Stored former-module evidence is not deleted.');
    $db->query(str_replace('toolkit',$schema,file_get_contents(__DIR__.'/../database/migration_030_leave_ranges.sql')));
    $_SESSION=['user_id'=>$author];Permissions::Reset();
    $request=['date_from'=>'2026-10-26','date_to'=>'2026-10-27','leave_type'=>'LWAP','leave_period'=>'WHOLE','status'=>'Submitted','remarks'=>'Synthetic unpaid leave'];
    $id=LeaveRequests::Save($db,$author,$request);$row=LeaveRequests::Get($db,$author,$id);
    LwCheck($row['leave_type']==='LWAP' && $row['working_days']===2 && $row['total_hours']==16,'Four-character LWAP submits as a full date-range application.');
    LwCheck(DailyLogs::LEAVES['LWAP']==='Leave without Pay','Shared catalogs expose the requested label.');
    $calendar=LeaveRequests::Calendar($db,$author,['month'=>'2026-10']);
    LwCheck(count(array_filter($calendar['leaves'],fn($r)=>$r['leave_type']==='LWAP'))===2,'Calendar includes every LWAP working day.');
    $_SESSION=['user_id'=>$head];Permissions::Reset();
    LeaveRequests::ApproveBatch($db,$head,['requests'=>[['log_id'=>$id,'version'=>$row['version']]]]);
    LwCheck(LeaveRequests::Get($db,$head,$id)['status']==='Reviewed','Existing batch approval supports LWAP.');
    $report=DailyLogReports::Daily($db,$head,['unit_id'=>$unit,'date_from'=>'2026-10-26','date_to'=>'2026-10-27','status'=>'Reviewed']);
    LwCheck(str_contains(json_encode($report),'LWAP'),'Approved LWAP appears in report data.');
    $_SESSION=['user_id'=>$author];Permissions::Reset();
    $half=LeaveRequests::Save($db,$author,array_replace($request,['date_from'=>'2026-10-28','date_to'=>'2026-10-28','leave_period'=>'AM']));
    LwCheck(LeaveRequests::Get($db,$author,$half)['total_hours']==4,'LWAP supports half days without a new special workflow.');
    $rule=Database::Scalar($db->query("SELECT pg_get_expr(conbin,conrelid) FROM pg_constraint WHERE conrelid='daily_logs'::regclass AND conname='daily_logs_leave_type_check'"));
    LwCheck(str_contains($rule,"'BL'")&&str_contains($rule,"'LWAP'"),'Migration retains custom code checks while adding LWAP.');
    try{$db->query("INSERT INTO daily_logs(user_id,activity_date,entry_kind,leave_type,leave_period,duration_hours,status) VALUES(?,'2026-10-29','leave','NOPE','WHOLE',8,'Draft')",[$author]);LwCheck(false,'Unknown codes rejected.');}catch(\CodeIgniter\Database\Exceptions\DatabaseException $e){LwCheck(true,'Unknown leave codes remain rejected.');}
    LwCheck(!isset(Permissions::Capabilities()['centraldb'])&&!isset(Audit::Modules()['centraldb']),'Removed module is absent from active capability and navigation catalogs.');
    echo $checks." assertions passed.\n";
}finally{$db->query('SET search_path TO toolkit,public');$db->query('DROP SCHEMA IF EXISTS "'.$schema.'" CASCADE');}
