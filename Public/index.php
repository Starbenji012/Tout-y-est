<?php

declare(strict_types=1);

$composerAutoload = dirname(__DIR__) . '/vendor/autoload.php';

if (is_file($composerAutoload)) {
    require_once $composerAutoload;
}

use App\Core\Database;
use App\Core\Request;
use App\Core\Router;
use App\Core\Session;
use App\Controllers\ErrorController;
use App\Controllers\CategoryController;
use App\Models\Cart;
use App\Models\Category;
use App\Models\Favorite;
use App\Models\PasswordResetToken;
use App\Models\User;
use App\Models\Setting;
use App\Services\MoneyService;
use App\Models\UserAddress;
use App\Models\DeliveryZone;
use App\Services\CheckoutService;
use App\Services\AuthService;
use App\Services\CartService;
use App\Services\CategoryService;
use App\Services\FavoriteService;
use App\Services\EmailVerificationService;
use App\Services\LoginThrottleService;
use App\Services\PasswordResetService;
use App\Services\SmtpEmailSender;
use App\Models\Product;
use App\Services\ProductService;

// Une erreur HTTP non interceptée reste neutre pour le visiteur ; le détail est journalisé côté serveur.
set_exception_handler(static function (Throwable $exception): void {
    error_log('Erreur HTTP non interceptée : ' . $exception);
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: text/html; charset=UTF-8');
        header('Cache-Control: no-store');
    }
    require dirname(__DIR__) . '/App/views/errors/500.php';
});

// Laisse le serveur PHP livrer directement les images, feuilles de style et scripts.
if (PHP_SAPI === 'cli-server') {
    $requestedPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
    $requestedFile = __DIR__ . ($requestedPath ?: '/');

    if (is_file($requestedFile)) {
        return false;
    }
}

