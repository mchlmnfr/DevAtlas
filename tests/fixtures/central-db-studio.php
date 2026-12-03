<?php
/** Synthetic metadata only. Never use this fixture as production configuration. */
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
function HexText(string $text): string
{
    return strtoupper(bin2hex(iconv('UTF-8', 'UTF-16LE', $text)));
}
function EncodeRows(array $rows): array
{
    return array_map(static function (array $row): array {
        foreach ($row as $key => $value)
        {
            if (is_string($value) && $key !== 'InsertedAt')
            {
                $row[$key] = HexText($value);
            }
        }
        return $row;
    }, $rows);
}
function BuildFixture(): array
{
    $time = '2026-12-03T12:00:00.123';
    $active = ['Is_Active' => true, 'InsertedAt' => $time];
    $inactive = ['Is_Active' => false, 'InsertedAt' => $time];
    $tables = [
        'consol_data' => [[
            'ReportCode' => 'RPT-2026-001', 'SMFCode' => null, 'ReportName' => 'Synthetic café 😀',
            'TableName' => 'rpt_2026_001', 'Recipient' => null, 'Department' => '', 'GroupCode' => null,
            'Frequency' => 'Daily', 'Schedule' => null, 'Fields' => null, 'SourceSystem' => null,
            'Remarks' => str_repeat("Long text: \"quoted\" \\ ampersand & < >\r\n\t😀\0", 110), 'InsertedAt' => $time,
        ], [
            'ReportCode' => 'RPT-2026-002', 'SMFCode' => null, 'ReportName' => 'No logical tables',
            'TableName' => 'rpt_2026_002', 'Recipient' => null, 'Department' => null, 'GroupCode' => null,
            'Frequency' => null, 'Schedule' => null, 'Fields' => null, 'SourceSystem' => null,
            'Remarks' => null, 'InsertedAt' => $time,
        ]],
        'Source_database_tbl' => [
            ['Source_DB_Code' => 'SBD-2026-001', 'Schema_Name' => 'TEST_A'] + $active,
            ['Source_DB_Code' => 'SBD-2026-002', 'Schema_Name' => 'TEST_B'] + $inactive,
        ],
        'Source_tbl' => [
            ['Source_DB_Code' => 'SBD-2026-001', 'Source_Table_Code' => 'STC-2026-001', 'Source_Table_Name' => 'T'] + $active,
            ['Source_DB_Code' => 'SBD-2026-002', 'Source_Table_Code' => 'STC-2026-002', 'Source_Table_Name' => 'T'] + $active,
        ],
        'Source_column_tbl' => [
            ['Source_Table_Code' => 'STC-2026-001', 'Source_Column_Code' => 'SCC-2026-001', 'Source_Column_Name' => 'A'] + $active,
            ['Source_Table_Code' => 'STC-2026-001', 'Source_Column_Code' => 'SCC-2026-002', 'Source_Column_Name' => 'B'] + $active,
            ['Source_Table_Code' => 'STC-2026-002', 'Source_Column_Code' => 'SCC-2026-003', 'Source_Column_Name' => 'A'] + $active,
        ],
        'Report_tbl' => [
            ['Report_Code' => 'RPT-2026-001', 'Report_Table_Code' => 'RTC-2026-001', 'Table_Name' => 'T'] + $active,
            ['Report_Code' => 'RPT-2026-001', 'Report_Table_Code' => 'RTC-2026-002', 'Table_Name' => 'NO_COLUMNS'] + $active,
        ],
        'Report_Column_tbl' => [
            ['Report_Table_Code' => 'RTC-2026-001', 'Report_Column_Code' => 'RCC-2026-001', 'Report_Column_Name' => 'A'] + $active,
            ['Report_Table_Code' => 'RTC-2026-001', 'Report_Column_Code' => 'RCC-2026-002', 'Report_Column_Name' => 'B'] + $active,
        ],
        'Report_Column_Mapping_tbl' => [
            ['Report_Column_Code' => 'RCC-2026-001', 'Source_Column_Code' => 'SCC-2026-001'] + $active,
            ['Report_Column_Code' => 'RCC-2026-001', 'Source_Column_Code' => 'SCC-2026-002'] + $active,
            ['Report_Column_Code' => 'RCC-2026-001', 'Source_Column_Code' => 'SCC-2026-003'] + $active,
            ['Report_Column_Code' => 'RCC-2026-002', 'Source_Column_Code' => 'SCC-2026-002'] + $inactive,
        ],
        'Report_vw' => [
            ['Report_Code' => 'RPT-2026-001', 'Report_Table_Code' => 'RTC-2026-001', 'Report_Column_Code' => 'RCC-2026-001', 'Source_DB_Code' => 'SBD-2026-001', 'Source_Table_Code' => 'STC-2026-001', 'Source_Column_Code' => 'SCC-2026-001'],
            ['Report_Code' => 'RPT-2026-001', 'Report_Table_Code' => 'RTC-2026-001', 'Report_Column_Code' => 'RCC-2026-001', 'Source_DB_Code' => 'SBD-2026-001', 'Source_Table_Code' => 'STC-2026-001', 'Source_Column_Code' => 'SCC-2026-002'],
        ],
    ];
    return ['format' => 'central-db-metadata', 'version' => 1, 'database' => 'central_db',
        'text_encoding' => 'utf16le-hex', 'snapshot_id' => '11111111-2222-4333-8444-555555555555',
        'captured_at_utc' => $time . 'Z', 'tables' => array_map('EncodeRows', $tables), 'counts' => array_map('count', $tables)];
}
function Frame(array $snapshot): string
{
    $chunks = str_split(json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), 2000);
    $lines = [];
    foreach ($chunks as $i => $chunk)
    {
        $prefix = sprintf('%s|%08d|%08d|', $snapshot['snapshot_id'], $i + 1, count($chunks));
        $lines[] = 'CDB1|' . $prefix . strtoupper(hash('sha256', $prefix . $chunk)) . '|' . $chunk;
    }
    return implode("\r\n", $lines) . "\r\n";
}
