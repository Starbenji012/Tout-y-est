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

    public function __construct(private readonly ?User $users) {}

    /** Centralise les rÃ´les d'administration; le futur Super Admin pourra Ãªtre ajoutÃ© ici. */
    public static function isAdministrativeRole(string $role): bool
    {
        return in_array(strtolower($role), ['admin'], true);
    }

    /** Identifiant fourni par le contrôleur serveur, jamais par les champs du formulaire. */
    public function accessForUser(int $id, bool $lock = false): array
    {
        if ($id < 1) return ['error'=>'Connectez-vous avec un compte administrateur.', 'status'=>401];
        if (!$this->users) return ['error'=>'Administration indisponible.', 'status'=>503];
        $user = $this->users->findAccessState($id, $lock);
        if (!$user || !self::isAdministrativeRole((string) $user['role']) || !in_array(strtolower((string) $user['statut']), ['actif','active'], true)) {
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
            && $lastActivity > 0
            && $lastActivity <= $now
            && ($now - $lastActivity) < self::AUTHORIZATION_IDLE_SECONDS;
        if (!$isCurrent) {
            Session::remove(self::AUTHORIZATION_SESSION_KEY);
            throw new DomainException('Une confirmation du mot de passe est nécessaire pour accéder à l’administration.', 428);
        }

        // L'expiration est glissante : toute activité sur une route Admin la renouvelle.
        Session::set(self::AUTHORIZATION_SESSION_KEY, [
            'user_id' => $identity['id'],
            'session_version' => $identity['session_version'],
            'last_activity' => $now,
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
            || !in_array(strtolower((string) ($state['statut'] ?? '')), ['actif', 'active'], true)) {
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
        ];
    }

    /** Accorde l'autorisation seulement si l'identité/version revérifiées correspondent au mot de passe vérifié. */
    public function authorizeCurrentAdmin(int $expectedUserId, int $expectedVersion): void
    {
        $identity = $this->currentAdminIdentity();
        if ($identity['id'] !== $expectedUserId || $identity['session_version'] !== $expectedVersion) {
            throw new DomainException('La session a changé. Recommencez la confirmation.', 409);
        }
        Session::set(self::AUTHORIZATION_SESSION_KEY, [
            'user_id' => $identity['id'],
            'session_version' => $identity['session_version'],
            'last_activity' => time(),
        ]);
    }

    /** Retire le privilège de navigation Admin sans toucher à la session client. */
    public function revokeCurrentAdminAuthorization(): void
    {
        Session::remove(self::AUTHORIZATION_SESSION_KEY);
    }
}
