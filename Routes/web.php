<?php

declare(strict_types=1);

use App\Controllers\AccountController;
use App\Controllers\AuthController;
use App\Controllers\CartController;
use App\Controllers\CheckoutController;
use App\Controllers\CategoryController;
use App\Controllers\EmailVerificationController;
use App\Controllers\HomeController;
use App\Controllers\FavoriteController;
use App\Controllers\PasswordResetController;
use App\Controllers\ProductController;

// Réunit ici les contrôleurs déjà configurés par le point d'entrée.
$accountController = new AccountController($emailVerificationService,$database instanceof PDO?new \App\Services\CourierTourService($database,$deliveryWorkflowMode):null,$deliveryWorkflowMode);
$authController = new AuthController(
    $authService,
    $request,
    $loginThrottleService,
    $cartService,
    $favoriteService,
);
$cartController = new CartController($cartService, $request);
$checkoutController = new CheckoutController($checkoutService, $request, $orderService);
$categoryController = new CategoryController($categoryService, $request);
$homeController = new HomeController($productService);
$favoriteController = new FavoriteController($favoriteService, $productService, $request);
$emailVerificationController = new EmailVerificationController($emailVerificationService, $request);
$passwordResetController = new PasswordResetController($passwordResetService, $request);
$productController = new ProductController($productService, $request);

