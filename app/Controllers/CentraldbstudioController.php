<?php
namespace App\Controllers;
use Auth;
use Audit;
use Database;
use Permissions;
use DevAtlas\CentralDbStudio\Studio;
use DevAtlas\CentralDbStudio\DefinitionImport;
use DomainException;
use InvalidArgumentException;
use Throwable;

final class CentraldbstudioController extends BaseController
{
    private function Boot(): void
    {
        require_once ROOTPATH.'lib/Auth.php';
        require_once ROOTPATH.'lib/helpers.php';
        require_once ROOTPATH.'lib/CentralDbStudio.php';
        require_once ROOTPATH.'lib/CentralDbStudio/DefinitionImport.php';
    }
    public function Index()
    {
        $this->Boot(); Auth::RequirePage(); Permissions::Require('centraldbstudio');
        $pageTitle='Central DB Studio'; $pageSubtitle='Offline report metadata, definitions and source mappings';
        $activeNav='centraldbstudio'; $bodyClass='workspace-page studio-page';
        $pageStyles=['assets/css/workspace.css','assets/css/central-db-studio.css'];
        $pageScript='assets/js/central-db-studio.js';
        return $this->Render('centraldbstudio/index',get_defined_vars());
    }
    private function Upload(string $field,array $extensions,int $max): array
    {
        $file=$_FILES[$field] ?? null;
        if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK || !is_string($file['tmp_name'] ?? null) || !is_uploaded_file($file['tmp_name'])) throw new InvalidArgumentException('Choose an upload within the active PHP upload/post limits.');
        $extension=strtolower(pathinfo((string)$file['name'],PATHINFO_EXTENSION));
        if (!in_array($extension,$extensions,true) || filesize($file['tmp_name'])>$max) throw new InvalidArgumentException('Invalid upload type or size.');
        return [$file['tmp_name'],$extension];
    }
    public function Api()
    {
        $this->Boot(); Auth::RequireApi(); Permissions::Require('centraldbstudio');
        $action=$_GET['action'] ?? '';
        $operations=['state'=>'view','browse'=>'view','tree'=>'view','draft'=>'view','export_detail'=>'view',
            'export_query'=>'export','review_query'=>'export','template'=>'view','create_environment'=>'view',
            'import_snapshot'=>'create','activate_snapshot'=>'review','save_draft'=>'create','definition_import'=>'create',
            'approve'=>'review','export'=>'export','download'=>'export','receipt'=>'review','reconcile'=>'review'];
        if (!is_string($action) || !isset($operations[$action])) JsonResponse(['error'=>'Unknown action.'],404);
        $reads=['state','browse','tree','draft','export_detail','export_query','review_query','template'];
        if (($_SERVER['REQUEST_METHOD'] ?? '')!==(in_array($action,$reads,true)?'GET':'POST')) JsonResponse(['error'=>'Invalid request method.'],405);
        if (!in_array($action,$reads,true)) RequireCsrf();
        // save_draft distinguishes Create/Edit from the body in the service and shared route guard.
        if ($action!=='save_draft') Permissions::Require('centraldbstudio',$operations[$action]);
        try {
            if ($action==='export_query' || $action==='review_query') {
                $name=$action==='export_query'?'export-metadata.sql':'review-metadata.sql';
                return $this->response->download(ROOTPATH.'database/central-db-studio/'.$name,null)->setContentType('application/sql');
            }
            if ($action==='template') return $this->response->download('central-db-definition.csv',"ReportTable,ReportColumn,SourceSchema,SourceTable,SourceColumn\r\n")->setContentType('text/csv');
            $studio=new Studio(Database::GetConnection('app'));
            $environment=is_string($_GET['environment'] ?? null)?$_GET['environment']:null;
            if ($action==='state') JsonResponse($studio->State($environment));
            if ($action==='browse') JsonResponse($studio->Browse($environment ?? '',(string)($_GET['kind'] ?? 'reports'),(string)($_GET['search'] ?? ''),(int)($_GET['page'] ?? 1)));
            if ($action==='tree') JsonResponse($studio->Tree($environment ?? '',(string)($_GET['kind'] ?? ''),(string)($_GET['code'] ?? '')));
            if ($action==='draft') JsonResponse($studio->Draft((string)($_GET['id'] ?? ''),isset($_GET['version'])?(int)$_GET['version']:null));
            if ($action==='export_detail') JsonResponse($studio->ExportDetail((string)($_GET['id'] ?? '')));
            if ($action==='import_snapshot') {
                [$file]=$this->Upload('snapshot',['txt'],40*1024*1024);
                JsonResponse($studio->Import((string)($_POST['environment'] ?? ''),file_get_contents($file)));
            }
            if ($action==='definition_import') {
                [$file,$extension]=$this->Upload('definition',['csv','xlsx'],5*1024*1024);
                JsonResponse(['rows'=>DefinitionImport::Read($file,$extension)]);
            }
            if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0)>8*1024*1024) throw new InvalidArgumentException('Request exceeds the 8 MiB JSON limit.');
            $raw=file_get_contents('php://input');
            try { $data=json_decode($raw ?: '{}',true,64,JSON_THROW_ON_ERROR); }
            catch (\JsonException $e) { throw new InvalidArgumentException('Invalid JSON request.'); }
            if (!is_array($data)) throw new InvalidArgumentException('Invalid request body.');
            if ($action==='download') {
                $id=Studio::Id($data['id'] ?? null); $sql=$studio->Download($id);
                return $this->response->download('central-db-'.$id.'.sql',$sql)->setContentType('application/sql');
            }
            $result=match($action){
                'create_environment'=>$studio->CreateEnvironment($data),'activate_snapshot'=>$studio->Activate($data),
                'save_draft'=>$studio->SaveDraft($data),'approve'=>$studio->Approve($data),'export'=>$studio->Export($data),
                'receipt'=>$studio->Receipt($data),'reconcile'=>$studio->Reconcile($data),default=>[]
            };
            JsonResponse($result);
        } catch (\App\Http\ResponseComplete $done) { throw $done;
        } catch (InvalidArgumentException | DomainException $error) {
            Audit::Result('failed'); JsonResponse(['error'=>$error->getMessage()],422);
        } catch (Throwable $error) {
            Audit::Result('failed');
            // Do not log SQL parameters, snapshot bodies, names or metadata text.
            JsonResponse(['error'=>'Central DB Studio could not complete the operation. Confirm its PostgreSQL migration is installed and try again.'],500);
        }
    }
}
