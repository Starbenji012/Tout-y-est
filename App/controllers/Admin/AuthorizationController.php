<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Controller;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Middleware\CsrfMiddleware;
use App\Services\AdminAccessService;
use App\Services\AdminNavigation;
use App\Services\AuthService;
use App\Services\LoginThrottleService;
use App\Services\AdminTotpService;
use DomainException;
use Throwable;

/** Réauthentifie un compte Admin existant avant d'activer son autorisation d'administration. */
final class AuthorizationController extends Controller
{
    public function __construct(
        private readonly Request $request,
        private readonly AdminAccessService $adminAccess,
        private readonly AuthService $authService,
        private readonly LoginThrottleService $loginThrottle,
        private readonly ?AdminTotpService $totp = null,
    ) {
    }

    public function index(): void
    {
        if ($this->request->isPost()) {
            $this->submit();
            return;
        }
        if ($this->request->method() !== 'GET') {
            header('Allow: GET, POST');
            $this->showFailure(405);
            return;
        }

        $query = $this->request->queryParameters();
        $returnTo = $this->returnPath($query['return'] ?? '');
        $recentReauthentication = ($query['recent'] ?? '') === '1';
        $recentConfirmationIsCurrent = false;
        try {
            $this->adminAccess->currentAdminIdentity();
            try {
                $this->adminAccess->requireCurrentAdmin();
                $authorization = Session::get(AdminAccessService::AUTHORIZATION_SESSION_KEY);
                $verifiedAt = is_array($authorization) ? (int) ($authorization['reauthenticated_at'] ?? 0) : 0;
                $recentConfirmationIsCurrent = $verifiedAt > 0 && $verifiedAt <= time()
                    && time() - $verifiedAt < AdminAccessService::SENSITIVE_REAUTH_SECONDS;
                if (!$recentReauthentication || $recentConfirmationIsCurrent) Response::redirect($returnTo);
            } catch (DomainException $error) {
                if ($error->getCode() !== 428) throw $error;
            }
        } catch (DomainException $error) {
            $this->showFailure($error->getCode());
            return;
        } catch (Throwable) {
            $this->showFailure(503);
            return;
        }

        $prompt = $recentReauthentication && !$recentConfirmationIsCurrent
            ? 'Confirmez à nouveau votre mot de passe pour poursuivre cette action sensible.'
            : null;
        $this->renderPrompt($returnTo, $prompt);
    }

