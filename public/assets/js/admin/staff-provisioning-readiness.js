/* Phase 4D: read-only provisioning preflight, no account mutations. */
(() => {
  "use strict";
  const root = document.querySelector("[data-staff-requests-live]");
  if (!root) return;
  root.addEventListener("click", async (event) => {
    const button = event.target.closest("[data-srl-readiness-url]");
    if (!button || !root.contains(button)) return;
    const target = button.parentElement?.querySelector("[data-srl-readiness-result]");
    const url = button.getAttribute("data-srl-readiness-url");
    if (!target || !url) return;
    button.disabled = true;
    target.textContent = "Checking account provisioning prerequisites…";
    try {
      const response = await fetch(url, { credentials: "same-origin", cache: "no-store", headers: { "Accept": "application/json" } });
      if (!response.ok) throw new Error("Readiness check failed (HTTP " + response.status + ")");
      const data = await response.json();
      if (!data || !Array.isArray(data.checks) || data.can_create_account !== false) throw new Error("Unexpected readiness response");
      const heading = document.createElement("p");
      heading.textContent = data.message || "Account creation is not enabled.";
      const list = document.createElement("ul");
      for (const item of data.checks) {
        const li = document.createElement("li");
        li.textContent = (item.ok ? "PASS: " : "BLOCKED: ") + String(item.label || "Check");
        li.className = item.ok ? "srl-ready-ok" : "srl-ready-blocked";
        list.appendChild(li);
      }
      target.replaceChildren(heading, list);
    } catch (err) {
      target.textContent = "Could not load provisioning readiness. Please retry.";
    } finally {
      button.disabled = false;
    }
  });
})();
