<?php

declare(strict_types=1);

namespace App\Controllers;

/** Affiche les erreurs HTTP sans charger les composants fonctionnels du site. */
final class ErrorController
{
    public function notFound(): void
    {
        self::renderStandalone(404);
    }

    /** Les refus d'accès Admin partagent la même page statique et accessible. */
    public static function renderStandalone(int $status): void
    {
        $status = in_array($status, [403, 404, 405, 500, 503], true) ? $status : 500;
        [$errorTitle, $errorMessage, $errorSecondaryAction] = match ($status) {
            403 => [
                'Accès réservé',
                'Cette page est réservée aux personnes autorisées. Vous pouvez revenir à la boutique ou à votre compte.',
                ['label' => 'Mon compte', 'href' => '/compte'],
            ],
            404 => [
                'Page introuvable',
                'La page demandée n’est pas disponible. Son adresse a peut-être changé.',
                null,
            ],
            405 => [
                'Action non disponible',
                'Cette action ne peut pas être effectuée depuis cette page. Revenez à la boutique pour continuer.',
                null,
            ],
            503 => [
                'Service momentanément indisponible',
                'Nous rencontrons un contretemps. Le service devrait être de nouveau disponible bientôt.',
                null,
            ],
            default => [
                'Une erreur est survenue',
                'Nous n’avons pas pu terminer cette demande. Réessayez dans quelques instants.',
                null,
            ],
        };

        http_response_code($status);
        header('Content-Type: text/html; charset=UTF-8');
        header('Cache-Control: no-store');

        if ($status === 404) {
            require dirname(__DIR__) . '/views/errors/404.php';
            return;
        }
        if ($status === 500) {
            require dirname(__DIR__) . '/views/errors/500.php';
            return;
        }

        require dirname(__DIR__) . '/views/errors/error-page.php';
    }
}
