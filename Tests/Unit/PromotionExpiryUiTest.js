const assert = require("node:assert/strict");
const fs = require("node:fs");
const vm = require("node:vm");

let now = 0;
let tick = null;
let reloads = 0;
let observeMutations = null;
const makeElement = (end, serverNow, options = {}) => ({
  dataset: { promotionEnd: new Date(end).toISOString(), promotionServerNow: new Date(serverNow).toISOString() },
  hidden: Boolean(options.card),
  output: { textContent: "" },
  units: { days: { textContent: "—" }, hours: { textContent: "—" }, minutes: { textContent: "—" }, seconds: { textContent: "—" } },
  matches(selector) {
    if (selector === "[data-promotion-end][data-promotion-server-now]") return true;
    if (selector === "[data-promotion-card-note]") return Boolean(options.card);
    if (selector === "[data-promotion-banner-countdown]") return Boolean(options.banner);
    if (selector === "[data-promotion-countdown]") return options.countdown !== false;
    return false;
  },
  querySelector(selector) {
    if (selector === "[data-promotion-countdown-value]") return this.output;
    if (selector === "[data-promotion-days]") return this.units.days;
    if (selector === "[data-promotion-hours]") return this.units.hours;
    if (selector === "[data-promotion-minutes]") return this.units.minutes;
    if (selector === "[data-promotion-seconds]") return this.units.seconds;
    return null;
  },
});
const serverNow = Date.parse("2026-12-29T10:00:00Z");
const card = makeElement(serverNow + 25 * 3600 * 1000, serverNow, { card: true });
const countdown = makeElement(serverNow + 23 * 3600 * 1000 + 59 * 60 * 1000, serverNow);
const longCountdown = makeElement(serverNow + 2 * 86400 * 1000 + 3 * 3600 * 1000, serverNow);
const banner = makeElement(serverNow + 2 * 86400 * 1000 + 3 * 3600 * 1000 + 4 * 60 * 1000 + 5000, serverNow, { banner: true });
const cartItem = makeElement(serverNow + 48 * 3600 * 1000, serverNow, { countdown: false });
const elements = [card, countdown, longCountdown, banner, cartItem];
const document = { querySelectorAll: () => elements };
const window = { location: { reload: () => { reloads += 1; } }, setInterval: (callback) => { tick = callback; return 1; } };
class TestMutationObserver {
  constructor(callback) { observeMutations = callback; }
  observe() {}
}
const source = fs.readFileSync("Public/assets/js/promotion-expiry.js", "utf8");
vm.runInNewContext(source, {
  document,
  window,
  performance: { now: () => now },
  MutationObserver: TestMutationObserver,
  Node: { ELEMENT_NODE: 1 },
});
assert.equal(card.hidden, true, "Pas d'alerte carte avant les 24 h");
assert.equal(countdown.hidden, false, "Compte à rebours affiché dans la fenêtre de 24 h");
assert.match(countdown.output.textContent, /^23 h 59 min/);
assert.equal(longCountdown.hidden, false, "La fiche et le Quick View peuvent afficher un compte à rebours au-delà de 24 h");
assert.match(longCountdown.output.textContent, /^2 j 03 h/);
assert.equal(banner.hidden, false, "Le bandeau actif reste visible au-delà de 24 h");
assert.deepEqual(Object.values(banner.units).map(({ textContent }) => textContent), ["02", "03", "04", "05"], "Le bandeau utilise l'échéance serveur réelle en jours/heures/minutes/secondes");
assert.equal(cartItem.hidden, false, "Une échéance de panier ne masque pas la ligne");
const quickView = makeElement(serverNow + 4 * 3600 * 1000, serverNow);
quickView.nodeType = 1;
elements.push(quickView);
observeMutations([{ addedNodes: [quickView] }]);
tick();
assert.equal(quickView.hidden, false, "Un Quick View ajouté dynamiquement affiche son compte à rebours");
assert.match(quickView.output.textContent, /^04 h/);
now = 2 * 3600 * 1000;
tick();
assert.equal(card.hidden, false, "Alerte carte activée quand l'offre passe sous 24 h");
now = 25 * 3600 * 1000 + 1;
tick();
assert.equal(reloads, 1, "Une actualisation déclenchée à l'échéance réelle");
tick();
assert.equal(reloads, 1, "Pas de boucle de rechargement dans la page expirée");
console.log("PROMOTION_EXPIRY_UI_OK");
