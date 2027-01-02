<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Controller;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Middleware\CsrfMiddleware;
use App\Models\User;
use App\Services\AdminAccessService;
use App\Services\AdminTotpService;
use App\Services\AuthService;
use DomainException;
use Throwable;

/** HTTP flow for enrollment, challenge and self-service recovery-code management. */
final class AdminTotpController extends Controller
{
    public function __construct(
        private readonly Request $request,
        private readonly AdminAccessService $access,
        private readonly ?AdminTotpService $totp,
        private readonly AuthService $auth,
        private readonly ?User $users,
    ) {}

    public function setup(): void
    {
        try {
            $identity = $this->access->currentAdminIdentity();
            $state = Session::get('_admin_totp_setup');
            if (!is_array($state) || (int) ($state['user_id'] ?? 0) !== $identity['id'] || (int) ($state['expires_at'] ?? 0) < time()) throw new DomainException('La configuration n’est plus disponible. Confirmez à nouveau votre mot de passe.', 428);
            $codes = Session::get('_admin_totp_recovery_codes');
            if (is_array($codes) && $codes !== []) { $this->renderCodes($codes); return; }
            if (!$this->request->isPost()) {
                $pending = $this->totp?->pendingSetup($identity['id']);
                if ($pending === null) throw new DomainException('La configuration a expiré. Recommencez la confirmation.', 410);
                $fingerprint = $state['fingerprint'] ?? null;
                if (is_string($fingerprint) && $fingerprint !== '' && !hash_equals((string) $pending['fingerprint'], $fingerprint)) {
                    throw new DomainException('Cette configuration a été remplacée. Recommencez pour associer le bon code.', 409);
                }
                if (!is_string($fingerprint) || $fingerprint === '') {
                    $state['fingerprint'] = $pending['fingerprint'];
                    $state['reason'] = $pending['reason'];
                    Session::set('_admin_totp_setup', $state);
                }
                $this->renderPage('admin/totp-setup', ['title'=>'Configurer la double authentification | Tout y est','adminPage'=>'security','setup'=>$pending,'csrfToken'=>CsrfMiddleware::token(),'formError'=>null,'pageScripts'=>['/assets/js/admin-totp-setup.js']]);
                return;
            }
            $input = $this->validatedPost(['code','setup_fingerprint']);
            $actorRole = (string) $identity['role'];
            $fingerprint = is_string($state['fingerprint'] ?? null) ? $state['fingerprint'] : '';
            $submittedFingerprint = is_string($input['setup_fingerprint'] ?? null) ? $input['setup_fingerprint'] : '';
            if ($fingerprint === '' || !hash_equals($fingerprint, $submittedFingerprint)) {
                throw new DomainException('Cette page de configuration a été remplacée. Rechargez-la avant de saisir un code.', 409);
            }
            $recovery = $this->totp?->completeSetup($identity['id'], $this->scalar($input['code'] ?? ''), (string) ($_SERVER['REMOTE_ADDR'] ?? ''), $identity['id'], $actorRole, $fingerprint);
            if (!is_array($recovery)) throw new DomainException('La double authentification est temporairement indisponible.', 503);
            Session::set('_admin_totp_recovery_codes', $recovery);
            Session::set('_admin_totp_recovery_user', $identity['id']);
            Session::set('_admin_totp_setup', array_replace($state, ['expires_at'=>time()+600]));
            $this->renderCodes($recovery);
        } catch (Throwable $error) { $this->failure($error, 'setup'); }
    }

