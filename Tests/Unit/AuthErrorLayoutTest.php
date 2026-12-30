<?php
declare(strict_types=1);

$root = dirname(__DIR__, 2);
spl_autoload_register(static function (string $class) use ($root): void {
    if (!str_starts_with($class, 'App\\')) {
        return;
    }
    $parts = explode('\\', substr($class, 4));
    $parts[0] = strtolower($parts[0]);
    $file = $root . '/App/' . implode('/', $parts) . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});

final class AuthErrorLayoutTestController extends App\Core\Controller
{
    public function page(string $view, array $data): void
    {
        $this->render($view, $data, 'auth');
    }
}

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};

App\Core\Session::start();
$renderer = new AuthErrorLayoutTestController();
$token = App\Middleware\CsrfMiddleware::token();

$pages = [
    ['auth/index', ['title' => 'Connexion', 'csrfToken' => $token, 'authErrors' => [], 'fieldErrors' => [], 'oldInput' => []], '/connexion', 'data-auth-panel="login"'],
    ['auth/password-reset-request', ['title' => 'Mot de passe oublié', 'csrfToken' => $token], '/mot-de-passe-oublie', 'name="email"'],
    ['auth/password-reset-form', ['title' => 'Nouveau mot de passe', 'csrfToken' => $token, 'token' => 'test-token', 'resetStatus' => 'valid'], '/reinitialiser-mot-de-passe/appliquer', 'name="password_confirmation"'],
    ['auth/email-verification', ['title' => 'Vérification', 'verificationStatus' => 'verified'], '/connexion', 'Adresse e-mail vérifiée'],
];

foreach ($pages as [$view, $data, $expectedAction, $expectedContent]) {
    ob_start();
    $renderer->page($view, $data);
    $html = (string) ob_get_clean();
    $assert(str_contains($html, 'class="auth-page"'), $view . ': cadre Auth conservé');
    $assert(str_contains($html, 'class="site-header"') && str_contains($html, 'class="site-footer"'), $view . ': navigation publique commune');
    $assert(str_contains($html, '/assets/images/logo/nouveau_logo.jpeg'), $view . ': logo officiel');
    $assert(str_contains($html, $expectedContent), $view . ': contenu conservé');
    $assert(str_contains($html, $expectedAction), $view . ': action conservée');
    $assert(str_contains($html, 'href="/boutique"'), $view . ': retour vers la boutique conservé');
}

ob_start();
$renderer->page('auth/index', ['csrfToken' => $token, 'authErrors' => [], 'fieldErrors' => [], 'oldInput' => []]);
$loginHtml = (string) ob_get_clean();
$assert(substr_count($loginHtml, 'data-auth-form') === 2 && substr_count($loginHtml, 'method="post"') === 2, 'Connexion et inscription restent utilisables en formulaires POST sans JavaScript');
$assert(substr_count($loginHtml, 'name="_token" value="' . htmlspecialchars($token, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"') === 2, 'CSRF présent sur les deux formulaires Auth');

ob_start();
$renderer->page('auth/password-reset-request', ['csrfToken' => $token]);
$requestHtml = (string) ob_get_clean();
$assert(str_contains($requestHtml, 'method="post"'), 'Demande de réinitialisation utilisable sans JavaScript');
$assert(str_contains($requestHtml, 'name="_token" value="' . htmlspecialchars($token, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"'), 'Jeton CSRF conservé au formulaire de demande');

$authCss = file_get_contents($root . '/Public/assets/css/auth.css');
$errorCss = file_get_contents($root . '/Public/assets/css/errors.css');
$assert(is_string($authCss) && str_contains($authCss, '@media (max-width: 48rem)') && str_contains($authCss, 'width: min(100% - 1.25rem, 40rem)'), 'Shell Auth adapté aux écrans mobiles');
$assert(is_string($errorCss) && str_contains($errorCss, '@media (max-width: 36rem)') && str_contains($errorCss, 'flex-direction: column'), 'Actions des erreurs réorganisées sur mobile');

foreach ([403, 404, 500, 503] as $status) {
    ob_start();
    App\Controllers\ErrorController::renderStandalone($status);
    $html = (string) ob_get_clean();
    $assert(http_response_code() === $status, 'Statut HTTP ' . $status . ' conservé');
    $assert(str_contains($html, 'nouveau_logo.jpeg') && str_contains($html, 'Retour à la boutique'), 'Page d’erreur autonome et utile');
    $assert(!preg_match('/SQLSTATE|Stack trace|Fatal error|C:\\\\|\\.env|password=|DB_PASSWORD/i', $html), 'Aucun détail technique dans la réponse ' . $status);
}

$outageView = file_get_contents($root . '/App/views/errors/service-unavailable.php');
$outageLayout = file_get_contents($root . '/App/views/errors/error-page.php');
$entry = file_get_contents($root . '/Public/index.php');
$assert(is_string($outageView) && is_string($outageLayout) && !str_contains($outageView, 'Session::') && !str_contains($outageLayout, 'Session::') && !str_contains($outageLayout, 'Database::'), '503 statique, sans session ni accès DB');
$assert(strpos($entry, 'Session::start();') > strpos($entry, 'catch (PDOException $exception)'), 'Session démarrée après le test de connexion DB');

App\Core\Session::destroy();
echo "AUTH_ERROR_LAYOUT_OK (écrans Auth, CSRF, statuts HTTP et 503 autonome).\n";
