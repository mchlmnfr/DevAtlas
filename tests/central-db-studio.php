<?php
/** Disposable PostgreSQL integration, authorization, evidence and concurrency regression checks. */
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
define('DEVATLAS_CI',true);
session_set_save_handler(static fn()=>true,static fn()=>true,static fn()=>'',static fn()=>true,static fn()=>true,static fn()=>0);
require_once __DIR__.'/../lib/CentralDbStudio.php';
require_once __DIR__.'/../lib/Permissions.php';
require_once __DIR__.'/../lib/Audit.php';
require_once __DIR__.'/../lib/helpers.php';
require_once __DIR__.'/fixtures/central-db-studio.php';
set_exception_handler(static function(Throwable $e):void{fwrite(STDERR,get_class($e).': '.$e->getMessage()."\n".$e->getTraceAsString()."\n");exit(1);});
use DevAtlas\CentralDbStudio\Studio;
use DevAtlas\CentralDbStudio\Definition;
$db=Database::GetConnection('app');
function CdbActor(int $id):void{$_SESSION=['user_id'=>$id];Permissions::Reset();}
if(($argv[1] ?? '')==='--activate-worker'){
    $schema=$argv[2];if(!preg_match('/^cdbs_fixture_[a-f0-9]{12}$/D',$schema))exit(2);
    $db->query('SET search_path TO "'.$schema.'",public');CdbActor((int)$argv[5]);
    try{(new Studio($db))->Activate(['environment'=>'race','snapshot_id'=>$argv[3],'expected_current_id'=>null,'confirm'=>true]);echo 'OK';}
    catch(DomainException $e){echo 'CONFLICT';}exit;
}
$schema='cdbs_fixture_'.bin2hex(random_bytes(6));$checks=0;
function CdbCheck(bool $v,string $label):void{global $checks;if(!$v)throw new RuntimeException($label);$checks++;}
function CdbReject(callable $f,string $label):void{try{$f();}catch(InvalidArgumentException|DomainException $e){CdbCheck(true,$label);return;}CdbCheck(false,$label);}
function CdbDeny(callable $f,string $label):void{ob_start();try{$f();}catch(App\Http\ResponseComplete $e){ob_end_clean();CdbCheck(http_response_code()===403,$label);http_response_code(200);return;}ob_end_clean();CdbCheck(false,$label);}
function CdbWire(int $offset=-60,?string $id=null):string{$f=BuildFixture();$f['snapshot_id']=$id ?? Studio::Uuid();$f['captured_at_utc']=gmdate('Y-m-d\TH:i:s',time()+$offset).'.123Z';return Frame($f);}
try{
    $db->query(str_replace('toolkit',$schema,file_get_contents(__DIR__.'/../database/schema.sql')));
    $db->query(str_replace('toolkit',$schema,file_get_contents(__DIR__.'/../database/migration_20261203_central_db_studio.sql')));
    $db->query('SET search_path TO "'.$schema.'",public');
    $admin=(int)Database::Scalar($db->query("SELECT user_id FROM users WHERE role_key='admin' LIMIT 1"));
    $analyst=(int)Database::Scalar($db->query("INSERT INTO users(employee_id,password_hash,first_name,last_name,role_key) VALUES('cdbfixture','synthetic','Synthetic','Analyst','analyst') RETURNING user_id"));
    CdbActor($admin);$studio=new Studio($db);
    $studio->CreateEnvironment(['environment'=>'test','label'=>'Synthetic Test']);$studio->CreateEnvironment(['environment'=>'other','label'=>'Synthetic Other']);
    $import=$studio->Import('test',CdbWire());
    CdbCheck($studio->State('test')['environment']['current_snapshot_id']===null,'Import preview never silently activates.');
    $payload=Database::Scalar($db->query('SELECT payload_text FROM cdbs_snapshots WHERE id=?',[$import['id']]));
    CdbCheck(str_contains(json_decode($payload,true)['tables']['consol_data'][0]['Remarks'],"\0"),'Serialized JSON TEXT round-trips NUL without stripping metadata.');
    $sourceId=$import['snapshot_uuid'];$wire=CdbWire(-60,$sourceId);
    $oldPayload=json_decode($payload,true);
    // Reuse the exact wire, not a separately timestamped re-export with the same identifier.
    $f=BuildFixture();$f['snapshot_id']=$sourceId;$f['captured_at_utc']=$oldPayload['captured_at_utc'];
    CdbCheck($studio->Import('test',Frame($f))['id']===$import['id'],'Identical reimport is idempotent.');
    $f['tables']['consol_data'][0]['ReportName']=HexText('Different content');
    CdbReject(fn()=>$studio->Import('test',Frame($f)),'Same identifier with changed digest rejected.');
    CdbReject(fn()=>$studio->Import('test','broken snapshot'),'Invalid snapshot does not replace metadata.');
    $studio->Activate(['environment'=>'test','snapshot_id'=>$import['id'],'expected_current_id'=>null,'confirm'=>true]);
    CdbCheck($studio->State('test')['environment']['current_snapshot_id']===$import['id'],'Explicit activation updates the environment pointer.');
    CdbReject(fn()=>$studio->Activate(['environment'=>'other','snapshot_id'=>$import['id'],'expected_current_id'=>null,'confirm'=>true]),'Cross-environment activation rejected.');
    $older=$studio->Import('test',CdbWire(-120));
    CdbReject(fn()=>$studio->Activate(['environment'=>'test','snapshot_id'=>$older['id'],'expected_current_id'=>$import['id'],'confirm'=>true]),'Older snapshot requires separate explicit historical confirmation.');
    CdbReject(fn()=>$studio->Activate(['environment'=>'test','snapshot_id'=>$older['id'],'expected_current_id'=>null,'confirm'=>true,'allow_older'=>true]),'Stale activation preview rejected.');
    $row=['ReportTable'=>'T','ReportColumn'=>'A','SourceSchema'=>'TEST_A','SourceTable'=>'T','SourceColumn'=>'A'];
    $draft=$studio->SaveDraft(['environment'=>'test','report_code'=>'RPT-2026-001','rows'=>[$row]]);
    CdbCheck($draft['version']===1&&$studio->Draft($draft['id'])['definition']['rows'][0]===$row,'Draft version stores natural paths separately from authoritative identifiers.');
    CdbReject(fn()=>$studio->SaveDraft(['environment'=>'test','report_code'=>'RPT-2026-999','rows'=>[$row]]),'Missing master report rejected.');
    CdbReject(fn()=>$studio->SaveDraft(['environment'=>'other','report_code'=>'RPT-2026-001','id'=>$draft['id'],'expected_version'=>1,'rows'=>[$row]]),'Draft environment cannot be changed.');
    $preview=$studio->Export(['draft_id'=>$draft['id'],'version'=>1]);
    CdbCheck(str_contains($studio->Download($preview['id']),'@CommitChanges BIT = 0'),'Export defaults to rollback-only preview.');
    CdbCheck(!isset($studio->ExportDetail($preview['id'])['export']['sql_text']),'View endpoints never bypass SQL download permissions.');
    CdbReject(fn()=>$studio->Export(['draft_id'=>$draft['id'],'version'=>1,'mode'=>'commit','confirmation'=>'COMMIT']),'Commit export without approval rejected.');
    $studio->Approve(['draft_id'=>$draft['id'],'version'=>1,'confirm'=>true]);
    CdbReject(fn()=>$studio->Export(['draft_id'=>$draft['id'],'version'=>1,'mode'=>'commit']),'Approval alone does not replace explicit commit confirmation.');
    $commit=$studio->Export(['draft_id'=>$draft['id'],'version'=>1,'mode'=>'commit','confirmation'=>'COMMIT']);
    CdbCheck(str_contains($studio->Download($commit['id']),'@CommitChanges BIT = 1'),'Approved confirmed commit export generated.');
    $receipt=['environment'=>'test','export_id'=>$commit['id'],'version'=>1,'sql_sha256'=>$commit['sql_sha256'],'status'=>'committed','confirm'=>true];
    CdbReject(fn()=>$studio->Receipt(array_replace($receipt,['version'=>2])),'Receipt with wrong draft version rejected.');
    CdbReject(fn()=>$studio->Receipt(array_replace($receipt,['sql_sha256'=>str_repeat('0',64)])),'Receipt with wrong digest rejected.');
    CdbReject(fn()=>$studio->Receipt(array_replace($receipt,['environment'=>'other'])),'Receipt with wrong environment rejected.');
    CdbReject(fn()=>$studio->Receipt(array_replace($receipt,['export_id'=>$preview['id'],'sql_sha256'=>$preview['sql_sha256']])),'Preview export cannot receive a committed receipt.');
    $studio->Receipt($receipt);
    CdbCheck(count($studio->ExportDetail($commit['id'])['receipts'])===1,'Manual receipt is separate append-only evidence.');
    CdbReject(fn()=>$studio->Reconcile(['export_id'=>$commit['id'],'snapshot_id'=>$import['id']]),'Pre-export snapshot cannot confirm later observation.');
    $fresh=$studio->Import('test',CdbWire(2));
    $observation=$studio->Reconcile(['export_id'=>$commit['id'],'snapshot_id'=>$fresh['id']]);
    CdbCheck($observation['result']['status']==='observed_present'&&$observation['result']['rows'][0]['present_at_export'],'Reconciliation identifies preexisting paths without claiming causal execution.');
    $other=$studio->Import('other',CdbWire(2));
    CdbReject(fn()=>$studio->Reconcile(['export_id'=>$commit['id'],'snapshot_id'=>$other['id']]),'Cross-environment reconciliation rejected.');
    $v2=$studio->SaveDraft(['id'=>$draft['id'],'environment'=>'test','report_code'=>'RPT-2026-001','expected_version'=>1,'rows'=>[$row]]);
    CdbCheck($v2['version']===2&&count($studio->Draft($draft['id'])['versions'])===2,'Saving creates an immutable new version.');
    CdbReject(fn()=>$studio->SaveDraft(['id'=>$draft['id'],'environment'=>'test','report_code'=>'RPT-2026-001','expected_version'=>1,'rows'=>[$row]]),'Concurrent stale draft save rejected.');
    CdbReject(fn()=>$studio->Download($commit['id']),'Editing invalidates further downloads of old commit approval.');
    CdbReject(fn()=>$studio->Export(['draft_id'=>$draft['id'],'version'=>2,'mode'=>'commit','confirmation'=>'COMMIT']),'Old approval cannot authorize a new version.');
    $studio->Activate(['environment'=>'test','snapshot_id'=>$fresh['id'],'expected_current_id'=>$import['id'],'confirm'=>true]);
    CdbReject(fn()=>$studio->Approve(['draft_id'=>$draft['id'],'version'=>2,'confirm'=>true]),'Snapshot change requires draft rebase before approval.');
    foreach(['cdbs_snapshots'=>['id',$import['id'],'payload_text'], 'cdbs_exports'=>['id',$commit['id'],'sql_text']] as $table=>[$key,$id,$field]){
        try{$db->query("UPDATE $table SET $field='changed' WHERE $key=?",[$id]);CdbCheck(false,'Evidence update must fail.');}catch(CodeIgniter\Database\Exceptions\DatabaseException $e){CdbCheck(str_contains($e->getMessage(),'immutable'),'Immutable evidence protected by PostgreSQL.');}
    }
    CdbActor($analyst);CdbDeny(fn()=>$studio->State('test'),'Unpermitted role cannot browse module.');
    $db->query("UPDATE role_permissions SET is_allowed=TRUE WHERE role_key='analyst' AND module='centraldbstudio' AND permission='view'");Permissions::Reset();
    CdbCheck($studio->Browse('test','reports')['total']===2,'View role can browse imported report inventory.');
    CdbDeny(fn()=>$studio->Download($preview['id']),'View role cannot download SQL.');
    CdbDeny(fn()=>$studio->SaveDraft(['environment'=>'test','report_code'=>'RPT-2026-001','rows'=>[$row]]),'View role cannot create drafts.');
    CdbDeny(fn()=>$studio->Approve(['draft_id'=>$draft['id'],'version'=>2,'confirm'=>true]),'View role cannot approve.');
    CdbDeny(fn()=>$studio->CreateEnvironment(['environment'=>'blocked','label'=>'Blocked']),'Environment administration remains restricted.');
    CdbActor($admin);$studio->CreateEnvironment(['environment'=>'race','label'=>'Concurrent activation']);$race=$studio->Import('race',CdbWire());
    $authorityDraft=$studio->SaveDraft(['environment'=>'test','report_code'=>'RPT-2026-001','rows'=>[$row]]);
    $db->query("UPDATE role_permissions SET is_allowed=TRUE WHERE role_key='analyst' AND module='centraldbstudio' AND permission='review'");
    CdbActor($analyst);$studio->Approve(['draft_id'=>$authorityDraft['id'],'version'=>1,'confirm'=>true]);
    CdbActor($admin);$db->query("UPDATE role_permissions SET is_allowed=FALSE WHERE role_key='analyst' AND module='centraldbstudio' AND permission='review'");
    CdbReject(fn()=>$studio->Export(['draft_id'=>$authorityDraft['id'],'version'=>1,'mode'=>'commit','confirmation'=>'COMMIT']),'Revoked reviewer authority invalidates an otherwise matching approval.');
    $workers=[];
    for($i=0;$i<2;$i++){
        $pipes=[];$process=proc_open([PHP_BINARY,__FILE__,'--activate-worker',$schema,$race['id'],'unused',(string)$admin],[1=>['pipe','w'],2=>['pipe','w']],$pipes);
        if(!is_resource($process))throw new RuntimeException('Cannot start concurrent activation workers.');$workers[]=[$process,$pipes];
    }
    $out=[];foreach($workers as [$process,$pipes]){$out[]=trim(stream_get_contents($pipes[1]));$error=stream_get_contents($pipes[2]);foreach($pipes as $pipe)fclose($pipe);if(proc_close($process)!==0)throw new RuntimeException('Activation worker failed: '.$error);}
    sort($out);CdbCheck($out===['CONFLICT','OK'],'Concurrent activation allows one reviewed pointer update and rejects the stale request.');
    $events=$db->query('SELECT details_json::text FROM cdbs_events')->getResultArray();
    CdbCheck(!str_contains(Definition::Json($events),'Synthetic caf')&&!str_contains(Definition::Json($events),'Remarks'),'Audit evidence contains outcomes and IDs, not snapshot bodies.');
    echo "$checks assertions passed using a disposable PostgreSQL schema. No MSSQL connection used.\n";
}finally{$db->query('SET search_path TO public');$db->query('DROP SCHEMA IF EXISTS "'.$schema.'" CASCADE');}