    /** A deliberate POST replaces only the pending secret; an active factor remains untouched. */
    public function restartSetup(): void
    {
        try {
            $this->validatedPost([]);
            $identity = $this->access->currentAdminIdentity();
            $state = Session::get('_admin_totp_setup');
            if (!is_array($state) || (int) ($state['user_id'] ?? 0) !== $identity['id'] || (int) ($state['expires_at'] ?? 0) < time()) {
                throw new DomainException('La configuration n’est plus disponible. Confirmez à nouveau votre mot de passe.', 428);
            }
            if (is_array(Session::get('_admin_totp_recovery_codes')) && Session::get('_admin_totp_recovery_codes') !== []) {
                throw new DomainException('Conservez ou confirmez d’abord les codes de récupération affichés.', 409);
            }
            $reason = ($state['reason'] ?? '') === 'rotation' ? 'rotation' : 'initial';
            $setup = $this->totp?->beginSetup($identity['id'], $reason);
            if (!is_array($setup)) throw new DomainException('La double authentification est temporairement indisponible.', 503);
            $state['fingerprint'] = $setup['fingerprint'];
            $state['reason'] = $reason;
            $state['expires_at'] = time() + 600;
            Session::set('_admin_totp_setup', $state);
            Response::redirect('/administration/totp/configurer');
        } catch (Throwable $error) { $this->failure($error, 'setup'); }
    }

    public function challenge(): void
    {
        try {
            $identity = $this->access->currentAdminIdentity();
            $state = Session::get('_admin_totp_challenge');
            if (!is_array($state) || (int) ($state['user_id'] ?? 0) !== $identity['id']
                || (int) ($state['session_version'] ?? 0) !== $identity['session_version']
                || (int) ($state['admin_access_version'] ?? 0) !== $identity['admin_access_version']
                || (int) ($state['expires_at'] ?? 0) < time()) throw new DomainException('Confirmez à nouveau votre mot de passe pour poursuivre.', 428);
            if (!$this->request->isPost()) {
                $this->renderPage('admin/totp-challenge', ['title'=>'Vérification administrative | Tout y est','adminPage'=>'security','csrfToken'=>CsrfMiddleware::token(),'formError'=>null]);
                return;
            }
            $input = $this->validatedPost(['code']);
            $this->totp?->verifyAndConsume($identity['id'], $this->scalar($input['code'] ?? ''), (string) ($_SERVER['REMOTE_ADDR'] ?? ''), $identity['id'], (string) $identity['role']);
            Session::remove('_admin_totp_challenge');
            Session::regenerate();
            CsrfMiddleware::refresh();
            $this->access->markTotpProof($identity['id']);
            $this->access->authorizeCurrentAdmin($identity['id'], $identity['session_version']);
            Response::redirect((string) ($state['return_to'] ?? '/admin/commandes'));
        } catch (Throwable $error) { $this->failure($error, 'challenge'); }
    }

    public function acknowledgeRecoveryCodes(): void
    {
        try {
            $input = $this->validatedPost(['saved']);
            if (($input['saved'] ?? '') !== '1') throw new DomainException('Confirmez avoir conservé vos codes de récupération.', 422);
            $userId = (int) Session::get('_admin_totp_recovery_user', 0);
            $identity = $this->access->currentAdminIdentity();
            if ($userId < 1 || $identity['id'] !== $userId || !is_array(Session::get('_admin_totp_recovery_codes'))) throw new DomainException('Ces codes ne sont plus disponibles. Recommencez la configuration.', 410);
            $setup = Session::get('_admin_totp_setup');
            $returnTo = is_array($setup) ? (string) ($setup['return_to'] ?? '/admin/commandes') : '/admin/commandes';
            Session::remove('_admin_totp_recovery_codes');
            Session::remove('_admin_totp_recovery_user');
            Session::remove('_admin_totp_setup');
            Session::regenerate();
            CsrfMiddleware::refresh();
            $this->access->markTotpProof($identity['id']);
            $this->access->authorizeCurrentAdmin($identity['id'], $identity['session_version']);
            Response::redirect($returnTo);
        } catch (Throwable $error) { $this->failure($error, 'setup'); }
    }

