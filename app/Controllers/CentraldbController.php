<?php
namespace App\Controllers;
use Auth;
use Database;
use Permissions;
use CentralDbRepository;
use CentralDbValidator;
use CentralDbExcel;
use InvalidArgumentException;
use DomainException;
use OutOfBoundsException;

/** Offline report design. No endpoint executes generated SQL. */
class CentraldbController extends BaseController
{
    private function Boot(): CentralDbRepository
    {
        require_once ROOTPATH.'lib/Auth.php';
        require_once ROOTPATH.'lib/helpers.php';
        require_once ROOTPATH.'lib/CentralDbRepository.php';
        require_once ROOTPATH.'lib/CentralDbExcel.php';
        return new CentralDbRepository(Database::GetConnection('app'));
    }
    public function Index()
    {
        $this->Boot(); Auth::RequirePage(); Permissions::Require('centraldb');
        $pageTitle='Central DB'; $pageSubtitle='Offline report design and SQL Server registration'; $activeNav='centraldb';
        $bodyClass='workspace-page centraldb-page'; $pageStyles=['assets/css/workspace.css','assets/css/centraldb.css']; $pageScript='assets/js/centraldb.js';
        return $this->Render('centraldb/index',get_defined_vars());
    }
    public function Api()
    {
        $repo=$this->Boot(); Auth::RequireApi();
        $action=is_string($_GET['action']??null)?$_GET['action']:'';
        $reads=['state','get_draft','get_version','evidence','lookup_report','excel_template'];
        $writes=['save_draft','validate_report','approve_commit','generate_sql','export_snapshot','download','import_result','preview_excel'];
        if (!in_array($action,array_merge($reads,$writes),true)) JsonError('Unknown action.',404);
        $read=in_array($action,$reads,true);
        if (($_SERVER['REQUEST_METHOD']??'')!==($read?'GET':'POST')) JsonError('Invalid request method.',405);
        if (!$read) RequireCsrf();
        $data=(!$read && !in_array($action,['import_result','preview_excel'],true))?ReadJsonBody():[];
        Permissions::Require('centraldb',Permissions::Operation('centraldb','api.php',$action,$read?'GET':'POST',$data));
        $actor=(int)$_SESSION['user_id'];
        try {
            if ($action==='lookup_report') {
                if (!is_string($_GET['report_code']??null)) throw new InvalidArgumentException('Enter a ReportCode.');
                JsonResponse($repo->Lookup($actor,$_GET['report_code']));
            }
            if ($action==='excel_template') return $this->response->download('CentralDB_Definitions.xlsx',CentralDbExcel::Template())->setContentType('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
            if ($action==='preview_excel') {
                if (!Permissions::Can('centraldb','create') && !Permissions::Can('centraldb','edit')) Permissions::Deny(true);
                $file=$_FILES['workbook']??[];
                if (($file['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK || ($file['size']??0)>5242880 || !is_uploaded_file($file['tmp_name']??'') || strtolower(pathinfo($file['name']??'',PATHINFO_EXTENSION))!=='xlsx') throw new InvalidArgumentException('Upload a static .xlsx workbook up to 5 MB.');
                if (!is_string($_POST['report_code']??null)) throw new InvalidArgumentException('Enter a ReportCode first.');
                try { $preview=(new CentralDbExcel())->Preview($file['tmp_name'],$_POST['report_code']); }
                catch (\PhpOffice\PhpSpreadsheet\Exception|\PhpOffice\PhpSpreadsheet\Reader\Exception $e) { throw new InvalidArgumentException('The workbook could not be read. Use a static Definitions or Normalize_Tbl worksheet.'); }
                JsonResponse(['preview'=>$preview]);
            }
            if ($action==='state') JsonResponse($repo->State($actor));
            if ($action==='get_draft') JsonResponse(['draft'=>$repo->Get($actor,(int)($_GET['draft_id']??0))]);
            if ($action==='get_version') JsonResponse(['version'=>$repo->Version($actor,(int)($_GET['draft_id']??0),(int)($_GET['version']??0))]);
            if ($action==='evidence') JsonResponse(['evidence'=>$repo->Evidence($actor,(string)($_GET['export_id']??''))]);
            if ($action==='import_result') {
                $file=$_FILES['result']??[];
                if (($file['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK || ($file['size']??0)>10485760 || !is_uploaded_file($file['tmp_name']??'')) throw new InvalidArgumentException('Upload a DevAtlas XML result, maximum 10 MB (also subject to your PHP upload limit).');
                $result=$repo->Import($actor,(string)($_POST['export_id']??''),file_get_contents($file['tmp_name']),($_POST['confirm_snapshot']??'')==='1');
                JsonResponse($result);
            }
            if ($action==='validate_report') JsonResponse(['document'=>CentralDbValidator::Document($data['document']??[]),'notice'=>'Local validation only. SQL Server preflight runs when an administrator executes the script.']);
            if ($action==='save_draft') JsonResponse(['draft'=>$repo->Save($actor,$data)]);
            if ($action==='approve_commit') JsonResponse($repo->Approve($actor,$data));
            if ($action==='generate_sql' || $action==='export_snapshot') {
                if ($action==='export_snapshot') $data['mode']='snapshot';
                elseif (($data['mode']??'rollback')==='snapshot') throw new InvalidArgumentException('Use the metadata snapshot action.');
                JsonResponse(['export'=>$repo->Export($actor,$data)]);
            }
            $file=$repo->Download($actor,(string)($data['export_id']??''));
            return $this->response->download($file['filename'],$file['content'])->setContentType('application/sql')->setHeader('Cache-Control','no-store');
        } catch (InvalidArgumentException $e) { JsonError($e->getMessage(),422); }
        catch (OutOfBoundsException $e) { JsonError($e->getMessage(),404); }
        catch (DomainException $e) { JsonError($e->getMessage(),409); }
    }
}
