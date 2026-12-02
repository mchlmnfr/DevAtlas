<?php
/** Offline CSV/XLSX and generated SQL contracts; never contacts SQL Server. */
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/../lib/DataConversion.php';
use function DevAtlas\DataConversion\consolRead;
use function DevAtlas\DataConversion\consolSql;
use function DevAtlas\DataConversion\departmentWorkbookToCsv;
use function DevAtlas\DataConversion\parseCsv;
$checks=0;$dir=sys_get_temp_dir().'/conversion-'.bin2hex(random_bytes(5));mkdir($dir);
function DcCheck(bool $v,string $why):void{global $checks;$checks++;if(!$v)throw new RuntimeException($why);}
function DcReject(callable $f,string $why):void{try{$f();}catch(RuntimeException $e){DcCheck(true,$why);return;}DcCheck(false,$why);}
function DcCsv(array $rows):string{global $dir;$p=$dir.'/input.csv';$f=fopen($p,'wb');foreach($rows as $r)fputcsv($f,$r,',','"','');fclose($f);return $p;}
function DcSql(string $p):string{ob_start();try{consolSql($p,',');return ob_get_contents();}finally{ob_end_clean();}}
try{
    $p=DcCsv([['ReportName','Department'],['Synthetic report','Fixture']]);$r=consolRead($p,',');
    DcCheck($r['rows']===1 && $r['generated_code_rows']===1,'Only ReportName is required.');
    DcCheck($r['preview'][0]['ReportCode']===null && $r['preview'][0]['TableName']===null,'PHP never allocates a missing code or table name.');
    $sql=DcSql($p);
    DcCheck(str_contains($sql,'INSERT INTO dbo.consol_data ([ReportName], [Department])'),'Code-free INSERT omits system code/table columns.');
    DcCheck(!str_contains($sql,'usp_RegisterReport'),'Uses the selected existing trigger, not a registration procedure.');
    DcCheck(str_contains($sql,'is_instead_of_trigger=1') && str_contains($sql,'t.is_disabled=0'),'Generated SQL requires an enabled INSERT allocator before writes.');
    DcCheck(strpos($sql,'is_instead_of_trigger=1')<strpos($sql,'INSERT INTO dbo.consol_data'),'Trigger preflight precedes the first INSERT.');
    DcCheck(str_contains($sql,'EXCEPT SELECT') && str_contains($sql,'[SMFCode], [ReportName], [Recipient]'),'Code-free duplicate check uses complete NULL-safe metadata.');
    DcCheck(str_contains($sql,'COUNT(*)') && str_contains($sql,'LOWER(REPLACE(@AssignedCode'),'Actual trigger-created code/table are verified.');
    DcCheck(str_contains($sql,'UPDLOCK,HOLDLOCK') && str_contains($sql,'ROLLBACK TRANSACTION'),'Duplicate checks and failures are transactional.');
    DcCheck(strpos($sql,'COMMIT TRANSACTION')<strpos($sql,'SELECT SourceRow,ReportCode'),'Assignments are returned after commit.');
    $p=DcCsv([['ReportCode','ReportName'],['','First'],['','Second']]);$r=consolRead($p,',');DcCheck($r['generated_code_rows']===2,'Multiple blank codes are accepted without duplicate-code errors.');
    $p=DcCsv([['ReportCode','ReportName'],['RPT-2026-001','Explicit'],['','Automatic']]);$r=consolRead($p,',');$sql=DcSql($p);
    DcCheck($r['generated_code_rows']===1 && $r['preview'][0]['TableName']==='rpt_2026_001','Mixed automatic and supplied codes remain supported.');
    DcCheck(str_contains($sql,'INSERT INTO dbo.consol_data ([ReportCode], [ReportName], [TableName])'),'Supplied-code rows retain explicit code/table insertion.');
    DcCheck(str_contains($sql,"[ReportCode]=N'RPT-2026-001' OR [TableName]=N'rpt_2026_001'"),'Supplied-code duplicate policy is preserved.');
    $p=DcCsv([['ReportCode','ReportName'],['RPT-2026-001','A'],['RPT-2026-001','B']]);DcReject(fn()=>consolRead($p,','),'Duplicate nonempty codes are rejected.');
    $p=DcCsv([['ReportCode','ReportName'],['BAD','A']]);DcReject(fn()=>consolRead($p,','),'Malformed optional codes still fail validation.');
    $p=DcCsv([['ReportName'],['']]);DcReject(fn()=>consolRead($p,','),'Empty report data is rejected.');
    $p=DcCsv([['Department'],['Fixture']]);DcReject(fn()=>consolRead($p,','),'Missing ReportName header remains an error.');
    $p=DcCsv([['ReportName','TableName','InsertedAt'],['Actual','ignored','ignored']]);$r=consolRead($p,',');DcCheck($r['ignored']===['TableName','InsertedAt'],'System-managed source values remain excluded.');
    $p=DcCsv([['ReportName','Remarks'],["O'Brien", "Line one\nLine two"]]);$sql=DcSql($p);DcCheck(str_contains($sql,"N'O''Brien'") && str_contains($sql,"Line one\nLine two"),'Quotes and ordinary multiline metadata remain intact.');
    $p=DcCsv([['ReportName','Remarks'],['A',"Text\nGO\nText"]]);DcReject(fn()=>consolRead($p,','),'SSMS batch command lines cannot break a metadata literal.');
    $book=$dir.'/reports.xlsx';$zip=new ZipArchive();$zip->open($book,ZipArchive::CREATE);
    $zip->addFromString('xl/workbook.xml','<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Reports" sheetId="1" r:id="rId1"/></sheets></workbook>');
    $zip->addFromString('xl/_rels/workbook.xml.rels','<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Target="worksheets/sheet1.xml"/></Relationships>');
    $zip->addFromString('xl/worksheets/sheet1.xml','<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData><row r="1"><c r="A1" t="inlineStr"><is><t>Data Extract Files (name of report)</t></is></c><c r="B1" t="inlineStr"><is><t>Department</t></is></c></row><row r="2"><c r="A2" t="inlineStr"><is><t>Synthetic Excel report</t></is></c><c r="B2" t="inlineStr"><is><t>Fixture</t></is></c></row></sheetData></worksheet>');$zip->close();
    $normalized=$dir.'/normalized.csv';departmentWorkbookToCsv($book,'__ALL__',$normalized,83886080);$r=consolRead($normalized,',');
    DcCheck($r['rows']===1 && $r['generated_code_rows']===1,'Excel workbook without ReportCode normalizes and validates.');
    DcCheck($r['preview'][0]['ReportName']==='Synthetic Excel report','Workbook aliases and metadata are retained.');
    departmentWorkbookToCsv($book,'Reports',$normalized,83886080);DcCheck(consolRead($normalized,',')['rows']===1,'Single worksheet selection also accepts no code header.');
    $p=DcCsv([['ReportCode','TableName','BusinessField'],['ignored','ignored','value']]);$generic=parseCsv($p,',',['system_columns'=>['ReportCode','TableName']],null,['dbo','Fixture'],true);
    DcCheck(count($generic['fields'])===1 && $generic['fields'][0]['name']==='BusinessField','Generic conversion system-column behavior is unchanged.');
    echo $checks." assertions passed. SQL Server was not contacted.\n";
}finally{foreach(glob($dir.'/*') as $p)unlink($p);rmdir($dir);}
