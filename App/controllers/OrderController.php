<?php
declare(strict_types=1);
namespace App\Controllers;

use App\Core\{Controller, Request, Response, Session};
use App\Middleware\CsrfMiddleware;
use App\Services\OrderService;
use App\Services\ProductService;
use App\Services\CheckoutContext;
use DomainException;
use Throwable;

final class OrderController extends Controller
{
    public function __construct(private readonly ?OrderService $orders, private readonly Request $request, private readonly ?ProductService $products = null, private readonly ?\App\Services\PaymentService $payments = null, private readonly string $contactWhatsapp = '') {}

    public function create(): void
    {
        if (!$this->request->isPost()) { Response::json(['error' => 'Méthode non autorisée.'], 405); return; }
        $userId = $this->userId();
        if ($userId < 1) { Response::json(['error' => 'Connectez-vous pour continuer.'], 401); return; }
        $input = $this->request->postParameters();
        if (!CsrfMiddleware::isValid($input['_token'] ?? null)) { Response::json(['error' => 'Session expirée. Rechargez la page.'], 419); return; }
        $key = is_string($input['_creation_key'] ?? null) ? $input['_creation_key'] : '';
        if ($this->orders === null) { Response::json(['error' => 'Création momentanément indisponible.'], 503); return; }
        try {
            $id = is_string($input['context'] ?? null) ? $input['context'] : '';
            $flow = CheckoutContext::get($id, $userId);
            if ($flow['userId'] !== $userId || !hash_equals($flow['key'], $key)) throw new DomainException('Clé Checkout invalide. Rechargez la page.');
            $draft = $flow['draft'];
            if (!is_array($draft) || ($draft['userId'] ?? null) !== $userId) throw new DomainException('Validez votre livraison avant de continuer.');
            if (!is_string($draft['acceptedQuote'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $draft['acceptedQuote'])) throw new DomainException('Confirmez le récapitulatif avant de continuer.');
            $result = $this->orders->create($userId, $draft, $key, $flow['selection']);
            CheckoutContext::complete($id, $userId);
            Response::json(['success' => true, 'reused' => $result['reused'], 'url' => '/checkout/paiement?commande=' . $result['id']]);
        } catch (DomainException $error) { Response::json(['error' => $error->getMessage()], $error->getCode() === 409 ? 409 : 422); }
        catch (Throwable $error) {
            error_log('Création commande : ' . get_class($error) . ' [' . $error->getCode() . ']');
            Response::json(['error' => 'Impossible de créer la commande. Réessayez : la même demande ne sera pas dupliquée.'], 503);
        }
    }

    public function payment(): void
    {
        if ($this->userId() < 1) { Response::redirect('/connexion'); }
        if ($this->orders === null) { http_response_code(503); echo 'Service indisponible.'; return; }
        try {
            $data = $this->orders->forUser($this->userId(), $this->request->queryInteger('commande'));
            if (in_array($data['order']['statut'], ['en_preparation','en_livraison','livree'],true)) {
                Response::redirect('/compte/commande?commande=' . (int)$data['order']['id_commande']);
            }
            if ($data['order']['statut'] === 'confirmee') { Response::redirect('/checkout/confirmation?commande=' . (int) $data['order']['id_commande']); return; }
            $data['cashAvailable'] = $this->payments?->cashAvailable() ?? false;
            $data['csrfToken'] = CsrfMiddleware::token();
            $whatsapp = preg_replace('/\D+/', '', $this->contactWhatsapp) ?? '';
            $data['contactWhatsapp'] = preg_match('/^[1-9][0-9]{6,14}$/D', $whatsapp) ? $whatsapp : '';
            $orderPrices = new \App\Services\OrderPricePresentation(new \App\Services\MoneyService());
            foreach ($data['lines'] as &$line) $line += $orderPrices->line($line, (string) ($data['order']['devise_reference'] ?? ''));
            unset($line);
            $data['pricing'] = $orderPrices->totals($data['order'], $data['lines'], (string) ($data['order']['devise_reference'] ?? ''));
            // Images actuelles uniquement ; noms, prix et taux restent les snapshots historiques.
            $images = $this->products?->productImages(array_column($data['lines'], 'id_produit')) ?? [];
            foreach ($data['lines'] as &$line) $line['image'] = $images[(int) $line['id_produit']][0] ?? null;
            unset($line);
            header('Cache-Control: no-store');
            $this->render('checkout/payment', $data + ['title' => 'Paiement | Tout y est', 'pageStyles' => ['/assets/css/checkout.css'], 'pageScripts' => ['/assets/js/checkout-payment.js']]);
        } catch (DomainException) { http_response_code(404); echo 'Commande introuvable pour ce compte.'; }
        catch (Throwable) { http_response_code(503); echo 'Commande momentanément indisponible. Réessayez.'; }
    }

    private function userId(): int
    {
        $user = Session::get('user');
        return is_array($user) ? (int) ($user['id'] ?? 0) : 0;
    }
}
