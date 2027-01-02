<?php
declare(strict_types=1);
namespace App\Services;

use App\Core\Session;
use App\Models\User;
use DomainException;

/** Le rôle en session ne fait jamais autorité ; les droits sont relus en BDD. */
final class AdminAccessService
{
    public const AUTHORIZATION_SESSION_KEY = '_admin_authorization';
    public const AUTHORIZATION_IDLE_SECONDS = 900;
    public const SENSITIVE_REAUTH_SECONDS = 300;
    public const TOTP_SETTINGS_PROOF_KEY = '_admin_totp_settings_authorization';
    public const TOTP_SETTINGS_PROOF_SECONDS = 300;

    public function __construct(private readonly ?User $users, private readonly ?AdminTotpService $totp = null) {}

    /** Centralise les rÃ´les d'administration; le futur Super Admin pourra Ãªtre ajoutÃ© ici. */
    public static function isAdministrativeRole(string $role): bool
    {
        return in_array(strtolower($role), ['admin', 'super_admin'], true);
    }

    public static function isSuperAdminRole(string $role): bool
    {
        return strtolower($role) === 'super_admin';
    }

    /** Identifiant fourni par le contrôleur serveur, jamais par les champs du formulaire. */
    public function accessForUser(int $id, bool $lock = false): array
    {
        if ($id < 1) return ['error'=>'Connectez-vous avec un compte administrateur.', 'status'=>401];
        if (!$this->users) return ['error'=>'Administration indisponible.', 'status'=>503];
        $user = $this->users->findAccessState($id, $lock);
        if (!$user || !self::isAdministrativeRole((string) $user['role']) || !in_array(strtolower((string) $user['statut']), ['actif','active'], true) || $user['admin_access_suspended_at'] !== null) {
            return ['error'=>'Accès réservé aux administrateurs autorisés.', 'status'=>403];
        }
        return ['success'=>true];
    }

    public function requireCurrentAdmin(bool $lock = false): int
    {
        $identity = $this->currentAdminIdentity($lock);
        $authorization = Session::get(self::AUTHORIZATION_SESSION_KEY);
        $now = time();
        $lastActivity = is_array($authorization) ? (int) ($authorization['last_activity'] ?? 0) : 0;
        $isCurrent = is_array($authorization)
            && (int) ($authorization['user_id'] ?? 0) === $identity['id']
            && (int) ($authorization['session_version'] ?? 0) === $identity['session_version']
            && (int) ($authorization['admin_access_version'] ?? 0) === $identity['admin_access_version']
            && $lastActivity > 0
            && $lastActivity <= $now
            && ($now - $lastActivity) < self::AUTHORIZATION_IDLE_SECONDS;
        if (!$isCurrent) {
            Session::remove(self::AUTHORIZATION_SESSION_KEY);
            Session::remove(self::TOTP_SETTINGS_PROOF_KEY);
            throw new DomainException('Une confirmation du mot de passe est nécessaire pour accéder à l’administration.', 428);
        }

        if ($this->totp !== null) {
            $factor = $this->totp->status($identity['id']);
            $factorVersion = (int) ($authorization['factor_version'] ?? 0);
            $factorVerifiedAt = (int) ($authorization['totp_verified_at'] ?? 0);
            if (!$factor['enabled'] || $factorVersion !== $factor['version'] || $factorVerifiedAt < 1 || $factorVerifiedAt > $now) {
                Session::remove(self::AUTHORIZATION_SESSION_KEY);
                Session::remove(self::TOTP_SETTINGS_PROOF_KEY);
                throw new DomainException($factor['enabled'] ? 'Confirmez votre code de double authentification.' : 'Configurez la double authentification avant d’accéder à l’administration.', 428);
            }
        }

        // L'expiration est glissante : toute activité sur une route Admin la renouvelle.
        Session::set(self::AUTHORIZATION_SESSION_KEY, [
            'user_id' => $identity['id'],
            'session_version' => $identity['session_version'],
            'admin_access_version' => $identity['admin_access_version'],
            'last_activity' => $now,
            'reauthenticated_at' => is_array($authorization) ? (int)($authorization['reauthenticated_at'] ?? 0) : 0,
            'factor_version' => is_array($authorization) ? (int)($authorization['factor_version'] ?? 0) : 0,
            'totp_verified_at' => is_array($authorization) ? (int)($authorization['totp_verified_at'] ?? 0) : 0,
        ]);
        return $identity['id'];
    }

