<?php
declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Controller;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Middleware\CsrfMiddleware;
use App\Services\AdminCategoryService;
use DomainException;
use Throwable;

/** Gestion Admin des catégories, exclusivement par formulaires HTML et POST protégé. */
final class CategoryController extends Controller
{
    public function __construct(private readonly ?AdminCategoryService $service, private readonly Request $request) {}

    public function index(): void
    {
        header('Cache-Control: no-store');
        try {
            if (!$this->service) throw new DomainException('Administration temporairement indisponible.',503);
            if ($this->request->method() !== 'GET') throw new DomainException('Méthode non autorisée.',405);
            $id = $this->request->queryInteger('id');
            $this->page(null,[], $id > 0 ? $id : null);
        } catch (Throwable $error) { $this->failure($error); }
    }

    public function save(): void
    {
        header('Cache-Control: no-store');
        $input = $this->request->postParameters();
        try {
            $this->requirePost($input);
            $result = $this->service->save($input);
            Session::set('_admin_category_flash',$result['message']);
            Response::redirect('/admin/categories');
        } catch (Throwable $error) {
            $errors = $error instanceof \App\Services\ProductFormValidationException ? $error->errors : [];
            $status = $error instanceof DomainException ? $error->getCode() : 503;
            if (in_array($status,[401,403,405,419,404,409,422],true)) http_response_code($status);
            if ($status === 401 || $status === 403 || $status === 405 || $status === 503) {
                $this->failure($error);
                return;
            }
            try { $this->page($errors !== [] ? 'Vérifiez les champs indiqués.' : $error->getMessage(),$input,isset($input['id_categorie'])?(int)$input['id_categorie']:null,$errors); }
            catch (Throwable $pageError) { $this->failure($pageError); }
        }
    }

    /** GET affiche une confirmation explicite; seul le POST confirme la désactivation. */
    public function deactivate(): void
    {
        header('Cache-Control: no-store');
        if ($this->request->isPost()) {
            $input = $this->request->postParameters();
            try {
                $this->requirePost($input);
                $id = filter_var($input['id_categorie'] ?? null,FILTER_VALIDATE_INT);
                if ($id === false || $id < 1 || array_diff(array_keys($input),['_token','id_categorie'])) throw new DomainException('Catégorie invalide.',422);
                $result = $this->service->status((int)$id,'inactif');
                Session::set('_admin_category_flash',$result['message']);
                Response::redirect('/admin/categories');
            } catch (Throwable $error) { $this->failure($error); }
            return;
        }
        try {
            if (!$this->service) throw new DomainException('Administration temporairement indisponible.',503);
            if ($this->request->method() !== 'GET') throw new DomainException('Méthode non autorisée.',405);
            $id = $this->request->queryInteger('id');
            if ($id < 1) throw new DomainException('Catégorie introuvable.',404);
            $data = $this->service->form($id);
            $this->render('admin/category-deactivate',$data+['title'=>'Confirmer la désactivation | Tout y est','adminPage'=>'categories','csrfToken'=>CsrfMiddleware::token(),'pageStyles'=>['/assets/css/admin-categories.css']],'admin');
        } catch (Throwable $error) { $this->failure($error); }
    }

    public function status(): void
    {
        header('Cache-Control: no-store');
        $input = $this->request->postParameters();
        try {
            $this->requirePost($input);
            $id = filter_var($input['id_categorie'] ?? null,FILTER_VALIDATE_INT);
            if ($id === false || $id < 1 || array_diff(array_keys($input),['_token','id_categorie','statut'])) throw new DomainException('Catégorie invalide.',422);
            if (($input['statut'] ?? null) !== 'actif') throw new DomainException('Action de catégorie invalide.',422);
            $result = $this->service->status((int)$id,'actif');
            Session::set('_admin_category_flash',$result['message']);
            Response::redirect('/admin/categories');
        } catch (Throwable $error) { $this->failure($error); }
    }

    private function requirePost(array $input): void
    {
        if (!$this->service) throw new DomainException('Administration temporairement indisponible.',503);
        $this->service->authorize();
        if (!$this->request->isPost()) throw new DomainException('Méthode non autorisée.',405);
        if (!CsrfMiddleware::isValid($input['_token'] ?? null)) throw new DomainException('Session expirée. Rechargez la page.',419);
    }

    private function page(?string $error=null,array $old=[],?int $editId=null,array $errors=[]): void
    {
        if (!$this->service) throw new DomainException('Administration temporairement indisponible.',503);
        $rawQuery = $this->request->queryParameters()['q'] ?? '';
        $data = $this->service->listing(is_string($rawQuery)?$rawQuery:'');
        $category = $editId === null ? null : $this->service->form($editId)['category'];
        $flash = Session::get('_admin_category_flash'); Session::remove('_admin_category_flash');
        $this->render('admin/categories',$data+['category'=>$category,'title'=>'Catégories | Tout y est','adminPage'=>'categories','categoryError'=>$error,'fieldErrors'=>$errors,'categoryFlash'=>is_string($flash)?$flash:null,'old'=>$old,'csrfToken'=>CsrfMiddleware::token(),'pageStyles'=>['/assets/css/admin-categories.css']],'admin');
    }

    private function failure(Throwable $error): void
    {
        $status = $error instanceof DomainException && in_array($error->getCode(),[401,403,404,405,419,422,503],true) ? $error->getCode() : 503;
        if (!$error instanceof DomainException) error_log('Gestion des catégories : '.get_class($error));
        http_response_code($status);
        if (in_array($status,[401,403,405],true)) {(new AccessController())->failure($status,'/admin/categories');return;}
        $message = $error instanceof DomainException && in_array($status,[404,419,422],true) ? $error->getMessage() : 'Gestion des catégories temporairement indisponible.';
        try { $this->page($message); }
        catch (Throwable) { echo 'Administration temporairement indisponible.'; }
    }
}
