<?php
declare(strict_types=1);
namespace DevAtlas\CentralDbStudio;
use CodeIgniter\Database\BaseConnection;
use Database;
use InvalidArgumentException;
use DomainException;
use Permissions;
use Throwable;

final class Studio
{
    public function __construct(private BaseConnection $db, private Integration $integration = new OfflineExchange()) {}
    private function Actor(): int { return (int)(Permissions::Actor()['user_id'] ?? 0); }
    private function Guard(string $permission='view'): void { Permissions::Require('centraldbstudio',$permission); }
    public static function Id(mixed $id): string
    {
        if (!is_string($id) || !preg_match('/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/', $id)) throw new InvalidArgumentException('Invalid record identifier.');
        return $id;
    }
    public static function Uuid(): string
    {
        $b=random_bytes(16); $b[6]=chr((ord($b[6])&15)|64); $b[8]=chr((ord($b[8])&63)|128); $h=bin2hex($b);
        return substr($h,0,8).'-'.substr($h,8,4).'-'.substr($h,12,4).'-'.substr($h,16,4).'-'.substr($h,20);
    }
    private function One(string $sql,array $args=[]): ?array { return $this->db->query($sql,$args)->getUnbufferedRow('array') ?: null; }
    private function All(string $sql,array $args=[]): array { return $this->db->query($sql,$args)->getResultArray(); }
    private function Tx(callable $f): mixed
    {
        $this->db->transBegin();
        try { $out=$f(); if (!$this->db->transCommit()) throw new DomainException('Transaction could not complete.'); return $out; }
        catch (Throwable $e) { $this->db->transRollback(); throw $e; }
    }
    private function Event(string $action,?string $id,array $details=[]): void
    {
        $this->db->query('INSERT INTO cdbs_events(actor_id,action,object_id,details_json) VALUES(?,?,?,?::jsonb)',[$this->Actor(),$action,$id,Definition::Json($details)]);
    }
    private function Environment(string $key,bool $lock=false): array
    {
        if (!preg_match('/\A[a-z][a-z0-9_-]{0,39}\z/',$key)) throw new InvalidArgumentException('Select a valid environment.');
        return $this->One('SELECT * FROM cdbs_environments WHERE environment_key=?'.($lock?' FOR UPDATE':''),[$key]) ?? throw new DomainException('Environment not found.');
    }
    public function CreateEnvironment(array $data): array
    {
        $this->Guard(); if (!Permissions::IsAdmin()) Permissions::Deny(true);
        $key=$data['environment'] ?? ''; $label=trim((string)($data['label'] ?? ''));
        if (!is_string($key) || !preg_match('/\A[a-z][a-z0-9_-]{0,39}\z/',$key) || $label==='' || mb_strlen($label)>80 || preg_match('/[\x00-\x1f]/',$label)) throw new InvalidArgumentException('Use an environment key such as test or production and a label up to 80 characters.');
        return $this->Tx(function()use($key,$label){
            if ($this->One('SELECT 1 FROM cdbs_environments WHERE environment_key=?',[$key])) throw new DomainException('Environment already exists.');
            $this->db->query('INSERT INTO cdbs_environments(environment_key,label) VALUES(?,?)',[$key,$label]);
            $this->Event('environment_created',null); return $this->Environment($key);
        });
    }
    public function State(?string $environment): array
    {
        $this->Guard();
        $envs=$this->All('SELECT e.*,s.captured_at,s.snapshot_uuid FROM cdbs_environments e LEFT JOIN cdbs_snapshots s ON s.id=e.current_snapshot_id ORDER BY e.label');
        if (!$environment) $environment=$envs[0]['environment_key'] ?? null;
        if (!$environment) return ['environments'=>$envs,'environment'=>null,'snapshots'=>[],'drafts'=>[],'exports'=>[]];
        $env=$this->Environment($environment);
        return ['environments'=>$envs,'environment'=>$env,
            'snapshots'=>$this->All('SELECT id,snapshot_uuid,captured_at,imported_at,imported_by,wire_sha256,counts_json FROM cdbs_snapshots WHERE environment_key=? ORDER BY imported_at DESC LIMIT 100',[$environment]),
            'drafts'=>$this->All('SELECT id,report_code,current_version,created_by,updated_at FROM cdbs_drafts WHERE environment_key=? ORDER BY updated_at DESC LIMIT 100',[$environment]),
            'exports'=>$this->All('SELECT e.id,e.draft_id,d.report_code,e.version,e.mode,e.exported_at,e.sql_sha256,(SELECT r.reported_status FROM cdbs_receipts r WHERE r.export_id=e.id ORDER BY r.recorded_at DESC LIMIT 1) AS manual_report FROM cdbs_exports e JOIN cdbs_drafts d ON d.id=e.draft_id WHERE e.environment_key=? ORDER BY e.exported_at DESC LIMIT 100',[$environment])];
    }
    public function Import(string $environment,string $bytes): array
    {
        $this->Guard('create'); $this->Environment($environment);
        $snapshot=$this->integration->ParseSnapshot($bytes);
        $payload=Definition::Json($snapshot);
        return $this->Tx(function()use($environment,$snapshot,$payload){
            $env=$this->Environment($environment,true);
            $old=$this->One('SELECT id,wire_sha256 FROM cdbs_snapshots WHERE environment_key=? AND snapshot_uuid=?',[$environment,$snapshot['snapshot_id']]);
            if ($old && !hash_equals($old['wire_sha256'],$snapshot['wire_sha256'])) throw new DomainException('This snapshot ID was already imported with different content.');
            $id=$old['id'] ?? self::Uuid();
            if (!$old) $this->db->query('INSERT INTO cdbs_snapshots(id,environment_key,snapshot_uuid,captured_at,imported_by,wire_sha256,payload_text,counts_json) VALUES(?,?,?,?,?,?,?,?::jsonb)',[$id,$environment,$snapshot['snapshot_id'],$snapshot['captured_at_utc'],$this->Actor(),$snapshot['wire_sha256'],$payload,Definition::Json($snapshot['counts'])]);
            $this->Event($old?'snapshot_reimported':'snapshot_validated',$id,['counts'=>$snapshot['counts']]);
            return ['id'=>$id,'snapshot_uuid'=>$snapshot['snapshot_id'],'captured_at'=>$snapshot['captured_at_utc'],'counts'=>$snapshot['counts'],
                'wire_sha256'=>$snapshot['wire_sha256'],'already_imported'=>(bool)$old,'expected_current_id'=>$env['current_snapshot_id'],
                'preview'=>array_map(static fn($r)=>['ReportCode'=>$r['ReportCode'],'ReportName'=>$r['ReportName']],array_slice($snapshot['tables']['consol_data'],0,5))];
        });
    }
    public function Activate(array $data): array
    {
        $this->Guard('review'); $id=self::Id($data['snapshot_id'] ?? null); $environment=(string)($data['environment'] ?? '');
        if (($data['confirm'] ?? false)!==true || !array_key_exists('expected_current_id',$data)) throw new InvalidArgumentException('Review and explicitly confirm snapshot activation.');
        return $this->Tx(function()use($data,$id,$environment){
            $env=$this->Environment($environment,true);
            if ($env['current_snapshot_id']!==$data['expected_current_id']) throw new DomainException('The active snapshot changed. Refresh and review again.');
            $snapshot=$this->Snapshot($environment,$id);
            if (strtotime($snapshot['captured_at'])>time()+300) throw new DomainException('Snapshot capture time is in the future. Check the exporting server clock.');
            if ($env['current_snapshot_id'] && $env['current_snapshot_id']!==$id) {
                $current=$this->Snapshot($environment,$env['current_snapshot_id']);
                if (strtotime($snapshot['captured_at'])<=strtotime($current['captured_at']) && ($data['allow_older'] ?? false)!==true) throw new DomainException('This snapshot is older than or equal to the current capture time. Explicitly confirm historical activation.');
            }
            $this->db->query('UPDATE cdbs_environments SET current_snapshot_id=? WHERE environment_key=?',[$id,$environment]);
            $this->Event('snapshot_activated',$id,['historical'=>($data['allow_older'] ?? false)===true]); return ['id'=>$id];
        });
    }
    private function Snapshot(string $environment,?string $id=null): array
    {
        $env=$this->Environment($environment); $id=$id ?? $env['current_snapshot_id'];
        if (!$id) throw new DomainException('Import and activate a snapshot first.');
        return $this->One('SELECT * FROM cdbs_snapshots WHERE environment_key=? AND id=?',[$environment,self::Id($id)]) ?? throw new DomainException('Snapshot not found in this environment.');
    }
    private function Payload(array $snapshot): array { return json_decode($snapshot['payload_text'],true,64,JSON_THROW_ON_ERROR); }
    public function Browse(string $environment,string $kind,string $search='',int $page=1): array
    {
        $this->Guard(); $snapshot=$this->Snapshot($environment); $tables=$this->Payload($snapshot)['tables'];
        $table=match($kind){'reports'=>'consol_data','sources'=>'Source_database_tbl',default=>throw new InvalidArgumentException('Unknown inventory.')};
        $search=mb_substr($search,0,200); $items=array_values(array_filter($tables[$table],static function($row)use($search){
            if ($search==='') return true;
            foreach ($row as $value) if (is_string($value) && mb_stripos($value,$search)!==false) return true;
            return false;
        }));
        $page=max(1,min($page,500));
        return ['snapshot_id'=>$snapshot['id'],'captured_at'=>$snapshot['captured_at'],'total'=>count($items),'page'=>$page,'items'=>array_slice($items,($page-1)*50,50)];
    }
    public function Tree(string $environment,string $kind,string $code): array
    {
        $this->Guard(); $snapshot=$this->Snapshot($environment); $tables=$this->Payload($snapshot)['tables'];
        if ($kind==='reports') {
            Definition::ReportCode($code); $master=array_column($tables['consol_data'],null,'ReportCode')[$code] ?? throw new DomainException('Report not found in this snapshot.');
            $reportTables=array_values(array_filter($tables['Report_tbl'],static fn($r)=>$r['Report_Code']===$code));
            $ids=array_column($reportTables,'Report_Table_Code');
            $columns=array_values(array_filter($tables['Report_Column_tbl'],static fn($r)=>in_array($r['Report_Table_Code'],$ids,true)));
            $columnIds=array_column($columns,'Report_Column_Code');
            $mappings=array_values(array_filter($tables['Report_Column_Mapping_tbl'],static fn($r)=>in_array($r['Report_Column_Code'],$columnIds,true)));
            $sources=[]; $sc=array_column($tables['Source_column_tbl'],null,'Source_Column_Code'); $st=array_column($tables['Source_tbl'],null,'Source_Table_Code'); $sd=array_column($tables['Source_database_tbl'],null,'Source_DB_Code');
            foreach ($mappings as &$m) { $c=$sc[$m['Source_Column_Code']]; $t=$st[$c['Source_Table_Code']]; $d=$sd[$t['Source_DB_Code']]; $m['path']=[$d['Schema_Name'],$t['Source_Table_Name'],$c['Source_Column_Name']]; $m['source_active']=$d['Is_Active']&&$t['Is_Active']&&$c['Is_Active']; } unset($m);
            return ['master'=>$master,'tables'=>$reportTables,'columns'=>$columns,'mappings'=>$mappings];
        }
        if ($kind!=='sources' || !preg_match('/\ASBD-[0-9]{4}-(?!000)[0-9]{3}\z/',$code)) throw new InvalidArgumentException('Invalid source schema.');
        $master=array_column($tables['Source_database_tbl'],null,'Source_DB_Code')[$code] ?? throw new DomainException('Source not found.');
        $sourceTables=array_values(array_filter($tables['Source_tbl'],static fn($r)=>$r['Source_DB_Code']===$code)); $ids=array_column($sourceTables,'Source_Table_Code');
        return ['master'=>$master,'tables'=>$sourceTables,'columns'=>array_values(array_filter($tables['Source_column_tbl'],static fn($r)=>in_array($r['Source_Table_Code'],$ids,true)))];
    }
    public function SaveDraft(array $data): array
    {
        $id=empty($data['id'])?null:self::Id($data['id']); $this->Guard($id?'edit':'create');
        $environment=(string)($data['environment'] ?? ''); $report=Definition::ReportCode($data['report_code'] ?? null); $rows=Definition::Rows($data['rows'] ?? null);
        return $this->Tx(function()use($id,$environment,$report,$rows,$data){
            $env=$this->Environment($environment,true); $snapshot=$this->Snapshot($environment,$env['current_snapshot_id']);
            if (!isset(array_column($this->Payload($snapshot)['tables']['consol_data'],null,'ReportCode')[$report])) throw new DomainException('Report not found in the active snapshot. Import fresh metadata or register the master report separately through Data Conversion.');
            $draft=$id?$this->One('SELECT * FROM cdbs_drafts WHERE id=? FOR UPDATE',[$id]):null;
            if ($id && (!$draft || $draft['environment_key']!==$environment || $draft['report_code']!==$report)) throw new DomainException('Draft, report and environment do not match.');
            if ($draft && (int)$draft['current_version']!==($data['expected_version'] ?? null)) throw new DomainException('The draft changed. Reload before saving your changes.');
            $uuid=$id ?? self::Uuid(); $version=$draft?((int)$draft['current_version']+1):1;
            if (!$draft) $this->db->query('INSERT INTO cdbs_drafts(id,environment_key,report_code,current_version,created_by) VALUES(?,?,?,?,?)',[$uuid,$environment,$report,$version,$this->Actor()]);
            else $this->db->query('UPDATE cdbs_drafts SET current_version=?,updated_at=now() WHERE id=?',[$version,$uuid]);
            $payload=Definition::Json(['report_code'=>$report,'rows'=>$rows]);
            $this->db->query('INSERT INTO cdbs_draft_versions(draft_id,version,baseline_snapshot_id,payload_text,payload_sha256,created_by) VALUES(?,?,?,?,?,?)',[$uuid,$version,$snapshot['id'],$payload,hash('sha256',$payload),$this->Actor()]);
            $this->Event('draft_saved',$uuid,['version'=>$version,'row_count'=>count($rows)]); return ['id'=>$uuid,'version'=>$version];
        });
    }
    public function Draft(string $id,?int $version=null): array
    {
        $this->Guard(); $draft=$this->One('SELECT * FROM cdbs_drafts WHERE id=?',[self::Id($id)]) ?? throw new DomainException('Draft not found.');
        $version=$version ?? (int)$draft['current_version'];
        $record=$this->One('SELECT * FROM cdbs_draft_versions WHERE draft_id=? AND version=?',[$id,$version]) ?? throw new DomainException('Draft version not found.');
        $definition=json_decode($record['payload_text'],true,64,JSON_THROW_ON_ERROR); unset($record['payload_text']);
        $snapshot=$this->Payload($this->Snapshot($draft['environment_key'],$record['baseline_snapshot_id']));
        $definition['baseline_observation']=Reconciler::Compare($draft['report_code'],$definition['rows'],$snapshot);
        return ['draft'=>$draft,'version'=>$record,'definition'=>$definition,
            'versions'=>$this->All('SELECT version,baseline_snapshot_id,created_at FROM cdbs_draft_versions WHERE draft_id=? ORDER BY version DESC',[$id]),
            'approvals'=>$this->All('SELECT id,version,snapshot_id,approved_by,approved_at FROM cdbs_approvals WHERE draft_id=? ORDER BY approved_at DESC LIMIT 30',[$id])];
    }
    private function CurrentDraft(string $id,int $version): array
    {
        // Lock order is always environment, then draft, including approval and export.
        $draft=$this->One('SELECT * FROM cdbs_drafts WHERE id=?',[$id]) ?? throw new DomainException('Draft not found.');
        $env=$this->Environment($draft['environment_key'],true);
        $draft=$this->One('SELECT * FROM cdbs_drafts WHERE id=? FOR UPDATE',[$id]);
        $record=$this->One('SELECT * FROM cdbs_draft_versions WHERE draft_id=? AND version=?',[$id,$version]);
        if (!$record || (int)$draft['current_version']!==$version) throw new DomainException('Use the current draft version.');
        if ($record['baseline_snapshot_id']!==$env['current_snapshot_id']) throw new DomainException('The active snapshot changed. Review and save a new draft version before approval or export.');
        return [$draft,$record,$env];
    }
    public function Approve(array $data): array
    {
        $this->Guard('review'); $id=self::Id($data['draft_id'] ?? null); $version=$data['version'] ?? 0;
        if (!is_int($version) || ($data['confirm'] ?? false)!==true) throw new InvalidArgumentException('Review the definition and confirm approval of this version.');
        return $this->Tx(function()use($id,$version){
            [$draft,$record,$env]=$this->CurrentDraft($id,$version); $approval=self::Uuid();
            $this->db->query('INSERT INTO cdbs_approvals(id,draft_id,version,snapshot_id,payload_sha256,approved_by) VALUES(?,?,?,?,?,?)',[$approval,$id,$version,$env['current_snapshot_id'],$record['payload_sha256'],$this->Actor()]);
            $this->Event('commit_export_approved',$id,['version'=>$version]); return ['id'=>$approval];
        });
    }
    public function Export(array $data): array
    {
        $this->Guard('export'); $id=self::Id($data['draft_id'] ?? null); $version=$data['version'] ?? 0; $mode=$data['mode'] ?? 'preview';
        if (!is_int($version) || !in_array($mode,['preview','commit'],true)) throw new InvalidArgumentException('Select a valid draft version and export mode.');
        if ($mode==='commit' && ($data['confirmation'] ?? '')!=='COMMIT') throw new InvalidArgumentException('Type COMMIT to confirm commit-mode SQL generation.');
        return $this->Tx(function()use($id,$version,$mode){
            [$draft,$record,$env]=$this->CurrentDraft($id,$version); $approval=null;
            if ($mode==='commit') {
                $approvals=$this->All('SELECT * FROM cdbs_approvals WHERE draft_id=? AND version=? AND snapshot_id=? AND payload_sha256=? ORDER BY approved_at DESC',[$id,$version,$env['current_snapshot_id'],$record['payload_sha256']]);
                foreach ($approvals as $candidate) if ($candidate['approved_by'] && Permissions::UserCan($this->db,(int)$candidate['approved_by'],'centraldbstudio','review')) { $approval=$candidate; break; }
                if (!$approval) throw new DomainException('This exact draft version and snapshot require approval from an active reviewer before commit export.');
            }
            $definition=json_decode($record['payload_text'],true,64,JSON_THROW_ON_ERROR); $export=self::Uuid();
            $sql=$this->integration->RegistrationSql($draft['report_code'],$definition['rows'],$mode==='commit',
                ['export_id'=>$export,'draft_id'=>$id,'snapshot_id'=>$env['current_snapshot_id'],'environment'=>$draft['environment_key'],'version'=>$version]);
            $sha=hash('sha256',$sql);
            $this->db->query('INSERT INTO cdbs_exports(id,environment_key,snapshot_id,draft_id,version,mode,approval_id,sql_text,sql_sha256,exported_by) VALUES(?,?,?,?,?,?,?,?,?,?)',[$export,$draft['environment_key'],$env['current_snapshot_id'],$id,$version,$mode,$approval['id'] ?? null,$sql,$sha,$this->Actor()]);
            $this->Event('sql_exported',$export,['version'=>$version,'mode'=>$mode]);
            return ['id'=>$export,'mode'=>$mode,'sql_sha256'=>$sha,'status'=>'exported'];
        });
    }
    private function ExportRecord(string $id): array { return $this->One('SELECT * FROM cdbs_exports WHERE id=?',[self::Id($id)]) ?? throw new DomainException('Export not found.'); }
    public function ExportDetail(string $id): array
    {
        $this->Guard(); $record=$this->ExportRecord($id); unset($record['sql_text']);
        $record['report_code']=$this->One('SELECT report_code FROM cdbs_drafts WHERE id=?',[$record['draft_id']])['report_code'];
        return ['export'=>$record,'receipts'=>$this->All('SELECT * FROM cdbs_receipts WHERE export_id=? ORDER BY recorded_at DESC',[$id]),
            'reconciliations'=>$this->All('SELECT * FROM cdbs_reconciliations WHERE export_id=? ORDER BY recorded_at DESC',[$id])];
    }
    public function Download(string $id): string
    {
        $this->Guard('export'); $record=$this->ExportRecord($id);
        if ($record['mode']==='commit') {
            return $this->Tx(function()use($record){
                $this->CurrentDraft($record['draft_id'],(int)$record['version']);
                $approval=$this->One('SELECT * FROM cdbs_approvals WHERE id=?',[$record['approval_id']]);
                if (!$approval || !$approval['approved_by'] || !Permissions::UserCan($this->db,(int)$approval['approved_by'],'centraldbstudio','review')) throw new DomainException('Commit approval is no longer valid.');
                return $record['sql_text'];
            });
        }
        return $record['sql_text'];
    }
    public function Receipt(array $data): array
    {
        $this->Guard('review'); $record=$this->ExportRecord(self::Id($data['export_id'] ?? null));
        if ($record['mode']!=='commit' || ($data['version'] ?? null)!==(int)$record['version'] || !is_string($data['sql_sha256'] ?? null) || !hash_equals($record['sql_sha256'],$data['sql_sha256']) || ($data['environment'] ?? null)!==$record['environment_key']) throw new DomainException('Receipt must match the commit export, environment, draft version and SQL digest.');
        if (($data['confirm'] ?? false)!==true || !in_array($data['status'] ?? '',['committed','failed'],true)) throw new InvalidArgumentException('Explicitly confirm the manually reported execution status.');
        $execution=empty($data['execution_uuid'])?null:self::Id(strtolower((string)$data['execution_uuid']));
        return $this->Tx(function()use($record,$data,$execution){
            $id=self::Uuid(); $this->db->query('INSERT INTO cdbs_receipts(id,export_id,reported_status,execution_uuid,recorded_by) VALUES(?,?,?,?,?)',[$id,$record['id'],$data['status'],$execution,$this->Actor()]);
            $this->Event('manual_receipt_recorded',$record['id'],['status'=>$data['status'],'version'=>(int)$record['version']]); return ['id'=>$id,'status'=>'manually_reported_'.$data['status']];
        });
    }
    public function Reconcile(array $data): array
    {
        $this->Guard('review'); $export=$this->ExportRecord(self::Id($data['export_id'] ?? null)); $snapshot=$this->Snapshot($export['environment_key'],self::Id($data['snapshot_id'] ?? null));
        if (strtotime($snapshot['captured_at'])<strtotime($export['exported_at'])) throw new DomainException('Use a fresh snapshot captured after this export.');
        if (strtotime($snapshot['captured_at'])>time()+300) throw new DomainException('Check the snapshot capture clock before reconciliation.');
        $definition=$this->One('SELECT payload_text FROM cdbs_draft_versions WHERE draft_id=? AND version=?',[$export['draft_id'],$export['version']]);
        $payload=json_decode($definition['payload_text'],true,64,JSON_THROW_ON_ERROR);
        $result=Reconciler::Compare($payload['report_code'],$payload['rows'],$this->Payload($snapshot));
        $before=Reconciler::Compare($payload['report_code'],$payload['rows'],$this->Payload($this->Snapshot($export['environment_key'],$export['snapshot_id'])));
        foreach ($result['rows'] as $i=>&$row) $row['present_at_export']=$before['rows'][$i]['status']==='observed_present'; unset($row);
        return $this->Tx(function()use($export,$snapshot,$result){
            $id=self::Uuid(); $this->db->query('INSERT INTO cdbs_reconciliations(id,export_id,snapshot_id,result_text,recorded_by) VALUES(?,?,?,?,?)',[$id,$export['id'],$snapshot['id'],Definition::Json($result),$this->Actor()]);
            $this->Event('snapshot_reconciled',$export['id'],['status'=>$result['status'],'row_count'=>count($result['rows'])]); return ['id'=>$id,'result'=>$result];
        });
    }
}
