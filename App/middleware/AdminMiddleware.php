<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Services\AdminAccessService;
use DomainException;
use Throwable;

/** Relit rôle et statut en base; la copie du rôle en session ne fait pas autorité. */
final class AdminMiddleware
{
    public function __construct(private readonly ?AdminAccessService $access)
    {
    }

    public function handle(callable $next): void
    {
        if ($this->access === null) {
            http_response_code(503);
            echo 'Administration temporairement indisponible.';
            return;
        }
        try {
            $this->access->requireCurrentAdmin();
        } catch (DomainException $error) {
            $status = in_array($error->getCode(), [401, 403, 428], true) ? $error->getCode() : 503;
            http_response_code($status);
            if ($status === 428) {
                echo 'Confirmez votre mot de passe pour acceder a l administration.';
                return;
            }
            echo $status === 503 ? 'Administration temporairement indisponible.' : 'Accès interdit.';
            return;
        } catch (Throwable) {
            http_response_code(503);
            echo 'Administration temporairement indisponible.';
            return;
        }
        $next();
    }
}