// Charge les classes actuellement utilisées par l'application.
require_once dirname(__DIR__) . '/App/core/Database.php';
require_once dirname(__DIR__) . '/App/core/Request.php';
require_once dirname(__DIR__) . '/App/core/Router.php';
require_once dirname(__DIR__) . '/App/core/Response.php';
require_once dirname(__DIR__) . '/App/core/Controller.php';
require_once dirname(__DIR__) . '/App/core/Session.php';
require_once dirname(__DIR__) . '/App/middleware/CsrfMiddleware.php';
require_once dirname(__DIR__) . '/App/middleware/AuthMiddleware.php';
require_once dirname(__DIR__) . '/App/middleware/GuestMiddleware.php';
require_once dirname(__DIR__) . '/App/middleware/AdminMiddleware.php';
require_once dirname(__DIR__) . '/App/contracts/EmailSender.php';
require_once dirname(__DIR__) . '/App/contracts/PasswordResetSender.php';
require_once dirname(__DIR__) . '/App/contracts/OrderNotificationEmailSender.php';
require_once dirname(__DIR__) . '/App/contracts/AdminInvitationSender.php';
require_once dirname(__DIR__) . '/App/models/Cart.php';
require_once dirname(__DIR__) . '/App/models/Payment.php';
require_once dirname(__DIR__) . '/App/models/PaymentMethod.php';
require_once dirname(__DIR__) . '/App/services/PaymentService.php';
require_once dirname(__DIR__) . '/App/models/AdminOrderJournal.php';
require_once dirname(__DIR__) . '/App/services/AdminAccessService.php';
require_once dirname(__DIR__) . '/App/services/AdminTotpService.php';
require_once dirname(__DIR__) . '/App/services/AdminActivityLogger.php';
require_once dirname(__DIR__) . '/App/services/AdminInvitationPolicy.php';
require_once dirname(__DIR__) . '/App/services/AdminAccountService.php';
require_once dirname(__DIR__) . '/App/services/AdminActivityService.php';
require_once dirname(__DIR__) . '/App/models/AdminActivityLog.php';
require_once dirname(__DIR__) . '/App/controllers/Admin/AdministratorController.php';
require_once dirname(__DIR__) . '/App/controllers/Admin/ActivityController.php';
require_once dirname(__DIR__) . '/App/controllers/AdminInvitationController.php';
require_once dirname(__DIR__) . '/App/services/AuthRateLimiter.php';
require_once dirname(__DIR__) . '/App/services/DeliveryWorkflowMode.php';
require_once dirname(__DIR__) . '/App/models/AdminProductRead.php';
require_once dirname(__DIR__) . '/App/models/AdminCategory.php';
require_once dirname(__DIR__) . '/App/models/Promotion.php';
require_once dirname(__DIR__) . '/App/services/AdminProductReadService.php';
require_once dirname(__DIR__) . '/App/services/AdminCategoryService.php';
require_once dirname(__DIR__) . '/App/services/AdminPromotionService.php';
require_once dirname(__DIR__) . '/App/services/PromotionFormValidationException.php';
require_once dirname(__DIR__) . '/App/models/AdminProductWrite.php';
require_once dirname(__DIR__) . '/App/services/AdminProductWriteService.php';
require_once dirname(__DIR__) . '/App/services/AdminProductVariantService.php';
require_once dirname(__DIR__) . '/App/models/ProductImage.php';
require_once dirname(__DIR__) . '/App/services/UploadService.php';
require_once dirname(__DIR__) . '/App/services/ProductPhotoPreparation.php';
require_once dirname(__DIR__) . '/App/services/HttpImageUpload.php';
require_once dirname(__DIR__) . '/App/services/AdminProductImageService.php';
require_once dirname(__DIR__) . '/App/controllers/Admin/ProductController.php';
require_once dirname(__DIR__) . '/App/services/AdminNavigation.php';
require_once dirname(__DIR__) . '/App/controllers/Admin/AccessController.php';
require_once dirname(__DIR__) . '/App/controllers/Admin/AuthorizationController.php';
require_once dirname(__DIR__) . '/App/controllers/AdminTotpController.php';
require_once dirname(__DIR__) . '/App/services/CourierAssignmentService.php';
require_once dirname(__DIR__) . '/App/services/CourierTourService.php';
require_once dirname(__DIR__) . '/App/controllers/CourierTourController.php';
require_once dirname(__DIR__) . '/App/services/AdminOrderService.php';
require_once dirname(__DIR__) . '/App/models/AdminOrderRead.php';
require_once dirname(__DIR__) . '/App/models/Courier.php';
require_once dirname(__DIR__) . '/App/services/AdminCourierService.php';
require_once dirname(__DIR__) . '/App/controllers/Admin/CourierController.php';
require_once dirname(__DIR__) . '/App/controllers/Admin/CategoryController.php';
require_once dirname(__DIR__) . '/App/controllers/Admin/PromotionController.php';
require_once dirname(__DIR__) . '/App/services/AdminOrderReadService.php';
require_once dirname(__DIR__) . '/App/controllers/Admin/OrderReadController.php';
require_once dirname(__DIR__) . '/App/controllers/Admin/OrderController.php';
require_once dirname(__DIR__) . '/App/controllers/PaymentController.php';
require_once dirname(__DIR__) . '/App/services/CustomerOrderService.php';
require_once dirname(__DIR__) . '/App/controllers/CustomerOrderController.php';
require_once dirname(__DIR__) . '/App/services/CustomerCancellationService.php';
require_once dirname(__DIR__) . '/App/models/CustomerClaim.php';
require_once dirname(__DIR__) . '/App/services/CustomerClaimService.php';
require_once dirname(__DIR__) . '/App/services/AdminClaimService.php';
require_once dirname(__DIR__) . '/App/controllers/CustomerClaimController.php';
require_once dirname(__DIR__) . '/App/controllers/Admin/ClaimController.php';
require_once dirname(__DIR__) . '/App/controllers/CustomerCancellationController.php';
require_once dirname(__DIR__) . '/App/models/Favorite.php';
require_once dirname(__DIR__) . '/App/models/Product.php';
require_once dirname(__DIR__) . '/App/models/Category.php';
require_once dirname(__DIR__) . '/App/models/User.php';
require_once dirname(__DIR__) . '/App/services/AuthSessionService.php';
require_once dirname(__DIR__) . '/App/models/Setting.php';
require_once dirname(__DIR__) . '/App/services/MoneyService.php';
require_once dirname(__DIR__) . '/App/services/PromotionService.php';
require_once dirname(__DIR__) . '/App/services/OrderPricePresentation.php';
require_once dirname(__DIR__) . '/App/models/UserAddress.php';
require_once dirname(__DIR__) . '/App/models/DeliveryZone.php';
require_once dirname(__DIR__) . '/App/services/CheckoutService.php';
require_once dirname(__DIR__) . '/App/controllers/CheckoutController.php';
foreach (['models/ProductVariant','models/Order','models/OrderItem','models/Delivery','services/OrderService','controllers/OrderController'] as $orderFile) require_once dirname(__DIR__) . '/App/' . $orderFile . '.php';
require_once dirname(__DIR__) . '/App/services/DeliveryZoneService.php';
require_once dirname(__DIR__) . '/App/controllers/Admin/DeliveryController.php';
require_once dirname(__DIR__) . '/App/models/PasswordResetToken.php';
require_once dirname(__DIR__) . '/App/services/AuthService.php';
require_once dirname(__DIR__) . '/App/services/LoginThrottleService.php';
require_once dirname(__DIR__) . '/App/services/ProductService.php';
require_once dirname(__DIR__) . '/App/services/CategoryService.php';
require_once dirname(__DIR__) . '/App/services/CartService.php';
require_once dirname(__DIR__) . '/App/services/FavoriteService.php';
require_once dirname(__DIR__) . '/App/services/SmtpEmailSender.php';
require_once dirname(__DIR__) . '/App/services/OrderNotificationOutbox.php';
require_once dirname(__DIR__) . '/App/services/EmailVerificationService.php';
require_once dirname(__DIR__) . '/App/services/PasswordResetService.php';
require_once dirname(__DIR__) . '/App/controllers/CartController.php';
require_once dirname(__DIR__) . '/App/controllers/CategoryController.php';
require_once dirname(__DIR__) . '/App/controllers/AccountController.php';
require_once dirname(__DIR__) . '/App/controllers/AuthController.php';
require_once dirname(__DIR__) . '/App/controllers/EmailVerificationController.php';
require_once dirname(__DIR__) . '/App/controllers/PasswordResetController.php';
require_once dirname(__DIR__) . '/App/controllers/ErrorController.php';
require_once dirname(__DIR__) . '/App/controllers/HomeController.php';
require_once dirname(__DIR__) . '/App/controllers/FavoriteController.php';
require_once dirname(__DIR__) . '/App/controllers/ProductController.php';

