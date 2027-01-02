<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Controller;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Middleware\CsrfMiddleware;
use App\Services\AuthService;
use App\Services\CartService;
use App\Services\FavoriteService;
use App\Services\LoginThrottleService;
use PDOException;
use App\Services\CheckoutContext;

require_once dirname(__DIR__) . '/services/CheckoutContext.php';

/** Coordonne les écrans et les actions de connexion et d'inscription. */
final class AuthController extends Controller
{
    /** Reçoit les services nécessaires sans créer de dépendance dans le contrôleur. */
    public function __construct(
        private readonly AuthService $authService,
        private readonly Request $request,
        private readonly LoginThrottleService $loginThrottleService,
        private readonly CartService $cartService,
        private readonly FavoriteService $favoriteService,
    ) {
    }

    /** Affiche le formulaire ou traite la tentative d'authentification reçue. */
    public function index(): void
    {
        if (!$this->request->isPost()) {
            $this->renderPage();
            return;
        }

        $input = $this->request->postParameters();
        $returnInput = is_string($input['return_to'] ?? null) ? $input['return_to'] : '';
        $returnTo = $this->safeReturnPath($returnInput);
        if (str_starts_with($returnInput, '/checkout?') && $returnTo === null) {
            http_response_code(422);
            $this->renderPage(['Ce parcours a expiré ou ne vous appartient pas. Recommencez depuis le produit.']);
            return;
        }
        $directCheckout = false;
        if ($returnTo !== null && str_starts_with($returnTo, '/checkout?context=')) {
            $owner = Session::get('user');
            $flow = CheckoutContext::get(substr($returnTo, strlen('/checkout?context=')), (int) ($owner['id'] ?? 0));
            $directCheckout = $flow['origin'] === 'buy_now';
        }

        if (!CsrfMiddleware::isValid($input['_token'] ?? null)) {
            http_response_code(419);
            $this->renderPage(['Votre session a expiré. Rechargez la page et réessayez.'], $input);
            return;
        }

        $mode = ($input['mode'] ?? '') === 'register' ? 'register' : 'login';
        $email = strtolower(trim((string) ($input['email'] ?? '')));
        $clientIp = $this->clientIp();
        $throttle = ['available' => true, 'count' => 0, 'showHelp' => false, 'blocked' => false, 'retryAfter' => 0];

        if ($mode === 'login') {
            $throttle = $this->loginThrottleService->status($email, $clientIp);
            if (!$throttle['available']) {
                http_response_code(503);
                $this->renderPage(['La connexion au compte est temporairement indisponible.']);
                return;
            }
            if ($throttle['blocked']) {
                $this->renderThrottleResponse($input, $throttle);
                return;
            }
        }

        $result = $mode === 'register'
            ? $this->authService->register($input)
            : $this->authService->login($input);

        if (!$result['success']) {
            if ($mode === 'login' && ($result['reason'] ?? '') === 'invalid_credentials') {
                $throttle = $this->loginThrottleService->recordFailure($email, $clientIp);
                if (!$throttle['available']) {
                    http_response_code(503);
                    $this->renderPage(['La connexion au compte est temporairement indisponible.']);
                    return;
                }
            }

            if ($mode === 'login' && $throttle['blocked']) {
                $this->renderThrottleResponse($input, $throttle, $result['advice'] ?? null);
                return;
            }

            http_response_code(422);
            $fieldErrors = is_array($result['fieldErrors'] ?? null) ? $result['fieldErrors'] : [];
            $globalErrors = array_values(array_filter(
                $result['errors'],
                static fn (string $error): bool => !in_array($error, $fieldErrors, true),
            ));
            $this->renderPage($globalErrors, $input, [
                'authAdvice' => $result['advice'] ?? null,
                'fieldErrors' => $fieldErrors,
                'loginFailures' => $throttle['count'],
                'showLoginHelp' => $throttle['showHelp'],
            ]);
            return;
        }

        if ($mode === 'login') {
            $this->loginThrottleService->clear($email);
        }

        Session::regenerate();
        CsrfMiddleware::refresh();
        // Une connexion ordinaire ne prolonge jamais une autorisation Admin antérieure.
        Session::remove(\App\Services\AdminAccessService::AUTHORIZATION_SESSION_KEY);
        Session::set('user', $result['user']);

        if ($mode === 'register') {
            $verificationStatus = (string) ($result['emailVerification']['status'] ?? 'unavailable');
            Session::set('_email_verification_notice', $verificationStatus);
        }

        if (!$directCheckout && !Session::get('_cart_fusion_done', false)) {
            $merged = $this->cartService->mergeGuestCart(
                (int) ($result['user']['id'] ?? 0),
                (string) ($input['cart_items'] ?? ''),
            );
            if ($merged) {
                Session::set('_cart_fusion_done', true);
                Session::set('_cart_fusion_completed', true);
            }
        }

        if (!Session::get('_favorite_fusion_done', false)) {
            try {
                $merged = $this->favoriteService->mergeGuestFavorites(
                    (int) ($result['user']['id'] ?? 0),
                    (string) ($input['favorite_items'] ?? ''),
                );
            } catch (PDOException) {
                $merged = false;
            }

            if ($merged) {
                Session::set('_favorite_fusion_done', true);
                Session::set('_favorite_fusion_completed', true);
            }
        }

        if (!empty($input['remember'])) {
            Session::remember();
        }

        // Le contexte invité survit à la rotation de session et est lié au compte à l'entrée checkout.
        Response::redirect($returnTo ?? '/compte');
    }

