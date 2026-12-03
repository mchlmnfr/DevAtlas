<?php
/**
 * Central DB V1.0 metadata import reference (PHP 8.1+).
 * No SQL Server connection. No database writes. Validates a framed SSMS export,
 * then returns decoded metadata or writes a new normalized UTF-8 JSON file.
 */
declare(strict_types=1);

namespace DevAtlas\CentralDbStudio;
use InvalidArgumentException;
use stdClass;
use RuntimeException;

final class SnapshotImporter
{
    private const MAX_PAYLOAD = 16777216;
    private const MAX_FILE = 40 * 1024 * 1024;
    private const CHUNK_SIZE = 2000;
    private const SCHEMA = [
        'consol_data' => [
            'ReportCode' => 'RPT',
            'SMFCode' => '?100',
            'ReportName' => '500',
            'TableName' => '128',
            'Recipient' => '?max',
            'Department' => '?150',
            'GroupCode' => '?150',
            'Frequency' => '?100',
            'Schedule' => '?250',
            'Fields' => '?max',
            'SourceSystem' => '?150',
            'Remarks' => '?max',
            'InsertedAt' => 'date',
        ],
        'Source_database_tbl' => [
            'Source_DB_Code' => 'SBD',
            'Schema_Name' => 'name',
            'Is_Active' => 'bool',
            'InsertedAt' => 'date',
        ],
        'Source_tbl' => [
            'Source_DB_Code' => 'SBD',
            'Source_Table_Code' => 'STC',
            'Source_Table_Name' => 'name',
            'Is_Active' => 'bool',
            'InsertedAt' => 'date',
        ],
        'Source_column_tbl' => [
            'Source_Table_Code' => 'STC',
            'Source_Column_Code' => 'SCC',
            'Source_Column_Name' => 'name',
            'Is_Active' => 'bool',
            'InsertedAt' => 'date',
        ],
        'Report_tbl' => [
            'Report_Code' => 'RPT',
            'Report_Table_Code' => 'RTC',
            'Table_Name' => 'name',
            'Is_Active' => 'bool',
            'InsertedAt' => 'date',
        ],
        'Report_Column_tbl' => [
            'Report_Table_Code' => 'RTC',
            'Report_Column_Code' => 'RCC',
            'Report_Column_Name' => 'name',
            'Is_Active' => 'bool',
            'InsertedAt' => 'date',
        ],
        'Report_Column_Mapping_tbl' => [
            'Report_Column_Code' => 'RCC',
            'Source_Column_Code' => 'SCC',
            'Is_Active' => 'bool',
            'InsertedAt' => 'date',
        ],
        'Report_vw' => [
            'Report_Code' => 'RPT',
            'Report_Table_Code' => 'RTC',
            'Report_Column_Code' => 'RCC',
            'Source_DB_Code' => 'SBD',
            'Source_Table_Code' => 'STC',
            'Source_Column_Code' => 'SCC',
        ],
    ];
    private const PRIMARY_KEYS = [
        'consol_data' => ['ReportCode'],
        'Source_database_tbl' => ['Source_DB_Code'],
        'Source_tbl' => ['Source_Table_Code'],
        'Source_column_tbl' => ['Source_Column_Code'],
        'Report_tbl' => ['Report_Table_Code'],
        'Report_Column_tbl' => ['Report_Column_Code'],
        'Report_Column_Mapping_tbl' => ['Report_Column_Code', 'Source_Column_Code'],
        'Report_vw' => ['Report_Column_Code', 'Source_Column_Code'],
    ];

    private static function Check(bool $condition, string $message): void
    {
        if (!$condition)
        {
            throw new InvalidArgumentException($message);
        }
    }

    private static function ObjectFields(mixed $value, array $keys, string $at): array
    {
        self::Check($value instanceof stdClass, "$at must be an object.");
        $fields = get_object_vars($value);
        self::Check(count($fields) === count($keys) && !array_diff($keys, array_keys($fields)), "$at has unexpected or missing fields.");
        return $fields;
    }

