/* EcoLot LK Admin-only staff request review dialog; no client-side mutation. */
(() => {
  "use strict";
  const root = document.querySelector("[data-staff-requests-live]");
  if (!root) return;
  root.addEventListener("click", (event) => {
    const open = event.target.closest("[data-srl-open]");
    if (open && root.contains(open)) {
      const id = open.getAttribute("data-srl-open");
      const dialog = [...root.querySelectorAll("dialog[data-srl-dialog]")].find(
        (item) => item.getAttribute("data-srl-dialog") === id
      );
      if (!dialog) return;
      if (typeof dialog.showModal === "function") dialog.showModal();
      else dialog.setAttribute("open", "");
      return;
    }
    const close = event.target.closest("[data-srl-close]");
    if (close && root.contains(close)) {
      const dialog = close.closest("dialog");
      if (!dialog) return;
      if (typeof dialog.close === "function") dialog.close();
      else dialog.removeAttribute("open");
    }
  });
  root.querySelectorAll("dialog[data-srl-dialog]").forEach((dialog) => {
    dialog.addEventListener("click", (event) => {
      if (event.target !== dialog) return;
      const bounds = dialog.getBoundingClientRect();
      if (event.clientX < bounds.left || event.clientX > bounds.right ||
          event.clientY < bounds.top || event.clientY > bounds.bottom) dialog.close();
    });
  });
})();
