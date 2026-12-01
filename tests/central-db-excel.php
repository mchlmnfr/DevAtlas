<?php
/** Synthetic workbook previews only; no MSSQL, no production workbook seed. */
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
session_set_save_handler(static fn()=>true,static fn()=>true,static fn()=>'',static fn()=>true,static fn()=>true,static fn()=>0);
require_once __DIR__.'/../config/Database.php';Framework::Boot();
require_once __DIR__.'/../lib/CentralDbExcel.php';
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
$checks=0;
function ExCheck(bool $v,string $why):void{global $checks;$checks++;if(!$v)throw new RuntimeException($why);}
$path=tempnam(sys_get_temp_dir(),'cdb-excel-test-');
function ExBook(array $rows,string $sheet='Definitions'):void{global $path;$b=new Spreadsheet();$b->getActiveSheet()->setTitle($sheet);$b->getActiveSheet()->fromArray($rows,null,'A1');(new Xlsx($b))->save($path);$b->disconnectWorksheets();}
try{
    $headers=['ReportCode','LogicalTable','TargetColumn','DataType','DataLength','Precision','Scale','Nullable','ColumnOrder','TransformationSQL','SourceServer','SourceDatabase','SourceSchema','SourceTable','SourceColumn','MappingRemarks'];
    $row=['RPT-2026-501','SYNTHETIC_LOGICAL','AMOUNT','decimal',null,19,4,'true',1,null,'SERVER_A','DB','dbo','SYNTHETIC_SOURCE','PRINCIPAL',null];
    $second=$row;$second[14]='INTEREST';$other=$row;$other[0]='RPT-2026-502';$other[1]='DO_NOT_IMPORT';
    ExBook([$headers,$row,$second,$other]);$p=(new CentralDbExcel())->Preview($path,'RPT-2026-501');
    ExCheck($p['valid'],'Valid flat workbook accepted.');ExCheck($p['counts']===['tables'=>1,'columns'=>1,'mappings'=>2],'Multiple dependencies merge into one target and other reports are excluded.');
    ExCheck(!str_contains(json_encode($p['document']),'DO_NOT_IMPORT'),'No other report metadata included.');
    ExBook([$headers,$row,$row]);$p=(new CentralDbExcel())->Preview($path,'RPT-2026-501');ExCheck($p['valid']&&$p['counts']['mappings']===1,'Identical mapping deduplicated with warning.');
    $many=[$headers];for($i=0;$i<205;$i++)$many[]=$row;$conflict=$row;$conflict[5]=10;$many[]=$conflict;
    ExBook($many);$p=(new CentralDbExcel())->Preview($path,'RPT-2026-501');ExCheck(!$p['valid'],'Errors still block apply after the displayed issue limit.');
    $second[5]=10;ExBook([$headers,$row,$second]);$p=(new CentralDbExcel())->Preview($path,'RPT-2026-501');ExCheck(!$p['valid']&&$p['document']===null,'Conflicting target types block applying preview.');
    ExBook([$headers,$row]);$p=(new CentralDbExcel())->Preview($path,'RPT-2026-999');ExCheck(!$p['valid'],'Missing selected report is not silently retargeted.');
    $bad=$row;$bad[2]='=1+1';ExBook([$headers,$bad]);try{(new CentralDbExcel())->Preview($path,'RPT-2026-501');ExCheck(false,'Formula blocked.');}catch(InvalidArgumentException $e){ExCheck(true,'Formula blocked.');}
    $normalized=[['Report_tbl'],['Report_Code','Report_Table_Code','Table_Name'],['RPT-2026-501','T1','SYNTHETIC_LOGICAL'],[],['Report_Column_tbl'],['Report_Table_Code','Report_Column_Code','Report_Column_Name'],['T1','C1','AMOUNT'],[],['Source_database_tbl'],['Source_DB_Code','Schema_Name'],['D1','dbo'],[],['Source_tbl'],['Source_DB_Code','Source_Table_Code','Source_Table_Name'],['D1','S1','SYNTHETIC_SOURCE'],[],['Source_column_tbl'],['Source_Table_Code','Source_Column_Code','Source_Column_Name'],['S1','F1','PRINCIPAL'],[],['Report_vw'],['Report_Code','Report_Table_Code','Report_Column_Code','Source_DB_Code','Source_Table_Code','Source_Column_Code'],['RPT-2026-501','T1','C1','D1','S1','F1']];
    ExBook($normalized,'Normalize_Tbl');$p=(new CentralDbExcel())->Preview($path,'RPT-2026-501');ExCheck($p['valid']&&$p['counts']['mappings']===1,'Normalize_Tbl block layout resolves local references.');
    ExCheck($p['document']['tables'][0]['columns'][0]['data_type']===null,'No types guessed for workbook columns.');
    ExCheck(!str_contains(json_encode($p['document']),'"T1"'),'Workbook tokens never become permanent IDs.');
    $normalized[22][3]='WRONG_PARENT';ExBook($normalized,'Normalize_Tbl');$p=(new CentralDbExcel())->Preview($path,'RPT-2026-501');ExCheck(!$p['valid']&&$p['document']===null,'Parent mismatch blocks import.');
    file_put_contents($path,CentralDbExcel::Template());$p=(new CentralDbExcel())->Preview($path,'RPT-2026-501');ExCheck(!$p['valid'],'Blank template contains no sample data to import.');
    ExCheck(str_starts_with(file_get_contents($path),'PK'),'Template is an actual XLSX archive.');
    echo $checks." assertions passed.\n";
}finally{unlink($path);}