    /** Lit l'identité et les droits administratifs courants sans exiger une réauthentification récente. */
    public function currentAdminIdentity(bool $lock = false): array
    {
        $sessionUser = Session::get('user');
        $id = is_array($sessionUser) ? (int) ($sessionUser['id'] ?? 0) : 0;
        if ($id < 1) throw new DomainException('Connectez-vous avant d’accéder à l’administration.', 401);
        if (!$this->users) throw new DomainException('Administration indisponible.', 503);

        $state = $this->users->findSessionState($id, $lock);
        if (!$state || !self::isAdministrativeRole((string) ($state['role'] ?? ''))
            || !in_array(strtolower((string) ($state['statut'] ?? '')), ['actif', 'active'], true)
            || ($state['admin_access_suspended_at'] ?? null) !== null) {
            throw new DomainException('Accès réservé aux administrateurs autorisés.', 403);
        }
        $sessionVersion = filter_var($sessionUser['authSessionVersion'] ?? null, FILTER_VALIDATE_INT);
        if ($sessionVersion === false || (int) $sessionVersion !== (int) $state['auth_session_version']
            || !is_string($sessionUser['role'] ?? null)
            || !hash_equals((string) $state['role'], (string) $sessionUser['role'])) {
            Session::remove(self::AUTHORIZATION_SESSION_KEY);
            throw new DomainException('La session a expiré. Reconnectez-vous.', 401);
        }

        return [
            'id' => $id,
            'email' => is_string($sessionUser['email'] ?? null) ? strtolower(trim($sessionUser['email'])) : '',
            'role' => (string) $state['role'],
            'session_version' => (int) $state['auth_session_version'],
            'admin_access_version' => (int) $state['admin_access_version'],
        ];
    }

    /** Return a verified author for auditing an authorization denial, including a suspended Admin. */
    public function currentIdentityForAudit(): ?array
    {
        $sessionUser = Session::get('user');
        if (!is_array($sessionUser)) return null;
        $id = filter_var($sessionUser['id'] ?? null, FILTER_VALIDATE_INT);
        $version = filter_var($sessionUser['authSessionVersion'] ?? null, FILTER_VALIDATE_INT);
        if ($id === false || $id < 1 || $version === false || !is_string($sessionUser['role'] ?? null)) return null;

        try {
            $state = $this->users?->findSessionState((int) $id);
        } catch (\Throwable) {
            return null;
        }
        if (!is_array($state)
            || !self::isAdministrativeRole((string) ($state['role'] ?? ''))
            || !in_array(strtolower((string) ($state['statut'] ?? '')), ['actif', 'active'], true)
            || (int) ($state['auth_session_version'] ?? 0) !== (int) $version
            || !hash_equals((string) $state['role'], $sessionUser['role'])) {
            return null;
        }

        return ['id'=>(int) $id, 'role'=>(string) $state['role']];
    }

    /** Accorde l'autorisation seulement si l'identité/version revérifiées correspondent au mot de passe vérifié. */
    public function authorizeCurrentAdmin(int $expectedUserId, int $expectedVersion): void
    {
        $identity = $this->currentAdminIdentity();
        if ($identity['id'] !== $expectedUserId || $identity['session_version'] !== $expectedVersion) {
            throw new DomainException('La session a changé. Recommencez la confirmation.', 409);
        }
        $factorVersion = 0;
        $factorVerifiedAt = 0;
        if ($this->totp !== null) {
            $factor = $this->totp->status($identity['id']);
            $proof = Session::get('_admin_totp_proof');
            if (!$factor['enabled'] || !is_array($proof)
                || (int) ($proof['user_id'] ?? 0) !== $identity['id']
                || (int) ($proof['factor_version'] ?? 0) !== $factor['version']
                || (int) ($proof['expires_at'] ?? 0) <= time()) {
                throw new DomainException('Un code de double authentification valide est nécessaire.', 428);
            }
            $factorVersion = $factor['version'];
            $factorVerifiedAt = (int) $proof['verified_at'];
            Session::remove('_admin_totp_proof');
        }
        Session::set(self::AUTHORIZATION_SESSION_KEY, [
            'user_id' => $identity['id'],
            'session_version' => $identity['session_version'],
            'admin_access_version' => $identity['admin_access_version'],
            'last_activity' => time(),
            'reauthenticated_at' => time(),
            'factor_version' => $factorVersion,
            'totp_verified_at' => $factorVerifiedAt,
        ]);
        Session::remove(self::TOTP_SETTINGS_PROOF_KEY);
    }

