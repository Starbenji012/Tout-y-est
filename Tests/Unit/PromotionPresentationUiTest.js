const assert = require("node:assert/strict");
const fs = require("node:fs");
const read = (path) => fs.readFileSync(path, "utf8");

const card = read("App/views/components/product-card.php");
const promotionPage = read("App/views/shop/promotions.php");
const promotionController = read("App/controllers/ProductController.php");
const productService = read("App/services/ProductService.php");
const homeController = read("App/controllers/HomeController.php");
const homePromotions = read("App/views/home/sections/promotions.php");
const banner = read("App/views/components/promotion-banner.php");
const detail = read("App/views/products/show.php");
const quickView = read("App/views/components/quick-view.php");
const cart = read("App/views/components/cart-item.php");
const checkout = read("App/views/checkout/summary.php");
const payment = read("App/views/checkout/payment.php");
const confirmation = read("App/views/checkout/confirmation.php");
const customerOrder = read("App/views/account/order-detail.php");
const adminOrder = read("App/views/admin/order-detail.php");
const globalCss = read("Public/assets/css/global.css");
const promoCss = read("Public/assets/css/product-section.css");
const adminPromoCss = read("Public/assets/css/admin-promotions.css");

for (const [name, view] of [["fiche", detail], ["Quick View", quickView]]) {
  assert.match(view, /data-promotion-countdown/ , `${name}: compte à rebours lié à l'expiration`);
}
assert.match(card, /promotion-expiry\.php/, "Les cartes exposent l'alerte de fin proche");
assert.match(promotionPage, /'context' => 'promotions'/, "La page promotions signale son contexte aux cartes");
assert.match(promotionController, /effectivePromotionCampaigns\(\$products\)/, "Le contrôleur résume les campagnes à partir des mêmes produits résolus");
assert.match(productService, /function effectivePromotionCampaigns\(array \$products\)/, "Le service expose un résumé calculé sans nouvelle requête");
assert.match(promotionPage, /'campaigns' => \$promotionCampaigns/, "La page promotions reçoit ses campagnes actives");
assert.match(banner, /foreach \(\$promotionBannerCampaigns as \$promotionCampaign\)/, "Chaque campagne est présentée séparément");
assert.match(banner, /data-promotion-countdown data-promotion-banner-countdown data-promotion-end/, "Chaque campagne réutilise son échéance UTC et le chronomètre existant");
assert.match(promotionPage, /'banner' => !empty\(\$promotionCampaigns\)/, "Aucune bannière promotionnelle n'est inventée lorsqu'il n'y a pas de campagne");
assert.match(card, /promotionCardName.*promotionName/s, "La carte de promotions nomme la campagne retenue");
assert.match(card, /product-card__promotion-countdown[^>]*data-promotion-end/s, "Chaque carte de promotions utilise sa propre échéance serveur");
assert.match(homeController, /nextPromotionCountdown\(\$promotionalProducts\)/, "L'accueil calcule l'échéance réelle depuis ses promotions");
assert.match(homePromotions, /promotionEndIso.*promotionBannerCountdown\['end'\]/s, "Le bandeau reçoit la date de fin réelle");
assert.match(banner, /data-promotion-banner-countdown/, "Le bandeau est relié au compte à rebours commun");
assert.match(banner, /if \(\$promotionBannerHasCountdown\)/, "Aucun compte à rebours n'est rendu sans date active valide");
assert.doesNotMatch(banner, /promotionBannerCountdown.*'00'/s, "Aucune échéance fictive à zéro n'est injectée par défaut");
assert.match(cart, /data-promotion-end/, "Le panier se recalcule à l'échéance promotionnelle");
assert.match(checkout, /data-promotion-end/, "Le récapitulatif checkout se recalcule à l'échéance");
for (const [name, view] of [["paiement", payment], ["confirmation", confirmation], ["commande client", customerOrder], ["commande Admin", adminOrder]]) {
  assert.match(view, /order-price-breakdown\.php/, `${name}: totaux historiques partagés`);
}
assert.match(checkout, /Sous-total avant réduction/);
assert.match(globalCss, /promotion-order-totals/);
assert.match(globalCss, /\.product-card__title\s*\{[^}]*min-height/s, "Titres de cartes alignés verticalement");
assert.match(promoCss, /product-card__purchase-actions \.product-card__buy-now[^}]*color:/s, "Bouton Acheter maintenant contrasté sur la section sombre");
assert.match(adminPromoCss, /td:nth-child\(4\).*white-space:\s*nowrap/s, "Dates Admin non coupées en plein milieu");
assert.match(adminPromoCss, /confirm-actions \.btn-danger[^}]*background:/s, "Confirmation de désactivation distinguée");
assert.match(adminPromoCss, /admin-promotions__row-actions \.btn[^}]*white-space:\s*nowrap/s, "Actions Admin restent lisibles sans coupure au bureau");
assert.match(adminPromoCss, /admin-promotions__row-actions \{ display:grid; grid-template-columns:repeat\(auto-fit/, "Actions Admin adaptées aux cartes mobiles");
console.log("PROMOTION_PRESENTATION_UI_OK");