    public static function ReadFile(string $path): array
    {
        self::Check(is_file($path) && is_readable($path), 'Input must be a readable local file.');
        $data = file_get_contents($path, false, null, 0, self::MAX_FILE + 1);
        self::Check(is_string($data), 'Cannot read input file.');
        return self::Parse($data);
    }

    public static function Parse(string $data): array
    {
        self::Check(strlen($data) <= self::MAX_FILE, 'Export file exceeds 40 MiB.');
        self::Check(function_exists('iconv'), 'PHP iconv extension is required.');
        if (str_starts_with($data, "\xFF\xFE") || str_starts_with($data, "\xFE\xFF"))
        {
            $encoding = str_starts_with($data, "\xFF\xFE") ? 'UTF-16LE' : 'UTF-16BE';
            $decoded = @iconv($encoding, 'UTF-8', substr($data, 2));
            self::Check(is_string($decoded), 'Invalid UTF-16 export file.');
            $data = $decoded;
        }
        elseif (str_starts_with($data, "\xEF\xBB\xBF"))
        {
            $data = substr($data, 3);
        }
        $json = '';
        $expected = 1;
        $total = null;
        $frameId = null;
        foreach (preg_split('/\r\n|\r|\n/', $data) as $line)
        {
            // SSMS text results may pad the output column with spaces.
            $line = trim($line, " \t");
            if ($line === '')
            {
                continue;
            }
            $parts = explode('|', $line, 6);
            self::Check(count($parts) === 6 && $parts[0] === 'CDB1', 'Invalid snapshot line. Export without SSMS headers or CSV quoting.');
            self::Check(preg_match('/\A[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}\z/', $parts[1]) === 1, 'Invalid frame snapshot ID.');
            $frameId ??= $parts[1];
            self::Check($frameId === $parts[1], 'Chunks from different snapshots cannot be mixed.');
            self::Check(preg_match('/\A[0-9]{8}\z/', $parts[2]) === 1 && preg_match('/\A[0-9]{8}\z/', $parts[3]) === 1, 'Invalid chunk number.');
            $index = (int) $parts[2];
            $declared = (int) $parts[3];
            self::Check($declared >= 1 && $declared <= (int) ceil(self::MAX_PAYLOAD / self::CHUNK_SIZE), 'Invalid chunk count.');
            $total ??= $declared;
            self::Check($declared === $total && $index === $expected && $index <= $total, 'Missing, duplicate, mixed or out-of-order chunk.');
            $chunk = $parts[5];
            self::Check(strlen($chunk) >= 1 && strlen($chunk) <= self::CHUNK_SIZE && ($index === $total || strlen($chunk) === self::CHUNK_SIZE), 'Invalid chunk length.');
            self::Check(preg_match('/\A[!-~]+\z/', $chunk) === 1, 'Unexpected non-ASCII or whitespace in wire payload.');
            self::Check(preg_match('/\A[0-9a-fA-F]{64}\z/', $parts[4]) === 1 && hash_equals(hash('sha256', $parts[1] . '|' . $parts[2] . '|' . $parts[3] . '|' . $chunk), strtolower($parts[4])), 'Chunk checksum mismatch.');
            $json .= $chunk;
            self::Check(strlen($json) <= self::MAX_PAYLOAD, 'Snapshot exceeds 16 MiB.');
            ++$expected;
        }
        self::Check($total !== null && $expected === $total + 1, 'Incomplete or empty export.');
        $raw = json_decode($json, false, 64, JSON_THROW_ON_ERROR);
        $header = self::ObjectFields($raw, ['format', 'version', 'database', 'text_encoding', 'snapshot_id', 'captured_at_utc', 'tables', 'counts'], 'Snapshot');
        self::Check($header['format'] === 'central-db-metadata' && $header['version'] === 1 && $header['database'] === 'central_db' && $header['text_encoding'] === 'utf16le-hex', 'Unsupported snapshot format, version, database or encoding.');
        self::Check(is_string($header['snapshot_id']) && preg_match('/\A[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}\z/', $header['snapshot_id']) === 1, 'Invalid snapshot ID.');
        self::Check(strtolower($header['snapshot_id']) === strtolower($frameId), 'Frame ID does not match snapshot ID.');
        self::Check(is_string($header['captured_at_utc']) && str_ends_with($header['captured_at_utc'], 'Z'), 'Capture time must be UTC.');
        $captured = self::Date(substr($header['captured_at_utc'], 0, -1), 'captured_at_utc') . 'Z';
        $tableObjects = self::ObjectFields($header['tables'], array_keys(self::SCHEMA), 'tables');
        $counts = self::ObjectFields($header['counts'], array_keys(self::SCHEMA), 'counts');
        $tables = [];
        $indexes = [];
        $recordTotal = 0;
        foreach (self::SCHEMA as $table => $columns)
        {
            self::Check(is_array($tableObjects[$table]), "$table must be an array.");
            self::Check(is_int($counts[$table]) && $counts[$table] === count($tableObjects[$table]), "$table count mismatch.");
            $recordTotal += $counts[$table];
            self::Check($recordTotal <= 50000, 'Snapshot exceeds 50000 rows.');
            $tables[$table] = [];
            $indexes[$table] = [];
            foreach ($tableObjects[$table] as $i => $rawRow)
            {
                $at = "$table row " . ($i + 1);
                $fields = self::ObjectFields($rawRow, array_keys($columns), $at);
                $row = [];
                foreach ($columns as $column => $type)
                {
                    $row[$column] = self::Field($fields[$column], $type, "$at.$column");
                }
                $key = implode('|', array_map(static fn ($k) => $row[$k], self::PRIMARY_KEYS[$table]));
                self::Check(!isset($indexes[$table][$key]), "$at duplicate primary key.");
                $indexes[$table][$key] = $row;
                $tables[$table][] = $row;
            }
        }
        self::Relationships($tables, $indexes);
        return [
            'format' => 'central-db-metadata',
            'version' => 1,
            'database' => 'central_db',
            'text_encoding' => 'utf-8',
            'snapshot_id' => strtolower($header['snapshot_id']),
            'captured_at_utc' => $captured,
            'wire_sha256' => hash('sha256', $json),
            'tables' => $tables,
            'counts' => $counts,
        ];
    }

