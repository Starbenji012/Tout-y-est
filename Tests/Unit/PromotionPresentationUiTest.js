const assert = require("node:assert/strict");
const fs = require("node:fs");
const read = (path) => fs.readFileSync(path, "utf8");

const card = read("App/views/components/product-card.php");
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
console.log("PROMOTION_PRESENTATION_UI_OK");
