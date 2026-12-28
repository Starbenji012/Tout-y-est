<?php
declare(strict_types=1);
namespace App\Controllers\Admin;

use App\Core\{Request, Response, Session};
use App\Middleware\CsrfMiddleware;
use App\Services\AdminOrderService;
use DomainException;
use Throwable;

/** Mutations uniquement : aucune interface ni changement libre de statut. */
final class OrderController
{
    public function __construct(private readonly ?AdminOrderService $orders, private readonly Request $request) {}
    public function prepare(): void { $this->handle('prepare'); }
    public function ship(): void { $this->handle('ship'); }
    public function deliver(): void { $this->handle('deliver'); }
    public function collectCash(): void { $this->handle('collectCash'); }
    public function cancel(): void { $this->handle('cancel'); }
    public function closeUndelivered(): void { $this->handle('closeUndelivered'); }
    public function assign(): void { $this->handle('assign'); }

    private function handle(string $action): void
    {
        if (!$this->request->isPost()) { Response::json(['error'=>'Méthode non autorisée.'],405); return; }
        if (!$this->orders) { Response::json(['error'=>'Administration indisponible.'],503); return; }
        try {
            $this->orders->authorize();
            $input = $this->request->postParameters();
            if (!CsrfMiddleware::isValid($input['_token'] ?? null)) { Response::json(['error'=>'Session expirée. Rechargez la page.'],419); return; }
            $allowed = match($action) {'cancel'=>['commande','motif','_token'],'closeUndelivered'=>['commande','motif','dispositions','_token'],'ship'=>$this->orders->isManualDelivery()?['commande','_token']:['commande','id_livreur','_token'],'assign'=>['commande','id_livreur','ancien_id_livreur','_token'],default=>['commande','_token']};
            if (array_diff(array_keys($input),$allowed) !== []) throw new DomainException('Paramètres non autorisés.',422);
            $id = filter_var($input['commande'] ?? null,FILTER_VALIDATE_INT);
            if (!$id || $id < 1) throw new DomainException('Commande invalide.',422);
            if ($action==='assign' && filter_var($input['ancien_id_livreur']??null,FILTER_VALIDATE_INT)===false) throw new DomainException('Affectation précédente invalide.',422);
            $result = $action === 'cancel'
                ? $this->orders->cancel($id,is_string($input['motif'] ?? null) ? $input['motif'] : '')
                : ($action==='closeUndelivered'?$this->orders->closeUndelivered($id,is_string($input['motif']??null)?$input['motif']:'',is_array($input['dispositions']??null)?$input['dispositions']:[])
                : ($action==='assign'?$this->orders->assign($id,(int)(filter_var($input['id_livreur']??null,FILTER_VALIDATE_INT)?:0),(int)$input['ancien_id_livreur'])
                    :($action==='ship'?$this->orders->ship($id,(int)(filter_var($input['id_livreur']??null,FILTER_VALIDATE_INT)?:0)):$this->orders->{$action}($id))));
            $result['redirect']='/admin/commande?'.http_build_query(['reference'=>$result['reference']]);
            if (str_contains((string)($_SERVER['HTTP_ACCEPT']??''),'text/html')) {
                Session::set('_admin_order_flash',['reference'=>$result['reference'],'message'=>$result['message']]);
                Response::redirect($result['redirect']);
            }
            Response::json($result);
        } catch (DomainException $error) {
            $code = in_array($error->getCode(),[401,403,404,409,422,503],true) ? $error->getCode() : 422;
            Response::json(['error'=>$error->getMessage()],$code);
        } catch (Throwable $error) {
            error_log('Action Admin commande : ' . get_class($error) . ' [' . $error->getCode() . ']');
            Response::json(['error'=>'Action impossible pour le moment. Réessayez sans modifier votre demande.'],503);
        }
    }
}
