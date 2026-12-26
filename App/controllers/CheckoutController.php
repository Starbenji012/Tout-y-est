<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Controller;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Middleware\CsrfMiddleware;
use App\Services\CheckoutService;
use App\Services\CheckoutContext;
use DomainException;
use PDOException;

final class CheckoutController extends Controller
{
    public function __construct(private readonly CheckoutService $checkoutService, private readonly Request $request, private readonly ?\App\Services\OrderService $orders = null) {}

    public function index(): void
    {
        header('Cache-Control: no-store');
        $id = $this->request->queryParameters()['context'] ?? null;
        try {
            if ($id === null) {
                $id = CheckoutContext::create($this->userId());
                Response::redirect('/checkout?context=' . $id);
            }
            $flow = CheckoutContext::get(is_string($id) ? $id : '', $this->userId(), true);
        } catch (DomainException $error) {
            http_response_code(422);
            echo htmlspecialchars($error->getMessage(), ENT_QUOTES, 'UTF-8');
            return;
        }
        if ($this->userId() < 1) {
            Response::redirect('/connexion?return=' . rawurlencode('/checkout?context=' . $id));
        }
        $created = $this->orders?->createdForKey($this->userId(), $flow['key']);
        if ($created !== null) Response::redirect('/checkout/paiement?commande=' . $created);
        try { $context = $this->checkoutService->context($this->userId(), $flow['selection']); }
        catch (DomainException $error) { http_response_code(422); echo htmlspecialchars($error->getMessage(), ENT_QUOTES, 'UTF-8'); return; }
        if (isset($context['error'])) {
            if ($flow['origin'] === 'buy_now') {
                http_response_code($context['status'] ?? 422);
                echo htmlspecialchars($context['error'], ENT_QUOTES, 'UTF-8');
                return;
            }
            Session::set('_checkout_notice', $context['error']);
            Response::redirect('/panier');
        }
        header('Cache-Control: no-store');
        $creationKey = $flow['key'];
        $this->render('checkout/index', [
            'title' => 'Informations & livraison | Tout y est',
            'activePage' => 'cart',
            'pageStyles' => ['/assets/css/checkout.css'],
            'pageScripts' => ['/assets/js/checkout.js'],
            'checkout' => $context,
            'csrfToken' => CsrfMiddleware::token(),
            'creationKey' => $creationKey,
            'checkoutContextId' => $id,
            'checkoutOrigin' => $flow['origin'],
            'checkoutDraft' => $flow['draft'],
        ]);
    }

    public function buyNow(): void
    {
        if (!$this->request->isPost()) { Response::json(['error' => 'Méthode non autorisée.'], 405); return; }
        $input = $this->request->postParameters();
        if (!CsrfMiddleware::isValid($input['_token'] ?? null)) { Response::json(['error' => 'Session expirée. Rechargez la page.'], 419); return; }
        try {
            $selection = [];
            foreach (['productId', 'variantId', 'quantity'] as $field) {
                $selection[$field] = filter_var($input[$field] ?? null, FILTER_VALIDATE_INT);
            }
            $cart = $this->checkoutService->directCart($selection);
            $item = $cart['items'][0];
            $product = $item['product'];
            $resumeSummary = ['productName' => (string) ($product['name'] ?? 'Produit'),
                'options' => is_array($product['variantOptions'] ?? null) ? $product['variantOptions'] : [],
                'quantity' => (int) $item['quantity']];
            $id = CheckoutContext::create($this->userId(), $selection, $resumeSummary);
            Response::json(['url' => '/checkout?context=' . $id]);
        } catch (DomainException $error) { Response::json(['error' => $error->getMessage()], 422); }
        catch (PDOException) { Response::json(['error' => 'Achat momentanément indisponible.'], 503); }
    }

    public function summary(): void
    {
        if ($this->request->method() !== 'GET') {
            Response::json(['error' => 'Méthode non autorisée.'], 405);
            return;
        }
        if ($this->userId() < 1) { Response::json(['error' => 'Reconnectez-vous pour continuer.'], 401); return; }
        try {
            $id = $this->contextId($this->request->queryParameters());
            $flow = CheckoutContext::get($id, $this->userId());
            $result = $this->checkoutService->summary($this->userId(), $this->request->queryInteger('zone'), $flow['selection']);
            if (!isset($result['error'])) {
                $result['quote'] = CheckoutContext::quote($id, $this->userId(), $this->checkoutService->fingerprint($result));
                $result['html'] = $this->renderPartial('checkout/summary', ['cart' => $result['cart'], 'summary' => $result]);
                unset($result['cart']);
            }
            Response::json($result, $result['status'] ?? 200);
        } catch (DomainException $error) { Response::json(['error' => $error->getMessage()], 422); }
        catch (PDOException) { Response::json(['error' => 'Récapitulatif momentanément indisponible.'], 503); }
    }

    public function delivery(): void
    {
        if (!$this->request->isPost()) {
            Response::json(['error' => 'Méthode non autorisée.'], 405);
            return;
        }
        if ($this->userId() < 1) {
            Response::json(['error' => 'Connectez-vous pour continuer.'], 401);
            return;
        }
        $input = $this->request->postParameters();
        if (!CsrfMiddleware::isValid($input['_token'] ?? null)) {
            Response::json(['error' => 'Votre session a expiré. Rechargez la page.'], 419);
            return;
        }
        try {
            $id = $this->contextId($input);
            $flow = CheckoutContext::get($id, $this->userId());
            $quote = is_string($input['_quote'] ?? null) ? $input['_quote'] : '';
            $accepted = $flow['quotes'][$quote] ?? '';
            $result = $this->checkoutService->validateDelivery($this->userId(), $input, $flow['selection'], $accepted);
            if (!empty($result['success'])) {
                // Brouillon de session uniquement : aucun INSERT commande ou paiement.
                CheckoutContext::delivery($id, $this->userId(), ['userId' => $this->userId(), 'address' => $result['address'], 'addressId' => $result['addressId'], 'acceptedQuote' => $accepted]);
            }
            if (isset($result['summary'])) {
                $result['summary']['quote'] = CheckoutContext::quote($id, $this->userId(), $this->checkoutService->fingerprint($result['summary']));
                $result['summary']['html'] = $this->renderPartial('checkout/summary', ['cart' => $result['summary']['cart'], 'summary' => $result['summary']]);
                unset($result['summary']['cart']);
            }
            Response::json($result, $result['status'] ?? 200);
        } catch (DomainException $error) { Response::json(['error' => $error->getMessage()], 422);
        } catch (PDOException) {
            Response::json(['error' => 'Impossible d’enregistrer cette adresse. Réessayez plus tard.'], 503);
        }
    }

    private function contextId(array $input): string
    {
        return is_string($input['context'] ?? null) ? $input['context'] : '';
    }

    private function userId(): int
    {
        $user = Session::get('user');
        return is_array($user) ? (int) ($user['id'] ?? 0) : 0;
    }
}