    /** Ferme la session courante puis renvoie l'utilisateur vers la connexion. */
    public function logout(): void
    {
        if ($this->request->isPost() && CsrfMiddleware::isValid($this->request->postParameters()['_token'] ?? null)) {
            Session::destroy();
        }

        Response::redirect('/');
    }

    /** Centralise les données communes envoyées à la page d'authentification. */
    private function renderPage(array $errors = [], array $old = [], array $context = []): void
    {
        unset($old['_token'], $old['password'], $old['password_confirmation']);

        $this->render('auth/index', [
            'title' => 'Connexion et inscription | Tout y est',
            'metaDescription' => 'Connectez-vous ou créez votre compte Tout y est.',
            'activePage' => 'account',
            'pageLibraries' => ['gsap'],
            'pageStyles' => ['/assets/css/account.css'],
            'pageScripts' => ['/assets/js/validation.js', '/assets/js/account.js'],
            'csrfToken' => CsrfMiddleware::token(),
            'authErrors' => $errors,
            'fieldErrors' => is_array($context['fieldErrors'] ?? null) ? $context['fieldErrors'] : [],
            'oldInput' => $old,
            'authAdvice' => $context['authAdvice'] ?? null,
            'loginFailures' => (int) ($context['loginFailures'] ?? 0),
            'showLoginHelp' => (bool) ($context['showLoginHelp'] ?? false),
            'loginRetryAfter' => (int) ($context['loginRetryAfter'] ?? 0),
            'returnTo' => $this->safeReturnPath((string) ($old['return_to'] ?? $this->request->queryParameters()['return'] ?? '')),
            'resetSuccess' => ($this->request->queryParameters()['reset'] ?? '') === 'success',
            'invitationAccepted' => ($this->request->queryParameters()['invitation'] ?? '') === 'acceptee',
        ], 'auth');
    }

    /** Présente un message clair lorsque trop de tentatives ont été effectuées. */
    private function renderThrottleResponse(array $input, array $throttle, ?string $advice = null): void
    {
        $retryAfter = max(1, (int) $throttle['retryAfter']);
        http_response_code(429);
        header('Retry-After: ' . $retryAfter);
        $this->renderPage(
            ['Plusieurs tentatives ont échoué. Patientez un instant avant de réessayer.'],
            $input,
            [
                'authAdvice' => $advice ?? 'Utilisez « Mot de passe oublié ? » si vous ne retrouvez plus vos informations.',
                'loginFailures' => $throttle['count'],
                'showLoginHelp' => true,
                'loginRetryAfter' => $retryAfter,
            ],
        );
    }

    /** Accepte uniquement une destination interne sûre après authentification. */
    private function safeReturnPath(string $path): ?string
    {
        $user = Session::get('user');
        $checkoutPath = CheckoutContext::returnPath($path, (int) ($user['id'] ?? 0));
        if ($checkoutPath !== null) return $checkoutPath;
        if (in_array($path, ['/favoris', '/panier', '/boutique', '/checkout'], true)) return $path;
        return \App\Services\AdminNavigation::safeReturn($path);
    }

    /** N'utilise pas les en-têtes proxy non fiables pour la portée IP du limiteur. */
    private function clientIp(): string
    {
        return (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
    }
}
