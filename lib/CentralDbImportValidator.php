<?php
require_once __DIR__.'/CentralDbValidator.php';

/** Structural and identity validation of administrator-supplied SQL Server evidence. */
final class CentralDbImportValidator
{
    private static function Require(bool $ok,string $message='Imported metadata is inconsistent.'): void
    {
        if (!$ok) throw new InvalidArgumentException($message);
    }
    private static function Physical(array $r): void
    {
        CentralDbValidator::Code($r['code']??null,'RPT');
        self::Require(($r['physical']??'')===strtolower(str_replace('-','_',$r['code'])),'Physical master table does not match its authoritative report code.');
    }
    public static function Execution(array $data,array $doc): void
    {
        self::Require(isset($data['report']) && is_array($data['report']),'Missing report result.');
        self::Physical($data['report']);
        if ($doc['report']['existing_report_code']) self::Require($doc['report']['existing_report_code']===$data['report']['code'],'Result belongs to another master report.');
        $tables=$data['tables']??null; $cols=$data['columns']??null; $maps=$data['mappings']??null;
        self::Require(is_array($tables) && is_array($cols) && is_array($maps),'Missing execution result collections.');
        self::Require(count($tables)===count($doc['tables']),'Logical table count differs from the exported draft.');
        $tableBy=[]; $tableCodes=[];
        foreach ($tables as $r) {
            $n=$r['local_no']??'';
            self::Require(ctype_digit($n) && (string)(int)$n===$n && (int)$n>=1 && isset($doc['tables'][(int)$n-1]) && !isset($tableBy[$n]),'Invalid local table reference.');
            CentralDbValidator::Code($r['code']??null,'RTC');
            self::Require(($r['name']??'')===$doc['tables'][(int)$n-1]['name'] && !isset($tableCodes[$r['code']]),'Returned table name or code differs from its draft definition.');
            $tableBy[$n]=$r; $tableCodes[$r['code']]=true;
        }
        $expected=[]; $n=0; $expectedMaps=[];
        foreach ($doc['tables'] as $i=>$t) foreach ($t['columns'] as $c) {
            $expected[++$n]=['name'=>$c['name'],'table_code'=>$tableBy[(string)($i+1)]['code'],'definition'=>$c];
            foreach ($c['sources'] as $s) $expectedMaps[]=[$n,$s];
        }
        self::Require(count($cols)===count($expected) && count($maps)===count($expectedMaps),'Result column or mapping count differs from the draft.');
        $seen=[]; $codes=[];
        foreach ($cols as $r) {
            $no=$r['local_no']??''; $e=$expected[(int)$no]??null;
            CentralDbValidator::Code($r['code']??null,'RCC');
            self::Require($e && (string)(int)$no===$no && !isset($seen[$no]) && !isset($codes[$r['code']]) && ($r['name']??'')===$e['name'] && ($r['table_code']??'')===$e['table_code'],'Column ownership or local reference differs from the draft.');
            if ($e['definition']['data_type']!==null) {
                foreach (['data_type','data_length','numeric_precision','numeric_scale'] as $field) self::Require(($r[$field]??null)===($e['definition'][$field]===null?null:(string)$e['definition'][$field]),'Returned column type differs from the approved draft.');
                self::Require(($r['is_nullable']??'')===($e['definition']['is_nullable']?'1':'0'),'Returned column nullability differs from the approved draft.');
            }
            $seen[$no]=true; $codes[$r['code']]=true;
        }
        $seenMaps=[]; $identities=['sbd'=>[],'stc'=>[],'scc'=>[]]; $sourceCodes=['sbd'=>[],'stc'=>[],'scc'=>[]];
        foreach ($maps as $r) {
            CentralDbValidator::Code($r['sbd']??null,'SBD'); CentralDbValidator::Code($r['stc']??null,'STC'); CentralDbValidator::Code($r['scc']??null,'SCC');
            $matched=null;
            foreach ($expectedMaps as $i=>[$no,$s]) {
                if (isset($seenMaps[$i]) || ($r['column_no']??'')!==(string)$no) continue;
                foreach (['server','database','schema','table','column'] as $field) if (($r[$field]??null)!==$s[$field]) continue 2;
                $matched=$i; break;
            }
            self::Require($matched!==null,'Source mapping differs from the exported dependency.');
            $seenMaps[$matched]=true;
            $keys=['sbd'=>json_encode([$r['server']??null,$r['database']??null,$r['schema']]),'stc'=>json_encode([$r['sbd'],$r['table']]),'scc'=>json_encode([$r['stc'],$r['column']])];
            foreach ($keys as $field=>$key) {
                $key=mb_strtolower($key);
                self::Require(!isset($sourceCodes[$field][$r[$field]]) || $sourceCodes[$field][$r[$field]]===$key,'Source code has conflicting parent identities.');
                self::Require(!isset($identities[$field][$key]) || $identities[$field][$key]===$r[$field],'One source identity has conflicting canonical codes.');
                $sourceCodes[$field][$r[$field]]=$key; $identities[$field][$key]=$r[$field];
            }
        }
    }
    public static function Snapshot(array $data): void
    {
        $spec=['reports'=>['RPT',null,null],'tables'=>['RTC','reports','report_code'],'columns'=>['RCC','tables','table_code'],'databases'=>['SBD',null,null],'sources'=>['STC','databases','database_code'],'source_columns'=>['SCC','sources','table_code']];
        $indices=[];
        foreach ($spec as $collection=>[$prefix,$parent,$fk]) {
            self::Require(isset($data[$collection]) && is_array($data[$collection]),'Snapshot is missing '.$collection.'.');
            $indices[$collection]=[];
            foreach ($data[$collection] as $r) {
                $code=CentralDbValidator::Code($r['code']??null,$prefix);
                self::Require(!isset($indices[$collection][$code]),'Duplicate authoritative code in snapshot.');
                if ($parent) self::Require(isset($indices[$parent][$r[$fk]??'']),'Snapshot contains an orphaned '.$collection.' record.');
                if ($prefix==='RPT') self::Physical($r);
                CentralDbValidator::Text($r[$prefix==='SBD'?'schema':'name']??null,$prefix==='RPT'?500:128);
                if ($prefix!=='RPT') self::Require(in_array($r['active']??'', ['0','1'],true),'Invalid active flag in snapshot.');
                if ($prefix==='RCC') {
                    foreach (['data_length','numeric_precision','numeric_scale'] as $field) if (isset($r[$field])) self::Require((bool)preg_match('/^-?[0-9]{1,10}$/D',$r[$field]),'Invalid numeric type parameter in snapshot.');
                    self::Require(in_array($r['is_nullable']??'', ['0','1'],true),'Invalid nullability flag in snapshot.');
                    $c=['name'=>$r['name'],'data_type'=>$r['data_type']??null,'data_length'=>isset($r['data_length'])?(int)$r['data_length']:null,'numeric_precision'=>isset($r['numeric_precision'])?(int)$r['numeric_precision']:null,'numeric_scale'=>isset($r['numeric_scale'])?(int)$r['numeric_scale']:null,'is_nullable'=>($r['is_nullable']??'1')==='1'];
                    // Reuse the type contract without synthesizing permanent identifiers.
                    CentralDbValidator::Document(['report'=>['report_name'=>'Snapshot type validation'],'tables'=>[['name'=>'Validation','columns'=>[$c]]]]);
                }
                $indices[$collection][$code]=$r;
            }
        }
        self::Require(isset($data['mappings'],$data['physical_columns']),'Snapshot is missing mapping or physical metadata.');
        $seen=[];
        foreach ($data['mappings'] as $r) {
            self::Require(isset($indices['columns'][$r['rcc']??''],$indices['source_columns'][$r['scc']??'']),'Snapshot mapping contains an unknown target or source.');
            $key=$r['rcc'].'/'.$r['scc']; self::Require(!isset($seen[$key]),'Duplicate snapshot mapping.'); $seen[$key]=true;
        }
        foreach ($data['physical_columns'] as $r) {
            self::Require(isset($indices['reports'][$r['report_code']??'']),'Physical column belongs to an unknown master.');
            CentralDbValidator::Text($r['name']??null);
        }
    }
}
