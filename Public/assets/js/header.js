// Gère uniquement le menu mobile et l'état sticky du Header.
const header = document.querySelector('[data-header]');

if (header) {
  const menu = header.querySelector('[data-mobile-menu]');
  const openButton = header.querySelector('[data-menu-open]');
  const closeButton = header.querySelector('[data-menu-close]');
  const overlay = header.querySelector('[data-menu-overlay]');
  const categoriesTrigger = header.querySelector('[data-categories-trigger]');
  const categoryNavigation = header.querySelector('[data-category-navigation]');
  const mobileBreakpoint = window.matchMedia('(max-width: 48rem)');
  const isHomePage = header.dataset.page === 'home';
  const hero = isHomePage ? document.querySelector('[data-hero]') : null;
  let pageScrollLock = null;
  // Referme le panneau Catégories et remet son état accessible à zéro.
  const resetCategoryNavigation = () => {
    if (categoryNavigation) categoryNavigation.hidden = true;
    categoriesTrigger?.setAttribute('aria-expanded', 'false');
  };

  // Fige le document sans perdre la position de lecture pendant l'ouverture du drawer.
  const lockPageScroll = () => {
    if (pageScrollLock) return;
    const body = document.body;
    const scrollY = window.scrollY;
    pageScrollLock = {
      scrollY,
      bodyStyle: body.getAttribute('style'),
      scrollBehavior: document.documentElement.style.scrollBehavior,
    };
    body.style.position = 'fixed';
    body.style.top = `-${scrollY}px`;
    body.style.left = '0';
    body.style.right = '0';
    body.style.width = '100%';
    body.style.overflow = 'hidden';
  };

  // Restaure les styles antérieurs et la position exacte avant de rendre le document.
  const unlockPageScroll = () => {
    if (!pageScrollLock) return;
    const locked = pageScrollLock;
    pageScrollLock = null;
    if (locked.bodyStyle === null) document.body.removeAttribute('style');
    else document.body.setAttribute('style', locked.bodyStyle);
    document.documentElement.style.scrollBehavior = 'auto';
    window.scrollTo(0, locked.scrollY);
    window.requestAnimationFrame(() => {
      document.documentElement.style.scrollBehavior = locked.scrollBehavior;
    });
  };

  // Ferme le drawer mobile et rend éventuellement le focus au bouton d'ouverture.
  const closeMenu = (restoreFocus = true) => {
    if (!header.classList.contains('is-menu-open')) return;
    header.classList.remove('is-menu-open');
    document.body.classList.remove('menu-open');
    openButton.setAttribute('aria-expanded', 'false');
    overlay.setAttribute('aria-hidden', 'true');
    resetCategoryNavigation();
    unlockPageScroll();

    if (restoreFocus) {
      openButton.focus();
    }
  };

  // Ouvre le drawer mobile et place le focus sur son bouton de fermeture.
  const openMenu = () => {
    if (!mobileBreakpoint.matches || header.classList.contains('is-menu-open')) return;
    lockPageScroll();
    header.classList.add('is-menu-open');
    document.body.classList.add('menu-open');
    openButton.setAttribute('aria-expanded', 'true');
    overlay.setAttribute('aria-hidden', 'false');
    closeButton.focus();
  };

  openButton.addEventListener('click', openMenu);
  closeButton.addEventListener('click', () => closeMenu());
  overlay.addEventListener('click', () => closeMenu());

  menu.addEventListener('click', (event) => {
    if (event.target.closest('a') && mobileBreakpoint.matches) {
      closeMenu(false);
    }
  });

  document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape' && header.classList.contains('is-menu-open')) {
      closeMenu();
      return;
    }

    if (event.key === 'Tab' && header.classList.contains('is-menu-open')) {
      const focusableElements = [...menu.querySelectorAll('a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])')]
        .filter((element) => element.getClientRects().length > 0);
      const firstElement = focusableElements[0];
      const lastElement = focusableElements[focusableElements.length - 1];

      if (focusableElements.length === 0) return;

      if (!focusableElements.includes(document.activeElement)) {
        event.preventDefault();
        firstElement.focus();
      } else if (event.shiftKey && document.activeElement === firstElement) {
        event.preventDefault();
        lastElement?.focus();
      } else if (!event.shiftKey && document.activeElement === lastElement) {
        event.preventDefault();
        firstElement?.focus();
      }
    }
  });

  mobileBreakpoint.addEventListener('change', (event) => {
    if (!event.matches) {
      if (header.classList.contains('is-menu-open')) {
        closeMenu(false);
        menu.querySelector('.site-navigation__link[href]')?.focus();
      } else {
        resetCategoryNavigation();
      }
      return;
    }

    resetCategoryNavigation();
  });

  let scrollUpdatePending = false;
  let hasLeftPageTop = window.scrollY > 96;

  // Met à jour le Header une seule fois par frame pendant le défilement.
  const updateStickyState = () => {
    const scrollPosition = window.scrollY;
    const navigation = header.querySelector('.site-navigation');
    const shouldBeSticky = isHomePage && hero && navigation && !mobileBreakpoint.matches
      ? hero.getBoundingClientRect().bottom <= navigation.getBoundingClientRect().bottom + 1
      : scrollPosition > 48;
    header.classList.toggle('is-sticky', Boolean(shouldBeSticky));

    if (scrollPosition > 96) {
      hasLeftPageTop = true;
    } else if (scrollPosition <= 1 && hasLeftPageTop) {
      hasLeftPageTop = false;
      window.MotionSystem?.headerIn(header);
    }

    scrollUpdatePending = false;
  };

  window.addEventListener('scroll', () => {
    if (!scrollUpdatePending) {
      window.requestAnimationFrame(updateStickyState);
      scrollUpdatePending = true;
    }
  }, { passive: true });

  window.addEventListener('resize', () => {
    if (!scrollUpdatePending) {
      window.requestAnimationFrame(updateStickyState);
      scrollUpdatePending = true;
    }
  }, { passive: true });

  updateStickyState();

  if (window.scrollY <= 1) {
    window.MotionSystem?.headerIn(header);
  }
}
