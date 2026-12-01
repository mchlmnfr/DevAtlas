<?php
/** Disposable PostgreSQL and synthetic XML fixtures; never calls Microsoft SQL Server. */
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
session_set_save_handler(static fn()=>true,static fn()=>true,static fn()=>'',static fn()=>true,static fn()=>true,static fn()=>0);
require_once __DIR__.'/../lib/CentralDbRepository.php';
set_exception_handler(static function(Throwable $e):void { fwrite(STDERR,$e->getMessage()."\n".$e->getTraceAsString()."\n");exit(1); });
$db=Database::GetConnection('app'); $schema='centraldb_fixture_'.bin2hex(random_bytes(5)); $checks=0;
function CdCheck(bool $ok,string $why):void { global $checks; $checks++; if (!$ok) throw new RuntimeException($why); }
function CdReject(callable $f,string $why):void { try { $f(); } catch(InvalidArgumentException|DomainException|OutOfBoundsException $e) { CdCheck(true,$why);return; } CdCheck(false,$why); }
function CdDoc():array { return ['report'=>['report_name'=>"Synthetic O'Brien report"],'tables'=>[['name'=>'SYNTHETIC_LOGICAL','columns'=>[['name'=>'SYNTHETIC_AMOUNT','data_type'=>'decimal','numeric_precision'=>19,'numeric_scale'=>4,'sources'=>[['server'=>'SYNTHETIC_SERVER_A','database'=>'SYNTHETIC_DB','schema'=>'dbo','table'=>'SYNTHETIC_SOURCE','column'=>'AMOUNT'],['server'=>'SYNTHETIC_SERVER_B','database'=>'SYNTHETIC_DB','schema'=>'dbo','table'=>'SYNTHETIC_SOURCE','column'=>'AMOUNT']]]]]]]; }
function CdXml(array $e,array $doc,string $status='PREVIEW_PASS'):string
{
    $x=new SimpleXMLElement('<centraldb/>');
    foreach (['protocol'=>'1','kind'=>'execution','export_id'=>$e['export_id'],'draft_id'=>$e['draft_id'],'draft_version'=>$e['draft_version'],'document_hash'=>$e['document_hash'],'mode'=>$e['mode'],'synchronize'=>$e['synchronize']?'1':'0','database'=>'central_db','server'=>'SYNTHETIC_SQLSERVER','recorded_at'=>'2026-12-01T09:00:00+08:00','status'=>$status] as $k=>$v) $x->addAttribute($k,(string)$v);
    if ($status==='FAILED') { $x->addAttribute('error_number','51815');return $x->asXML(); }
    if ($e['synchronize']) $x->addAttribute('sync_execution_id','00000000-0000-4000-8000-000000000001');
    $r=$x->addChild('report');$r->addAttribute('code',$doc['report']['existing_report_code']??'RPT-2026-001');$r->addAttribute('physical',strtolower(str_replace('-','_',(string)$r['code'])));
    $tables=$x->addChild('tables');$cols=$x->addChild('columns');$maps=$x->addChild('mappings');$n=0;$mapping=0;
    foreach ($doc['tables'] as $i=>$t) {
        $rtc='RTC-2026-'.str_pad((string)($i+1),3,'0',STR_PAD_LEFT);$r=$tables->addChild('table');
        foreach (['local_no'=>$i+1,'name'=>$t['name'],'code'=>$rtc] as $k=>$v) $r->addAttribute($k,(string)$v);
        foreach ($t['columns'] as $c) {
            $n++;$r=$cols->addChild('column');foreach (['local_no'=>$n,'name'=>$c['name'],'code'=>'RCC-2026-'.str_pad((string)$n,3,'0',STR_PAD_LEFT),'table_code'=>$rtc] as $k=>$v) $r->addAttribute($k,(string)$v);
            foreach (['data_type','data_length','numeric_precision','numeric_scale'] as $k) if ($c[$k]!==null) $r->addAttribute($k,(string)$c[$k]);
            $r->addAttribute('is_nullable',$c['is_nullable']?'1':'0');
            foreach ($c['sources'] as $s) {
                $mapping++;$r=$maps->addChild('mapping');foreach (['column_no'=>$n,'sbd'=>'SBD-2026-'.str_pad((string)$mapping,3,'0',STR_PAD_LEFT),'stc'=>'STC-2026-'.str_pad((string)$mapping,3,'0',STR_PAD_LEFT),'scc'=>'SCC-2026-'.str_pad((string)$mapping,3,'0',STR_PAD_LEFT)] as $k=>$v) $r->addAttribute($k,(string)$v);
                foreach (['server','database','schema','table','column'] as $k) if ($s[$k]!==null) $r->addAttribute($k,$s[$k]);
            }
        }
    }
    return $x->asXML();
}
function CdSnapshot(array $e):string
{
    $x=new SimpleXMLElement('<centraldb/>');
    foreach (['protocol'=>'1','kind'=>'snapshot','export_id'=>$e['export_id'],'document_hash'=>$e['document_hash'],'mode'=>'snapshot','status'=>'SNAPSHOT','database'=>'central_db','server'=>'SYNTHETIC_SQLSERVER','recorded_at'=>'2026-12-01T09:00:00+08:00'] as $k=>$v) $x->addAttribute($k,$v);
    $data=['reports'=>['report',['code'=>'RPT-2026-002','name'=>'Synthetic imported master','physical'=>'rpt_2026_002']],
        'tables'=>['table',['code'=>'RTC-2026-002','report_code'=>'RPT-2026-002','name'=>'SYNTHETIC','active'=>'1']],
        'columns'=>['column',['code'=>'RCC-2026-002','table_code'=>'RTC-2026-002','name'=>'SYNTHETIC_COLUMN','data_type'=>'int','active'=>'1','is_nullable'=>'1']],
        'databases'=>['database',['code'=>'SBD-2026-002','schema'=>'dbo','active'=>'1']],
        'sources'=>['source',['code'=>'STC-2026-002','database_code'=>'SBD-2026-002','name'=>'SYNTHETIC_SOURCE','active'=>'1']],
        'source_columns'=>['source_column',['code'=>'SCC-2026-002','table_code'=>'STC-2026-002','name'=>'SYNTHETIC_SOURCE_COLUMN','active'=>'1']],
        'mappings'=>['mapping',['rcc'=>'RCC-2026-002','scc'=>'SCC-2026-002']],
        'physical_columns'=>['physical_column',['report_code'=>'RPT-2026-002','name'=>'DataID','data_type'=>'bigint']]];
    foreach($data as $key=>[$tag,$attrs]) { $row=$x->addChild($key)->addChild($tag);foreach($attrs as $k=>$v)$row->addAttribute($k,$v); }
    return $x->asXML();
}
try {
    $db->query(str_replace('toolkit',$schema,file_get_contents(__DIR__.'/../database/schema.sql')));$db->query('SET search_path TO "'.$schema.'",public');
    $migration=str_replace('toolkit',$schema,file_get_contents(__DIR__.'/../database/migration_20261201_centraldb_offline.sql'));$db->query($migration);$db->query($migration);
    foreach (['author','reviewer','viewer','outsider'] as $role) {
        $db->query('INSERT INTO app_roles(role_key,role_name) VALUES(?,?)',['cd_'.$role,'Central fixture '.$role]);
        foreach (['view','create','edit','export','review'] as $p) $db->query('INSERT INTO role_permissions(role_key,module,permission,is_allowed) VALUES(?,?,?,?)',['cd_'.$role,'centraldb',$p,$role==='reviewer' || ($role==='author' && $p!=='review') || ($role==='viewer' && $p==='view')]);
        $users[$role]=(int)Database::Scalar($db->query("INSERT INTO users(employee_id,password_hash,first_name,last_name,role_key) VALUES(?,'fixture','Synthetic','Fixture',?) RETURNING user_id",['cd_'.$role,'cd_'.$role]));
    }
    $author=$users['author'];$reviewer=$users['reviewer'];$viewer=$users['viewer'];$outsider=$users['outsider'];$repo=new CentralDbRepository($db);$adapter=new CentralDbOfflineIntegration();
    CdCheck(!Permissions::UserCan($db,$outsider,'centraldb','view'),'Default deny is enforced.');
    CdCheck(Permissions::Operation('centraldb','api.php','approve_commit','POST')==='review','Commit approval maps to Review.');
    CdCheck(Permissions::Operation('centraldb','api.php','download','POST')==='export','Download maps to Export.');
    CdCheck(Permissions::Operation('centraldb','api.php','save_draft','POST',['draft_id'=>1])==='edit','Existing drafts map to Edit.');
    CdCheck(Permissions::Operation('centraldb','api.php','import_result','POST')==='review','Evidence imports map to Review.');
    $doc=CentralDbValidator::Document(CdDoc());CdCheck(count($doc['tables'][0]['columns'][0]['sources'])===2,'Many-to-many source dependencies survive normalization.');
    CdReject(fn()=>CentralDbValidator::Document('wrong-shape'),'Scalar metadata is a validation error.');
    foreach ([['nvarchar',4001,null,null],['varchar',0,null,null],['char',-1,null,null],['decimal',null,39,0],['decimal',null,10,11],['float',null,54,null],['datetime2',null,null,8],['int',1,null,null],['geography',null,null,null],[null,12,null,null]] as [$t,$l,$p,$s]) {
        $d=CdDoc();$d['tables'][0]['columns'][0]=['name'=>'SYNTHETIC_COLUMN','data_type'=>$t,'data_length'=>$l,'numeric_precision'=>$p,'numeric_scale'=>$s];CdReject(fn()=>CentralDbValidator::Document($d),'Invalid type parameters rejected.');
    }
    foreach ([['nvarchar',-1,null,null],['varchar',8000,null,null],['nchar',4000,null,null],['decimal',null,38,38],['float',null,53,null],['time',null,null,7]] as [$t,$l,$p,$s]) {
        $d=CdDoc();$d['tables'][0]['columns'][0]=['name'=>'SYNTHETIC_COLUMN','data_type'=>$t,'data_length'=>$l,'numeric_precision'=>$p,'numeric_scale'=>$s];CdCheck(CentralDbValidator::Document($d)['tables'][0]['columns'][0]['data_type']===$t,'Boundary type accepted.');
    }
    foreach (['DataID','insertedAT','REPORT_TABLE_CODE'] as $name) { $d=CdDoc();$d['tables'][0]['columns'][0]['name']=$name;CdReject(fn()=>CentralDbValidator::Document($d),'Protected column blocked.'); }
    $d=CdDoc();$d['tables'][]=$d['tables'][0];CdReject(fn()=>CentralDbValidator::Document($d),'Duplicate logical table rejected.');
    $d=CdDoc();$d['tables'][]=['name'=>'SECOND','columns'=>[['name'=>'SYNTHETIC_AMOUNT','data_type'=>'int']]];CdReject(fn()=>CentralDbValidator::Document($d),'Shared physical type conflict rejected.');
    $d=CdDoc();$d['tables'][0]['columns'][0]['sources'][]=$d['tables'][0]['columns'][0]['sources'][0];CdReject(fn()=>CentralDbValidator::Document($d),'Duplicate source dependency rejected.');
    foreach (["inert\nGO\nDROP TABLE nope", "inert\n:r dangerous.sql", "inert\n!! command"] as $text) { $d=CdDoc();$d['report']['remarks']=$text;CdReject(fn()=>CentralDbValidator::Document($d),'SSMS batch/command injection blocked.'); }
    $d=CdDoc();$d['tables'][0]['RTC']='RTC-2026-001';CdReject(fn()=>CentralDbValidator::Document($d),'Draft cannot assign canonical identifiers.');
    $d=CdDoc();$d['tables'][0]['columns'][0]['default_value']='GETDATE()';CdReject(fn()=>CentralDbValidator::Document($d),'Executable defaults are unsupported.');
    CdReject(fn()=>$repo->Save($outsider,['document'=>CdDoc()]),'Unauthorized create blocked.');
    $draft=$repo->Save($author,['document'=>CdDoc()]);$id=$draft['draft_id'];CdCheck($draft['version']===1 && is_int($id),'PostgreSQL draft identifier is numeric and separate.');
    CdReject(fn()=>$repo->Get($viewer,$id),'Other users cannot read private drafts.');
    CdCheck($repo->Get($reviewer,$id)['version']===1,'Reviewers can inspect drafts.');
    CdReject(fn()=>$repo->Save($reviewer,['draft_id'=>$id,'version'=>1,'document'=>CdDoc()]),'Review grant does not allow rewriting another author draft.');
    $same=$repo->Save($author,['draft_id'=>$id,'version'=>1,'document'=>CdDoc()]);CdCheck($same['version']===1,'Identical save is idempotent.');
    $opts=['draft_id'=>$id,'version'=>1,'request_id'=>Audit::Uuid()];$e=$repo->Export($author,$opts);
    CdCheck($e['mode']==='rollback' && $e['status']==='generated','Rollback-only is the default, with unconfirmed status.');
    CdCheck($repo->Export($author,$opts)['export_id']===$e['export_id'],'Export retries are idempotent.');
    $download=$repo->Download($author,$e['export_id']);$sql=$download['content'];
    CdCheck(str_contains($sql,"@CommitChanges bit=0") && str_contains($sql,"N'Synthetic O''Brien report'"),'Rollback mode and Unicode quote escaping are explicit.');
    CdCheck(str_contains($sql,'EXEC dbo.usp_CodeLock') && str_contains($sql,'@Code=@RPT OUTPUT'),'Server controls atomic registration and code allocation.');
    CdCheck(str_contains($sql,'@ApplyToShared=0') && str_contains($sql,'XACT_STATE()<>1 OR @@TRANCOUNT<>1'),'No silent peer reconfiguration or invalid commit.');
    CdCheck(strpos($sql,'RAISERROR')<strpos($sql,'SET XACT_ABORT ON'),'Existing caller transactions are refused before XACT_ABORT is enabled.');
    CdCheck(!preg_match('/OPENROWSET|OPENQUERY|CREATE OR ALTER|STRING_AGG|FOR JSON|JSON_VALUE|DROP TABLE/i',$sql),'Generator stays offline, nondestructive and SQL Server 2012 compatible.');
    CdCheck(str_contains($sql,"FOR XML PATH('centraldb')") && !str_contains($sql,'{{INPUT}}'),'Final XML evidence is generated.');
    CdReject(fn()=>$repo->Export($author,$opts+['mode'=>'commit']),'Commit cannot reuse rollback export settings.');
    CdReject(fn()=>$repo->Export($author,['draft_id'=>$id,'version'=>1,'mode'=>'commit','request_id'=>Audit::Uuid()]),'Unapproved commit blocked.');
    $approval=['draft_id'=>$id,'version'=>1,'reason'=>'Synthetic approval for testing','confirmation'=>'APPROVE COMMIT'];
    CdReject(fn()=>$repo->Approve($author,$approval),'Author without Review cannot approve.');
    CdReject(fn()=>$repo->Approve($reviewer,$approval),'Approval requires a matching imported rollback success.');
    $xml=CdXml($e,$doc);$parsed=$adapter->ReadResult($xml);CdCheck($parsed['data']['tables'][0]['code']==='RTC-2026-001','XML attribute parsing preserves authoritative fields.');
    CdReject(fn()=>$repo->Import($author,$e['export_id'],$xml),'Only reviewers may attest execution.');
    foreach ([['draft_version="1"','draft_version="2"'],['mode="rollback"','mode="commit"'],['synchronize="0"','synchronize="1"'],['SYNTHETIC_AMOUNT','DIFFERENT_AMOUNT'],['SYNTHETIC_SERVER_B','WRONG_SERVER'],[$e['document_hash'],str_repeat('a',64)],['table_code="RTC-2026-001"','table_code="RTC-2026-999"']] as [$from,$to]) CdReject(fn()=>$repo->Import($reviewer,$e['export_id'],str_replace($from,$to,$xml)),'Mismatched result rejected.');
    CdReject(fn()=>$repo->Import($reviewer,Audit::Uuid(),$xml),'Wrong export identity rejected.');
    $pass=$repo->Import($reviewer,$e['export_id'],$xml);CdCheck($pass['status']==='test_passed','Rollback success is tracked separately from commit.');
    CdCheck($repo->Import($reviewer,$e['export_id'],$xml)['duplicate'],'Identical import is idempotent.');
    CdCheck(!str_contains(json_encode($repo->Get($author,$id)['document']),'RPT-2026-001'),'Rollback-generated codes do not enter drafts as authoritative IDs.');
    CdReject(fn()=>$repo->Import($reviewer,$e['export_id'],CdXml($e,$doc,'FAILED')),'Conflicting evidence cannot overwrite history.');
    CdReject(fn()=>$repo->Approve($reviewer,array_replace($approval,['confirmation'=>'yes'])),'Explicit approval phrase required.');
    $a=$repo->Approve($reviewer,$approval);CdCheck(isset($a['approval_id']),'Explicit review approval recorded.');
    $changed=CdDoc();$changed['report']['remarks']='Second synthetic version';$v2=$repo->Save($author,['draft_id'=>$id,'version'=>1,'document'=>$changed]);
    CdCheck($v2['version']===2 && count($repo->Get($author,$id)['versions'])===2,'Versions are immutable and counted.');
    CdReject(fn()=>$repo->Export($author,['draft_id'=>$id,'version'=>2,'mode'=>'commit','request_id'=>Audit::Uuid(),'approval_id'=>$a['approval_id']]),'Stale test and approval cannot authorize a changed draft.');
    CdReject(fn()=>$repo->Save($author,['draft_id'=>$id,'version'=>1,'document'=>$changed]),'Stale saves rejected.');
    $opts2=['draft_id'=>$id,'version'=>2,'request_id'=>Audit::Uuid(),'synchronize'=>true];$e2=$repo->Export($author,$opts2);$doc2=$v2['document'];
    CdReject(fn()=>$repo->Approve($reviewer,array_replace($approval,['version'=>2,'synchronize'=>true])),'Physical option requires its own test.');
    $repo->Import($reviewer,$e2['export_id'],CdXml($e2,$doc2));
    CdReject(fn()=>$repo->Approve($reviewer,array_replace($approval,['version'=>2,'synchronize'=>false])),'Sync test cannot authorize metadata-only mode.');
    $a2=$repo->Approve($reviewer,array_replace($approval,['version'=>2,'synchronize'=>true]));
    $commitOpts=['draft_id'=>$id,'version'=>2,'mode'=>'commit','request_id'=>Audit::Uuid(),'approval_id'=>$a2['approval_id'],'synchronize'=>true];$commit=$repo->Export($author,$commitOpts);
    CdCheck($commit['mode']==='commit' && $commit['status']==='generated','Approved SQL export remains unconfirmed.');
    CdCheck($repo->Export($author,$commitOpts)['export_id']===$commit['export_id'],'Commit generation retry returns the same artifact.');
    CdCheck(str_contains($repo->Download($author,$commit['export_id'])['content'],'@CommitChanges bit=1'),'Approved commit is explicit in SQL.');
    CdCheck(str_contains($repo->Download($author,$commit['export_id'])['content'],"@ExpectedServer nvarchar(128)=N'SYNTHETIC_SQLSERVER'"),'Commit export is bound to the tested SQL Server.');
    CdReject(fn()=>$repo->Export($author,array_replace($commitOpts,['request_id'=>Audit::Uuid()])),'Duplicate outstanding commit export blocked.');
    $change3=$changed;$change3['report']['remarks']='Cannot mutate unresolved export';CdReject(fn()=>$repo->Save($author,['draft_id'=>$id,'version'=>2,'document'=>$change3]),'Draft with unconfirmed commit cannot change.');
    CdReject(fn()=>$repo->Import($reviewer,$commit['export_id'],CdXml($commit,$doc2)),'Preview status cannot confirm commit.');
    CdReject(fn()=>$repo->Import($reviewer,$commit['export_id'],str_replace('SYNTHETIC_SQLSERVER','ANOTHER_SQLSERVER',CdXml($commit,$doc2,'COMMITTED'))),'Commit evidence from another server is rejected.');
    $confirmed=$repo->Import($reviewer,$commit['export_id'],CdXml($commit,$doc2,'COMMITTED'));CdCheck($confirmed['status']==='committed','Only matching commit evidence confirms registration.');
    CdCheck($repo->Evidence($author,$commit['export_id'])['payload']['data']['report']['code']==='RPT-2026-001','Canonical identifiers are preserved in evidence, separate from local IDs.');
    $existing=CdDoc();$existing['report']=['existing_report_code'=>'RPT-2026-001'];CdCheck($repo->Save($author,['document'=>$existing])['version']===1,'Confirmed master can be selected for a new draft.');
    $snap=$repo->Export($reviewer,['mode'=>'snapshot','request_id'=>Audit::Uuid()]);$sx=CdSnapshot($snap);
    CdReject(fn()=>$repo->Import($reviewer,$snap['export_id'],$sx),'Snapshot requires actual-metadata attestation.');
    CdReject(fn()=>$repo->Import($reviewer,$snap['export_id'],str_replace('report_code="RPT-2026-002"','report_code="RPT-2026-999"',$sx),true),'Orphaned metadata rejected.');
    CdCheck($repo->Import($reviewer,$snap['export_id'],$sx,true)['status']==='snapshot_imported','Read-only metadata snapshot imports.');
    $existing['report']=['existing_report_code'=>'RPT-2026-002'];CdCheck($repo->Save($author,['document'=>$existing])['version']===1,'Imported existing master can be used without minting codes.');
    $existing['report']=['existing_report_code'=>'RPT-2026-999'];$unverified=$repo->Save($author,['document'=>$existing]);CdCheck($repo->Lookup($author,'RPT-2026-999')['status']==='unverified','Typed code stays unverified until SSMS execution.');
    $missing=$repo->Export($author,['draft_id'=>$unverified['draft_id'],'version'=>1,'request_id'=>Audit::Uuid()]);
    $missingXml=CdXml($missing,$unverified['document'],'FAILED');$missingXml=str_replace('status="FAILED"','status="REPORT_NOT_FOUND"',$missingXml);
    CdCheck($repo->Import($reviewer,$missing['export_id'],$missingXml)['status']==='failed','Missing report is imported as failure, never registration.');
    $missingSql=$repo->Download($author,$missing['export_id'])['content'];CdCheck(strpos($missingSql,"N'REPORT_NOT_FOUND'")<strpos($missingSql,'BEGIN TRANSACTION;'),'Missing master guard precedes registration transaction.');
    CdReject(fn()=>$repo->Export($author,['mode'=>'snapshot','request_id'=>Audit::Uuid()]),'Source inventory export requires Review as well as Export.');
    $failDraft=$repo->Save($author,['document'=>CdDoc()]);$failed=$repo->Export($author,['draft_id'=>$failDraft['draft_id'],'version'=>1,'request_id'=>Audit::Uuid()]);
    CdCheck($repo->Import($reviewer,$failed['export_id'],CdXml($failed,$doc,'FAILED'))['status']==='failed','Execution failures are explicit evidence.');
    $unconfigured=CdDoc();$unconfigured['tables'][0]['columns'][0]=['name'=>'UNCONFIGURED'];$u=$repo->Save($author,['document'=>$unconfigured]);
    CdReject(fn()=>$repo->Export($author,['draft_id'=>$u['draft_id'],'version'=>1,'synchronize'=>true,'request_id'=>Audit::Uuid()]),'Unconfigured types block physical synchronization.');
    CdCheck($repo->Export($author,['draft_id'=>$u['draft_id'],'version'=>1,'request_id'=>Audit::Uuid()])['mode']==='rollback','Unconfigured metadata can still be registered without physical sync.');
    foreach (['<broken','<!DOCTYPE centraldb [<!ENTITY x SYSTEM "file:///etc/passwd">]><centraldb/>','<centraldb protocol="2"/>'] as $bad) CdReject(fn()=>$adapter->ReadResult($bad),'Malformed/entity/unsupported XML rejected.');
    CdReject(fn()=>$adapter->ReadResult(str_repeat('x',10485761)),'Oversize XML rejected.');
    CdReject(fn()=>$adapter->ReadResult(mb_convert_encoding('<centraldb/>','UTF-16LE','UTF-8')),'UTF-16/null-byte XML is rejected; UTF-8 required.');
    CdCheck($repo->Version($author,$id,1)['document_hash']===$draft['document_hash'],'Original version still available after later commit.');
    CdCheck($repo->State($viewer)['drafts']===[],'Private drafts do not leak into another user overview.');
    CdCheck($repo->Download($reviewer,$snap['export_id'])['content']!=='' && !extension_loaded('sqlsrv'),'Full workflow needs no SQLSRV extension.');
    echo $checks." assertions passed (PostgreSQL and offline generator/import contracts; SQL Server was not contacted).\n";
} finally { $db->query('SET search_path TO toolkit,public');$db->query('DROP SCHEMA IF EXISTS "'.$schema.'" CASCADE'); }
