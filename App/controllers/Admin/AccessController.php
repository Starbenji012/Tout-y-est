<?php
declare(strict_types=1);
namespace App\Controllers\Admin;
use App\Controllers\ErrorController;
use App\Core\Response;
use App\Services\{AdminAccessService,AdminNavigation};

/** Parcours HTML uniquement : les API gardent leurs réponses JSON existantes. */
final class AccessController
{
    public function guard(AdminAccessService $access,string $uri,bool $api=false): bool
    {
        try {
            $access->requireCurrentAdmin();
            return true;
        } catch (\DomainException $error) {
            $status = in_array($error->getCode(), [401, 403, 428], true) ? $error->getCode() : 503;
            $this->failure($status, $uri, $api);
            return false;
        } catch (\Throwable) {
            $this->failure(503, $uri, $api);
            return false;
        }
    }

    public function failure(int $status,string $uri='',bool $api=false): void
    {
        header('Cache-Control: no-store');
        $returnTo = AdminNavigation::safeReturn(parse_url($uri, PHP_URL_PATH) . (($query = parse_url($uri, PHP_URL_QUERY)) !== null ? '?' . $query : '')) ?? '/admin/commandes';
        if ($status === 428) {
            $reauthenticationUrl = '/administration/acces?' . http_build_query(['return' => $returnTo]);
            if ($api) {
                Response::json([
                    'error' => 'Confirmez votre mot de passe pour reprendre l’administration.',
                    'code' => 'admin_reauthentication_required',
                    'reauthentication_url' => $reauthenticationUrl,
                ], 428);
                return;
            }
            header('Location: ' . $reauthenticationUrl, true, 303);
            return;
        }
        if ($status===401) {
            if ($api) {
                Response::json(['error' => 'Connectez-vous avant de poursuivre.', 'code' => 'authentication_required'], 401);
                return;
            }
            header('Location: /connexion?'.http_build_query(['return'=>$returnTo]),true,303);
            return;
        }
        if ($api && $status === 403) {
            Response::json(['error' => 'Accès réservé aux administrateurs autorisés.', 'code' => 'admin_access_denied'], 403);
            return;
        }
        if ($api) {
            Response::json(['error' => 'Administration temporairement indisponible.', 'code' => 'admin_access_unavailable'], 503);
            return;
        }
        $status=in_array($status,[403,404,405],true)?$status:503;
        ErrorController::renderStandalone($status);
    }
}
