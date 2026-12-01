<?php
use CodeIgniter\Database\BaseConnection;
require_once __DIR__.'/../config/Database.php';
require_once __DIR__.'/Permissions.php';
require_once __DIR__.'/Audit.php';
require_once __DIR__.'/CentralDbOfflineIntegration.php';

/** PostgreSQL workflow and immutable evidence; no MSSQL execution occurs here. */
final class CentralDbRepository
{
    public function __construct(private BaseConnection $db, private CentralDbIntegration $integration = new CentralDbOfflineIntegration()) {}
    private function Gate(int $actor, string $permission): void
    {
        if (!Permissions::UserCan($this->db,$actor,'centraldb',$permission)) throw new DomainException('Your role does not allow this Central DB action.');
    }
    private function Atomic(callable $work)
    {
        $this->db->transBegin();
        try { $result=$work(); $this->db->transCommit(); return $result; }
        catch (Throwable $e) { $this->db->transRollback(); throw $e; }
    }
    private function One(string $sql, array $args=[]): ?array { return $this->db->query($sql,$args)->getRowArray(); }
    private static function Decode(array $row): array
    {
        foreach (['document','payload'] as $key) if (isset($row[$key]) && is_string($row[$key])) $row[$key]=json_decode($row[$key],true,64,JSON_THROW_ON_ERROR);
        foreach (['draft_id','version','draft_version'] as $key) if (isset($row[$key])) $row[$key]=(int)$row[$key];
        return $row;
    }
    private static function Json(array $v): string { return json_encode($v,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES); }
    private static function Uuid($v): string
    {
        if (!is_string($v) || !preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D',$v)) throw new InvalidArgumentException('Invalid local export or approval identifier.');
        return $v;
    }
    private function Draft(int $actor, int $id, bool $lock=false, bool $edit=false): array
    {
        $this->Gate($actor,'view');
        $r=$this->One('SELECT * FROM centraldb_drafts WHERE draft_id=?'.($lock?' FOR UPDATE':''),[$id]);
        if (!$r || ((int)$r['owner_id']!==$actor && !Permissions::UserCan($this->db,$actor,'centraldb','review'))) throw new OutOfBoundsException('Draft is unavailable.');
        if ($edit && (int)$r['owner_id']!==$actor && !Permissions::UserCan($this->db,$actor,'permissions','edit')) throw new DomainException('Only the draft owner or an administrator can edit this draft.');
        return self::Decode($r);
    }
    public function Get(int $actor, int $id): array
    {
        $r=$this->Draft($actor,$id);
        $r['versions']=$this->db->query('SELECT version,document_hash,saved_by,saved_at FROM centraldb_versions WHERE draft_id=? ORDER BY version DESC',[$id])->getResultArray();
        $r['approvals']=$this->db->query('SELECT * FROM centraldb_approvals WHERE draft_id=? ORDER BY approved_at DESC',[$id])->getResultArray();
        return $r;
    }
    public function Version(int $actor,int $id,int $version): array
    {
        $this->Draft($actor,$id);
        $r=$this->One('SELECT * FROM centraldb_versions WHERE draft_id=? AND version=?',[$id,$version]);
        if (!$r) throw new OutOfBoundsException('Draft version is unavailable.');
        return self::Decode($r);
    }
    public function State(int $actor): array
    {
        $this->Gate($actor,'view');
        $review=Permissions::UserCan($this->db,$actor,'centraldb','review');
        $where=$review?'':' WHERE d.owner_id=?';
        $drafts=$this->db->query('SELECT d.draft_id,d.title,d.owner_id,d.version,d.document_hash,d.updated_at FROM centraldb_drafts d'.$where.' ORDER BY d.updated_at DESC LIMIT 200',$review?[]:[$actor])->getResultArray();
        $history=$this->db->query('SELECT e.export_id,e.draft_id,e.draft_version,e.mode,e.synchronize,e.approval_id,e.document_hash,e.sql_hash,e.created_by,e.created_at,e.status,i.imported_by,i.imported_at FROM centraldb_exports e LEFT JOIN centraldb_drafts d ON d.draft_id=e.draft_id LEFT JOIN centraldb_imports i ON i.export_id=e.export_id'.($review?'':' WHERE d.owner_id=? OR (e.draft_id IS NULL AND e.created_by=?)').' ORDER BY e.created_at DESC LIMIT 200',$review?[]:[$actor,$actor])->getResultArray();
        $snapshot=$this->LatestSnapshot();
        return ['drafts'=>$drafts,'exports'=>$history,'snapshot'=>$snapshot,'capabilities'=>array_combine(['create','edit','export','review'],array_map(fn($p)=>Permissions::UserCan($this->db,$actor,'centraldb',$p),['create','edit','export','review'])),'adapter'=>'offline','actor'=>$actor,'administrator'=>Permissions::UserCan($this->db,$actor,'permissions','edit')];
    }
    private function LatestSnapshot(): ?array
    {
        $r=$this->One("SELECT e.export_id,e.created_at,i.imported_at,i.imported_by,i.payload FROM centraldb_exports e JOIN centraldb_imports i ON i.export_id=e.export_id WHERE e.mode='snapshot' AND e.status='snapshot_imported' ORDER BY i.imported_at DESC,i.import_id DESC LIMIT 1");
        return $r?self::Decode($r):null;
    }
    /** Offline lookup is evidence only; absence cannot establish live nonexistence. */
    public function Lookup(int $actor,string $code): array
    {
        $this->Gate($actor,'view'); CentralDbValidator::Code($code,'RPT');
        $snapshot=$this->LatestSnapshot();
        foreach ($snapshot['payload']['data']['reports']??[] as $r) if ($r['code']===$code)
            return ['code'=>$code,'status'=>'snapshot','name'=>$r['name'],'recorded_at'=>$snapshot['imported_at'],'message'=>'Found in an imported snapshot. SSMS will recheck the actual master table.'];
        $r=$this->One("SELECT 1 FROM centraldb_exports e JOIN centraldb_imports i ON i.export_id=e.export_id WHERE e.mode='commit' AND e.status='committed' AND i.payload->'data'->'report'->>'code'=?",[$code]);
        return ['code'=>$code,'status'=>$r?'confirmed_import':'unverified','message'=>$r?'Found in imported commit evidence. SSMS will recheck the actual master table.':'Not verified in imported metadata. The downloaded script will check consol_data and stop if the report does not exist.'];
    }
    public function Save(int $actor,array $data): array
    {
        $id=(int)($data['draft_id']??0); $this->Gate($actor,$id?'edit':'create');
        $doc=CentralDbValidator::Document($data['document']??[]);
        $hash=CentralDbValidator::Hash($doc);
        return $this->Atomic(function() use($actor,$data,$id,$doc,$hash) {
            $title=$doc['report']['report_name']??$doc['report']['existing_report_code'];
            if ($id) {
                $old=$this->Draft($actor,$id,true,true);
                if (($data['version']??null)!==$old['version']) throw new DomainException('The draft changed. Reload before saving.');
                if ($old['document_hash']===$hash) return $old;
                if ($this->One("SELECT 1 FROM centraldb_exports WHERE draft_id=? AND mode='commit' AND status IN('generated','committed')",[$id])) throw new DomainException('A commit script exists for this draft. Reconcile its result and create a separate draft for further changes.');
                $version=$old['version']+1;
                $this->db->query('UPDATE centraldb_drafts SET version=?,title=?,document=?::jsonb,document_hash=?,updated_by=?,updated_at=now() WHERE draft_id=?',[$version,$title,self::Json($doc),$hash,$actor,$id]);
            } else {
                $version=1;
                $id=(int)Database::Scalar($this->db->query('INSERT INTO centraldb_drafts(owner_id,version,title,document,document_hash,updated_by) VALUES(?,?,?,?::jsonb,?,?) RETURNING draft_id',[$actor,1,$title,self::Json($doc),$hash,$actor]));
            }
            $this->db->query('INSERT INTO centraldb_versions(draft_id,version,document,document_hash,saved_by) VALUES(?,?,?::jsonb,?,?)',[$id,$version,self::Json($doc),$hash,$actor]);
            return $this->Draft($actor,$id);
        });
    }
    private function Options(array $data): bool
    {
        $v=$data['synchronize']??false;
        if (!is_bool($v)) throw new InvalidArgumentException('Synchronization must be true or false.');
        return $v;
    }
    private function Current(int $actor,array $data): array
    {
        $r=$this->Draft($actor,(int)($data['draft_id']??0),true);
        if (($data['version']??null)!==$r['version']) throw new DomainException('This action refers to an outdated draft version.');
        return $r;
    }
    private function Tested(array $draft,bool $sync): array
    {
        $r=$this->One("SELECT e.export_id,i.payload FROM centraldb_exports e JOIN centraldb_imports i ON i.export_id=e.export_id WHERE e.draft_id=? AND e.draft_version=? AND e.document_hash=? AND e.synchronize=? AND e.mode='rollback' AND e.status='test_passed' ORDER BY i.imported_at DESC LIMIT 1",[$draft['draft_id'],$draft['version'],$draft['document_hash'],$sync]);
        if (!$r) throw new DomainException('Import a successful rollback result for this exact version and synchronization option before approving commit.');
        return self::Decode($r);
    }
    public function Approve(int $actor,array $data): array
    {
        $this->Gate($actor,'review');
        if (($data['confirmation']??'')!=='APPROVE COMMIT') throw new DomainException('Explicit APPROVE COMMIT confirmation is required.');
        $reason=CentralDbValidator::Text($data['reason']??null,1000);
        if (mb_strlen($reason)<10) throw new InvalidArgumentException('Provide an approval reason of at least 10 characters.');
        $sync=$this->Options($data);
        return $this->Atomic(function() use($actor,$data,$reason,$sync) {
            $r=$this->Current($actor,$data); $test=$this->Tested($r,$sync);
            if ($sync) CentralDbValidator::Synchronization($r['document']);
            $id=Audit::Uuid();
            $this->db->query('INSERT INTO centraldb_approvals(approval_id,draft_id,draft_version,document_hash,synchronize,tested_export_id,target_server,reason,approved_by) VALUES(?,?,?,?,?,?,?,?,?)',[$id,$r['draft_id'],$r['version'],$r['document_hash'],$sync,$test['export_id'],$test['payload']['header']['server'],$reason,$actor]);
            return ['approval_id'=>$id,'draft_id'=>$r['draft_id'],'version'=>$r['version'],'synchronize'=>$sync];
        });
    }
    public function Export(int $actor,array $data): array
    {
        $this->Gate($actor,'export');
        $id=self::Uuid($data['request_id']??null); $mode=$data['mode']??'rollback'; $sync=$this->Options($data);
        if (!in_array($mode,['rollback','commit','snapshot'],true)) throw new InvalidArgumentException('Invalid export mode.');
        if ($mode==='snapshot') $this->Gate($actor,'review');
        return $this->Atomic(function() use($actor,$data,$id,$mode,$sync) {
            // Idempotency for repeated download/generation requests, serialized on local UUID.
            $this->db->query('SELECT pg_advisory_xact_lock(hashtextextended(?,0))',[$id]);
            $draft=$mode==='snapshot'?null:$this->Current($actor,$data);
            $approval=$mode==='commit'?self::Uuid($data['approval_id']??null):null;
            $hash=$draft['document_hash']??hash('sha256','centraldb-snapshot-protocol-1');
            if ($old=$this->One('SELECT * FROM centraldb_exports WHERE export_id=?',[$id])) {
                if ((int)$old['created_by']!==$actor || $old['mode']!==$mode || (bool)$old['synchronize']!==$sync || $old['document_hash']!==$hash || (int)$old['draft_id']!==(int)($draft['draft_id']??0) || (int)$old['draft_version']!==(int)($draft['version']??0) || $old['approval_id']!==$approval) throw new DomainException('The request identifier has already been used for different export settings.');
                unset($old['sql_text']); return self::Decode($old);
            }
            if ($draft) {
                if ($sync) CentralDbValidator::Synchronization($draft['document']);
                if ($this->One("SELECT 1 FROM centraldb_exports WHERE draft_id=? AND mode='commit' AND status IN('generated','committed')",[$draft['draft_id']])) throw new DomainException('This draft has an unresolved or confirmed commit export. Reconcile its result; create a separate draft for subsequent changes.');
            } elseif ($sync) throw new InvalidArgumentException('Snapshot exports cannot synchronize columns.');
            if ($mode==='commit') {
                $this->Tested($draft,$sync);
                $a=$this->One('SELECT * FROM centraldb_approvals WHERE approval_id=? FOR UPDATE',[$approval]);
                if (!$a || $a['consumed_at']!==null || (int)$a['draft_id']!==$draft['draft_id'] || (int)$a['draft_version']!==$draft['version'] || $a['document_hash']!==$hash || (bool)$a['synchronize']!==$sync || !Permissions::UserCan($this->db,(int)$a['approved_by'],'centraldb','review')) throw new DomainException('Approval is missing, used, outdated, or no longer authorized.');
                $this->db->query('UPDATE centraldb_approvals SET consumed_at=now() WHERE approval_id=?',[$approval]);
            }
            $e=['export_id'=>$id,'draft_id'=>$draft['draft_id']??null,'draft_version'=>$draft['version']??null,'document_hash'=>$hash,'mode'=>$mode,'synchronize'=>$sync,'approval_id'=>$approval,'target_server'=>$a['target_server']??null];
            $sql=$draft?$this->integration->Registration($draft['document'],$e):$this->integration->Snapshot($e);
            $this->db->query('INSERT INTO centraldb_exports(export_id,draft_id,draft_version,document_hash,mode,synchronize,approval_id,target_server,sql_text,sql_hash,created_by) VALUES(?,?,?,?,?,?,?,?,?,?,?)',[$id,$e['draft_id'],$e['draft_version'],$hash,$mode,$sync,$approval,$e['target_server'],$sql,hash('sha256',$sql),$actor]);
            return $e+['status'=>'generated','sql_hash'=>hash('sha256',$sql)];
        });
    }
    public function Download(int $actor,string $id): array
    {
        $this->Gate($actor,'export'); $id=self::Uuid($id);
        $r=$this->One('SELECT * FROM centraldb_exports WHERE export_id=?',[$id]);
        if (!$r) throw new OutOfBoundsException('Export is unavailable.');
        if ($r['draft_id']) $this->Draft($actor,(int)$r['draft_id']);
        elseif ((int)$r['created_by']!==$actor) $this->Gate($actor,'review');
        return ['filename'=>'centraldb-'.$r['mode'].'-'.$id.'.sql','content'=>$r['sql_text']];
    }
    public function Evidence(int $actor,string $id): array
    {
        $this->Gate($actor,'view'); $id=self::Uuid($id);
        $r=$this->One('SELECT e.draft_id,i.* FROM centraldb_exports e JOIN centraldb_imports i ON i.export_id=e.export_id WHERE e.export_id=?',[$id]);
        if (!$r) throw new OutOfBoundsException('No imported evidence for this export.');
        if ($r['draft_id']) $this->Draft($actor,(int)$r['draft_id']);
        return self::Decode($r);
    }
    public function Import(int $actor,string $exportId,string $content,bool $confirmedSnapshot=false): array
    {
        $this->Gate($actor,'review'); $id=self::Uuid($exportId);
        $payload=$this->integration->ReadResult($content); $header=$payload['header'];
        if (($header['export_id']??'')!==$id) throw new DomainException('Imported result does not belong to the selected export.');
        if (($header['database']??'')!=='central_db' || empty($header['server']) || empty($header['recorded_at'])) throw new InvalidArgumentException('Missing database provenance.');
        CentralDbValidator::Text($header['server'],128);
        return $this->Atomic(function() use($actor,$id,$payload,$header,$content,$confirmedSnapshot) {
            $e=$this->One('SELECT * FROM centraldb_exports WHERE export_id=? FOR UPDATE',[$id]);
            if (!$e) throw new OutOfBoundsException('Export is unavailable.');
            if (($header['mode']??'')!==$e['mode'] || ($header['document_hash']??'')!==$e['document_hash']) throw new DomainException('Export mode or document fingerprint does not match.');
            if ($e['mode']==='commit' && ($header['server']??'')!==$e['target_server']) throw new DomainException('Commit result belongs to a different server than the approved rollback test.');
            if ($e['mode']==='snapshot') {
                if (!$confirmedSnapshot || ($header['kind']??'')!=='snapshot' || ($header['status']??'')!=='SNAPSHOT') throw new DomainException('Confirm that this is an actual database metadata snapshot, not sample workbook metadata.');
                CentralDbImportValidator::Snapshot($payload['data']); $status='snapshot_imported';
            } else {
                $draft=$this->Draft($actor,(int)$e['draft_id']);
                if (($header['kind']??'')!=='execution' || (string)$e['draft_id']!==($header['draft_id']??'') || (string)$e['draft_version']!==($header['draft_version']??'') || ($header['synchronize']??'')!==($e['synchronize']?'1':'0')) throw new DomainException('Result draft identifier, version, or synchronization option does not match its export.');
                $v=$this->Version($actor,(int)$e['draft_id'],(int)$e['draft_version']);
                if ($v['document_hash']!==$e['document_hash']) throw new DomainException('Export does not match the stored draft version.');
                $s=$header['status']??'';
                if ($s==='REPORT_NOT_FOUND') {
                    if ($v['document']['report']['existing_report_code']===null || $payload['data']) throw new InvalidArgumentException('Invalid missing-report result.');
                    $status='failed';
                } elseif ($s==='FAILED') { if (empty($header['error_number'])) throw new InvalidArgumentException('Failed results require an SQL Server error number.'); $status='failed'; }
                else {
                    $expected=$e['mode']==='commit'?'COMMITTED':'PREVIEW_PASS';
                    if ($s!==$expected) throw new DomainException('Execution status is incompatible with the export mode.');
                    CentralDbImportValidator::Execution($payload['data'],$v['document']);
                    if ($e['synchronize'] && empty($header['sync_execution_id'])) throw new InvalidArgumentException('Missing synchronization execution identifier.');
                    $status=$e['mode']==='commit'?'committed':'test_passed';
                }
            }
            $hash=hash('sha256',self::Json($payload));
            $old=$this->One('SELECT content_hash FROM centraldb_imports WHERE export_id=?',[$id]);
            if ($old) {
                if ($old['content_hash']!==$hash) throw new DomainException('Conflicting evidence already exists. Generate a new rollback export for another test; do not rerun commit scripts.');
                return ['export_id'=>$id,'status'=>$e['status'],'duplicate'=>true];
            }
            $this->db->query('INSERT INTO centraldb_imports(export_id,content_hash,payload,imported_by) VALUES(?,?,?::jsonb,?)',[$id,$hash,self::Json($payload),$actor]);
            $this->db->query('UPDATE centraldb_exports SET status=? WHERE export_id=?',[$status,$id]);
            return ['export_id'=>$id,'status'=>$status,'duplicate'=>false,'execution_status'=>$header['status'],'historical'=>isset($draft) && (int)$e['draft_version']!==$draft['version']];
        });
    }
}

require_once __DIR__.'/CentralDbImportValidator.php';
