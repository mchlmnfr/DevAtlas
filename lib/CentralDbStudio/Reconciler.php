<?php
declare(strict_types=1);
namespace DevAtlas\CentralDbStudio;

final class Reconciler
{
    /** Compare exact natural names; SQL Server's live collation remains authoritative. */
    public static function Compare(string $reportCode, array $rows, array $snapshot): array
    {
        $tables = $snapshot['tables']; $indexes = [];
        foreach ([['Report_tbl','Report_Code','Table_Name'],['Report_Column_tbl','Report_Table_Code','Report_Column_Name'],
                  ['Source_database_tbl',null,'Schema_Name'],['Source_tbl','Source_DB_Code','Source_Table_Name'],
                  ['Source_column_tbl','Source_Table_Code','Source_Column_Name']] as [$table,$parent,$name]) {
            foreach ($tables[$table] as $row) $indexes[$table][Definition::Json([$parent?$row[$parent]:null,$row[$name]])]=$row;
        }
        $master = array_column($tables['consol_data'],null,'ReportCode');
        $mappings = [];
        foreach ($tables['Report_Column_Mapping_tbl'] as $row) $mappings[$row['Report_Column_Code'].'|'.$row['Source_Column_Code']]=$row;
        $find = static fn($table,$parent,$name)=>$indexes[$table][Definition::Json([$parent,$name])] ?? null;
        $result = [];
        foreach ($rows as $i=>$input) {
            $rt = $find('Report_tbl',$reportCode,$input['ReportTable']);
            $rc = $rt && $input['ReportColumn']!==null ? $find('Report_Column_tbl',$rt['Report_Table_Code'],$input['ReportColumn']):null;
            $sd = $input['SourceSchema']!==null ? $find('Source_database_tbl',null,$input['SourceSchema']):null;
            $st = $sd ? $find('Source_tbl',$sd['Source_DB_Code'],$input['SourceTable']):null;
            $sc = $st ? $find('Source_column_tbl',$st['Source_Table_Code'],$input['SourceColumn']):null;
            $mapping = $rc && $sc ? ($mappings[$rc['Report_Column_Code'].'|'.$sc['Source_Column_Code']] ?? null):null;
            $required = [$rt];
            if ($input['ReportColumn']!==null) $required[]=$rc;
            if ($input['SourceSchema']!==null) array_push($required,$sd,$st,$sc,$mapping);
            $missing = !isset($master[$reportCode]) || in_array(null,$required,true);
            $inactive = count(array_filter($required, static fn($r)=>$r!==null && !$r['Is_Active']))>0;
            $status = $inactive?'inactive_conflict':($missing?'not_observed':'observed_present');
            $codes = ['Report_Code'=>$reportCode,'Report_Table_Code'=>$rt['Report_Table_Code'] ?? null,
                'Report_Column_Code'=>$rc['Report_Column_Code'] ?? null,'Source_DB_Code'=>$sd['Source_DB_Code'] ?? null,
                'Source_Table_Code'=>$st['Source_Table_Code'] ?? null,'Source_Column_Code'=>$sc['Source_Column_Code'] ?? null];
            $result[] = ['row'=>$i+1,'status'=>$status,'codes'=>$codes];
        }
        $statuses = array_column($result,'status');
        $summary = count(array_unique($statuses))===1?$statuses[0]:'partially_present';
        return ['status'=>$summary,'rows'=>$result,'comparison'=>'Exact names; snapshot observation does not establish execution attribution.'];
    }
}
