<?php
declare(strict_types=1);
// Rendu de la vraie vue sans aucune connexion BDD ou session applicative.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
if (str_starts_with($argv[1] ?? '', 'card-')) {
    require_once dirname(__DIR__,2) . '/App/Core/Session.php';
    require_once dirname(__DIR__,2) . '/App/models/CatalogVisibility.php';
    if (!in_array(($argv[1] ?? ''), ['card-guest','card-variable-guest'], true)) $_SESSION['user'] = ['id_utilisateur'=>7,'name'=>'TEST'];
$product = ['id'=>31,'variantId'=>41,'hasOptions'=>in_array(($argv[1] ?? ''), ['card-variable','card-variable-guest'], true),'name'=>'Produit carte test','category'=>'TEST','description'=>'TEST','price'=>'$20.00','currencyReference'=>'USD','stock'=>8,'productStatus'=>'actif','categoryStatus'=>'actif','variantStatus'=>'actif','variantCombinationValid'=>true,'image'=>'/assets/images/logo/nouveau_logo.jpeg','alt'=>'TEST','width'=>1000,'height'=>1000,'url'=>'/produit?id=31'];
    $productCardContext = 'catalog';
    echo '<!doctype html><html lang="fr"><head><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="csrf-token" content="test-csrf"></head><body><main data-quick-view-host>';
    require dirname(__DIR__,2) . '/App/views/components/product-card.php';
    echo '</main></body></html>'; exit;
}
if (($argv[1] ?? '') === 'variant-options') {
    $product = ['id'=>31];
    $variantPicker = [
        'options' => [
            ['id'=>1,'name'=>'Couleur','values'=>[['id'=>10,'label'=>'Noir'],['id'=>11,'label'=>'Blanc']]],
            ['id'=>2,'name'=>'Taille','values'=>[['id'=>20,'label'=>'S'],['id'=>21,'label'=>'M']]],
        ],
        'variants' => [
            ['id'=>101,'selection'=>[1=>10,2=>20],'sku'=>'TEST-NOIR-S','price'=>'$10.00','oldPrice'=>null,'stock'=>4,'status'=>'available'],
            ['id'=>102,'selection'=>[1=>11,2=>20],'sku'=>'TEST-BLANC-S','price'=>'$12.00','oldPrice'=>'$15.00','stock'=>0,'status'=>'out-of-stock'],
        ],
    ];
    require dirname(__DIR__,2) . '/App/views/components/variant-picker.php';
    exit;
}
if (in_array($argv[1] ?? '', ['product','quick'], true)) {
    $product = ['id'=>1,'variantId'=>2,'name'=>'Produit de test','category'=>'TEST','description'=>'Description de test','price'=>'$20.00','currencyReference'=>'USD','stock'=>10,'image'=>'','alt'=>'TEST','width'=>1000,'height'=>1000];
    $quickViewProduct=$product; $relatedProducts=[];
    echo '<!doctype html><html lang="fr"><head><meta name="viewport" content="width=device-width, initial-scale=1"></head><body>';
    require dirname(__DIR__,2).($argv[1]==='product'?'/App/views/products/show.php':'/App/views/components/quick-view.php');
    echo '</body></html>'; exit;
}
$checkoutContextId = str_repeat('a',48); $creationKey = str_repeat('b',64); $csrfToken = 'test-csrf'; $checkoutOrigin = 'buy_now';
if (($argv[1] ?? '') === 'draft') $checkoutDraft=['addressId'=>0,'address'=>['prenom_destinataire'=>'Reprise','nom_destinataire'=>'TEST','telephone'=>'+243812345678','commune'=>'TEST','adresse'=>'Adresse conservée','id_zone_livraison'=>1]];
$checkout = ['profile'=>['prenom'=>'Alice','nom'=>'TEST','telephone'=>'+243812345678','email_verified_at'=>'2026-01-01'],
    'addresses'=>[['id_adresse'=>1,'nom_destinataire'=>'TEST','prenom_destinataire'=>'Alice','telephone'=>'+243812345678','commune'=>'TEST','adresse'=>'TEST adresse','id_zone_livraison'=>1,'adresse_par_defaut'=>true]],
    'zones'=>[['id_zone_livraison'=>1,'nom'=>'TEST zone','devise_reference'=>'USD','frais_reference'=>'5.00']],
    'cart'=>['items'=>[['quantity'=>2,'product'=>['name'=>'TEST produit','sku'=>'TEST','variantId'=>1,'price'=>'$20.00']]],'subtotal'=>'$40.00','total'=>'$40.00']];
echo '<!doctype html><html lang="fr"><head><meta name="viewport" content="width=device-width, initial-scale=1"></head><body>';
require dirname(__DIR__,2).'/App/views/checkout/index.php';
echo '</body></html>';