    /** Short-lived, server-session proof issued only after a consumed TOTP/recovery code. */
    public function markTotpProof(int $userId): void
    {
        if ($this->totp === null) return;
        $factor = $this->totp->status($userId);
        if (!$factor['enabled']) throw new DomainException('La double authentification n’est pas activée.', 428);
        Session::set('_admin_totp_proof', ['user_id' => $userId, 'factor_version' => $factor['version'], 'verified_at' => time(), 'expires_at' => time() + 60]);
    }

    /** A settings step-up is separate from the five-minute proof for sensitive operations. */
    public function markTotpSettingsProof(array $identity, int $factorVersion, ?int $now = null): void
    {
        $now ??= time();
        Session::set(self::TOTP_SETTINGS_PROOF_KEY, [
            'user_id' => (int) $identity['id'],
            'session_version' => (int) $identity['session_version'],
            'admin_access_version' => (int) $identity['admin_access_version'],
            'factor_version' => $factorVersion,
            'verified_at' => $now,
            'expires_at' => $now + self::TOTP_SETTINGS_PROOF_SECONDS,
        ]);
    }

    /** Rejects stale proofs after account/session/factor changes and never extends the five-minute window. */
    public function hasRecentTotpSettingsProof(array $identity, int $factorVersion, ?int $now = null): bool
    {
        $now ??= time();
        $proof = Session::get(self::TOTP_SETTINGS_PROOF_KEY);
        $verifiedAt = is_array($proof) ? (int) ($proof['verified_at'] ?? 0) : 0;
        $expiresAt = is_array($proof) ? (int) ($proof['expires_at'] ?? 0) : 0;
        $valid = is_array($proof)
            && (int) ($proof['user_id'] ?? 0) === (int) $identity['id']
            && (int) ($proof['session_version'] ?? 0) === (int) $identity['session_version']
            && (int) ($proof['admin_access_version'] ?? 0) === (int) $identity['admin_access_version']
            && (int) ($proof['factor_version'] ?? 0) === $factorVersion
            && $verifiedAt > 0 && $verifiedAt <= $now
            && $expiresAt > $now && $expiresAt <= $verifiedAt + self::TOTP_SETTINGS_PROOF_SECONDS;
        if (!$valid) Session::remove(self::TOTP_SETTINGS_PROOF_KEY);
        return $valid;
    }

    /** Les opérations sensibles exigent une confirmation récente du mot de passe, en plus du rôle revérifié en BDD. */
    public function requireSuperAdmin(bool $recentReauthentication = false, bool $lock = false): int
    {
        $id = $this->requireCurrentAdmin($lock);
        $identity = $this->currentAdminIdentity($lock);
        if (!self::isSuperAdminRole($identity['role'])) {
            throw new DomainException('Cette action est réservée au Super Admin.', 403);
        }
        if ($recentReauthentication) {
            $authorization = Session::get(self::AUTHORIZATION_SESSION_KEY);
            $verifiedAt = is_array($authorization) ? (int)($authorization['reauthenticated_at'] ?? 0) : 0;
            $now = time();
            if ($verifiedAt < 1 || $verifiedAt > $now || ($now - $verifiedAt) >= self::SENSITIVE_REAUTH_SECONDS) {
                throw new DomainException('Confirmez à nouveau votre mot de passe pour cette opération sensible.', 428);
            }
        }
        return $id;
    }

    public function requireRecentAdminReauthentication(): int
    {
        $id = $this->requireCurrentAdmin();
        $authorization = Session::get(self::AUTHORIZATION_SESSION_KEY);
        $verifiedAt = is_array($authorization) ? (int) ($authorization['reauthenticated_at'] ?? 0) : 0;
        $now = time();
        if ($verifiedAt < 1 || $verifiedAt > $now || ($now - $verifiedAt) >= self::SENSITIVE_REAUTH_SECONDS) {
            throw new DomainException('Confirmez à nouveau votre mot de passe et votre code de double authentification.', 428);
        }
        return $id;
    }

    /** Retire le privilège de navigation Admin sans toucher à la session client. */
    public function revokeCurrentAdminAuthorization(): void
    {
        Session::remove(self::AUTHORIZATION_SESSION_KEY);
        Session::remove(self::TOTP_SETTINGS_PROOF_KEY);
    }
}
