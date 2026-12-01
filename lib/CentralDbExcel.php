<?php
/** XLSX preview only. Workbook tokens resolve relationships, never allocate server codes. */
require_once __DIR__.'/CentralDbValidator.php';
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx as XlsxWriter;

final class CentralDbExcel
{
    private array $issues=[];
    private bool $hasErrors=false;
    private function Issue(string $message,int $row=0,string $severity='error'): void
    {
        if ($severity==='error') $this->hasErrors=true;
        if (count($this->issues)<200) $this->issues[]=['row'=>$row,'severity'=>$severity,'message'=>$message];
    }
    private static function Key(string $s): string { return strtolower(preg_replace('/[^a-zA-Z0-9]/','',$s)); }
    private static function Int($s): ?int
    {
        if ($s===null || $s==='') return null;
        if (!preg_match('/^-?[0-9]{1,10}$/D',(string)$s)) throw new InvalidArgumentException('Type parameters must be whole numbers.');
        return (int)$s;
    }
    private static function Column(array $r,string $name): array
    {
        $nullable=strtolower((string)($r['nullable']??$r['isnullable']??'true'));
        if (!in_array($nullable,['true','false','1','0','yes','no'],true)) throw new InvalidArgumentException('Nullable must be true/false, yes/no or 1/0.');
        return ['name'=>$name,'data_type'=>$r['datatype']??null,'data_length'=>self::Int($r['datalength']??null),'numeric_precision'=>self::Int($r['precision']??$r['numericprecision']??null),'numeric_scale'=>self::Int($r['scale']??$r['numericscale']??null),'is_nullable'=>in_array($nullable,['true','1','yes'],true),'column_order'=>self::Int($r['columnorder']??null),'transformation_sql'=>$r['transformationsql']??null,'sources'=>[]];
    }
    private static function ReadRows(string $path): array
    {
        if (!is_file($path) || filesize($path)>5242880) throw new InvalidArgumentException('Choose an .xlsx workbook up to 5 MB.');
        $zip=new ZipArchive();
        if ($zip->open($path)!==true) throw new InvalidArgumentException('Invalid XLSX archive.');
        try {
            $size=0;
            if ($zip->numFiles>250) throw new InvalidArgumentException('Workbook has too many archive entries.');
            for ($i=0;$i<$zip->numFiles;$i++) {
                $entry=$zip->statIndex($i); $size+=$entry['size'];
                if ($size>52428800 || preg_match('~externalLinks|vbaProject|\.bin$~i',$entry['name'])) throw new InvalidArgumentException('Use a static XLSX workbook without external links or macros, up to 50 MB expanded.');
            }
        } finally { $zip->close(); }
        $reader=new Xlsx();$reader->setReadDataOnly(true);$reader->setReadEmptyCells(false);
        $info=$reader->listWorksheetInfo($path);$sheet=null;
        foreach (['Definitions','Normalize_Tbl'] as $candidate) foreach ($info as $item) if ($item['worksheetName']===$candidate) {
            if ($item['totalRows']>5000 || $item['totalColumns']>24) throw new InvalidArgumentException('The import sheet supports up to 5,000 rows and 24 columns.');
            $sheet=$candidate;break 2;
        }
        if (!$sheet) throw new InvalidArgumentException('Workbook needs a Definitions or Normalize_Tbl sheet.');
        $reader->setLoadSheetsOnly([$sheet]);$book=$reader->load($path);
        try {
            $ws=$book->getSheetByName($sheet);$rows=[];
            foreach ($ws->getRowIterator() as $row) {
                $values=[];
                foreach ($row->getCellIterator() as $cell) {
                    $v=$cell->getValue();
                    if ($v===null || $v==='') continue;
                    if ($cell->getDataType()==='f') throw new InvalidArgumentException('Formulas are not accepted. Paste values first (row '.$cell->getRow().').');
                    if (!is_scalar($v) || strlen((string)$v)>80000) throw new InvalidArgumentException('Unsupported or oversized workbook cell.');
                    $values[$cell->getColumn()]=is_bool($v)?($v?'true':'false'):(string)$v;
                }
                if ($values) $rows[$row->getRowIndex()]=$values;
            }
            return [$sheet,$rows];
        } finally { $book->disconnectWorksheets(); }
    }
    public function Preview(string $path,string $reportCode): array
    {
        CentralDbValidator::Code($reportCode,'RPT');$this->issues=[];$this->hasErrors=false;
        [$sheet,$rows]=self::ReadRows($path);
        $doc=$sheet==='Definitions'?$this->Flat($rows,$reportCode):$this->Normalized($rows,$reportCode);
        try { $doc=CentralDbValidator::Document($doc); }
        catch (InvalidArgumentException $e) { $this->Issue($e->getMessage()); }
        $columns=0;$mappings=0;$unconfigured=0;$unmapped=0;$unspecified=0;
        foreach ($doc['tables'] as $t) foreach ($t['columns'] as $c) { $columns++;$mappings+=count($c['sources']);if (!$c['data_type'])$unconfigured++;if (!$c['sources'])$unmapped++;foreach($c['sources'] as $s)if(!$s['server']||!$s['database'])$unspecified++; }
        if ($unconfigured) $this->Issue($unconfigured.' target columns have no configured type; physical synchronization stays blocked.',0,'warning');
        if ($unmapped) $this->Issue($unmapped.' target columns have no source mappings. No dependencies were guessed.',0,'warning');
        if ($unspecified) $this->Issue('Some source server/database names are unspecified and remain NULL. Confirm source identities before registration.',0,'warning');
        $valid=!$this->hasErrors;
        return ['valid'=>$valid,'sheet'=>$sheet,'report_code'=>$reportCode,'counts'=>['tables'=>count($doc['tables']),'columns'=>$columns,'mappings'=>$mappings],'issues'=>$this->issues,'document'=>$valid?$doc:null,'notice'=>'Preview only. Workbook codes are local references. Nothing has been saved or registered.'];
    }
    private static function Fields(array $cells,array $headers): array
    {
        $r=[];foreach ($headers as $letter=>$name) if ($name!=='' && isset($cells[$letter]) && $cells[$letter]!=='') $r[$name]=$cells[$letter];return $r;
    }
    private function Source(array &$column,array $source,int $row): void
    {
        $key=mb_strtolower(json_encode(array_intersect_key($source,array_flip(['server','database','schema','table','column']))));
        foreach ($column['sources'] as $old) {
            $oldKey=mb_strtolower(json_encode(array_intersect_key($old,array_flip(['server','database','schema','table','column']))));
            if ($oldKey===$key) {
                if (($old['remarks']??null)!==($source['remarks']??null)) $this->Issue('Duplicate dependency has conflicting mapping remarks.',$row);
                else $this->Issue('Repeated source dependency will be reused once.',$row,'warning');
                return;
            }
        }
        $column['sources'][]=$source;
    }
    private function Flat(array $rows,string $code): array
    {
        $headers=[];$tables=[];$found=false;
        foreach ($rows as $n=>$cells) {
            if (!$headers) {foreach($cells as $letter=>$v)$headers[$letter]=self::Key($v);if(!in_array('reportcode',$headers,true)||!in_array('logicaltable',$headers,true)||!in_array('targetcolumn',$headers,true))throw new InvalidArgumentException('Definitions needs ReportCode, LogicalTable and TargetColumn headers.');continue;}
            $r=self::Fields($cells,$headers);if(strtoupper($r['reportcode']??'')!==$code)continue;$found=true;
            try {
                $table=CentralDbValidator::Text($r['logicaltable']??null);$name=CentralDbValidator::Text($r['targetcolumn']??null);
                $tk=mb_strtolower($table);$ck=mb_strtolower($name);$c=self::Column($r,$name);
                if (!isset($tables[$tk]))$tables[$tk]=['name'=>$table,'columns'=>[]];
                if (isset($tables[$tk]['columns'][$ck])) {
                    $old=$tables[$tk]['columns'][$ck];$old['sources']=[];
                    if ($old!==$c)$this->Issue('Repeated target has conflicting type, order, nullability or transformation.',$n);
                } else $tables[$tk]['columns'][$ck]=$c;
                $source=['server'=>$r['sourceserver']??null,'database'=>$r['sourcedatabase']??null,'schema'=>$r['sourceschema']??null,'table'=>$r['sourcetable']??null,'column'=>$r['sourcecolumn']??null,'remarks'=>$r['mappingremarks']??null];
                if (array_filter(array_slice($source,0,5))) {
                    if (!$source['schema']||!$source['table']||!$source['column'])$this->Issue('A source dependency requires schema, table and column.',$n);
                    else $this->Source($tables[$tk]['columns'][$ck],$source,$n);
                }
            } catch(InvalidArgumentException $e){$this->Issue($e->getMessage(),$n);}
        }
        if(!$found)$this->Issue('The selected ReportCode has no definition rows. Other reports will not be imported.');
        foreach($tables as &$t)$t['columns']=array_values($t['columns']);unset($t);
        return ['report'=>['existing_report_code'=>$code],'tables'=>array_values($tables)];
    }
    private function Normalized(array $rows,string $code): array
    {
        $names=['reporttbl','reportcolumntbl','sourcedatabasetbl','sourcetbl','sourcecolumntbl','reportvw','reportcolumnmappingtbl'];$blocks=[];$section=null;$headers=[];
        foreach($rows as $n=>$cells) {
            $first=self::Key($cells['A']??'');
            if(in_array($first,$names,true)){$section=$first;$headers=[];continue;}
            if(!$section)continue;
            if(!$headers || in_array($first,['reportcode','reporttablecode','sourcedbcode','sourcetablecode','reportcolumncode'],true)) {
                $headers=[];foreach($cells as $letter=>$v)if(in_array($letter,['A','B','C','D','E','F'],true))$headers[$letter]=self::Key($v);continue;
            }
            $blocks[$section][]=[$n,self::Fields($cells,$headers)];
        }
        $index=function(string $block,string $key)use($blocks){$out=[];foreach($blocks[$block]??[] as [$row,$r]){if(empty($r[$key])){$this->Issue('Missing workbook reference.',$row);continue;}if(isset($out[$r[$key]]))$this->Issue('Duplicate workbook reference '.$r[$key].'.',$row);else $out[$r[$key]]=[$row,$r];}return $out;};
        $rt=$index('reporttbl','reporttablecode');$rc=$index('reportcolumntbl','reportcolumncode');$db=$index('sourcedatabasetbl','sourcedbcode');$st=$index('sourcetbl','sourcetablecode');$sc=$index('sourcecolumntbl','sourcecolumncode');
        $tables=[];$targets=[];
        foreach($rt as $ref=>[$row,$r])if(strtoupper($r['reportcode']??'')===$code){$tables[$ref]=['name'=>$r['tablename']??'','columns'=>[]];}
        foreach($rc as $ref=>[$row,$r]) {
            $parent=$r['reporttablecode']??'';if(!isset($tables[$parent]))continue;
            try{
                $c=self::Column($r,$r['reportcolumnname']??'');
                foreach($tables[$parent]['columns'] as $old)if(mb_strtolower($old['name'])===mb_strtolower($c['name']))$this->Issue('Duplicate target name under the same logical table. Review whether to reuse it or give distinct output names.',$row);
                $tables[$parent]['columns'][$ref]=$c;$targets[$ref]=$parent;
            }catch(InvalidArgumentException $e){$this->Issue($e->getMessage(),$row);}
        }
        foreach(array_merge($blocks['reportvw']??[],$blocks['reportcolumnmappingtbl']??[]) as [$row,$r]) {
            $ref=$r['reportcolumncode']??'';
            if(!isset($targets[$ref])){if(strtoupper($r['reportcode']??'')===$code)$this->Issue('Mapping refers to an unknown target for the selected report.',$row);continue;}
            $parent=$targets[$ref];
            if((isset($r['reportcode'])&&strtoupper($r['reportcode'])!==$code)||(isset($r['reporttablecode'])&&$r['reporttablecode']!==$parent)){$this->Issue('Mapping disagrees with target report/table ownership.',$row);continue;}
            $src=$sc[$r['sourcecolumncode']??''][1]??null;$table=$src?($st[$src['sourcetablecode']??''][1]??null):null;$database=$table?($db[$table['sourcedbcode']??''][1]??null):null;
            if(!$src||!$table||!$database){$this->Issue('Mapping has an unknown source column, table or schema reference.',$row);continue;}
            if((isset($r['sourcetablecode'])&&$r['sourcetablecode']!==$src['sourcetablecode'])||(isset($r['sourcedbcode'])&&$r['sourcedbcode']!==$table['sourcedbcode'])){$this->Issue('Source parent codes disagree. Correct the workbook; parent identities will not be guessed.',$row);continue;}
            $source=['server'=>$database['servername']??null,'database'=>$database['databasename']??null,'schema'=>$database['schemaname']??null,'table'=>$table['sourcetablename']??null,'column'=>$src['sourcecolumnname']??null,'remarks'=>$r['mappingremarks']??null];
            if(str_contains($source['column']??'',','))$this->Issue('Source column contains a comma. Confirm whether this represents separate dependencies.',$row);
            $this->Source($tables[$parent]['columns'][$ref],$source,$row);
        }
        if(!$tables)$this->Issue('The selected ReportCode has no Report_tbl definitions.');
        foreach($tables as &$t)$t['columns']=array_values($t['columns']);unset($t);
        return ['report'=>['existing_report_code'=>$code],'tables'=>array_values($tables)];
    }
    public static function Template(): string
    {
        $book=new Spreadsheet();$sheet=$book->getActiveSheet();$sheet->setTitle('Definitions');
        $sheet->fromArray(['ReportCode','LogicalTable','TargetColumn','DataType','DataLength','Precision','Scale','Nullable','ColumnOrder','TransformationSQL','SourceServer','SourceDatabase','SourceSchema','SourceTable','SourceColumn','MappingRemarks'],null,'A1');
        $sheet->freezePane('A2');$sheet->setAutoFilter('A1:P1');foreach(range('A','P') as $c)$sheet->getColumnDimension($c)->setWidth(22);
        $path=tempnam(sys_get_temp_dir(),'cdb-template-');
        try{(new XlsxWriter($book))->save($path);return file_get_contents($path);}finally{if(is_file($path))unlink($path);$book->disconnectWorksheets();}
    }
}
