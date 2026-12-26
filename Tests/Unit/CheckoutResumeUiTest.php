<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/App/Core/Session.php';
require_once dirname(__DIR__, 2) . '/App/services/CheckoutContext.php';

$_SESSION = [];
App\Core\Session::start();
$userId = 701;
$activeId = App\Services\CheckoutContext::create(0,
    ['productId' => 12, 'variantId' => 34, 'quantity' => 2],
    ['productName' => 'Sac de test', 'options' => [['name' => 'Couleur', 'value' => 'Noir']], 'quantity' => 2]);
App\Services\CheckoutContext::get($activeId, $userId, true);
$completedId = App\Services\CheckoutContext::create($userId, ['productId' => 12, 'variantId' => 35, 'quantity' => 1]);
App\Services\CheckoutContext::complete($completedId, $userId);
$foreignId = App\Services\CheckoutContext::create($userId + 1, ['productId' => 12, 'variantId' => 36, 'quantity' => 1]);
$expiredId = App\Services\CheckoutContext::create($userId, ['productId' => 12, 'variantId' => 37, 'quantity' => 1]);
$contexts = App\Core\Session::get('_checkout_contexts');
$contexts[$expiredId]['expires'] = time() - 1;
$invalidId = bin2hex(random_bytes(24));
$contexts[$invalidId] = ['userId' => $userId, 'expires' => time() + 60, 'origin' => 'buy_now',
    'selection' => ['variantId' => 38], 'key' => 'invalid', 'draft' => null, 'quotes' => []];
App\Core\Session::set('_checkout_contexts', $contexts);

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$resumableIds = array_keys(App\Services\CheckoutContext::resumable($userId));
$assert($resumableIds === [$activeId], 'Seul le parcours actif appartenant au compte reste reprenable.');
App\Core\Session::set('user', ['id' => $userId]);
ob_start();
require dirname(__DIR__, 2) . '/App/views/components/checkout-resume.php';
$html = (string) ob_get_clean();
$assert(str_contains($html, 'Sac de test') && str_contains($html, 'Couleur : Noir') && str_contains($html, 'Quantité : 2'), 'Produit, option et quantité visibles.');
$assert(str_contains($html, 'Reprendre cet achat') && !str_contains($html, 'variante 34'), 'Action lisible sans identifiant technique.');
echo "CHECKOUT_RESUME_UI_OK\n";
if (session_status() === PHP_SESSION_ACTIVE) session_destroy();
