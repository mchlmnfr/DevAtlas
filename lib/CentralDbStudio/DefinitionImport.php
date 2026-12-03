<?php
declare(strict_types=1);
namespace DevAtlas\CentralDbStudio;
use InvalidArgumentException;

final class DefinitionImport
{
    /** Draft input only, never an authoritative metadata snapshot. No formulas are evaluated. */
    public static function Read(string $path,string $extension): array
    {
        if (!is_file($path) || filesize($path)>5*1024*1024) throw new InvalidArgumentException('Draft input must be at most 5 MiB.');
        if ($extension==='xlsx') {
            require_once __DIR__.'/../DataConversion/lib.php';
            require_once __DIR__.'/../DataConversion/xlsx.php';
            try { $sheets=\DevAtlas\DataConversion\getXlsxSheets($path,20*1024*1024); }
            catch (\RuntimeException $error) { throw new InvalidArgumentException($error->getMessage()); }
            if (count($sheets)!==1) throw new InvalidArgumentException('Use one worksheet containing definition rows.');
            $records=array_values(reset($sheets));
        } elseif ($extension==='csv') {
            $f=fopen($path,'rb'); $records=[];
            try { while (($row=fgetcsv($f,0,',','"',''))!==false) { $records[]=$row; if(count($records)>Definition::MAX_ROWS+10) throw new InvalidArgumentException('Use at most 5,000 definition rows.'); } }
            finally { fclose($f); }
        } else throw new InvalidArgumentException('Upload a UTF-8 CSV or XLSX definition file.');
        $header=array_shift($records) ?? []; $map=[];
        foreach ($header as $i=>$field) {
            $field=trim(preg_replace('/^\xEF\xBB\xBF/','',(string)$field));
            if (!in_array($field,Definition::FIELDS,true) || isset($map[$field])) throw new InvalidArgumentException('Use the five definition-template headers exactly once.');
            $map[$field]=$i;
        }
        if (count($map)!==5) throw new InvalidArgumentException('Required headers: '.implode(', ',Definition::FIELDS).'.');
        $rows=[];
        foreach ($records as $record) {
            if (!array_filter($record,static fn($v)=>$v!==null && trim((string)$v)!=='')) continue;
            if (array_diff(array_keys($record),range(0,4))) throw new InvalidArgumentException('Unexpected additional input columns.');
            $row=[]; foreach ($map as $field=>$i) $row[$field]=(string)($record[$i] ?? '');
            $rows[]=$row;
        }
        return Definition::Rows($rows);
    }
}
