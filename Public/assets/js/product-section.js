// Regroupe les interactions communes à toutes les cartes et fiches produit.
(() => {
  const quickViewHost = document.querySelector("[data-quick-view-host]");

  // Affiche un retour discret après une action de l'utilisateur.
  const notify = (title, icon = "success") => {
    window.MotionSystem?.fire({
      toast: true,
      position: "bottom-end",
      icon,
      title,
      showConfirmButton: false,
      timer: 2200,
      timerProgressBar: true,
    });
  };

  // Maintient la quantité dans les limites autorisées par le produit.
  const normalizeQuantity = (input, value) => {
    const minimum = Number(input.min) || 1;
    const maximum = Number(input.max) || Number.MAX_SAFE_INTEGER;
    return Math.min(maximum, Math.max(minimum, Number(value) || minimum));
  };

  // Remplace l'image principale et synchronise l'état des miniatures.
  const changeGalleryImage = (thumbnail) => {
    const gallery = thumbnail.closest(
      ".quick-view__gallery, .product-detail__media",
    );
    const mainImage = gallery?.querySelector("[data-gallery-main]");
    if (!mainImage) {
      return;
    }

    mainImage.src = thumbnail.dataset.imageSrc;
    mainImage.alt = thumbnail.dataset.imageAlt;
    gallery.querySelectorAll("[data-gallery-thumbnail]").forEach((button) => {
      const active = button === thumbnail;
      button.classList.toggle("is-active", active);
      button.setAttribute("aria-pressed", String(active));
    });
  };

  // Reflète l'état réel des favoris sur tous les boutons visibles.
  const syncFavoriteButtons = (root = document) => {
    if (!window.FavoriteStore) {
      return;
    }

    root
      .querySelectorAll("[data-product-action='favorite']")
      .forEach((button) => {
        const productCard = button.closest("[data-product-card]");
        const productId = Number(productCard?.dataset.productId);
        const active = window.FavoriteStore.has(productId);
        const productName =
          productCard
            ?.querySelector(
              ".product-card__title, .quick-view__title, .product-detail__title",
            )
            ?.textContent?.trim() || "ce produit";
        button.setAttribute("aria-pressed", String(active));
        button.setAttribute(
          "aria-label",
          `${active ? "Retirer" : "Ajouter"} ${productName} ${active ? "des" : "aux"} favoris`,
        );
        button.classList.toggle("is-active", active);
      });
  };

  // Ajoute ou retire un produit des favoris puis informe l'utilisateur.
  const toggleFavorite = async (button, productCard) => {
    button.disabled = true;
    button.setAttribute("aria-busy", "true");

    try {
      if (!window.FavoriteStore) {
        throw new Error("Les favoris ne sont pas disponibles pour le moment.");
      }

      const active = await window.FavoriteStore.toggle(
        Number(productCard.dataset.productId),
      );
      button.setAttribute("aria-pressed", String(active));
      button.classList.toggle("is-active", active);
      syncFavoriteButtons(productCard);
      notify(
        active ? "Produit ajouté aux favoris" : "Produit retiré des favoris",
        active ? "success" : "info",
      );

      if (active) {
        window.AuthPrompt?.favoriteSaved();
      }
    } catch (error) {
      notify(
        error?.message || "Impossible de modifier ce favori.",
        "error",
      );
    } finally {
      button.disabled = false;
      button.removeAttribute("aria-busy");
    }
  };

  // Confirme l'ajout uniquement après la réponse positive du serveur.
  const confirmCart = async (button, productCard) => {
    const quantity =
      Number(productCard.querySelector("[data-quantity-input]")?.value) || 1;
    const variantId = Number(productCard.dataset.productVariantId);

    button.disabled = true;
    button.setAttribute("aria-busy", "true");

    try {
      if (!window.CartStore) {
        throw new Error("Le panier n'est pas disponible pour le moment.");
      }

      if (!Number.isInteger(variantId) || variantId < 1) {
        throw new Error("Choisissez toutes les options avant l'ajout au panier.");
      }

      await window.CartStore.add(variantId, quantity);
      button.classList.remove("is-feedback");
      window.requestAnimationFrame(() => button.classList.add("is-feedback"));
      window.setTimeout(() => button.classList.remove("is-feedback"), 500);
      notify(
        `${quantity} × ${button.dataset.productName || "Produit"} ajouté au panier`,
      );
    } catch (error) {
      notify(
        error?.message || "Impossible d'ajouter ce produit au panier.",
        "error",
      );
    } finally {
      button.disabled = false;
      button.removeAttribute("aria-busy");
    }
  };

  const buyNow = async (button, card) => {
    if (button.disabled) return;
    const quantity = Number(card.querySelector('[data-quantity-input]')?.value ?? 1);
    const variantId = Number(card.dataset.productVariantId);
    if (!Number.isInteger(quantity) || quantity < 1 || quantity > 99 || !Number.isInteger(variantId) || variantId < 1) {
      notify('Sélectionnez une version et une quantité valide.', 'error'); return;
    }
    button.disabled = true; button.setAttribute('aria-busy', 'true');
    let leaving = false;
    try {
      const body = new FormData();
      body.set('_token', document.querySelector('meta[name="csrf-token"]')?.content || '');
      body.set('productId', card.dataset.productId);
      body.set('variantId', String(variantId)); body.set('quantity', String(quantity));
      const response = await fetch('/api/checkout/acheter-maintenant', {method: 'POST', body, headers: {Accept: 'application/json'}});
      const result = await response.json();
      if (!response.ok) throw new Error(result.error || 'Achat indisponible.');
      leaving = true; window.location.assign(result.url);
    } catch (error) { notify(error.message || 'Achat indisponible. Réessayez.', 'error'); }
    finally { if (!leaving) button.disabled = false; button.removeAttribute('aria-busy'); }
  };

  // Ferme l'aperçu une seule fois, après son animation de sortie.
  const closeQuickView = (dialog) => {
    if (!dialog?.open || dialog.dataset.closing === "true") {
      return;
    }

    dialog.dataset.closing = "true";
    dialog.classList.add("is-closing");
    const finish = () => dialog.close();

    if (window.MotionSystem) {
      window.MotionSystem.modalOut(dialog, finish);
    } else {
      finish();
    }
  };

  // Ouvre la modale et rend ensuite le focus au bouton d'origine.
  const revealQuickView = (dialog, trigger) => {
    dialog.showModal();
    dialog.addEventListener("cancel", (event) => {
      event.preventDefault();
      closeQuickView(dialog);
    });
    dialog.addEventListener(
      "close",
      () => {
        if (quickViewHost) {
          quickViewHost.innerHTML = "";
        }

        if (trigger?.isConnected) {
          trigger.focus();
        }
      },
      { once: true },
    );

    window.MotionSystem?.modalIn(dialog);
  };

  // Charge l'aperçu depuis le serveur sans recharger la page courante.
  const openQuickView = async (productId, button) => {
    if (!quickViewHost || button.disabled) {
      return;
    }

    const isFallbackLink = button.tagName === "A";
    const fallbackLink = isFallbackLink ? button.href : "";
    if (!isFallbackLink) button.disabled = true;
    button.setAttribute("aria-busy", "true");
    try {
      const response = await fetch(
        `/api/produit/apercu?id=${encodeURIComponent(productId)}`,
        { headers: { Accept: "application/json" } },
      );
      if (!response.ok) {
        throw new Error("Aperçu indisponible");
      }
      const result = await response.json();
      quickViewHost.innerHTML = result.html;
      window.VariantPicker?.initialize(quickViewHost);
      window.lucide?.createIcons();
      syncFavoriteButtons(quickViewHost);
      const dialog = quickViewHost.querySelector("[data-quick-view-dialog]");
      if (dialog) {
        revealQuickView(dialog, button);
      }
    } catch {
      if (fallbackLink) {
        window.location.assign(fallbackLink);
      } else {
        notify("Impossible d’afficher ce produit", "error");
      }
    } finally {
      if (!isFallbackLink) button.disabled = false;
      button.removeAttribute("aria-busy");
    }
  };

  // Les options sont chargées au premier clic afin de ne pas multiplier les requêtes du catalogue.
  const toggleInlineVariantPicker = async (trigger, root) => {
    if (trigger.getAttribute('aria-busy') === 'true') return;
    const panel = root.querySelector('[data-variant-picker-panel]');
    const slot = panel?.querySelector('[data-variant-picker-slot]');
    if (!panel || !slot) {
      if (trigger.href) window.location.assign(trigger.href);
      return;
    }
    if (!panel.hidden) {
      panel.hidden = true;
      root.classList.remove('is-variant-picker-open');
      trigger.setAttribute('aria-expanded', 'false');
      trigger.focus();
      return;
    }

    panel.hidden = false;
    root.classList.add('is-variant-picker-open');
    trigger.setAttribute('aria-expanded', 'true');
    if (slot.dataset.loaded !== 'true') {
      trigger.setAttribute('aria-busy', 'true');
      slot.textContent = 'Chargement des options…';
      try {
        const response = await fetch(
          `/api/produit/options?id=${encodeURIComponent(root.dataset.productId)}`,
          { headers: { Accept: 'application/json' } },
        );
        if (!response.ok) throw new Error('Options indisponibles');
        const result = await response.json();
        if (typeof result.html !== 'string' || result.html === '') throw new Error('Options indisponibles');
        slot.innerHTML = result.html;
        slot.dataset.loaded = 'true';
        window.VariantPicker?.initialize(root);
        window.lucide?.createIcons();
      } catch {
        panel.hidden = true;
        root.classList.remove('is-variant-picker-open');
        trigger.setAttribute('aria-expanded', 'false');
        if (trigger.href) window.location.assign(trigger.href);
        else notify('Impossible de charger les options. Réessayez.', 'error');
      } finally {
        trigger.removeAttribute('aria-busy');
      }
    }
    if (!panel.hidden) slot.querySelector('[data-variant-option]')?.focus();
  };

  document.addEventListener("change", (event) => {
    if (event.target.matches("[data-quantity-input]")) {
      event.target.value = String(
        normalizeQuantity(event.target, event.target.value),
      );
    }
  });

  // Une seule écoute gère les actions des cartes ajoutées maintenant ou plus tard.
  document.addEventListener("click", (event) => {
    const pickerClose = event.target.closest('[data-variant-picker-close]');
    if (pickerClose) {
      const root = pickerClose.closest('[data-product-card]');
      const panel = pickerClose.closest('[data-variant-picker-panel]');
      const trigger = root?.querySelector('[data-product-action="variant-picker-toggle"]');
      if (panel) panel.hidden = true;
      root?.classList.remove('is-variant-picker-open');
      trigger?.setAttribute('aria-expanded', 'false');
      trigger?.focus();
      return;
    }

    const closeButton = event.target.closest("[data-quick-view-close]");
    if (closeButton) {
      closeQuickView(closeButton.closest("dialog"));
      return;
    }

    const dialog = event.target.closest("[data-quick-view-dialog]");
    if (dialog && event.target === dialog) {
      closeQuickView(dialog);
      return;
    }

    const thumbnail = event.target.closest("[data-gallery-thumbnail]");
    if (thumbnail) {
      changeGalleryImage(thumbnail);
      return;
    }

    const quantityButton = event.target.closest("[data-quantity-change]");
    if (quantityButton) {
      const input = quantityButton
        .closest(".quantity-control")
        ?.querySelector("[data-quantity-input]");
      if (input) {
        input.value = String(
          normalizeQuantity(
            input,
            Number(input.value) + Number(quantityButton.dataset.quantityChange),
          ),
        );
      }
      return;
    }

    const actionButton = event.target.closest("[data-product-action]");
    const productCard = actionButton?.closest("[data-product-card]");
    if (!actionButton || !productCard) {
      return;
    }

    const action = actionButton.dataset.productAction;
    if (action === "favorite") {
      toggleFavorite(actionButton, productCard);
    } else if (action === "variant-picker-toggle") {
      if (actionButton.tagName === "A") event.preventDefault();
      toggleInlineVariantPicker(actionButton, productCard);
    } else if (action === "cart") {
      confirmCart(actionButton, productCard);
    } else if (action === "buy-now") {
      if (actionButton.hasAttribute("data-buy-now-opens-quick-view")) {
        openQuickView(productCard.dataset.productId, actionButton);
      } else {
        buyNow(actionButton, productCard);
      }
    } else if (action === "quick-view") {
      if (actionButton.tagName === "A") event.preventDefault();
      openQuickView(productCard.dataset.productId, actionButton);
    }

    productCard
      .closest("[data-product-section]")
      ?.dispatchEvent(
        new CustomEvent("product:action", {
          bubbles: true,
          detail: { action, productId: productCard.dataset.productId },
        }),
      );
  });

  window.addEventListener("favorites:updated", () => syncFavoriteButtons());
  window.addEventListener("favorites:sync", () => syncFavoriteButtons());
  syncFavoriteButtons();
})();
