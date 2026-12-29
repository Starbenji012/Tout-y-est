(() => {
  const clocks = new WeakMap();
  let reloading = false;
  const register = (scope) => {
    const candidates = [];
    if (scope.matches?.("[data-promotion-end][data-promotion-server-now]")) candidates.push(scope);
    candidates.push(...(scope.querySelectorAll?.("[data-promotion-end][data-promotion-server-now]") || []));
    candidates.forEach((element) => {
      if (clocks.has(element)) return;
      const end = Date.parse(element.dataset.promotionEnd || "");
      const serverNow = Date.parse(element.dataset.promotionServerNow || "");
      if (Number.isFinite(end) && Number.isFinite(serverNow)) clocks.set(element, { end, serverNow, startedAt: performance.now() });
    });
  };
  register(document);
  const render = () => {
    let expired = false;
    document.querySelectorAll("[data-promotion-end][data-promotion-server-now]").forEach((element) => {
      const clock = clocks.get(element);
      if (!clock) return;
      const { end, serverNow } = clock;
      const elapsed = Math.max(0, performance.now() - clock.startedAt);
      const remaining = Math.ceil((end - serverNow - elapsed) / 1000);
      if (remaining <= 0) {
        expired = true;
        return;
      }
      const soon = remaining < 24 * 60 * 60;
      const cardNote = element.matches("[data-promotion-card-note]");
      if (cardNote) {
        element.hidden = !soon;
        return;
      }
      if (!element.matches("[data-promotion-countdown]")) return;
      element.hidden = false;
      if (element.matches("[data-promotion-banner-countdown]")) {
        const days = Math.floor(remaining / 86400);
        const hours = Math.floor((remaining % 86400) / 3600);
        const minutes = Math.floor((remaining % 3600) / 60);
        const seconds = remaining % 60;
        const units = {
          "[data-promotion-days]": String(days).padStart(2, "0"),
          "[data-promotion-hours]": String(hours).padStart(2, "0"),
          "[data-promotion-minutes]": String(minutes).padStart(2, "0"),
          "[data-promotion-seconds]": String(seconds).padStart(2, "0"),
        };
        Object.entries(units).forEach(([selector, value]) => {
          const output = element.querySelector(selector);
          if (output) output.textContent = value;
        });
        return;
      }
      const output = element.querySelector("[data-promotion-countdown-value]");
      if (output) {
        const days = Math.floor(remaining / 86400);
        const hours = Math.floor((remaining % 86400) / 3600);
        const minutes = Math.floor((remaining % 3600) / 60);
        const seconds = remaining % 60;
        output.textContent = (days > 0 ? days + " j " : "") + String(hours).padStart(2, "0") + " h " + String(minutes).padStart(2, "0") + " min " + String(seconds).padStart(2, "0") + " s";
      }
    });
    if (expired && !reloading) {
      reloading = true;
      window.location.reload();
    }
  };
  if (typeof MutationObserver === "function") {
    new MutationObserver((records) => records.forEach((record) => record.addedNodes.forEach((node) => {
      if (node.nodeType === Node.ELEMENT_NODE) register(node);
    }))).observe(document.documentElement, { childList: true, subtree: true });
  }
  render();
  window.setInterval(render, 1000);
})();
