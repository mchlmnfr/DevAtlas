<?php
declare(strict_types=1);

namespace DevAtlas\DataConversion;

use RuntimeException;
use SplFileObject;

const CONSOL_COLUMNS = [
    'ReportCode', 'SMFCode', 'ReportName', 'TableName', 'Recipient',
    'Department', 'GroupCode', 'Frequency', 'Schedule', 'Fields',
    'SourceSystem', 'Remarks', 'InsertedAt'
];
const CONSOL_OPTIONAL_LENGTHS = [
    'SMFCode' => 100, 'Department' => 150, 'GroupCode' => 150,
    'Frequency' => 100, 'Schedule' => 250, 'SourceSystem' => 150,
];
/** Recognize exact database names and the headings in (1) Department.xlsx. */
function consolHeaderName(string $header): ?string {
    $key = strtolower(trim(preg_replace('/\s+/u', ' ', $header)));
    $key = preg_replace('/\s*\([^)]*\)/u', '', $key);
    $key = preg_replace('/[^a-z0-9]+/u', '', $key);
    $aliases = [
        'reportcode'=>'ReportCode', 'smfcode'=>'SMFCode', 'smfnumbers'=>'SMFCode',
        'reportname'=>'ReportName', 'dataextractfiles'=>'ReportName',
        'tablename'=>'TableName', 'recipient'=>'Recipient',
        'department'=>'Department', 'group'=>'GroupCode', 'groupcode'=>'GroupCode',
        'frequency'=>'Frequency', 'schedule'=>'Schedule',
        'fields'=>'Fields', 'source'=>'SourceSystem', 'sourcesystem'=>'SourceSystem',
        'remarks'=>'Remarks', 'insertedat'=>'InsertedAt',
    ];
    // The workbook contains parenthetical text in the headings and newlines.
    // Some cells use a spelling variant such as "Remarks (dcod comments)".
    return $aliases[$key] ?? null;
}
function consolLength(string $str): int {
    if (function_exists('mb_strlen')) return mb_strlen($str, 'UTF-8');
    return preg_match_all('/./us', $str) ?: 0;
}
function consolRead(string $file, string $delimiter, bool $preview = true): array {
    $fh = openCsv($file, $delimiter);
    $headers = $fh->fgetcsv();
    if (!is_array($headers) || $headers === [null]) throw new RuntimeException('Worksheet has no header row.');
    $headers[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string)$headers[0]);
    $columnMap = []; $ignored = [];
    
    foreach ($headers as $ix => $value) {
        $name = trim(utf8((string)$value));
        if ($name === '') throw new RuntimeException('Blank source header at column ' . ($ix + 1));
        $real = consolHeaderName($name);
        if ($real === null) throw new RuntimeException('Column ' . $name . ' cannot be mapped to dbo.consol_data.');
        if (isset($columnMap[$real]) || in_array($real, $ignored, true)) throw new RuntimeException('Duplicate source header: ' . $real);
        if (in_array($real, ['TableName', 'InsertedAt'], true)) { $ignored[] = $real; continue; }
        $columnMap[$real] = $ix;
    }
    foreach (['ReportName'] as $required) {
        if (!array_key_exists($required, $columnMap)) throw new RuntimeException('Source must include a ' . $required . ' column.');
    }
    $count = 0; $generated = 0; $seen = []; $sample = [];
    while (!$fh->eof()) {
        $cells = $fh->fgetcsv();
        if (!is_array($cells) || $cells === [null]) continue;
        $hasValue = false;
        foreach ($cells as $cell) if ($cell !== null && trim((string)$cell) !== '') { $hasValue = true; break; }
        if (!$hasValue) continue;
        if (count($cells) !== count($headers)) throw new RuntimeException('Record ' . ($count + 2) . ': column count does not match the header.');
        $data = consolValidateRow($cells, $columnMap, $count + 2);
        $code = $data['ReportCode'];
        if ($code === null) $generated++;
        if ($code !== null && isset($seen[$code])) throw new RuntimeException('Duplicate ReportCode in upload: ' . $code . ' (rows ' . $seen[$code] . ' and ' . ($count + 2) . ').');
        if ($code !== null) $seen[$code] = $count + 2;
        $count++;
        if ($count > 100000) throw new RuntimeException('Use no more than 100,000 data rows per conversion.');
        if ($preview && count($sample) < 5) $sample[] = $data;
    }
    if ($count === 0) throw new RuntimeException('No data rows in worksheet.');
    $ordered = array_values(array_filter(CONSOL_COLUMNS, static fn($c) => $c !== 'InsertedAt' && (in_array($c, ['ReportCode','TableName'], true) || isset($columnMap[$c]))));
    return ['rows' => $count, 'columns' => $ordered, 'preview' => $sample, 'ignored' => $ignored, 'generated_code_rows' => $generated];
}
function consolValidateRow(array $cells, array $columnMap, int $rowNum): array {
    $data = [];
    foreach ($columnMap as $col => $index) {
        $value = utf8((string)($cells[$index] ?? ''));
        if (preg_match('/^\h*(?:GO\b|!!|:)/mi', $value)) throw new RuntimeException("Row $rowNum: batch separators and SQLCMD command lines are not allowed in metadata.");
        if (str_contains($value, "\0")) throw new RuntimeException("Row $rowNum: NUL byte in $col.");
        $data[$col] = trim($value) === '' ? null : $value;
    }
    $code = trim((string)($data['ReportCode'] ?? ''));
    if ($code !== '' && !preg_match('/^RPT-[0-9]{4}-[0-9]{3}$/D', $code)) throw new RuntimeException("Row $rowNum: ReportCode must match RPT-0000-000, got '" . $code . "'.");
    $data['ReportCode'] = $code === '' ? null : $code;
    if (trim((string)($data['ReportName'] ?? '')) === '') throw new RuntimeException("Row $rowNum: ReportName is required.");
    if (consolLength((string)$data['ReportName']) > 500) throw new RuntimeException("Row $rowNum: ReportName exceeds 500 characters.");
    foreach (CONSOL_OPTIONAL_LENGTHS as $col => $max) {
        if (isset($data[$col]) && consolLength($data[$col]) > $max) throw new RuntimeException("Row $rowNum: $col exceeds $max characters.");
    }
    $data['TableName'] = $code === '' ? null : strtolower(str_replace('-', '_', $code));
    return $data;
}
/** Generate single-row INSERTs; the installed trigger allocates omitted codes. */
function consolSql(string $file, string $delimiter, int $unusedBatchSize = 500): void {
    $structure = consolRead($file, $delimiter, false);
    $columns = $structure['columns'];
    $autoColumns = array_values(array_diff($columns, ['ReportCode','TableName']));
    $metadata = array_values(array_diff(CONSOL_COLUMNS, ['ReportCode','TableName','InsertedAt']));
    echo "-- Report consolidation | SQL Server 2012 | INSERT ONLY\r\n";
    echo "-- Missing ReportCode/TableName are omitted so the existing automatic-code trigger assigns them.\r\n";
    echo "-- One INSERT per row. Supplied codes keep the existing code/table duplicate policy.\r\n";
    echo "-- Code-free rows skip identical metadata (all ten business fields, NULL-safe); no existing rows are updated.\r\n";
    echo "-- Review and run in a fresh SSMS window with SQLCMD mode OFF. No triggers or schema are changed.\r\n";
    echo "USE [central_db];\r\nGO\r\n";
    echo "IF @@TRANCOUNT<>0 BEGIN RAISERROR(N'Use a fresh session without an open transaction.',16,1); RETURN; END;\r\n";
    echo "SET NOCOUNT ON;\r\nSET XACT_ABORT ON;\r\n";
    echo "DECLARE @InsertedRows int=0, @SkippedRows int=0, @AssignedCode varchar(12), @AssignedTable sysname;\r\n";
    echo "DECLARE @Results table(SourceRow int,ReportCode varchar(12),TableName sysname,Outcome varchar(16));\r\n";
    echo "BEGIN TRY\r\n    BEGIN TRANSACTION;\r\n";
    if ($structure['generated_code_rows'] > 0) {
        echo "    IF NOT EXISTS(SELECT 1 FROM sys.triggers t JOIN sys.trigger_events e ON e.object_id=t.object_id\r\n";
        echo "        WHERE t.parent_id=OBJECT_ID(N'dbo.consol_data',N'U') AND t.is_instead_of_trigger=1 AND t.is_disabled=0 AND e.type_desc=N'INSERT')\r\n";
        echo "        THROW 51850, 'Code-free rows require an enabled INSTEAD OF INSERT automatic-code trigger on dbo.consol_data.', 1;\r\n";
    }
    $fh = openCsv($file, $delimiter); $headers = $fh->fgetcsv(); $map = [];
    foreach ($headers as $ix => $head) {
        $col = consolHeaderName(trim(preg_replace('/^\xEF\xBB\xBF/', '', (string)$head)));
        if ($col !== null && !in_array($col, ['TableName','InsertedAt'], true)) $map[$col] = $ix;
    }
    $row = 0;
    while (!$fh->eof()) {
        $cells = $fh->fgetcsv();
        if (!is_array($cells) || $cells === [null] || !array_filter($cells, static fn($v) => $v !== null && trim((string)$v) !== '')) continue;
        $data = consolValidateRow($cells, $map, $row + 2); $row++;
        $literal = static fn($v) => $v === null ? 'NULL' : sqlLiteral((string)$v, false);
        $hasCode = $data['ReportCode'] !== null;
        $insertColumns = $hasCode ? $columns : $autoColumns;
        $quoted = implode(', ', array_map(static fn($c) => quoteIdentifier($c), $insertColumns));
        $values = implode(', ', array_map(static fn($c) => $literal($data[$c] ?? null), $insertColumns));
        $code = $literal($data['ReportCode']); $table = $literal($data['TableName']);
        $left = implode(', ', array_map(static fn($c) => quoteIdentifier($c), $metadata));
        $right = implode(', ', array_map(static fn($c) => $literal($data[$c] ?? null), $metadata));
        $same = "NOT EXISTS(SELECT $left EXCEPT SELECT $right)";
        $predicate = $hasCode ? "[ReportCode]=$code OR [TableName]=$table" : $same;
        echo "\r\n    -- Source row $row\r\n    SET @AssignedCode=NULL; SET @AssignedTable=NULL;\r\n";
        echo "    IF NOT EXISTS(SELECT 1 FROM dbo.consol_data WITH (UPDLOCK,HOLDLOCK) WHERE $predicate)\r\n    BEGIN\r\n";
        echo "        INSERT INTO dbo.consol_data ($quoted) VALUES ($values);\r\n";
        $verify = $hasCode ? "[ReportCode]=$code AND [TableName]=$table" : $same;
        echo "        IF (SELECT COUNT(*) FROM dbo.consol_data WHERE $verify)<>1\r\n";
        echo "            THROW 51851, 'The trigger did not produce one verifiable report row. Changes were rolled back.', 1;\r\n";
        echo "        SELECT @AssignedCode=ReportCode,@AssignedTable=TableName FROM dbo.consol_data WHERE $verify;\r\n";
        echo "        IF @AssignedCode IS NULL OR @AssignedCode COLLATE Latin1_General_BIN2 NOT LIKE 'RPT-[0-9][0-9][0-9][0-9]-[0-9][0-9][0-9]'\r\n";
        echo "           OR RIGHT(@AssignedCode,3)='000' OR @AssignedTable IS NULL OR @AssignedTable COLLATE Latin1_General_BIN2<>LOWER(REPLACE(@AssignedCode,'-','_'))\r\n";
        echo "            THROW 51852, 'The trigger returned an invalid code or table mapping. Changes were rolled back.', 1;\r\n";
        echo "        SET @InsertedRows=@InsertedRows+1;\r\n";
        echo "        INSERT @Results VALUES($row,@AssignedCode,@AssignedTable,'INSERTED');\r\n    END\r\n    ELSE\r\n    BEGIN\r\n";
        echo "        SET @SkippedRows=@SkippedRows+1;\r\n        INSERT @Results VALUES($row,NULL,NULL,'SKIPPED');\r\n    END;\r\n";
    }
    echo "    IF XACT_STATE()<>1 OR @@TRANCOUNT<>1 THROW 51853, 'Unexpected transaction state; registration cannot commit.', 1;\r\n";
    echo "    COMMIT TRANSACTION;\r\n    SELECT @InsertedRows AS InsertedRows,@SkippedRows AS SkippedExistingRows;\r\n";
    echo "    SELECT SourceRow,ReportCode,TableName,Outcome FROM @Results ORDER BY SourceRow;\r\n";
    echo "END TRY\r\nBEGIN CATCH\r\n    IF XACT_STATE()<>0 ROLLBACK TRANSACTION;\r\n    THROW;\r\nEND CATCH;\r\nGO\r\n";
}
