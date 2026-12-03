<?php
/** Synthetic, in-memory import tests. No MSSQL/PostgreSQL connection or production data. */
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/../lib/CentralDbStudio/SnapshotImporter.php';
use DevAtlas\CentralDbStudio\SnapshotImporter as CentralDbSnapshotImporter;

require_once __DIR__.'/fixtures/central-db-studio.php';
$fixture = BuildFixture();
$wire = Frame($fixture);
$tests = 0;
function AssertTest(bool $ok, string $name): void
{
    global $tests;
    if (!$ok)
    {
        throw new RuntimeException('FAIL: ' . $name);
    }
    ++$tests;
    echo 'PASS: ' . $name . PHP_EOL;
}
function Reject(string $name, string $wire, string $expected): void
{
    try
    {
        CentralDbSnapshotImporter::Parse($wire);
    }
    catch (Throwable $error)
    {
        AssertTest(str_contains($error->getMessage(), $expected), $name . ' [' . $error->getMessage() . ']');
        return;
    }
    AssertTest(false, $name);
}
$parsed = CentralDbSnapshotImporter::Parse($wire);
AssertTest($parsed['counts'] === $fixture['counts'] && $parsed['counts']['Report_vw'] === 2, 'complete snapshot and active-only lineage');
AssertTest($parsed['tables']['consol_data'][0]['ReportName'] === 'Synthetic café 😀' && HexText($parsed['tables']['consol_data'][0]['Remarks']) === $fixture['tables']['consol_data'][0]['Remarks'], 'Unicode, long multiline text, quotes and control characters preserved');
AssertTest($parsed['tables']['consol_data'][0]['SMFCode'] === null && $parsed['tables']['consol_data'][0]['Department'] === '', 'NULL and empty string distinct');
AssertTest(CentralDbSnapshotImporter::Parse("\xEF\xBB\xBF" . $wire) === $parsed, 'UTF-8 BOM');
AssertTest(CentralDbSnapshotImporter::Parse("\xFF\xFE" . iconv('UTF-8', 'UTF-16LE', $wire)) === $parsed, 'UTF-16LE SSMS/Notepad export');
AssertTest(CentralDbSnapshotImporter::Parse("\xFE\xFF" . iconv('UTF-8', 'UTF-16BE', $wire)) === $parsed, 'UTF-16BE export');
AssertTest(CentralDbSnapshotImporter::Parse(str_replace("\r\n", "   \r\n", $wire)) === $parsed, 'SSMS space padding');
$empty = $fixture;
foreach ($empty['tables'] as $key => $rows)
{
    if ($key !== 'consol_data')
    {
        $empty['tables'][$key] = [];
        $empty['counts'][$key] = 0;
    }
}
AssertTest(CentralDbSnapshotImporter::Parse(Frame($empty))['counts']['Report_vw'] === 0, 'empty registries and unmapped master reports');
$lines = explode("\r\n", trim($wire));
Reject('missing final chunk', implode("\n", array_slice($lines, 0, -1)), 'Incomplete');
Reject('out of order chunks', implode("\n", array_reverse($lines)), 'out-of-order');
$broken = $lines;
$broken[0] = substr($broken[0], 0, -1) . ($broken[0][-1] === 'X' ? 'Y' : 'X');
Reject('checksum mismatch', implode("\n", $broken), 'checksum mismatch');
$other = $fixture;
$other['snapshot_id'] = 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee';
$otherLines = explode("\r\n", trim(Frame($other)));
$mixed = $lines;
$mixed[1] = $otherLines[1];
Reject('mixed snapshot chunks', implode("\n", $mixed), 'different snapshots');
Reject('SSMS header contamination', "SnapshotChunk\n" . $wire, 'Invalid snapshot line');
$bad = $fixture; $bad['version'] = 2; Reject('unsupported version', Frame($bad), 'Unsupported snapshot');
$bad = $fixture; ++$bad['counts']['Report_tbl']; Reject('count mismatch', Frame($bad), 'count mismatch');
$bad = $fixture; $bad['tables']['Report_tbl'][] = $bad['tables']['Report_tbl'][0]; ++$bad['counts']['Report_tbl']; Reject('duplicate primary key', Frame($bad), 'duplicate primary key');
$bad = $fixture; $bad['tables']['Report_tbl'][1]['Table_Name'] = HexText('t'); Reject('duplicate natural name', Frame($bad), 'duplicate names');
$bad = $fixture; $bad['tables']['Source_tbl'][0]['Source_DB_Code'] = HexText('SBD-2026-999'); Reject('orphan foreign key', Frame($bad), 'orphan foreign key');
$bad = $fixture; $bad['tables']['Report_vw'][0]['Source_DB_Code'] = HexText('SBD-2026-002'); Reject('inconsistent derived parent code', Frame($bad), 'inconsistent or missing lineage');
$bad = $fixture; array_pop($bad['tables']['Report_vw']); --$bad['counts']['Report_vw']; Reject('missing active view row', Frame($bad), 'active mapping count');
$bad = $fixture; $bad['tables']['Source_database_tbl'][0]['Is_Active'] = 1; Reject('invalid boolean', Frame($bad), 'must be boolean');
$bad = $fixture; $bad['tables']['consol_data'][0]['ReportName'] = '00D8'; Reject('unpaired UTF-16 surrogate', Frame($bad), 'invalid UTF-16');
$bad = $fixture; $bad['tables']['Report_tbl'][0]['Table_Name'] = HexText(str_repeat('a', 129)); Reject('SQL length exceeded', Frame($bad), 'exceeds its declared SQL length');
$bad = $fixture; $bad['tables']['consol_data'][0]['InsertedAt'] = '2026-02-30T12:00:00.000'; Reject('invalid date', Frame($bad), 'invalid date or time');
$bad = $fixture; $bad['tables']['Report_tbl'][0]['Report_Table_Code'] = HexText('RTC-2026-000'); Reject('zero sequence', Frame($bad), 'invalid identifier');
echo "PASS: $tests tests completed." . PHP_EOL;
if (isset($argv[1]))
{
    // Optional fixture for manually testing the importer; never production metadata.
    if (file_put_contents($argv[1], $wire, LOCK_EX) !== strlen($wire))
    {
        throw new RuntimeException('Fixture output failed.');
    }
}
