<?php
declare(strict_types=1);
namespace DevAtlas\CentralDbStudio;
use InvalidArgumentException;
use RuntimeException;

final class SqlGenerator
{
    public static function Generate(string $reportCode, array $rows, bool $commit, array $context): string
    {
        $reportCode = Definition::ReportCode($reportCode); $rows = Definition::Rows($rows);
        foreach (['export_id','draft_id','snapshot_id'] as $key) {
            if (!preg_match('/\A[0-9a-f-]{36}\z/', $context[$key] ?? '')) throw new InvalidArgumentException('Invalid SQL export context.');
        }
        if (!preg_match('/\A[a-z][a-z0-9_-]{0,39}\z/', $context['environment'] ?? '') || !is_int($context['version'] ?? null) || $context['version']<1) {
            throw new InvalidArgumentException('Invalid SQL export environment or draft version.');
        }
        $template = file_get_contents(__DIR__.'/../../database/central-db-studio/register-definition.sql');
        $start = strpos($template, '-- SECTION 1:'); $end = strpos($template, '-- SECTION 2:');
        if ($start===false || $end===false || $end<$start) throw new RuntimeException('Registration template is unavailable.');
        $header = '-- DevAtlas Central DB Studio | Environment label: '.$context['environment']."\r\n"
            .'-- Export: '.$context['export_id'].' | Draft: '.$context['draft_id'].' | Version: '.$context['version']."\r\n"
            .'-- Snapshot: '.$context['snapshot_id']." | Environment label does not verify the connected SQL Server instance.\r\n"
            ."-- Exporting is not execution. Review the destination and run the entire batch in SSMS with SQLCMD mode OFF.\r\n";
        $input = '-- SECTION 1: Generated reviewed definition.' . "\r\nDECLARE @CommitChanges BIT = ".($commit?'1':'0').";\r\n"
            ."DECLARE @ReportCodeInput NVARCHAR(4000) = N'".$reportCode."';\r\n"
            ."DECLARE @Input TABLE (InputRowID INT IDENTITY(1,1) PRIMARY KEY,ReportTable NVARCHAR(MAX) NOT NULL,ReportColumn NVARCHAR(MAX) NULL,SourceSchema NVARCHAR(MAX) NULL,SourceTable NVARCHAR(MAX) NULL,SourceColumn NVARCHAR(MAX) NULL);\r\n";
        foreach (array_chunk($rows,1000) as $batch) {
            $input .= 'INSERT @Input ('.implode(', ',Definition::FIELDS).") VALUES\r\n";
            $values = [];
            foreach ($batch as $row) {
                $values[] = '('.implode(', ',array_map(static fn($value)=>$value===null?'NULL':"N'".str_replace("'","''",$value)."'",array_values($row))).')';
            }
            $input .= implode(",\r\n",$values).";\r\n";
        }
        // Section 2 is copied byte-for-byte from the supplied approved engine.
        return $header.ltrim(substr($template,0,$start),"\xEF\xBB\xBF").$input."\r\n".substr($template,$end);
    }
}