    public function settings(): void
    {
        try {
            $id = $this->access->requireCurrentAdmin();
            $state = $this->totp?->status($id);
            if (!is_array($state)) throw new DomainException('La double authentification est temporairement indisponible.', 503);
            $identity = $this->access->currentAdminIdentity();
            $authorized = $state['enabled'] && $this->access->hasRecentTotpSettingsProof($identity, (int) $state['version']);
            $notice = Session::get('_admin_totp_settings_notice');
            Session::remove('_admin_totp_settings_notice');
            $this->renderPage('admin/totp-settings', [
                'title'=>'Sécurité du compte Admin | Tout y est',
                'adminPage'=>'security',
                'settingsAuthorized'=>$authorized,
                'state'=>$authorized ? $state : null,
                'settingsNotice'=>is_string($notice) ? $notice : null,
                'csrfToken'=>CsrfMiddleware::token(),
                'formError'=>null,
            ]);
        } catch (Throwable $error) { $this->failure($error, 'settings'); }
    }

    /** A dedicated TOTP step-up protects settings without replaying a sensitive operation. */
    public function authorizeSettings(): void
    {
        try {
            $input = $this->validatedPost(['code']);
            $id = $this->access->requireCurrentAdmin();
            $identity = $this->access->currentAdminIdentity();
            $state = $this->totp?->status($id);
            if (!is_array($state) || empty($state['enabled'])) throw new DomainException('Configurez d’abord la double authentification avant d’ouvrir ces réglages.', 428);
            $this->totp?->verifyAndConsume($id, $this->scalar($input['code'] ?? ''), (string) ($_SERVER['REMOTE_ADDR'] ?? ''), $id, (string) $identity['role']);
            Session::regenerate();
            CsrfMiddleware::refresh();
            $this->access->markTotpSettingsProof($identity, (int) $state['version']);
            Response::redirect('/admin/securite/totp');
        } catch (Throwable $error) { $this->failure($error, 'settings'); }
    }

    public function rotate(): void
    {
        try {
            $input = $this->validatedPost(['code']);
            $identity = $this->access->currentAdminIdentity();
            if (!$this->settingsProofOrRedirect($identity)) return;
            $id = $this->access->requireRecentAdminReauthentication();
            $identity = $this->access->currentAdminIdentity();
            $this->totp?->verifyAndConsume($id, $this->scalar($input['code'] ?? ''), (string) ($_SERVER['REMOTE_ADDR'] ?? ''), $id, (string) $identity['role']);
            $setup = $this->totp?->beginSetup($id, 'rotation');
            if (!is_array($setup)) throw new DomainException('La double authentification est temporairement indisponible.', 503);
            Session::set('_admin_totp_setup', ['user_id'=>$id,'return_to'=>'/admin/securite/totp','expires_at'=>time()+600,'reason'=>'rotation','fingerprint'=>$setup['fingerprint']]);
            Response::redirect('/administration/totp/configurer');
        } catch (Throwable $error) { $this->failure($error, 'settings'); }
    }

    public function regenerate(): void
    {
        try {
            $input = $this->validatedPost(['code']);
            $identity = $this->access->currentAdminIdentity();
            if (!$this->settingsProofOrRedirect($identity)) return;
            $id = $this->access->requireRecentAdminReauthentication();
            $identity = $this->access->currentAdminIdentity();
            $codes = $this->totp?->regenerateRecoveryCodes($id, $this->scalar($input['code'] ?? ''), (string) ($_SERVER['REMOTE_ADDR'] ?? ''), $id, (string) $identity['role']);
            if (!is_array($codes)) throw new DomainException('La double authentification est temporairement indisponible.', 503);
            Session::set('_admin_totp_recovery_codes', $codes);
            Session::set('_admin_totp_recovery_user', $id);
            Session::set('_admin_totp_setup', ['user_id'=>$id,'return_to'=>'/admin/securite/totp','expires_at'=>time()+600]);
            $this->renderCodes($codes);
        } catch (Throwable $error) { $this->failure($error, 'settings'); }
    }