    /** POST + CSRF only; no password, limit, or target user is accepted from the client. */
    private function submit(): void
    {
        $input = $this->request->postParameters();
        $returnTo = $this->returnPath($input['return_to'] ?? '');
        if (!CsrfMiddleware::isValid($input['_token'] ?? null)) {
            $this->renderPrompt($returnTo, 'Votre session a expiré. Rechargez la page puis réessayez.', 419);
            return;
        }

        try {
            $identity = $this->adminAccess->currentAdminIdentity();
        } catch (DomainException $error) {
            $this->showFailure($error->getCode());
            return;
        } catch (Throwable) {
            $this->showFailure(503);
            return;
        }

        $email = $identity['email'];
        if ($email === '') {
            $this->showFailure(401);
            return;
        }
        $clientIp = (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
        $throttle = $this->loginThrottle->status($email, $clientIp);
        if (!$throttle['available']) {
            $this->renderPrompt($returnTo, 'La vérification est temporairement indisponible. Réessayez plus tard.', 503);
            return;
        }
        if ($throttle['blocked']) {
            $retryAfter = max(1, (int) $throttle['retryAfter']);
            header('Retry-After: ' . $retryAfter);
            $this->renderPrompt($returnTo, 'Trop de tentatives. Patientez avant de réessayer.', 429);
            return;
        }

        $password = is_string($input['password'] ?? null) ? $input['password'] : '';
        $result = strlen($password) <= 4096
            ? $this->authService->login(['email' => $email, 'password' => $password])
            : ['success' => false, 'reason' => 'invalid_credentials'];
        if (!($result['success'] ?? false)) {
            if (($result['reason'] ?? '') === 'service_unavailable') {
                $this->renderPrompt($returnTo, 'La vérification est temporairement indisponible. Réessayez plus tard.', 503);
                return;
            }
            $recorded = $this->loginThrottle->recordFailure($email, $clientIp);
            if (!$recorded['available']) {
                $this->renderPrompt($returnTo, 'La vérification est temporairement indisponible. Réessayez plus tard.', 503);
                return;
            }
            if ($recorded['blocked']) {
                $retryAfter = max(1, (int) $recorded['retryAfter']);
                header('Retry-After: ' . $retryAfter);
                $this->renderPrompt($returnTo, 'Trop de tentatives. Patientez avant de réessayer.', 429);
                return;
            }
            $this->renderPrompt($returnTo, 'Le mot de passe ne correspond pas à ce compte.', 422);
            return;
        }

        $verifiedUser = $result['user'] ?? null;
        if (!is_array($verifiedUser)
            || (int) ($verifiedUser['id'] ?? 0) !== $identity['id']
            || !AdminAccessService::isAdministrativeRole((string) ($verifiedUser['role'] ?? ''))
            || (int) ($verifiedUser['authSessionVersion'] ?? 0) !== $identity['session_version']) {
            $this->showFailure(403);
            return;
        }

        try {
            $currentIdentity = $this->adminAccess->currentAdminIdentity();
            if ($currentIdentity['id'] !== $identity['id'] || $currentIdentity['session_version'] !== $identity['session_version']) {
                $this->showFailure(503);
                return;
            }
            if ($this->totp === null || !$this->totp->isReady()) {
                $this->showFailure(503);
                return;
            }
            Session::regenerate();
            Session::set('user', $verifiedUser);
            Session::remove(AdminAccessService::AUTHORIZATION_SESSION_KEY);
            Session::remove('_admin_totp_challenge');
            Session::remove('_admin_totp_setup');
            CsrfMiddleware::refresh();
            $this->loginThrottle->clear($email);
            $factor = $this->totp->status($identity['id']);
            if ($factor['enabled']) {
                Session::set('_admin_totp_challenge', [
                    'user_id'=>$identity['id'],
                    'session_version'=>$identity['session_version'],
                    'admin_access_version'=>$identity['admin_access_version'],
                    'return_to'=>$returnTo,
                    'expires_at'=>time()+300,
                ]);
                Response::redirect('/administration/totp/verifier');
            }
            $setup = $this->totp->beginSetup($identity['id'], 'initial');
            Session::set('_admin_totp_setup', [
                'user_id'=>$identity['id'],
                'return_to'=>$returnTo,
                'expires_at'=>time()+600,
                'reason'=>'initial',
                'fingerprint'=>$setup['fingerprint'],
            ]);
            Response::redirect('/administration/totp/configurer');
        } catch (DomainException $error) {
            $this->showFailure($error->getCode());
            return;
        } catch (Throwable) {
            $this->showFailure(503);
            return;
        }

        Response::redirect($returnTo);
    }

    /** Quitter l'Admin ne détruit pas le compte connecté ni son panier client. */
    public function leave(): void
    {
        if (!$this->request->isPost()) {
            http_response_code(405);
            header('Allow: POST');
            return;
        }
        if (!CsrfMiddleware::isValid($this->request->postParameters()['_token'] ?? null)) {
            http_response_code(419);
            echo 'Votre session a expiré. Rechargez la page puis réessayez.';
            return;
        }
        $this->adminAccess->revokeCurrentAdminAuthorization();
        Session::regenerate();
        CsrfMiddleware::refresh();
        Response::redirect('/boutique');
    }

    private function renderPrompt(string $returnTo, ?string $error = null, int $status = 200): void
    {
        http_response_code($status);
        header('Cache-Control: no-store');
        $this->render('admin/reauthenticate', [
            'title' => 'Confirmer l’accès à l’administration | Tout y est',
            'metaDescription' => 'Confirmez votre mot de passe pour ouvrir l’administration.',
            'activePage' => 'account',
            'pageLibraries' => [],
            'pageStyles' => ['/assets/css/account.css'],
            'pageScripts' => [],
            'returnTo' => $returnTo,
            'reauthenticationError' => $error,
            'csrfToken' => CsrfMiddleware::token(),
        ], 'main');
    }

    private function showFailure(int $status): void
    {
        $status = in_array($status, [401, 403, 404, 405], true) ? $status : 503;
        if ($status === 401) {
            Response::redirect('/connexion?' . http_build_query(['return' => '/admin/commandes']));
        }
        \App\Controllers\ErrorController::renderStandalone($status);
    }

    private function returnPath(mixed $value): string
    {
        return AdminNavigation::safeReturn(is_string($value) ? $value : '') ?? '/admin/commandes';
    }
}
