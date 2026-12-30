<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Session;
use App\Middleware\CsrfMiddleware;
use App\Models\User;
use Throwable;

/** Compare la version de session mémorisée avec le marqueur autoritatif en base. */
final class AuthSessionService
{
    public function __construct(private readonly User $users)
    {
    }

    /** Invalide au prochain HTTP toutes les sessions antérieures à une rotation serveur. */
    public function enforceCurrent(): void
    {
        $sessionUser = Session::get('user');
        if (!is_array($sessionUser)) return;
        $userId = (int) ($sessionUser['id'] ?? 0);
        try {
            $state = $userId > 0 ? $this->users->findSessionState($userId) : null;
        } catch (Throwable) {
            $state = null;
        }
        $versionMatches = is_array($state)
            && isset($sessionUser['authSessionVersion'])
            && (int) $sessionUser['authSessionVersion'] === (int) $state['auth_session_version'];
        $accountActive = is_array($state) && in_array(strtolower((string) $state['statut']), ['actif', 'active'], true);
        $roleMatches = is_array($state)
            && is_string($sessionUser['role'] ?? null)
            && hash_equals((string) $state['role'], (string) $sessionUser['role']);
        if ($versionMatches && $accountActive && $roleMatches) return;

        // Aucune ancienne session PHP n'a besoin d'être parcourue ou supprimée sur le disque.
        Session::remove('user');
        Session::remove(AdminAccessService::AUTHORIZATION_SESSION_KEY);
        Session::regenerate();
        CsrfMiddleware::refresh();
    }
}
