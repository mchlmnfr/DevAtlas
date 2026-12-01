<?php
/** Offline contract validation. Local positions are never SQL Server identifiers. */
final class CentralDbValidator
{
    public const TYPES = ['char','varchar','binary','varbinary','nchar','nvarchar','decimal','numeric','float','time','datetime2','datetimeoffset','bit','tinyint','smallint','int','bigint','money','smallmoney','real','date','datetime','smalldatetime','uniqueidentifier','xml'];

    public static function Text($value, int $max = 128, bool $optional = false): ?string
    {
        if ($optional && ($value === null || $value === '')) return null;
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || $value !== trim($value) || $value === '' || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value) || strlen(mb_convert_encoding($value, 'UTF-16LE', 'UTF-8')) / 2 > $max)
            throw new InvalidArgumentException('Enter nonempty text within the field limit, without surrounding whitespace or control characters.');
        // GO is a client-side batch separator, even inside multiline SQL literals.
        if (preg_match('/^\h*(?:GO\b|!!|:)/mi', $value)) throw new InvalidArgumentException('Batch separators and SQLCMD command lines are not allowed in metadata.');
        return $value;
    }
    public static function Code($value, string $prefix): string
    {
        if (!is_string($value) || !preg_match('/^'.preg_quote($prefix, '/').'-[0-9]{4}-[0-9]{3}$/D', $value) || substr($value, -3) === '000') throw new InvalidArgumentException('Invalid authoritative '.$prefix.' identifier.');
        return $value;
    }
    private static function Keys(array $data, array $allowed): void
    {
        if (array_diff(array_keys($data), $allowed)) throw new InvalidArgumentException('Unsupported metadata field; SQL Server codes cannot be assigned in drafts.');
    }
    private static function Number($n): ?int
    {
        if ($n === null || $n === '') return null;
        if (!is_int($n) || $n < -1 || $n > 2147483647) throw new InvalidArgumentException('Type parameters and column order must be whole numbers.');
        return $n;
    }
    public static function Document($input): array
    {
        if (!is_array($input)) throw new InvalidArgumentException('Report metadata must be a structured object.');
        self::Keys($input, ['report','tables']);
        $report = $input['report'] ?? null;
        if (!is_array($report)) throw new InvalidArgumentException('Report metadata is required.');
        $limits = ['smf_code'=>100,'recipient'=>20000,'department'=>150,'group_code'=>150,'frequency'=>100,'schedule'=>250,'fields'=>20000,'source_system'=>150,'remarks'=>20000];
        self::Keys($report, array_merge(['existing_report_code','report_name'], array_keys($limits)));
        $code = self::Text($report['existing_report_code'] ?? null, 12, true);
        $name = self::Text($report['report_name'] ?? null, 500, true);
        if (($code === null) === ($name === null)) throw new InvalidArgumentException('Choose an existing master report or enter a new report name.');
        if ($code !== null) self::Code($code, 'RPT');
        $r = ['existing_report_code'=>$code,'report_name'=>$name];
        foreach ($limits as $key=>$limit) {
            $r[$key] = self::Text($report[$key] ?? null, $limit, true);
            if ($code && $r[$key] !== null) throw new InvalidArgumentException('Master metadata is supplied for new reports only; registration never overwrites an existing master.');
        }
        $tables = $input['tables'] ?? null;
        if (!is_array($tables) || !array_is_list($tables) || count($tables)<1 || count($tables)>50) throw new InvalidArgumentException('Provide 1–50 logical tables.');
        $out = []; $names = []; $shared = []; $total = 0; $dependencies = 0;
        foreach ($tables as $t) {
            if (!is_array($t)) throw new InvalidArgumentException('Invalid table.');
            self::Keys($t, ['name','from_sql','join_sql','where_sql','group_by_sql','having_sql','columns']);
            $row = ['name'=>self::Text($t['name'] ?? null)];
            $key = mb_strtolower($row['name']);
            if (isset($names[$key])) throw new InvalidArgumentException('Logical table names must be unique within a master.');
            $names[$key] = true;
            foreach (['from_sql','join_sql','where_sql','group_by_sql','having_sql'] as $field) $row[$field] = self::Text($t[$field] ?? null, 20000, true);
            $cols = $t['columns'] ?? [];
            if (!is_array($cols) || !array_is_list($cols) || count($cols)>500) throw new InvalidArgumentException('Invalid target column list.');
            $row['columns'] = []; $seen = [];
            foreach ($cols as $c) {
                if (!is_array($c) || ++$total>500) throw new InvalidArgumentException('A draft supports up to 500 target definitions.');
                self::Keys($c, ['name','data_type','data_length','numeric_precision','numeric_scale','is_nullable','column_order','transformation_sql','sources']);
                $col = ['name'=>self::Text($c['name'] ?? null)]; $ck = mb_strtolower($col['name']);
                if (in_array($ck, ['dataid','insertedat','report_table_code'], true) || isset($seen[$ck])) throw new InvalidArgumentException('Duplicate or protected target column name.');
                $seen[$ck] = true;
                $col['data_type'] = self::Text($c['data_type'] ?? null, 30, true);
                if ($col['data_type'] !== null) $col['data_type'] = strtolower($col['data_type']);
                foreach (['data_length','numeric_precision','numeric_scale','column_order'] as $field) $col[$field] = self::Number($c[$field] ?? null);
                if ($col['column_order'] !== null && $col['column_order']<1) throw new InvalidArgumentException('Column order must be positive.');
                $col['is_nullable'] = $c['is_nullable'] ?? true;
                if (!is_bool($col['is_nullable'])) throw new InvalidArgumentException('Nullability must be true or false.');
                self::Type($col);
                $signature = array_intersect_key($col, array_flip(['data_type','data_length','numeric_precision','numeric_scale','is_nullable']));
                if (isset($shared[$ck]) && $shared[$ck] !== $signature) throw new InvalidArgumentException('Shared physical column '.$col['name'].' has conflicting types or nullability.');
                $shared[$ck] = $signature;
                $col['transformation_sql'] = self::Text($c['transformation_sql'] ?? null, 20000, true);
                $srcs = $c['sources'] ?? [];
                if (!is_array($srcs) || !array_is_list($srcs) || count($srcs)>50) throw new InvalidArgumentException('A column supports up to 50 source dependencies.');
                $col['sources'] = []; $sourceKeys = [];
                foreach ($srcs as $s) {
                    if (!is_array($s) || ++$dependencies>2000) throw new InvalidArgumentException('A draft supports up to 2,000 mappings.');
                    self::Keys($s, ['server','database','schema','table','column','remarks']);
                    $source = [];
                    foreach (['server','database','schema','table','column'] as $field) $source[$field] = self::Text($s[$field] ?? null, 128, in_array($field, ['server','database'], true));
                    $identity = mb_strtolower(json_encode(array_values($source), JSON_THROW_ON_ERROR));
                    if (isset($sourceKeys[$identity])) throw new InvalidArgumentException('Duplicate source dependency for one target column.');
                    $sourceKeys[$identity] = true;
                    $source['remarks'] = self::Text($s['remarks'] ?? null, 20000, true);
                    $col['sources'][] = $source;
                }
                $row['columns'][] = $col;
            }
            $out[] = $row;
        }
        return ['report'=>$r,'tables'=>$out];
    }
    private static function Type(array $c): void
    {
        $t=$c['data_type']; $l=$c['data_length']; $p=$c['numeric_precision']; $s=$c['numeric_scale'];
        if ($t===null) { $valid=$l===null && $p===null && $s===null; }
        elseif (!in_array($t,self::TYPES,true)) $valid=false;
        elseif (in_array($t,['char','varchar','binary','varbinary','nchar','nvarchar'],true)) {
            $max=in_array($t,['nchar','nvarchar'],true)?4000:8000;
            $valid=$l!==null && (($l>=1 && $l<=$max) || ($l===-1 && in_array($t,['varchar','nvarchar','varbinary'],true))) && $p===null && $s===null;
        } elseif (in_array($t,['decimal','numeric'],true)) $valid=$l===null && $p!==null && $p>=1 && $p<=38 && $s!==null && $s>=0 && $s<=$p;
        elseif ($t==='float') $valid=$l===null && $p!==null && $p>=1 && $p<=53 && $s===null;
        elseif (in_array($t,['time','datetime2','datetimeoffset'],true)) $valid=$l===null && $p===null && $s!==null && $s>=0 && $s<=7;
        else $valid=$l===null && $p===null && $s===null;
        if (!$valid) throw new InvalidArgumentException('Invalid SQL Server 2012 data type parameters for '.$c['name'].'.');
    }
    public static function Synchronization(array $doc): void
    {
        $count=0;
        foreach ($doc['tables'] as $t) foreach ($t['columns'] as $c) { $count++; if ($c['data_type']===null) throw new DomainException('Configure every target type before requesting physical synchronization. SQL Server will also validate all active peers.'); }
        if (!$count) throw new DomainException('Physical synchronization requires configured target columns.');
    }
    public static function Hash(array $doc): string { return hash('sha256', json_encode($doc, JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)); }
}