// Une panne ne devient jamais silencieusement un faux catalogue commercial.
$appConfig = require dirname(__DIR__) . '/Config/app.php';
define('APP_DELIVERY_WORKFLOW_MODE', $appConfig['delivery_workflow_mode']);
$deliveryWorkflowMode = new \App\Services\DeliveryWorkflowMode($appConfig['delivery_workflow_mode']);
$databaseConfig = require dirname(__DIR__) . '/Config/database.php';
$database = null;

try {
    $database = Database::connect($databaseConfig);
    $moneyService = new MoneyService(new Setting($database));
    $productService = new ProductService(
        new Product($database),
        $moneyService,
    );
} catch (PDOException $exception) {
    error_log('Connexion au catalogue indisponible : ' . $exception->getMessage());
    if (!$appConfig['catalog_demo_enabled']) {
        http_response_code(503);
        header('Content-Type: text/html; charset=UTF-8');
        header('Cache-Control: no-store');
        require dirname(__DIR__) . '/App/views/errors/service-unavailable.php';
        return;
    }
    $productService = new ProductService(demoEnabled: true);
}
// Une réponse 503 ne démarre pas de session et reste indépendante de la base.
Session::start();
$moneyService = $moneyService ?? new MoneyService();
$request = new Request();
$userModel = $database instanceof PDO ? new User($database) : null;
$authSessionService = $userModel instanceof User ? new \App\Services\AuthSessionService($userModel) : null;
$authSessionService?->enforceCurrent();
$adminActivityLogger = $database instanceof PDO ? new \App\Services\AdminActivityLogger($database) : null;
$authRateLimitKey = (string) ($appConfig['auth_rate_limit_key'] ?? '');
$authRateLimitKeyReady = \App\Services\AuthRateLimiter::configurationIsSafe((string) ($appConfig['environment'] ?? 'production'), $authRateLimitKey);
if ($database instanceof PDO && !$authRateLimitKeyReady) error_log('Authentication rate limiting unavailable: AUTH_RATE_LIMIT_KEY is missing or too short in production.');
$authRateLimiter = $database instanceof PDO && $authRateLimitKeyReady ? new \App\Services\AuthRateLimiter($database, $authRateLimitKey) : null;
$adminTotpService = $database instanceof PDO ? new \App\Services\AdminTotpService($database, $authRateLimiter, (string) ($appConfig['admin_totp_encryption_key'] ?? ''), $adminActivityLogger) : null;
$adminAccess = new \App\Services\AdminAccessService($userModel, $adminTotpService);
$adminProductReadService = $database instanceof PDO ? new \App\Services\AdminProductReadService($adminAccess,new \App\Models\AdminProductRead($database),$moneyService) : null;
$productPhotoPreparation = $database instanceof PDO ? new \App\Services\ProductPhotoPreparation($database,$adminAccess,new \App\Services\UploadService()) : null;
$adminProductWriteService = $database instanceof PDO ? new \App\Services\AdminProductWriteService($database,$adminAccess,new \App\Models\AdminProductWrite($database),$moneyService,$productPhotoPreparation,$adminActivityLogger) : null;
$adminProductVariantService = $database instanceof PDO ? new \App\Services\AdminProductVariantService($database,$adminAccess,$moneyService,$adminActivityLogger) : null;
$adminProductImageService = $database instanceof PDO ? new \App\Services\AdminProductImageService($database,$adminAccess,new \App\Models\ProductImage($database),new \App\Services\UploadService(),null,$adminActivityLogger) : null;
\App\Core\Controller::configureAdminAccess($adminAccess);
$mailConfig = require dirname(__DIR__) . '/Config/mail.php';
$emailSender = new SmtpEmailSender($mailConfig);
$adminAccountService = $database instanceof PDO ? new \App\Services\AdminAccountService($database,$adminAccess,$adminActivityLogger,$emailSender) : null;
$adminActivityService = $database instanceof PDO ? new \App\Services\AdminActivityService($adminAccess,new \App\Models\AdminActivityLog($database)) : null;
$authRateLimitKey = (string) ($appConfig['auth_rate_limit_key'] ?? '');
$authRateLimitKeyReady = \App\Services\AuthRateLimiter::configurationIsSafe(
    (string) ($appConfig['environment'] ?? 'production'),
    $authRateLimitKey,
);
if ($database instanceof PDO && !$authRateLimitKeyReady) {
    // Sans HMAC en production, l'identifiant prÃ©visible d'un compte ne doit pas devenir le repli persistant.
    error_log('Authentication rate limiting unavailable: AUTH_RATE_LIMIT_KEY is missing or too short in production.');
}
$authRateLimiter = $database instanceof PDO && $authRateLimitKeyReady
    ? new \App\Services\AuthRateLimiter($database, $authRateLimitKey)
    : null;