    private static function Date(mixed $value, string $at): string
    {
        self::Check(is_string($value) && preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})T([0-9]{2}):([0-9]{2}):([0-9]{2})(?:\.([0-9]{3}))?\z/', $value, $m) === 1, "$at invalid datetime2(3).");
        self::Check(checkdate((int) $m[2], (int) $m[3], (int) $m[1]) && (int) $m[4] <= 23 && (int) $m[5] <= 59 && (int) $m[6] <= 59, "$at invalid date or time.");
        return substr($value, 0, 19) . '.' . ($m[7] ?? '000');
    }

    private static function Field(mixed $value, string $type, string $at): mixed
    {
        if ($type === 'bool')
        {
            self::Check(is_bool($value), "$at must be boolean.");
            return $value;
        }
        if ($type === 'date')
        {
            return self::Date($value, $at);
        }
        $nullable = str_starts_with($type, '?');
        if ($value === null)
        {
            self::Check($nullable, "$at must not be null.");
            return null;
        }
        $type = ltrim($type, '?');
        self::Check(is_string($value) && strlen($value) % 4 === 0 && ($value === '' || ctype_xdigit($value)), "$at invalid UTF-16LE hex.");
        $length = intdiv(strlen($value), 4);
        $limit = ctype_digit($type) ? (int) $type : ($type === 'name' ? 128 : ($type === 'max' ? self::MAX_PAYLOAD : 12));
        self::Check($length <= $limit, "$at exceeds its declared SQL length.");
        $text = @iconv('UTF-16LE', 'UTF-8', hex2bin($value));
        self::Check(is_string($text), "$at contains invalid UTF-16.");
        if (in_array($type, ['RPT', 'RTC', 'RCC', 'SBD', 'STC', 'SCC'], true))
        {
            self::Check(preg_match('/\A' . $type . '-[0-9]{4}-(?!000)[0-9]{3}\z/', $text) === 1, "$at invalid identifier.");
        }
        elseif ($type === 'name')
        {
            self::Check($text !== '' && trim($text, ' ') === $text, "$at invalid registry name.");
        }
        return $text;
    }

    private static function Foreign(array $indexes, string $table, string $code, string $at): array
    {
        self::Check(isset($indexes[$table][$code]), "$at has an orphan foreign key to $table.");
        return $indexes[$table][$code];
    }

    private static function UniqueNames(array $rows, string $name, ?string $parent, string $table): void
    {
        $seen = [];
        foreach ($rows as $row)
        {
            // Detect exact/ASCII case duplicates. SQL Server collation remains authoritative for all Unicode comparisons.
            $key = ($parent === null ? '' : $row[$parent] . '|') . strtolower($row[$name]);
            self::Check(!isset($seen[$key]), "$table contains duplicate names within the same parent.");
            $seen[$key] = true;
        }
    }

    private static function Relationships(array $tables, array $indexes): void
    {
        self::UniqueNames($tables['consol_data'], 'TableName', null, 'consol_data');
        self::UniqueNames($tables['Source_database_tbl'], 'Schema_Name', null, 'Source_database_tbl');
        self::UniqueNames($tables['Source_tbl'], 'Source_Table_Name', 'Source_DB_Code', 'Source_tbl');
        self::UniqueNames($tables['Source_column_tbl'], 'Source_Column_Name', 'Source_Table_Code', 'Source_column_tbl');
        self::UniqueNames($tables['Report_tbl'], 'Table_Name', 'Report_Code', 'Report_tbl');
        self::UniqueNames($tables['Report_Column_tbl'], 'Report_Column_Name', 'Report_Table_Code', 'Report_Column_tbl');
        foreach ($tables['Source_tbl'] as $row)
        {
            self::Foreign($indexes, 'Source_database_tbl', $row['Source_DB_Code'], 'Source_tbl');
        }
        foreach ($tables['Source_column_tbl'] as $row)
        {
            self::Foreign($indexes, 'Source_tbl', $row['Source_Table_Code'], 'Source_column_tbl');
        }
        foreach ($tables['Report_tbl'] as $row)
        {
            self::Foreign($indexes, 'consol_data', $row['Report_Code'], 'Report_tbl');
        }
        foreach ($tables['Report_Column_tbl'] as $row)
        {
            self::Foreign($indexes, 'Report_tbl', $row['Report_Table_Code'], 'Report_Column_tbl');
        }
        $expected = [];
        foreach ($tables['Report_Column_Mapping_tbl'] as $mapping)
        {
            $rc = self::Foreign($indexes, 'Report_Column_tbl', $mapping['Report_Column_Code'], 'Mapping');
            $sc = self::Foreign($indexes, 'Source_column_tbl', $mapping['Source_Column_Code'], 'Mapping');
            $rt = $indexes['Report_tbl'][$rc['Report_Table_Code']];
            $st = $indexes['Source_tbl'][$sc['Source_Table_Code']];
            $sd = $indexes['Source_database_tbl'][$st['Source_DB_Code']];
            if (!$mapping['Is_Active'] || !$rc['Is_Active'] || !$rt['Is_Active'] || !$sc['Is_Active'] || !$st['Is_Active'] || !$sd['Is_Active'])
            {
                continue;
            }
            $key = $rc['Report_Column_Code'] . '|' . $sc['Source_Column_Code'];
            $expected[$key] = [
                'Report_Code' => $rt['Report_Code'],
                'Report_Table_Code' => $rt['Report_Table_Code'],
                'Report_Column_Code' => $rc['Report_Column_Code'],
                'Source_DB_Code' => $sd['Source_DB_Code'],
                'Source_Table_Code' => $st['Source_Table_Code'],
                'Source_Column_Code' => $sc['Source_Column_Code'],
            ];
        }
        self::Check(count($expected) === count($indexes['Report_vw']), 'Report_vw does not match the active mapping count.');
        foreach ($expected as $key => $row)
        {
            self::Check(isset($indexes['Report_vw'][$key]) && $indexes['Report_vw'][$key] === $row, 'Report_vw contains inconsistent or missing lineage.');
        }
    }
}

