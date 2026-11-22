/* EcoLot LK — Admin staff request workflow preview (browser-only). */
(() => {
  "use strict";
  const root = document.querySelector("[data-staff-requests-preview]");
  if (!root) return;
  const $ = (selector) => root.querySelector(selector);
  const table = $("[data-sar-rows]");
  const dialog = $("[data-sar-dialog]");
  const modalBody = $("[data-sar-dialog-body]");
  const modalTitle = $("[data-sar-dialog-title]");
  const storageKey = "ecolot-admin-request-preview-v1";
  const samples = [
    { id: "DEMO-1001", name: "Demo Officer One", email: "officer.one@example.test", phone: "0770000101", role: "MUNICIPAL_OFFICER", organization: "Colombo Municipal Council (Demo)", employeeRef: "DEMO-CMC-001", status: "PENDING", provisioned: false, smsSent: false, firstLogin: false, rejectionReason: "", verified: false },
    { id: "DEMO-1002", name: "Demo Collector Two", email: "collector.two@example.test", phone: "0770000202", role: "COLLECTOR", organization: "Galle Municipal Council (Demo)", employeeRef: "DEMO-GMC-002", status: "PENDING", provisioned: false, smsSent: false, firstLogin: false, rejectionReason: "", verified: false },
    { id: "DEMO-1003", name: "Demo Officer Three", email: "officer.three@example.test", phone: "0710000303", role: "MUNICIPAL_OFFICER", organization: "Kandy Municipal Council (Demo)", employeeRef: "DEMO-KMC-003", status: "APPROVED", provisioned: false, smsSent: false, firstLogin: false, rejectionReason: "", verified: true }
  ];
  const clone = (data) => JSON.parse(JSON.stringify(data));
  function load() {
    try {
      const saved = JSON.parse(sessionStorage.getItem(storageKey) || "null");
      if (Array.isArray(saved) && saved.every(isValidRequest)) return saved;
    } catch (_) { /* Storage may be blocked; memory-only preview still works. */ }
    return clone(samples);
  }
  const validRoles = ["MUNICIPAL_OFFICER", "COLLECTOR"];
  function isValidRequest(r) {
    return r && typeof r.id === "string" && typeof r.name === "string" && typeof r.email === "string" && typeof r.phone === "string" && typeof r.organization === "string" && typeof r.employeeRef === "string" && validRoles.includes(r.role) && ["PENDING", "APPROVED", "REJECTED"].includes(r.status) && typeof r.provisioned === "boolean" && typeof r.smsSent === "boolean" && typeof r.firstLogin === "boolean";
  }
  let requests = load();
  const esc = (value) => String(value ?? "").replace(/[&<>"']/g, (c) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" })[c]);
  const roleText = (role) => role === "MUNICIPAL_OFFICER" ? "Municipal Officer" : "Collector";
  const statusText = (r) => r.firstLogin ? "First login complete" : r.smsSent ? "SMS preview sent" : r.provisioned ? "Provisioned (demo)" : "Not created";
  const note = (message) => { $("[data-sar-result]").textContent = message; };
  function save(message = "") {
    try { sessionStorage.setItem(storageKey, JSON.stringify(requests)); } catch (_) { /* nonpersistent fallback */ }
    render();
    if (message) note(message);
  }
  function render() {
    for (const [type, count] of Object.entries({ total: requests.length, pending: requests.filter((r) => r.status === "PENDING").length, approved: requests.filter((r) => r.status === "APPROVED").length, rejected: requests.filter((r) => r.status === "REJECTED").length })) {
      $(`[data-sar-count="${type}"]`).textContent = String(count);
    }
    const search = ($("[data-sar-search]").value || "").trim().toLowerCase();
    const role = $("[data-sar-role]").value;
    const status = $("[data-sar-status]").value;
    const filtered = requests.filter((r) => (!role || r.role === role) && (!status || r.status === status) && (!search || [r.id, r.name, r.email, r.phone, r.organization, r.employeeRef].join(" ").toLowerCase().includes(search)));
    table.innerHTML = filtered.map((r) => `<tr><td><strong>${esc(r.name)}</strong><small>${esc(r.id)} · ${esc(r.email)}</small></td><td>${esc(roleText(r.role))}</td><td>${esc(r.organization)}</td><td><span class="sar-status sar-${r.status.toLowerCase()}">${esc(r.status)}</span></td><td>${esc(statusText(r))}</td><td><button type="button" class="sar-table-btn" data-sar-action="review" data-request-id="${esc(r.id)}">Review</button></td></tr>`).join("");
    $("[data-sar-empty]").hidden = filtered.length > 0;
  }
  function showModal(title, html, onSubmit = null, submitLabel = "Continue") {
    modalTitle.textContent = title;
    modalBody.innerHTML = `<form data-sar-form>${html}<div class="sar-dialog-actions"><button type="button" class="sar-secondary" data-sar-close>Close</button>${onSubmit ? `<button class="sar-primary" type="submit">${esc(submitLabel)}</button>` : ""}</div></form>`;
    const form = $("[data-sar-form]");
    if (onSubmit) form.addEventListener("submit", (event) => {
      event.preventDefault();
      if (!form.reportValidity()) return;
      onSubmit(new FormData(form));
    });
    if (typeof dialog.showModal === "function") dialog.showModal();
    else dialog.setAttribute("open", "");
  }
  function closeModal() {
    if (typeof dialog.close === "function") dialog.close();
    else dialog.removeAttribute("open");
  }
  function readRequest(id) { return requests.find((r) => r.id === id); }
  function details(r) {
    return `<dl class="sar-details"><dt>Reference</dt><dd>${esc(r.id)}</dd><dt>Applicant</dt><dd>${esc(r.name)}</dd><dt>Role</dt><dd>${esc(roleText(r.role))}</dd><dt>Mobile</dt><dd>${esc(r.phone)}</dd><dt>Email</dt><dd>${esc(r.email)}</dd><dt>Organization</dt><dd>${esc(r.organization)}</dd><dt>Employee / appointment reference</dt><dd>${esc(r.employeeRef)}</dd><dt>Review status</dt><dd>${esc(r.status)}</dd><dt>Account access</dt><dd>${esc(statusText(r))}</dd>${r.rejectionReason ? `<dt>Review reason</dt><dd>${esc(r.rejectionReason)}</dd>` : ""}</dl>`;
  }
  function review(id) {
    const r = readRequest(id);
    if (!r) return;
    let actions = "";
    if (r.status === "PENDING") {
      actions = `<p class="sar-guidance">Verify the applicant's identity and official assignment independently with their Local Authority. Google Form responses alone are not proof of employment.</p><div class="sar-decision-row"><button class="sar-primary" type="button" data-sar-action="approve" data-request-id="${esc(r.id)}">Approve Request</button><button class="sar-secondary" type="button" data-sar-action="reject" data-request-id="${esc(r.id)}">Reject Request</button></div>`;
    } else if (r.status === "APPROVED") {
      if (!r.provisioned) actions = `<p class="sar-guidance">Approval recorded in demo. Account creation is a separate simulated step.</p><div class="sar-decision-row"><button class="sar-primary" type="button" data-sar-action="provision" data-request-id="${esc(r.id)}">Create Account (Demo)</button></div>`;
      else if (!r.smsSent) actions = `<p class="sar-guidance">Demo account prepared. No database user was created.</p><div class="sar-decision-row"><button class="sar-primary" type="button" data-sar-action="sms" data-request-id="${esc(r.id)}">Send SMS (Preview)</button></div>`;
      else if (!r.firstLogin) actions = `<p class="sar-guidance">Demo SMS marked as sent. No SMS left this browser.</p><div class="sar-decision-row"><button class="sar-primary" type="button" data-sar-action="first-login" data-request-id="${esc(r.id)}">Simulate First Login</button></div>`;
      else actions = `<p class="sar-success">Demo onboarding completed. The real account and password remain unchanged.</p>`;
    } else actions = `<p class="sar-guidance">Rejected request: no account can be provisioned from this application.</p>`;
    showModal("Account Request Review", details(r) + actions);
  }
  function newRequest() {
    const fields = `<p class="sar-guidance">This simulates a new Google Form response. Enter fictional details only; this is not connected to Google Forms.</p><div class="sar-form-grid"><label>Full name *<input name="name" maxlength="120" autocomplete="off" required></label><label>Requested staff role *<select name="role" required><option value="">Select a role</option><option value="MUNICIPAL_OFFICER">Municipal Officer</option><option value="COLLECTOR">Collector</option></select></label><label>Email *<input name="email" type="email" maxlength="255" autocomplete="off" required></label><label>Mobile number *<input name="phone" type="tel" pattern="[0-9+ ()-]{9,20}" autocomplete="off" required></label><label>Local Authority / organization *<input name="organization" maxlength="150" required></label><label>Employee / appointment reference *<input name="employeeRef" maxlength="80" required></label></div>`;
    showModal("Simulate Google Form Submission", fields, (form) => {
      const value = (key) => String(form.get(key) ?? "").trim();
      const newId = "DEMO-" + String(Math.max(1000, ...requests.map((r) => Number(r.id.replace("DEMO-", "")) || 1000)) + 1);
      const r = { id: newId, name: value("name"), email: value("email"), phone: value("phone"), role: value("role"), organization: value("organization"), employeeRef: value("employeeRef"), status: "PENDING", provisioned: false, smsSent: false, firstLogin: false, rejectionReason: "", verified: false };
      if (!isValidRequest(r) || !r.name || !r.email || !r.organization || !r.employeeRef) { note("Invalid demo form values."); return; }
      requests.unshift(r);
      closeModal();
      save(`Demo request ${r.id} submitted. It is now Pending Review.`);
    }, "Submit Demo Request");
  }
  function approve(id) {
    const r = readRequest(id);
    if (!r || r.status !== "PENDING") return;
    showModal("Confirm Request Approval", details(r) + `<label class="sar-checkbox"><input type="checkbox" name="verified" required> I independently verified this staff member's identity and official appointment (demo confirmation).</label><p class="sar-guidance">Approval does not create a real user account. That step is separate in the preview.</p>`, (form) => {
      if (!form.has("verified")) return;
      r.status = "APPROVED";
      r.verified = true;
      closeModal();
      save(`${r.id} approved in preview.`);
      review(id);
    }, "Confirm Approval");
  }
  function reject(id) {
    const r = readRequest(id);
    if (!r || r.status !== "PENDING") return;
    showModal("Reject Staff Request", details(r) + `<label class="sar-full-field">Reason for rejection *<textarea name="reason" maxlength="500" rows="3" placeholder="Enter verification outcome" required></textarea></label>`, (form) => {
      const reason = String(form.get("reason") || "").trim();
      if (!reason) return;
      r.status = "REJECTED";
      r.rejectionReason = reason;
      closeModal();
      save(`${r.id} rejected in preview.`);
      review(id);
    }, "Confirm Rejection");
  }
  function provision(id) {
    const r = readRequest(id);
    if (!r || r.status !== "APPROVED" || !r.verified || r.provisioned) return;
    showModal("Create Staff Account — Simulation", details(r) + `<p class="sar-guidance">In production, this action will create an authorized account and issue a one-time activation credential. For this prototype, NO database records or passwords are created.</p>`, () => {
      r.provisioned = true;
      closeModal();
      save(`Demo staff account provisioned for ${r.id}. No actual account created.`);
      review(id);
    }, "Simulate Account Creation");
  }
  function sms(id) {
    const r = readRequest(id);
    if (!r || !r.provisioned || r.smsSent) return;
    const message = `EcoLot LK: Your staff account is ready. Login with your registered mobile number. Activation code: DEMO-ONLY. At first login, set a new password. Do not share this code.`;
    showModal("SMS Delivery Preview", `<p class="sar-guidance">The message below is an EXAMPLE ONLY. No SMS will be sent. A real activation code must be unique, single-use, short-lived and securely generated on the server.</p><dl class="sar-details"><dt>To</dt><dd>${esc(r.phone)}</dd><dt>Message</dt><dd>${esc(message)}</dd></dl>`, () => {
      r.smsSent = true;
      closeModal();
      save(`Simulated SMS delivery recorded for ${r.id}; no message sent.`);
      review(id);
    }, "Mark Demo SMS as Sent");
  }
  function firstLogin(id) {
    const r = readRequest(id);
    if (!r || !r.smsSent || r.firstLogin) return;
    showModal("First Login — Simulation", `<p class="sar-guidance">Demo onboarding only: the staff member signs in using the one-time credential, is required to set their own password, then signs in normally. No actual credentials are entered or changed here.</p><ol class="sar-login-steps"><li>Use registered mobile number and one-time activation credential</li><li>Mandatory password setup before workspace access</li><li>Temporary credential invalidated</li><li>Normal staff dashboard access enabled after successful setup</li></ol>`, () => {
      r.firstLogin = true;
      closeModal();
      save(`First-login workflow simulated for ${r.id}. No real password changed.`);
      review(id);
    }, "Complete First Login Demo");
  }
  root.addEventListener("click", (event) => {
    const close = event.target.closest("[data-sar-close]");
    if (close) { closeModal(); return; }
    const btn = event.target.closest("[data-sar-action]");
    if (!btn) return;
    const id = btn.dataset.requestId;
    switch (btn.dataset.sarAction) {
      case "new": newRequest(); break;
      case "reset": showModal("Reset Demonstration?", `<p>Reset all simulated request decisions and return to the original fictional examples? This has no effect on EcoLot LK records.</p>`, () => { requests = clone(samples); $("[data-sar-search]").value = ""; $("[data-sar-role]").value = ""; $("[data-sar-status]").value = ""; closeModal(); save("Demo restored to original examples."); }, "Reset Demo"); break;
      case "review": review(id); break;
      case "approve": closeModal(); approve(id); break;
      case "reject": closeModal(); reject(id); break;
      case "provision": closeModal(); provision(id); break;
      case "sms": closeModal(); sms(id); break;
      case "first-login": closeModal(); firstLogin(id); break;
    }
  });
  dialog.addEventListener("click", (event) => { if (event.target === dialog) closeModal(); });
  for (const selector of ["[data-sar-search]", "[data-sar-role]", "[data-sar-status]"]) $(selector).addEventListener("input", render);
  render();
})();
