<?php
declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Controller;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Middleware\CsrfMiddleware;
use App\Services\AdminPromotionService;
use App\Services\PromotionFormValidationException;
use DomainException;
use Throwable;

/** Gestion HTML des campagnes. Toutes les mutations repassent par le service Admin. */
final class PromotionController extends Controller
{
    public function __construct(private readonly ?AdminPromotionService $service, private readonly Request $request) {}

    public function index(): void
    {
        header('Cache-Control: no-store');
        try {
            if (!$this->service) throw new DomainException('Administration temporairement indisponible.', 503);
            if ($this->request->method() !== 'GET') throw new DomainException('Méthode non autorisée.', 405);
            $query = $this->request->queryParameters();
            $id = null;
            if (isset($query['id'])) {
                $candidate = filter_var($query['id'], FILTER_VALIDATE_INT);
                if ($candidate === false || $candidate < 1) throw new DomainException('Promotion invalide.', 422);
                $id = (int)$candidate;
            }
            $showForm = $id !== null || ($query['nouveau'] ?? '') === '1';
            $this->page($query, $showForm, $id, [], [], null);
        } catch (Throwable $error) { $this->failure($error); }
    }

    public function productSearch(): void
    {
        header('Cache-Control: no-store');
        try {
            if (!$this->service) throw new DomainException('Administration temporairement indisponible.', 503);
            if ($this->request->method() !== 'GET') throw new DomainException('Méthode non autorisée.', 405);
            $query = $this->request->queryParameters()['q'] ?? '';
            Response::json(['products' => $this->service->searchProducts($query)]);
        } catch (Throwable $error) {
            $status = $error instanceof DomainException && in_array($error->getCode(), [401,403,405,422], true) ? $error->getCode() : 503;
            Response::json(['error' => $status === 422 ? $error->getMessage() : 'Recherche temporairement indisponible.'], $status);
        }
    }

    public function save(): void
    {
        header('Cache-Control: no-store');
        $input = $this->request->postParameters();
        try {
            $this->requirePost($input, ['id_promotion','nom','pourcentage','type_cible','id_produits','id_categorie','date_debut','date_fin']);
            $result = $this->service->save($input);
            Session::set('_admin_promotion_flash', $result['message']);
            Response::redirect('/admin/promotions');
        } catch (Throwable $error) {
            $status = $error instanceof DomainException ? $error->getCode() : 503;
            if (in_array($status, [401,403,405,419,404,409,422], true)) http_response_code($status);
            if (in_array($status, [401,403,405,419,404,409,503], true) && !$error instanceof PromotionFormValidationException) {
                $this->failure($error);
                return;
            }
            $idValue = filter_var($input['id_promotion'] ?? '0', FILTER_VALIDATE_INT);
            $id = $idValue !== false && $idValue > 0 ? (int)$idValue : null;
            $errors = $error instanceof PromotionFormValidationException ? $error->errors : [];
            $message = $error instanceof DomainException ? $error->getMessage() : 'La promotion n’a pas pu être enregistrée.';
            try { $this->page([], true, $id, $input, $errors, $message); }
            catch (Throwable $pageError) { $this->failure($pageError); }
        }
    }

    public function deactivate(): void
    {
        header('Cache-Control: no-store');
        if ($this->request->isPost()) {
            $input = $this->request->postParameters();
            try {
                $this->requirePost($input, ['id_promotion']);
                $id = filter_var($input['id_promotion'] ?? null, FILTER_VALIDATE_INT);
                if ($id === false || $id < 1) throw new DomainException('Promotion invalide.', 422);
                Session::set('_admin_promotion_flash', $this->service->deactivate((int)$id));
                Response::redirect('/admin/promotions');
            } catch (Throwable $error) { $this->failure($error); }
            return;
        }
        try {
            if (!$this->service) throw new DomainException('Administration temporairement indisponible.', 503);
            if ($this->request->method() !== 'GET') throw new DomainException('Méthode non autorisée.', 405);
            $id = $this->request->queryInteger('id');
            $data = $this->service->deactivationForm($id);
            $this->render('admin/promotion-deactivate', $data + ['title'=>'Désactiver une promotion | Tout y est','adminPage'=>'promotions','csrfToken'=>CsrfMiddleware::token(),'pageStyles'=>['/assets/css/admin-promotions.css']], 'admin');
        } catch (Throwable $error) { $this->failure($error); }
    }

    public function reactivate(): void
    {
        header('Cache-Control: no-store');
        $input = $this->request->postParameters();
        try {
            $this->requirePost($input, ['id_promotion']);
            $id = filter_var($input['id_promotion'] ?? null, FILTER_VALIDATE_INT);
            if ($id === false || $id < 1) throw new DomainException('Promotion invalide.', 422);
            Session::set('_admin_promotion_flash', $this->service->reactivate((int)$id));
            Response::redirect('/admin/promotions');
        } catch (Throwable $error) { $this->failure($error); }
    }

    private function requirePost(array $input, array $fields): void
    {
        if (!$this->service) throw new DomainException('Administration temporairement indisponible.', 503);
        $this->service->authorize();
        if (!$this->request->isPost()) throw new DomainException('Méthode non autorisée.', 405);
        if (array_diff(array_keys($input), array_merge(['_token'], $fields))) throw new DomainException('Paramètres non autorisés.', 422);
        if (!CsrfMiddleware::isValid($input['_token'] ?? null)) throw new DomainException('Session expirée. Rechargez la page.', 419);
    }

    private function page(array $query, bool $showForm, ?int $id, array $old, array $errors, ?string $formError): void
    {
        if (!$this->service) throw new DomainException('Administration temporairement indisponible.', 503);
        $listing = $this->service->listing($query);
        $form = [];
        if ($showForm) {
            $productQuery = is_string($query['q_produit'] ?? null) ? $query['q_produit'] : '';
            $form = $this->service->form($id, $old, $productQuery);
        }
        $flash = Session::get('_admin_promotion_flash');
        Session::remove('_admin_promotion_flash');
        $this->render('admin/promotions', $listing + $form + [
            'showForm'=>$showForm,'title'=>'Promotions | Tout y est','adminPage'=>'promotions',
            'promotionFlash'=>is_string($flash)?$flash:null,'promotionError'=>$formError,'fieldErrors'=>$errors,
            'csrfToken'=>CsrfMiddleware::token(),'pageStyles'=>['/assets/css/admin-promotions.css','/assets/css/select-control.css'],
            'pageScripts'=>['/assets/js/select-control.js','/assets/js/admin-promotions.js'],
        ], 'admin');
    }

    private function failure(Throwable $error): void
    {
        $status = $error instanceof DomainException && in_array($error->getCode(), [401,403,404,405,409,419,422,503], true) ? $error->getCode() : 503;
        if (!$error instanceof DomainException) error_log('Admin promotions : ' . get_class($error));
        http_response_code($status);
        if (in_array($status, [401,403,405], true)) { (new AccessController())->failure($status, '/admin/promotions'); return; }
        $message = $error instanceof DomainException && in_array($status, [404,409,419,422], true) ? $error->getMessage() : 'Gestion des promotions temporairement indisponible.';
        echo htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
