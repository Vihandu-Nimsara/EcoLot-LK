/* Phase 4K-B: isolated Admin test-staging UI. Never dispatches SMS. */
(() => {
  "use strict";
  const root = document.querySelector("[data-staff-requests-live]");
  if (!root) return;

  root.addEventListener("submit", async (event) => {
    const form = event.target.closest("form[data-srl-stage-form]");
    if (!form || !root.contains(form)) return;
    event.preventDefault();
    if (!form.reportValidity() || form.dataset.srlBusy === "1") return;

    const button = form.querySelector("[data-srl-stage-submit]");
    const result = form.querySelector("[data-srl-stage-result]");
    const confirmation = form.querySelector('input[name="confirm_provision"]');
    if (!button || button.disabled || !result || !confirmation || !confirmation.checked) return;

    const live = confirmation.value === "PROVISION_LIVE_STAFF";
    const accountLabel = live ? "Staff account" : "Test account";
    form.dataset.srlBusy = "1";
    button.disabled = true;
    result.classList.remove("is-error");
    result.textContent = live ? "Staging staff account…" : "Staging test account…";
    let success = false;
    try {
      const response = await fetch(form.action, {
        method: "POST",
        credentials: "same-origin",
        cache: "no-store",
        redirect: "manual",
        headers: { Accept: "application/json" },
        body: new FormData(form),
      });
      const contentType = response.headers.get("content-type") || "";
      if (!contentType.includes("application/json")) throw new Error("The session or server response is unavailable. Reload and try again.");
      const data = await response.json();
      if (!response.ok) throw new Error(typeof data?.error === "string" ? data.error : "Provisioning failed. Check the request and retry.");
      if (response.status !== 201 || data?.account_status !== "PENDING"
          || data?.sms_outbox_status !== "STAGED_NOT_SENT"
          || !Number.isSafeInteger(data.user_id) || data.user_id < 1) {
        throw new Error("Unexpected staging result. Reload and verify the request before retrying.");
      }
      const row = form.closest("tr");
      const accountStatus = row?.querySelector("[data-srl-account-status]");
      const smsStatus = row?.querySelector("[data-srl-sms-status]");
      if (accountStatus) accountStatus.textContent = "Account #" + data.user_id;
      if (smsStatus) smsStatus.textContent = live ? "SMS: NOT SENT (outbox staged)" : "SMS: NOT SENT (test outbox staged)";
      result.textContent = accountLabel + " #" + data.user_id + " staged as PENDING. One-time code is stored securely for future dispatch; NO SMS was sent. Reload to inspect the linked account.";
      confirmation.checked = false;
      success = true;
    } catch (error) {
      result.classList.add("is-error");
      result.textContent = error instanceof Error ? error.message : "Account staging failed. Reload and check status.";
    } finally {
      delete form.dataset.srlBusy;
      if (!success) button.disabled = false;
    }
  });
})();