    public function resetTarget(): void
    {
        $identityForAudit = null;
        $targetId = null;
        $verificationAttempted = false;
        try {
            $input = $this->validatedPost(['id_utilisateur','code']);
            $target = filter_var($input['id_utilisateur'] ?? null, FILTER_VALIDATE_INT);
            $targetId = $target === false || $target < 1 ? null : (int) $target;
            $identityForAudit = $this->access->currentAdminIdentity();
            if ($targetId === null) throw new DomainException('Compte administrateur invalide. La réinitialisation n’a pas été exécutée.', 422);
            try {
                $actor = $this->access->requireSuperAdmin(true);
            } catch (Throwable $error) {
                $this->totp?->recordResetOutcome($identityForAudit, $targetId, $error instanceof DomainException && $error->getCode() === 403 ? 'refused_permission' : 'refused_reauthentication');
                throw $error;
            }
            $identity = $this->access->currentAdminIdentity();
            $verificationAttempted = true;
            $this->totp?->verifyAndConsume($actor, $this->scalar($input['code'] ?? ''), (string) ($_SERVER['REMOTE_ADDR'] ?? ''), $actor, (string) $identity['role']);
            $this->totp?->resetTarget((int) $target, $actor, (string) $identity['role']);
            Session::set('_admin_accounts_flash','Double authentification réinitialisée. Le compte devra la configurer à sa prochaine authentification Admin.');
            Session::set('_admin_accounts_flash_type','success');
            Response::redirect('/admin/administrateurs');
        } catch (Throwable $error) {
            $status = $error instanceof DomainException ? $error->getCode() : 503;
            if ($identityForAudit === null) $identityForAudit = $this->access->currentIdentityForAudit();
            if ($status === 419) {
                try { $this->totp?->recordResetOutcome($identityForAudit, $targetId, 'refused_csrf'); } catch (Throwable) {}
            } elseif ($status === 405) {
                try { $this->totp?->recordResetOutcome($identityForAudit, $targetId, 'refused_method'); } catch (Throwable) {}
            } elseif ($status === 428 && $identityForAudit !== null) {
                try { $this->totp?->recordResetOutcome($identityForAudit, $targetId, 'refused_reauthentication'); } catch (Throwable) {}
            } elseif (!$verificationAttempted && $status === 422) {
                try { $this->totp?->recordResetOutcome($identityForAudit, $targetId, 'failed_target'); } catch (Throwable) {}
            } elseif ($verificationAttempted && !($error instanceof DomainException && $error->getCode() === 422)) {
                try { $this->totp?->recordResetOutcome($identityForAudit, $targetId, 'failed_operation'); } catch (Throwable) {}
            }

            $message = $error instanceof DomainException ? $error->getMessage() : 'La double authentification est temporairement indisponible.';
            if ($status === 428) {
                Session::set('_admin_accounts_flash', 'Votre confirmation administrative récente est nécessaire. Aucune action n’a été effectuée. Reconfirmez votre mot de passe, puis relancez la réinitialisation depuis Administrateurs.');
                Session::set('_admin_accounts_flash_type', 'warning');
                Response::redirect('/administration/acces?' . http_build_query(['return'=>'/admin/administrateurs','recent'=>'1']));
                return;
            }
            if ($verificationAttempted && $status === 422) {
                $message = 'Code invalide, expiré ou déjà utilisé. Vérifiez l’heure de votre appareil ou utilisez un autre code de récupération. La réinitialisation n’a pas été exécutée.';
            } else {
                $message .= ' La réinitialisation n’a pas été exécutée.';
            }
            Session::set('_admin_accounts_flash', $message);
            Session::set('_admin_accounts_flash_type', 'error');
            Response::redirect('/admin/administrateurs');
        }
    }

    private function renderCodes(array $codes): void
    {
        header('Cache-Control: no-store');
        $this->renderPage('admin/totp-recovery-codes', ['title'=>'Conservez vos codes de récupération | Tout y est','adminPage'=>'security','codes'=>$codes,'csrfToken'=>CsrfMiddleware::token(),'formError'=>null,'pageScripts'=>['/assets/js/admin-totp-recovery.js']]);
    }

