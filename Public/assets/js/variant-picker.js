// Partage la résolution des combinaisons enregistrées entre fiche et aperçu.
(() => {
  const setAvailability = (element, message, unavailable) => {
    const icon = element.querySelector("svg, i");
    const replacement = icon?.cloneNode(true);
    if (replacement) {
      replacement.dataset.lucide = unavailable ? "circle-x" : "circle-check";
      element.replaceChildren(replacement, document.createTextNode(message));
      window.lucide?.createIcons();
    } else {
      element.textContent = message;
    }
    element.classList.toggle("is-unavailable", unavailable);
  };

  const initializePicker = (root) => {
    const payload = root.querySelector("[data-variant-payload]");
    if (!payload) return;
    if (root.dataset.variantPickerReady !== "true") {
      root.variantPickerData = JSON.parse(payload.textContent);
      root.dataset.variantPickerReady = "true";
      root.dataset.defaultVariantPrice =
        root.querySelector("[data-variant-price]")?.textContent || "";
      root.dataset.defaultVariantOldPrice =
        root.querySelector("[data-variant-old-price]")?.textContent || "";
      root.dataset.productVariantId = "";
    }
    // Enrichir le select natif seulement si le contrôle accessible commun est chargé.
    root.querySelectorAll("[data-variant-option]").forEach((select) => {
      window.SelectControl?.enhance(select);
    });
  };

  const initialize = (scope = document) => {
    if (scope.matches?.("[data-product-card][data-variant-picker]")) {
      initializePicker(scope);
    }
    scope
      .querySelectorAll?.("[data-product-card][data-variant-picker]")
      .forEach(initializePicker);
  };

  const updateSelection = (root) => {
    const data = root.variantPickerData;
    const selects = [...root.querySelectorAll("[data-variant-option]")];
    const selections = Object.fromEntries(
      selects
        .filter((select) => select.value !== "")
        .map((select) => [select.dataset.optionId, select.value]),
    );
    const complete = selects.length > 0 && selects.every((select) => select.value !== "");
    const addButton = root.querySelector('[data-product-action="cart"]');
    const buyButton = root.querySelector('[data-product-action="buy-now"]');
    const quantity = root.querySelector("[data-quantity-input]");
    const price = root.querySelector("[data-variant-price]");
    const oldPrice = root.querySelector("[data-variant-old-price]");
    const availability = root.querySelector("[data-variant-availability]");
    const sku = root.querySelector("[data-variant-sku]");

    root.dataset.productVariantId = "";
    if (addButton) addButton.disabled = true;
    if (buyButton) buyButton.disabled = true;
    if (sku) {
      sku.textContent = "";
      sku.hidden = true;
    }

    if (!complete) {
      if (price) price.textContent = root.dataset.defaultVariantPrice;
      if (oldPrice) {
        oldPrice.textContent = root.dataset.defaultVariantOldPrice;
        oldPrice.hidden = !root.dataset.defaultVariantOldPrice;
      }
      if (quantity) quantity.max = "99";
      if (availability) {
        setAvailability(
          availability,
          "Sélectionnez toutes les options pour voir la disponibilité.",
          false,
        );
      }
      return;
    }

    const variant = data.variants.find((candidate) =>
      Object.entries(selections).every(
        ([optionId, valueId]) =>
          String(candidate.selection[optionId]) === valueId,
      ) &&
      Object.keys(candidate.selection).length === Object.keys(selections).length,
    );

    if (!variant) {
      if (price) price.textContent = root.dataset.defaultVariantPrice;
      if (oldPrice) {
        oldPrice.textContent = root.dataset.defaultVariantOldPrice;
        oldPrice.hidden = !root.dataset.defaultVariantOldPrice;
      }
      if (quantity) quantity.max = "99";
      if (availability) {
        setAvailability(availability, "Cette combinaison n’existe pas.", true);
      }
      return;
    }

    if (price && variant.price !== null) price.textContent = variant.price;
    if (oldPrice) {
      oldPrice.textContent = variant.oldPrice || "";
      oldPrice.hidden = !variant.oldPrice;
    }
    if (sku) {
      sku.textContent = `SKU : ${variant.sku}`;
      sku.hidden = false;
    }
    if (quantity) {
      quantity.max = String(Math.min(99, Math.max(1, variant.stock)));
      quantity.value = String(
        Math.min(Number(quantity.value) || 1, Number(quantity.max)),
      );
    }

    if (variant.status === "inactive") {
      if (availability) {
        setAvailability(availability, "Cette combinaison est inactive.", true);
      }
      return;
    }
    if (variant.status === "price-unavailable") {
      if (availability) {
        setAvailability(availability, "Le prix de cette version n’est pas disponible.", true);
      }
      return;
    }
    if (variant.status === "out-of-stock") {
      if (availability) {
        setAvailability(availability, "Rupture de stock pour cette combinaison.", true);
      }
      return;
    }

    root.dataset.productVariantId = String(variant.id);
    if (addButton) addButton.disabled = false;
    if (buyButton) buyButton.disabled = buyButton.dataset.buyNowAuthorized !== "true";
    const stockMessage = variant.stock <= 5
      ? `Plus que ${variant.stock} disponible${variant.stock > 1 ? "s" : ""}`
      : "En stock";
    if (availability) setAvailability(availability, stockMessage, false);
  };

  document.addEventListener("change", (event) => {
    if (!event.target.matches("[data-variant-option]")) {
      return;
    }
    const root = event.target.closest("[data-product-card][data-variant-picker]");
    if (root) updateSelection(root);
  });

  window.VariantPicker = Object.freeze({ initialize });
  initialize();
  document.addEventListener("DOMContentLoaded", () => initialize(document), { once: true });
})();
