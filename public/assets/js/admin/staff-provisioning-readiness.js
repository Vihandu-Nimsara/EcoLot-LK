/* Phase 4D: read-only provisioning preflight, no account mutations. */
(() => {
  "use strict";
  const root = document.querySelector("[data-staff-requests-live]");
  if (!root) return;
  const messages = {
    approval: ["Request approved", "Approve the request before creating an account."],
    approval_audit: ["Approval verified", "The approval has no matching audit record. Review the approval history."],
    not_provisioned: ["No account linked", "This request already has a linked account."],
    applicant_data: ["Role and contact details verified", "Review the applicant’s role and contact details."],
    no_duplicate: ["Contact details available", "The mobile number or email is already registered."],
    activation_table: ["Activation storage available", "Account activation storage is unavailable. Contact the system operator."],
    secure_delivery: ["SMS activation available", "SMS activation is unavailable. Contact the system operator."],
  };

  root.addEventListener("click", async (event) => {
    const button = event.target.closest("[data-srl-readiness-url]");
    if (!button || !root.contains(button)) return;
    const target = button.parentElement?.querySelector("[data-srl-readiness-result]");
    const url = button.getAttribute("data-srl-readiness-url");
    if (!target || !url) return;
    button.disabled = true;
    target.textContent = "Checking account eligibility…";
    try {
      const response = await fetch(url, { credentials: "same-origin", cache: "no-store", headers: { "Accept": "application/json" } });
      if (!response.ok) throw new Error("Readiness check failed (HTTP " + response.status + ")");
      const data = await response.json();
      if (!data || !Array.isArray(data.checks) || data.can_create_account !== false) throw new Error("Unexpected readiness response");
      const heading = document.createElement("p");
      heading.textContent = data.message || "Account creation is not enabled.";
      const list = document.createElement("ul");
      const passed = (key) => data.checks.some((item) => item.key === key && item.ok === true);
      for (const item of data.checks) {
        const li = document.createElement("li");
        const duplicateCheckSkipped = item.key === "no_duplicate" && !item.ok
          && (!passed("applicant_data") || !passed("not_provisioned"));
        li.textContent = duplicateCheckSkipped
          ? "Contact availability was not checked. Resolve the role, contact, or linked-account result first."
          : messages[item.key]?.[item.ok ? 0 : 1] ?? String(item.label || "Check");
        li.className = item.ok ? "srl-ready-ok" : "srl-ready-blocked";
        list.appendChild(li);
      }
      target.replaceChildren(heading, list);
    } catch (err) {
      target.textContent = "Could not check account eligibility. Please retry.";
    } finally {
      button.disabled = false;
    }
  });
})();