    private function validatedPost(array $allowed): array
    {
        if (!$this->request->isPost()) { header('Allow: POST'); throw new DomainException('Méthode non autorisée.',405); }
        $input = $this->request->postParameters();
        if (array_diff(array_keys($input), array_merge(['_token'], $allowed))) throw new DomainException('Formulaire invalide.',422);
        if (!CsrfMiddleware::isValid($input['_token'] ?? null)) throw new DomainException('Votre session a expiré. Rechargez la page puis réessayez.',419);
        return $input;
    }

    private function scalar(mixed $value): string { return is_string($value) ? trim($value) : ''; }

    private function settingsProofOrRedirect(array $identity): bool
    {
        $state = $this->totp?->status((int) $identity['id']);
        if (is_array($state) && !empty($state['enabled'])
            && $this->access->hasRecentTotpSettingsProof($identity, (int) $state['version'])) return true;
        Session::set('_admin_totp_settings_notice', 'La vérification des réglages a expiré. Aucune action n’a été exécutée; confirmez de nouveau votre code pour poursuivre.');
        Response::redirect('/admin/securite/totp');
        return false;
    }

    private function renderPage(string $view, array $data): void
    {
        header('Cache-Control: no-store');
        $this->render($view, $data + ['activePage'=>'account','metaDescription'=>'Protection de l’administration Tout y est.','pageStyles'=>['/assets/css/admin-totp.css'],'pageScripts'=>[]], 'main');
    }

    private function failure(Throwable $error, string $view): void
    {
        $status = $error instanceof DomainException && in_array($error->getCode(),[401,403,405,409,410,419,422,428,429],true) ? $error->getCode() : 503;
        if ($status === 428 && $view === 'settings') {
            Response::redirect('/administration/acces?' . http_build_query(['return'=>'/admin/securite/totp','recent'=>'1']));
        }
        http_response_code($status);
        if ($status === 429) header('Retry-After: 30');
        $data = ['title'=>'Sécurité administrative | Tout y est','adminPage'=>'security','csrfToken'=>CsrfMiddleware::token(),'formError'=>$error instanceof DomainException ? $error->getMessage() : 'La double authentification est temporairement indisponible.'];
        try {
            if ($view === 'setup') {
                $identity = $this->access->currentAdminIdentity();
                $pending = $this->totp?->pendingSetup($identity['id']);
                $state = Session::get('_admin_totp_setup');
                $fingerprint = is_array($state) && is_string($state['fingerprint'] ?? null) ? $state['fingerprint'] : '';
                if ($pending !== null && ($fingerprint === '' || hash_equals((string) $pending['fingerprint'], $fingerprint))) {
                    $data['setup'] = $pending;
                    $data['pageScripts'] = ['/assets/js/admin-totp-setup.js'];
                }
                $recoveryCodes = Session::get('_admin_totp_recovery_codes');
                $data['canRestartSetup'] = is_array($state)
                    && (int) ($state['user_id'] ?? 0) === $identity['id']
                    && (int) ($state['expires_at'] ?? 0) >= time()
                    && (!is_array($recoveryCodes) || $recoveryCodes === []);
            } elseif ($view === 'settings') {
                $identity = $this->access->currentAdminIdentity();
                $factor = $this->totp?->status($identity['id']);
                $authorized = is_array($factor) && !empty($factor['enabled'])
                    && $this->access->hasRecentTotpSettingsProof($identity, (int) $factor['version']);
                $data['settingsAuthorized'] = $authorized;
                $data['state'] = $authorized ? $factor : null;
            }
            $this->renderPage($view === 'challenge' ? 'admin/totp-challenge' : ($view === 'settings' ? 'admin/totp-settings' : 'admin/totp-setup'), $data);
        } catch (Throwable) { echo htmlspecialchars($data['formError'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }
    }
}