// Chaque chemin public pointe vers une seule action de contrôleur.
/** @var \App\Services\OrderService|null $orderService */
/** @var \App\Services\PaymentService|null $paymentService */
/** @var \App\Services\CustomerOrderService|null $customerOrderService */
/** @var \App\Services\AdminOrderService|null $adminOrderService */
$adminOrderController = new \App\Controllers\Admin\OrderController($adminOrderService, $request);
$customerCancellationController=new \App\Controllers\CustomerCancellationController($customerCancellationService??null,$request);
$customerClaimController=new \App\Controllers\CustomerClaimController($customerClaimService??null,$request);
$adminClaimController=new \App\Controllers\Admin\ClaimController($adminClaimService??null,$request);
/** @var \App\Services\AdminOrderReadService|null $adminOrderReadService */
$adminOrderReadController = new \App\Controllers\Admin\OrderReadController($adminOrderReadService, $request);
/** @var \App\Services\AdminCourierService|null $adminCourierService */
$adminCourierController = new \App\Controllers\Admin\CourierController($adminCourierService,$request);
$adminCategoryController = new \App\Controllers\Admin\CategoryController($adminCategoryService,$request);
$adminPromotionController = new \App\Controllers\Admin\PromotionController($adminPromotionService ?? null,$request);
/** @var \App\Services\AdminProductReadService|null $adminProductReadService */
/** @var \App\Services\AdminProductWriteService|null $adminProductWriteService */
/** @var \App\Services\AdminProductImageService|null $adminProductImageService */
/** @var \App\Services\AdminProductVariantService|null $adminProductVariantService */
$adminProductController = new \App\Controllers\Admin\ProductController($adminProductReadService,$request,$adminProductWriteService,$adminProductImageService??null,$adminProductVariantService??null,$productPhotoPreparation??null);
return [
    '/administration/acces' => [$adminAuthorizationController, 'index'],
    '/administration/totp/configurer' => [$adminTotpController, 'setup'],
    '/administration/totp/recommencer' => [$adminTotpController, 'restartSetup'],
    '/administration/totp/verifier' => [$adminTotpController, 'challenge'],
    '/administration/totp/codes-confirmer' => [$adminTotpController, 'acknowledgeRecoveryCodes'],
    '/admin/securite/totp' => [$adminTotpController, 'settings'],
    '/admin/securite/totp/autoriser' => [$adminTotpController, 'authorizeSettings'],
    '/admin/securite/totp/codes' => [$adminTotpController, 'regenerate'],
    '/admin/securite/totp/changer' => [$adminTotpController, 'rotate'],
    '/admin/administrateurs/totp/reinitialiser' => [$adminTotpController, 'resetTarget'],
    '/administration/quitter' => [$adminAuthorizationController, 'leave'],
    '/admin/produits' => [$adminProductController,'index'],
    '/admin/produit/ajouter' => [$adminProductController,'create'],
    '/admin/produit' => [$adminProductController,'edit'],
    '/admin/produits/enregistrer' => [$adminProductController,'save'],
    '/admin/produits/versions' => [$adminProductController,'manageVersions'],
    '/admin/produits/variante' => [$adminProductController,'saveVariant'],
    '/admin/produits/photo' => [$adminProductController,'uploadPhoto'],
    '/admin/produits/photos/preparer' => [$adminProductController,'prepareCreationPhoto'],
    '/admin/produits/photos/apercu' => [$adminProductController,'previewCreationPhoto'],
    '/admin/produits/photo/modifier' => [$adminProductController,'managePhoto'],
    '/livreur/livraisons' => [new \App\Controllers\CourierTourController($database instanceof PDO ? new \App\Services\CourierTourService($database,$deliveryWorkflowMode,$orderNotificationOutbox) : null,$adminAccess,$request,$deliveryWorkflowMode),'index'],
    '/livreur/tournee/demarrer' => [new \App\Controllers\CourierTourController($database instanceof PDO ? new \App\Services\CourierTourService($database,$deliveryWorkflowMode,$orderNotificationOutbox) : null,$adminAccess,$request,$deliveryWorkflowMode),'start'],
    '/livreur/livraison/resultat' => [new \App\Controllers\CourierTourController($database instanceof PDO ? new \App\Services\CourierTourService($database,$deliveryWorkflowMode,$orderNotificationOutbox) : null,$adminAccess,$request,$deliveryWorkflowMode),'outcome'],
    '/livreur/tournee/retour' => [new \App\Controllers\CourierTourController($database instanceof PDO ? new \App\Services\CourierTourService($database,$deliveryWorkflowMode,$orderNotificationOutbox) : null,$adminAccess,$request,$deliveryWorkflowMode),'returned'],
    '/admin/remises-cash' => [new \App\Controllers\CourierTourController($database instanceof PDO ? new \App\Services\CourierTourService($database,$deliveryWorkflowMode,$orderNotificationOutbox) : null,$adminAccess,$request,$deliveryWorkflowMode),'remittances'],
    '/admin/remises-cash/confirmer' => [new \App\Controllers\CourierTourController($database instanceof PDO ? new \App\Services\CourierTourService($database,$deliveryWorkflowMode,$orderNotificationOutbox) : null,$adminAccess,$request,$deliveryWorkflowMode),'remit'],
    '/admin/livreurs/compte' => [new \App\Controllers\CourierTourController($database instanceof PDO ? new \App\Services\CourierTourService($database,$deliveryWorkflowMode,$orderNotificationOutbox) : null,$adminAccess,$request,$deliveryWorkflowMode),'link'],
    '/admin/livreurs' => [$adminCourierController,'index'],
    '/admin/livreurs/enregistrer' => [$adminCourierController,'save'],
    '/admin/livreurs/disponibilite' => [$adminCourierController,'availability'],
    '/admin/categories' => [$adminCategoryController,'index'],
    '/admin/categories/enregistrer' => [$adminCategoryController,'save'],
    '/admin/categories/desactiver' => [$adminCategoryController,'deactivate'],
    '/admin/categories/statut' => [$adminCategoryController,'status'],
    '/admin/promotions' => [$adminPromotionController,'index'],
    '/admin/promotions/enregistrer' => [$adminPromotionController,'save'],
    '/admin/promotions/produits' => [$adminPromotionController,'productSearch'],
    '/admin/promotions/desactiver' => [$adminPromotionController,'deactivate'],
    '/admin/promotions/reactiver' => [$adminPromotionController,'reactivate'],
    '/admin/reclamations' => [$adminClaimController,'index'],
    '/admin/reclamation' => [$adminClaimController,'detail'],
    '/admin/reclamations/traiter' => [$adminClaimController,'update'],
    '/admin/administrateurs' => [$adminAdministratorController,'index'],
    '/admin/administrateurs/inviter' => [$adminAdministratorController,'invite'],
    '/admin/administrateurs/desactiver' => [$adminAdministratorController,'deactivate'],
    '/admin/administrateurs/acces/suspendre' => [$adminAdministratorController,'suspendAdminAccessConfirm'],
    '/admin/administrateurs/acces/modifier' => [$adminAdministratorController,'changeAdminAccess'],
    '/admin/administrateurs/statut' => [$adminAdministratorController,'status'],
    '/admin/administrateurs/sessions/revoquer' => [$adminAdministratorController,'revokeSessions'],
    '/admin/administrateurs/invitation/renvoyer/confirmer' => [$adminAdministratorController,'resendConfirm'],
    '/admin/administrateurs/invitation/renvoyer' => [$adminAdministratorController,'resend'],
    '/admin/administrateurs/email/modifier' => [$adminAdministratorController,'emailChangeForm'],
    '/admin/administrateurs/email/enregistrer' => [$adminAdministratorController,'changeEmail'],
    '/admin/journal-activite' => [$adminActivityController,'index'],
    '/invitation-administrateur' => [$adminInvitationController,'index'],
    '/invitation-administrateur/accepter' => [$adminInvitationController,'accept'],
    '/invitation-administrateur/confirmation' => [$adminInvitationController,'confirmation'],
    '/admin' => [$adminOrderReadController, 'index'],
    '/admin/commandes' => [$adminOrderReadController, 'index'],
    '/admin/commande' => [$adminOrderReadController, 'detail'],
    '/api/admin/commandes/preparer' => [$adminOrderController, 'prepare'],
    '/api/admin/commandes/affecter' => [$adminOrderController, 'assign'],
    '/api/admin/commandes/mettre-en-livraison' => [$adminOrderController, 'ship'],
    '/api/admin/commandes/livrer' => [$adminOrderController, 'deliver'],
    '/api/admin/commandes/encaisser-cash' => [$adminOrderController, 'collectCash'],
    '/api/admin/commandes/annuler' => [$adminOrderController, 'cancel'],
    '/api/admin/commandes/cloturer-non-livree' => [$adminOrderController, 'closeUndelivered'],
    '/compte/commandes' => ['handler' => [new \App\Controllers\CustomerOrderController($customerOrderService, $request), 'index'], 'middleware' => ['auth']],
    '/compte/commande' => ['handler' => [new \App\Controllers\CustomerOrderController($customerOrderService, $request, (string) ($appConfig['contact_whatsapp'] ?? ''),$customerClaimService), 'detail'], 'middleware' => ['auth']],
    '/compte/commande/annuler' => ['handler'=>[$customerCancellationController,'cancel'],'middleware'=>['auth']],
    '/compte/commande/reclamation' => ['handler'=>[$customerClaimController,'create'],'middleware'=>['auth']],
    '/api/checkout/confirmer-cash' => [new \App\Controllers\PaymentController($paymentService, $request, $moneyService), 'confirmCash'],
    '/checkout/confirmation' => [new \App\Controllers\PaymentController($paymentService, $request, $moneyService), 'confirmation'],
    '/api/checkout/commande' => [new \App\Controllers\OrderController($orderService, $request), 'create'],
    '/checkout/paiement' => [new \App\Controllers\OrderController($orderService, $request, $productService, $paymentService, (string) ($appConfig['contact_whatsapp'] ?? '')), 'payment'],
    '/admin/zones-livraison' => [new \App\Controllers\Admin\DeliveryController($deliveryZoneService, $request), 'index'],
    '/api/admin/zones-livraison/enregistrer' => [new \App\Controllers\Admin\DeliveryController($deliveryZoneService, $request), 'save'],
    '/' => [$homeController, 'index'],
    '/compte' => [
        'handler' => [$accountController, 'index'],
        'middleware' => ['auth'],
    ],
    '/connexion' => [
        'handler' => [$authController, 'index'],
        'middleware' => ['guest'],
    ],
    '/deconnexion' => [$authController, 'logout'],
    '/verification-email' => [$emailVerificationController, 'verify'],
    '/verification-email/renvoyer' => [
        'handler' => [$emailVerificationController, 'resend'],
        'middleware' => ['auth'],
    ],
    '/mot-de-passe-oublie' => [$passwordResetController, 'request'],
    '/reinitialiser-mot-de-passe' => [$passwordResetController, 'form'],
    '/reinitialiser-mot-de-passe/appliquer' => [$passwordResetController, 'reset'],
    '/panier' => [$cartController, 'index'],
    '/checkout' => [$checkoutController, 'index'],
    '/api/checkout/acheter-maintenant' => [$checkoutController, 'buyNow'],
    '/api/checkout/recapitulatif' => [$checkoutController, 'summary'],
    '/api/checkout/livraison' => [$checkoutController, 'delivery'],
    '/boutique' => [$productController, 'index'],
    '/produit' => [$productController, 'show'],
    '/promotions' => [$productController, 'promotions'],
    '/favoris' => [$favoriteController, 'index'],
    '/api/catalogue' => [$productController, 'catalog'],
    '/api/navigation/categories' => [$categoryController, 'navigation'],
    '/api/navigation/highlights' => [$categoryController, 'highlights'],
    '/api/panier' => [$cartController, 'content'],
    '/api/panier/mutation' => [
        'handler' => [$cartController, 'mutate'],
        'middleware' => ['auth'],
    ],
    '/api/favoris' => [$favoriteController, 'content'],
    '/api/favoris/state' => [$favoriteController, 'state'],
    '/api/favoris/mutation' => [$favoriteController, 'mutate'],
    '/api/favoris/fusion' => [$favoriteController, 'merge'],
    '/api/recherche' => [$productController, 'suggestions'],
    '/api/produit/apercu' => [$productController, 'quickView'],
    '/api/produit/options' => [$productController, 'variantOptions'],
];
