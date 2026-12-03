<?php
declare(strict_types=1);
namespace DevAtlas\CentralDbStudio;
use InvalidArgumentException;

final class Definition
{
    public const FIELDS = ['ReportTable','ReportColumn','SourceSchema','SourceTable','SourceColumn'];
    public const MAX_ROWS = 5000;

    public static function ReportCode(mixed $value): string
    {
        if (!is_string($value) || !preg_match('/\ARPT-[0-9]{4}-(?!000)[0-9]{3}\z/', $value)) {
            throw new InvalidArgumentException('Select a valid existing ReportCode (RPT-YYYY-NNN).');
        }
        return $value;
    }

    public static function Name(mixed $value, bool $required = false): ?string
    {
        if ($value === null && !$required) return null;
        if (!is_string($value) || preg_match('//u', $value) !== 1) throw new InvalidArgumentException('Names must be valid Unicode text.');
        $name = trim($value, ' ');
        if ($name === '' && !$required) return null;
        $utf16 = iconv('UTF-8', 'UTF-16LE', $name);
        if ($name === '' || $utf16 === false || strlen($utf16)>256 || preg_match('/[\x00-\x1f\x7f]/u', $name)) {
            throw new InvalidArgumentException('Names must be 1–128 UTF-16 code units without control characters.');
        }
        if (str_contains($name, '$(')) throw new InvalidArgumentException('SQLCMD substitution syntax is not allowed in registry names.');
        return $name;
    }

    public static function Rows(mixed $rows): array
    {
        if (!is_array($rows) || !array_is_list($rows) || !$rows || count($rows)>self::MAX_ROWS) {
            throw new InvalidArgumentException('Provide 1–5,000 definition rows.');
        }
        $result = []; $seen = [];
        foreach ($rows as $i=>$row) {
            if (!is_array($row) || array_diff(array_keys($row), self::FIELDS)) throw new InvalidArgumentException('Unexpected fields in definition row '.($i+1).'.');
            $item = [];
            foreach (self::FIELDS as $field) $item[$field] = self::Name($row[$field] ?? null, $field==='ReportTable');
            $sources = count(array_filter([$item['SourceSchema'],$item['SourceTable'],$item['SourceColumn']], static fn($v)=>$v!==null));
            if (($sources!==0 && $sources!==3) || ($sources && $item['ReportColumn']===null)) {
                throw new InvalidArgumentException('Row '.($i+1).': provide the complete source schema/table/column path and a report column, or leave all source fields empty.');
            }
            $key = json_encode($item, JSON_THROW_ON_ERROR);
            if (isset($seen[$key])) throw new InvalidArgumentException('Duplicate definition row '.($i+1).'.');
            $seen[$key] = true; $result[] = $item;
        }
        return $result;
    }

    public static function Json(array $value): string
    {
        // Default escaping preserves U+0000 as literal JSON escape bytes for PostgreSQL TEXT.
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }
}
