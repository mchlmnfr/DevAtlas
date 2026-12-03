<?php
/** Pure offline definition, SQL and reconciliation checks. No database or driver. */
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
foreach(['Definition','SnapshotImporter','SqlGenerator','Reconciler','DefinitionImport'] as $name) require_once __DIR__.'/../lib/CentralDbStudio/'.$name.'.php';
require_once __DIR__.'/fixtures/central-db-studio.php';
use DevAtlas\CentralDbStudio\Definition;
use DevAtlas\CentralDbStudio\SqlGenerator;
use DevAtlas\CentralDbStudio\SnapshotImporter;
use DevAtlas\CentralDbStudio\Reconciler;
use DevAtlas\CentralDbStudio\DefinitionImport;
$checks=0;
function CdbU(bool $v,string $label):void{global $checks;if(!$v)throw new RuntimeException($label);$checks++;}
function CdbUR(callable $f,string $label):void{try{$f();}catch(InvalidArgumentException $e){CdbU(true,$label);return;}CdbU(false,$label);}
$context=['export_id'=>'11111111-2222-4333-8444-555555555555','draft_id'=>'11111111-2222-4333-8444-555555555556','snapshot_id'=>'11111111-2222-4333-8444-555555555557','environment'=>'test','version'=>1];
$rows=[['ReportTable'=>" O'Brien 😀 ",'ReportColumn'=>'Balance','SourceSchema'=>null,'SourceTable'=>null,'SourceColumn'=>null]];
$sql=SqlGenerator::Generate('RPT-2026-001',$rows,false,$context);
CdbU(str_contains($sql,"N'O''Brien 😀'")&&str_contains($sql,'@CommitChanges BIT = 0'),'Preview is default and Unicode literals are escaped.');
$template=file_get_contents(__DIR__.'/../database/central-db-studio/register-definition.sql');
CdbU(substr($sql,strpos($sql,'-- SECTION 2:'))===substr($template,strpos($template,'-- SECTION 2:')),'Approved registration engine is preserved byte-for-byte.');
CdbU(str_contains(SqlGenerator::Generate('RPT-2026-001',$rows,true,$context),'@CommitChanges BIT = 1'),'Commit switch only changes generated input.');
CdbU(str_contains($sql,'Master report does not exist')&&str_contains($sql,'PREVIEW_PASS'),'Live report guard and provisional preview status remain present.');
CdbUR(fn()=>Definition::ReportCode('RPT-2026-000'),'Zero sequence rejected.');
CdbUR(fn()=>Definition::Name(str_repeat('😀',65),true),'UTF-16 SQL name length counts surrogate pairs.');
CdbU(Definition::Name(str_repeat('😀',64),true)===str_repeat('😀',64),'128 UTF-16 units accepted.');
CdbUR(fn()=>Definition::Name("Name\nGO",true),'Control and batch command lines cannot enter names.');
CdbUR(fn()=>Definition::Name('$(ReplaceMe)',true),'SQLCMD substitutions cannot alter generated literals.');
$hostile=SqlGenerator::Generate('RPT-2026-001',[['ReportTable'=>"Name'); DROP TABLE X;--"]],false,$context);
CdbU(str_contains($hostile,"N'Name''); DROP TABLE X;--'"),'SQL-looking metadata remains a quoted Unicode literal.');
CdbUR(fn()=>Definition::Rows([['ReportTable'=>'T','ReportColumn'=>'C','SourceSchema'=>'S']]),'Partial source path rejected.');
CdbUR(fn()=>Definition::Rows([['ReportTable'=>'T','SourceSchema'=>'S','SourceTable'=>'T','SourceColumn'=>'C']]),'Source path without report column rejected.');
CdbUR(fn()=>Definition::Rows(array_merge($rows,$rows)),'Duplicate normalized row rejected.');
CdbUR(fn()=>Definition::Rows([['ReportTable'=>'T','arbitrary'=>'SQL']]),'Unknown definition field rejected.');
$many=[];for($i=0;$i<1001;$i++)$many[]=['ReportTable'=>'T','ReportColumn'=>'Column_'.$i];
CdbU(substr_count(SqlGenerator::Generate('RPT-2026-001',$many,false,$context),'INSERT @Input (')===2,'VALUES inputs split at 1000 rows.');
$snapshot=SnapshotImporter::Parse(Frame(BuildFixture()));
$result=Reconciler::Compare('RPT-2026-001',Definition::Rows([['ReportTable'=>'T','ReportColumn'=>'A','SourceSchema'=>'TEST_A','SourceTable'=>'T','SourceColumn'=>'A']]),$snapshot);
CdbU($result['status']==='observed_present'&&$result['rows'][0]['codes']['Report_Column_Code']==='RCC-2026-001','Actual identifiers are read from snapshot relationships.');
$result=Reconciler::Compare('RPT-2026-001',Definition::Rows([['ReportTable'=>'T','ReportColumn'=>'A','SourceSchema'=>'TEST_B','SourceTable'=>'T','SourceColumn'=>'A']]),$snapshot);
CdbU($result['status']==='inactive_conflict','Inactive source ancestor blocks observed-active status.');
$result=Reconciler::Compare('RPT-2026-001',Definition::Rows([['ReportTable'=>'NO_COLUMNS'],['ReportTable'=>'T','ReportColumn'=>'B']]),$snapshot);
CdbU($result['status']==='observed_present','Table-only and unmapped column paths are supported.');
CdbU(Reconciler::Compare('RPT-2026-001',Definition::Rows([['ReportTable'=>'missing']]),$snapshot)['status']==='not_observed','Missing path is not reported as registered.');
CdbU(Reconciler::Compare('RPT-2026-001',Definition::Rows([['ReportTable'=>'NO_COLUMNS'],['ReportTable'=>'missing']]),$snapshot)['status']==='partially_present','Mixed observations are reported as partial.');
$file=tempnam(sys_get_temp_dir(),'cdb-csv-');
try{
    file_put_contents($file,"ReportTable,ReportColumn,SourceSchema,SourceTable,SourceColumn\r\nT,C,S,T,C\r\n");
    CdbU(count(DefinitionImport::Read($file,'csv'))===1,'Optional definition CSV is validated independently of snapshot imports.');
    file_put_contents($file,"ReportTable,ReportColumn,SourceSchema,SourceTable,SourceColumn\r\nT,C,S,,\r\n");
    CdbUR(fn()=>DefinitionImport::Read($file,'csv'),'Incomplete imported source paths are rejected.');
}finally{unlink($file);}
echo "$checks assertions passed. No SQL Server connection used.\n";
