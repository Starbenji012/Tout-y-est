const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

const classes = () => {
  const values = new Set();
  return {
    add: (value) => values.add(value),
    remove: (value) => values.delete(value),
    contains: (value) => values.has(value),
    toggle(value, force) {
      const shouldAdd = force ?? !values.has(value);
      if (shouldAdd) values.add(value);
      else values.delete(value);
      return shouldAdd;
    },
  };
};
const element = (visible = true) => ({
  events: {},
  attributes: {},
  classList: classes(),
  addEventListener(type, callback) { this.events[type] = callback; },
  setAttribute(name, value) { this.attributes[name] = value; },
  focus() { document.activeElement = this; this.focused = true; },
  getClientRects() { return visible ? [{}] : []; },
  querySelector() { return null; },
  querySelectorAll() { return []; },
});

let heroBottom = 1000;
let navigationBottom = 150;
let scrollY = 0;
let restoredScroll = null;
const animationFrames = [];
let mediaChange;
const desktopMedia = { matches: false, addEventListener: (_, callback) => { mediaChange = callback; } };
const menu = element();
const openButton = element();
const closeButton = element();
const overlay = element();
const categoriesTrigger = element();
const categoryNavigation = { hidden: true };
const navigation = { getBoundingClientRect: () => ({ bottom: navigationBottom }) };
const hero = { getBoundingClientRect: () => ({ bottom: heroBottom }) };
const header = {
  dataset: { page: 'home' },
  classList: classes(),
  querySelector(selector) {
    return ({
      '[data-mobile-menu]': menu,
      '[data-menu-open]': openButton,
      '[data-menu-close]': closeButton,
      '[data-menu-overlay]': overlay,
      '[data-categories-trigger]': categoriesTrigger,
      '[data-category-navigation]': categoryNavigation,
      '.site-navigation': navigation,
    })[selector] ?? null;
  },
};
const firstLink = element();
const hiddenLink = element(false);
menu.querySelector = () => firstLink;
menu.querySelectorAll = () => [closeButton, firstLink, hiddenLink];
let bodyStyle = { color: 'red' };
let styleAttribute = 'color: red;';
const body = {
  classList: classes(),
  style: bodyStyle,
  getAttribute: (name) => name === 'style' ? styleAttribute : null,
  setAttribute(name, value) {
    if (name === 'style') {
      styleAttribute = value;
      bodyStyle = { color: 'red' };
      this.style = bodyStyle;
    }
  },
  removeAttribute(name) {
    if (name === 'style') {
      styleAttribute = null;
      bodyStyle = {};
      this.style = bodyStyle;
    }
  },
};
const documentListeners = {};
const document = {
  body,
  documentElement: { style: { scrollBehavior: 'smooth' } },
  activeElement: null,
  querySelector: (selector) => selector === '[data-header]' ? header : selector === '[data-hero]' ? hero : null,
  addEventListener(type, callback) { documentListeners[type] = callback; },
};
const windowListeners = {};
const window = {
  get scrollY() { return scrollY; },
  matchMedia: () => desktopMedia,
  addEventListener(type, callback) { windowListeners[type] = callback; },
  requestAnimationFrame(callback) { animationFrames.push(callback); },
  scrollTo(_, top) { restoredScroll = top; scrollY = top; },
};

vm.runInNewContext(fs.readFileSync('Public/assets/js/header.js', 'utf8'), { document, window });
assert.equal(header.classList.contains('is-sticky'), false, 'La navigation reste transparente tant que le Hero descend au-delà du menu.');
heroBottom = navigationBottom - 1;
scrollY = 700;
windowListeners.scroll();
animationFrames.shift()();
assert.equal(header.classList.contains('is-sticky'), true, 'Le fond devient anthracite après la limite basse du Hero.');
heroBottom = navigationBottom + 2;
windowListeners.scroll();
animationFrames.shift()();
assert.equal(header.classList.contains('is-sticky'), false, 'La transparence revient quand le Hero recouvre de nouveau la navigation.');

desktopMedia.matches = true;
mediaChange({ matches: true });
scrollY = 427;
openButton.events.click();
assert.equal(body.style.position, 'fixed', 'Le fond est réellement figé pendant l’ouverture du panneau.');
assert.equal(body.style.top, '-427px', 'La position initiale est conservée pendant l’ouverture.');
assert.equal(closeButton.focused, true, 'Le focus passe au bouton de fermeture.');
document.activeElement = hiddenLink;
let prevented = false;
documentListeners.keydown({ key: 'Tab', shiftKey: false, preventDefault: () => { prevented = true; } });
assert.equal(prevented, true, 'Les éléments cachés ne font pas sortir le focus du menu.');
assert.equal(document.activeElement, closeButton, 'Le focus revient au premier contrôle visible du panneau.');
documentListeners.keydown({ key: 'Escape', preventDefault() {} });
animationFrames.shift()();
assert.equal(header.classList.contains('is-menu-open'), false, 'Échap ferme le menu.');
assert.equal(body.classList.contains('menu-open'), false, 'La classe de verrouillage est retirée.');
assert.deepEqual(body.style, { color: 'red' }, 'Les styles inline précédents du body sont restaurés.');
assert.equal(restoredScroll, 427, 'La position de défilement est restaurée après fermeture.');
assert.equal(document.documentElement.style.scrollBehavior, 'smooth', 'Le comportement de défilement précédent est restauré.');
assert.equal(document.activeElement, openButton, 'Le focus revient au bouton d’ouverture après Échap.');

const headerCss = fs.readFileSync('Public/assets/css/header.css', 'utf8');
const headerMarkup = fs.readFileSync('App/views/components/header.php', 'utf8');
assert.match(headerCss, /data-page="home"\]\:not\(\.is-sticky\) \.site-navigation__categories\s*\{\s*border-color: transparent;\s*background-color: transparent;/, 'Catégories est transparente sur le Hero hors état interactif.');
assert.match(headerCss, /\.header-search button:hover\s*\{[^}]*border: 0 solid transparent/s, 'Le bouton de recherche ne révèle pas de coins blancs au survol.');
assert.match(headerCss, /\.header-actions \{ display: none; \}/, 'Les raccourcis Favoris, compte et panier sont retirés du header mobile.');
assert.match(headerCss, /grid-template-columns: minmax\(0, 1fr\) auto;/, 'Le header mobile ne réserve plus une colonne aux raccourcis supprimés.');
assert.match(headerMarkup, /site-navigation__personal[\s\S]*data-favorites-count[\s\S]*data-cart-count/s, 'Les compteurs restent présents dans le menu latéral.');
assert.match(headerMarkup, /if \(\$showAdminBridge \?\? false\)/, 'Le lien Admin reste conditionné à son autorisation serveur dans le menu.');

console.log('HEADER_RESPONSIVE_UI_OK');
