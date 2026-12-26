<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "Cette commande est réservée à PHP CLI.\n");
    exit(2);
}

if (($argv[1] ?? '') === '--help') {
    fwrite(STDOUT, "Usage : php bin/expire-order-reservations.php [limite]\nLimite facultative : entier de 1 à 1000 (défaut : 100).\n");
    exit(0);
}

$rawLimit = $argv[1] ?? '100';
if (!is_string($rawLimit) || !preg_match('/^[0-9]{1,4}$/D', $rawLimit) || (int) $rawLimit < 1 || (int) $rawLimit > 1000) {
    fwrite(STDERR, "Limite invalide : indiquez un entier entre 1 et 1000.\n");
    exit(2);
}

$root = dirname(__DIR__);
spl_autoload_register(static function (string $class) use ($root): void {
    if (!str_starts_with($class, 'App\\')) return;
    $parts = explode('\\', substr($class, 4));
    $parts[0] = strtolower($parts[0]);
    $file = $root . '/App/' . implode('/', $parts) . '.php';
    if (is_file($file)) require_once $file;
});

try {
    $config = require $root . '/Config/database.php';
    $database = new PDO(
        'mysql:host=' . $config['host'] . ';port=' . $config['port'] . ';dbname=' . $config['database'] . ';charset=' . $config['charset'],
        $config['username'],
        $config['password'],
        $config['options'],
    );
    $money = new App\Services\MoneyService(new App\Models\Setting($database));
    $users = new App\Models\User($database);
    $cart = new App\Models\Cart($database);
    $zones = new App\Models\DeliveryZone($database);
    $addresses = new App\Models\UserAddress($database);
    $products = new App\Services\ProductService(new App\Models\Product($database), $money);
    $checkout = new App\Services\CheckoutService(
        new App\Services\CartService($products, $cart, $money),
        new App\Services\AuthService($users),
        $users,
        $addresses,
        $zones,
        $money,
    );
    $orders = new App\Services\OrderService(
        $database,
        $users,
        $cart,
        new App\Models\ProductVariant($database),
        $zones,
        $addresses,
        new App\Models\Order($database),
        new App\Models\OrderItem($database),
        new App\Models\Delivery($database),
        $checkout,
        $money,
    );
    $expired = $orders->expireReservations((int) $rawLimit);
    fwrite(STDOUT, "Réservations expirées traitées : {$expired}.\n");
} catch (Throwable $error) {
    fwrite(STDERR, 'Échec du traitement des réservations (' . get_class($error) . ").\n");
    exit(1);
}
