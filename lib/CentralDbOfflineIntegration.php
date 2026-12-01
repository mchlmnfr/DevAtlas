<?php
require_once __DIR__.'/CentralDbIntegration.php';
require_once __DIR__.'/CentralDbValidator.php';

/** Generates text only. No SQL Server network or driver dependencies. */
final class CentralDbOfflineIntegration implements CentralDbIntegration
{
    private static function Literal($v): string
    {
        if ($v === null) return 'NULL';
        if (is_bool($v)) return $v ? '1' : '0';
        if (is_int($v)) return (string)$v;
        // Bound values in a downloadable script: never interpolate values as executable SQL.
        // Disable SSMS SQLCMD substitution through the documented fresh-window workflow.
        return "N'".str_replace("'", "''", $v)."'";
    }
    public function Registration(array $document, array $export): string
    {
        $doc=CentralDbValidator::Document($document);
        if ($export['synchronize']) CentralDbValidator::Synchronization($doc);
        $q=static fn($v)=>self::Literal($v);
        $commit=$export['mode']==='commit';
        if (!in_array($export['mode'],['rollback','commit'],true) || ($commit && empty($export['approval_id']))) throw new DomainException('Commit scripts require recorded approval.');
        $input="-- Export ".$export['export_id']." | draft ".$export['draft_id']." version ".$export['draft_version']."\n";
        $input.="-- ".($commit?'APPROVED COMMIT: permanent metadata'.($export['synchronize']?' AND physical columns':''):'ROLLBACK TEST: no identifiers are reserved')."\n";
        $input.="DECLARE @ExportId nvarchar(36)=".$q($export['export_id']).", @DraftId bigint=".(int)$export['draft_id'].", @DraftVersion int=".(int)$export['draft_version'].";\n";
        $input.="DECLARE @DocumentHash nvarchar(64)=".$q($export['document_hash']).", @ExportMode nvarchar(10)=".$q($export['mode']).";\n";
        $input.="DECLARE @ExpectedServer nvarchar(128)=".$q($export['target_server']??null).";\n";
        $input.="DECLARE @CommitChanges bit=".($commit?'1':'0').", @CreatePhysicalColumns bit=".$q($export['synchronize']).";\n";
        $input.="DECLARE @ExistingReportCode nvarchar(4000)=".$q($doc['report']['existing_report_code']).", @NewReportName nvarchar(max)=".$q($doc['report']['report_name']).";\n";
        $master=['SMFCode'=>'smf_code','Recipient'=>'recipient','Department'=>'department','GroupCode'=>'group_code','Frequency'=>'frequency','Schedule'=>'schedule','Fields'=>'fields','SourceSystem'=>'source_system','Remarks'=>'remarks'];
        foreach ($master as $var=>$key) $input.="DECLARE @".$var." nvarchar(max)=".$q($doc['report'][$key]).";\n";
        $rows=''; $columnNo=0;
        foreach ($doc['tables'] as $i=>$t) {
            $values=[$i+1,$t['name'],$t['from_sql'],$t['join_sql'],$t['where_sql'],$t['group_by_sql'],$t['having_sql']];
            $rows.='INSERT @Tables(TableNo,TableName,From_SQL,Join_SQL,Where_SQL,Group_By_SQL,Having_SQL) VALUES('.implode(',',array_map($q,$values)).");\n";
            foreach ($t['columns'] as $c) {
                $columnNo++;
                $values=[$columnNo,$i+1,$c['name'],$c['data_type'],$c['data_length'],$c['numeric_precision'],$c['numeric_scale'],$c['is_nullable'],$c['column_order'],$c['transformation_sql']];
                $rows.='INSERT @Columns(ColumnNo,TableNo,ColumnName,DataType,DataLength,NumPrecision,NumScale,Nullable,ColumnOrder,Transformation_SQL) VALUES('.implode(',',array_map($q,$values)).");\n";
                foreach ($c['sources'] as $s) {
                    $values=[$columnNo,$s['server'],$s['database'],$s['schema'],$s['table'],$s['column'],$s['remarks']];
                    $rows.='INSERT @Mappings(ColumnNo,ServerName,DatabaseName,SchemaName,SourceTable,SourceColumn,MappingRemarks) VALUES('.implode(',',array_map($q,$values)).");\n";
                }
            }
        }
        $tpl=file_get_contents(__DIR__.'/../database/central_db/registration.sql.tpl');
        // strtr does not recursively interpret markers appearing inside user metadata.
        return strtr($tpl,['{{INPUT}}'=>$input,'{{ROWS}}'=>$rows]);
    }
    public function Snapshot(array $export): string
    {
        $tpl=file_get_contents(__DIR__.'/../database/central_db/snapshot.sql.tpl');
        return strtr($tpl,['{{EXPORT_ID}}'=>self::Literal($export['export_id']),'{{DOCUMENT_HASH}}'=>self::Literal($export['document_hash'])]);
    }
    public function ReadResult(string $content): array
    {
        if (strlen($content)>10485760 || $content==='' || str_contains($content,"\0") || !mb_check_encoding($content,'UTF-8') || preg_match('/<!DOCTYPE|<!ENTITY/i',$content)) throw new InvalidArgumentException('Choose a UTF-8 DevAtlas result XML file up to 10 MB. DTDs and entities are forbidden.');
        $old=libxml_use_internal_errors(true);
        try { $xml=simplexml_load_string($content,'SimpleXMLElement',LIBXML_NONET|LIBXML_NOBLANKS); }
        finally { libxml_clear_errors(); libxml_use_internal_errors($old); }
        if ($xml===false || $xml->getName()!=='centraldb' || $xml->getNamespaces(true)) throw new InvalidArgumentException('Invalid DevAtlas XML result. Open and save the final DevAtlasResult XML cell in SSMS.');
        $root=[];
        foreach ($xml->attributes() as $k=>$v) $root[$k]=(string)$v;
        if (($root['protocol']??'')!=='1' || !in_array($root['kind']??'',['execution','snapshot'],true)) throw new InvalidArgumentException('Unsupported result protocol.');
        $out=['header'=>$root,'data'=>[]];
        $collections=['tables'=>'table','columns'=>'column','mappings'=>'mapping','reports'=>'report','databases'=>'database','sources'=>'source','source_columns'=>'source_column','physical_columns'=>'physical_column'];
        foreach ($xml->children() as $key=>$node) {
            if (isset($out['data'][$key]) || (!isset($collections[$key]) && $key!=='report')) throw new InvalidArgumentException('Unexpected or duplicate result collection.');
            if ($key==='report') { $out['data'][$key]=array_map('strval',iterator_to_array($node->attributes())); continue; }
            $items=[];
            foreach ($node->children() as $tag=>$row) {
                if ($tag!==$collections[$key] || count($row->children())) throw new InvalidArgumentException('Invalid result row.');
                $items[]=array_map('strval',iterator_to_array($row->attributes()));
                if (count($items)>30000) throw new InvalidArgumentException('Result collection exceeds 30,000 records; export a smaller metadata scope.');
            }
            $out['data'][$key]=$items;
        }
        return $out;
    }
}