$orderNotificationOutbox = $database instanceof PDO
    ? new \App\Services\OrderNotificationOutbox($database, $emailSender, (string) ($mailConfig['manager_email'] ?? ''))
    : null;
$emailVerificationService = new EmailVerificationService($userModel, $emailSender);
$passwordResetToken = $database instanceof PDO ? new PasswordResetToken($database) : null;
$passwordResetService = new PasswordResetService($userModel, $passwordResetToken, $emailSender, $database, null, $authRateLimiter);
$authService = new AuthService($userModel, $emailVerificationService);
$loginThrottleService = new LoginThrottleService($authRateLimiter);
$adminAuthorizationController = new \App\Controllers\Admin\AuthorizationController($request, $adminAccess, $authService, $loginThrottleService, $adminTotpService);
$adminTotpController = new \App\Controllers\AdminTotpController($request, $adminAccess, $adminTotpService, $authService, $userModel);
$categoryService = new CategoryService($database instanceof PDO ? new Category($database) : null, $productService);
$cartService = new CartService(
    $productService,
    $database instanceof PDO ? new Cart($database) : null,
    $moneyService,
);
$favoriteService = new FavoriteService(
    $productService,
    $database instanceof PDO ? new Favorite($database) : null,
);

$checkoutService = new CheckoutService(
    $cartService,
    $authService,
    $userModel,
    $database instanceof PDO ? new UserAddress($database) : null,
    $database instanceof PDO ? new DeliveryZone($database) : null,
    $moneyService,
);

