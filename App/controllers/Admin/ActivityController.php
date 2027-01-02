<?php
declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Controller;
use App\Core\Request;
use App\Core\Response;
use App\Middleware\CsrfMiddleware;
use App\Services\AdminActivityService;
use DomainException;
use Throwable;

final class ActivityController extends Controller
{
    public function __construct(private readonly AdminActivityService $activity,private readonly Request $request){}

    public function index():void
    {
        header('Cache-Control: no-store');
        $query=$this->request->queryParameters();
        $json=($query['format']??'')==='json';
        try{
            if($this->request->method()!=='GET')throw new DomainException('Méthode non autorisée.',405);
            $data=$this->activity->listing($query);
            if($json){Response::json(['rows'=>$data['rows'],'page'=>$data['page'],'pages'=>$data['pages'],'pageSize'=>$data['pageSize'],'hasMore'=>$data['page']<$data['pages']]);return;}
            $this->render('admin/activity-log',$data+['title'=>'Journal d’activité | Tout y est','adminPage'=>'activity','csrfToken'=>CsrfMiddleware::token(),'pageStyles'=>['/assets/css/select-control.css'],'pageScripts'=>['/assets/js/select-control.js','/assets/js/admin-activity-log.js']],'admin');
        }catch(Throwable $error){
            $status=$error instanceof DomainException&&in_array($error->getCode(),[401,403,405,422,428],true)?$error->getCode():503;
            if($json){Response::json(['error'=>$error instanceof DomainException?$error->getMessage():'Journal temporairement indisponible.'],$status);return;}
            if(in_array($status,[401,403,405,428],true)){(new AccessController())->failure($status,'/admin/journal-activite');return;}
            http_response_code($status);echo htmlspecialchars($error instanceof DomainException?$error->getMessage():'Journal temporairement indisponible.',ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        }
    }
}