// Associe l'adresse demandée au contrôleur chargé de produire la réponse.
$orderService = $database instanceof PDO ? new \App\Services\OrderService(
    $database, $userModel, new Cart($database), new \App\Models\ProductVariant($database),
    new DeliveryZone($database), new UserAddress($database), new \App\Models\Order($database),
    new \App\Models\OrderItem($database), new \App\Models\Delivery($database), $checkoutService, $moneyService,
) : null;
$paymentService = $database instanceof PDO ? new \App\Services\PaymentService($database, $orderNotificationOutbox) : null;
$adminOrderService = $database instanceof PDO ? new \App\Services\AdminOrderService($database, new \App\Services\AdminAccessService($userModel, $adminTotpService), $moneyService, $deliveryWorkflowMode, $orderNotificationOutbox) : null;
$adminCourierService = $database instanceof PDO ? new \App\Services\AdminCourierService($database,$adminAccess,$deliveryWorkflowMode) : null;
$adminCategoryService = $database instanceof PDO ? new \App\Services\AdminCategoryService($adminAccess,new \App\Models\AdminCategory($database),$database,$adminActivityLogger) : null;
$adminPromotionService = $database instanceof PDO ? new \App\Services\AdminPromotionService($database,$adminAccess,new \App\Models\Promotion($database),$adminActivityLogger) : null;
$adminOrderReadService = $database instanceof PDO ? new \App\Services\AdminOrderReadService(new \App\Services\AdminAccessService($userModel, $adminTotpService),new \App\Models\AdminOrderRead($database),new \App\Models\OrderItem($database),new \App\Models\Delivery($database),new \App\Models\Payment($database),new \App\Models\AdminOrderJournal($database),$moneyService,$productService,$adminOrderService) : null;
$customerCancellationService=$database instanceof PDO?new \App\Services\CustomerCancellationService($database,$orderNotificationOutbox):null;
$customerClaimModel=$database instanceof PDO?new \App\Models\CustomerClaim($database):null;
$customerClaimService=$database instanceof PDO&&$customerClaimModel instanceof \App\Models\CustomerClaim?new \App\Services\CustomerClaimService($database,$customerClaimModel,$orderNotificationOutbox):null;
$adminClaimService=$database instanceof PDO&&$customerClaimModel instanceof \App\Models\CustomerClaim?new \App\Services\AdminClaimService($database,$adminAccess,$customerClaimModel,$orderNotificationOutbox):null;
$customerOrderService = $database instanceof PDO ? new \App\Services\CustomerOrderService(new \App\Models\Order($database), new \App\Models\OrderItem($database), new \App\Models\Delivery($database), $moneyService, $productService, $orderService,new \App\Models\AdminOrderJournal($database)) : null;
$deliveryZoneService = new \App\Services\DeliveryZoneService(
    $userModel,
    $database instanceof PDO ? new DeliveryZone($database) : null,
    $moneyService,
    $database instanceof PDO ? $adminAccess : null,
    $database instanceof PDO ? $adminActivityLogger : null,
    $database instanceof PDO ? $database : null,
);
$adminAdministratorController = $adminAccountService instanceof \App\Services\AdminAccountService ? new \App\Controllers\Admin\AdministratorController($adminAccountService,$request) : null;
$adminActivityController = $adminActivityService instanceof \App\Services\AdminActivityService ? new \App\Controllers\Admin\ActivityController($adminActivityService,$request) : null;
$adminInvitationController = $adminAccountService instanceof \App\Services\AdminAccountService ? new \App\Controllers\AdminInvitationController($adminAccountService,$request) : null;
$routes = require dirname(__DIR__) . '/Routes/web.php';
$requestPath = rtrim((string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH), '/') ?: '/';
$route = $routes[$requestPath] ?? null;
// Les routes HTML et API Admin passent par la même autorisation serveur avant leur contrôleur.
if ($requestPath === '/admin' || str_starts_with($requestPath,'/admin/') || str_starts_with($requestPath,'/api/admin/')) {
    $isAdminApi = str_starts_with($requestPath, '/api/admin/');
    if (!(new \App\Controllers\Admin\AccessController($adminActivityLogger))->guard($adminAccess,(string)($_SERVER['REQUEST_URI']??'/admin/commandes'),$isAdminApi)) return;
}

if ($route === null) {
    (new ErrorController())->notFound();

    return;
}

Router::dispatch($routes, $requestPath, $adminAccess);
