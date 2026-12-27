/** Phase 4K-B simulated DOM contract: no browser, network, database or SMS. */
"use strict";
const assert = require("node:assert/strict");
const fs = require("node:fs");
const path = require("node:path");
const vm = require("node:vm");
const code = fs.readFileSync(path.join(__dirname, "../public/assets/js/admin/staff-admin-provision-phase4k.js"), "utf8");

function setup(fakeFetch) {
  const handlers = {};
  const status = {
    textContent: "",
    isError: false,
    classList: {
      add(name) { if (name === "is-error") status.isError = true; },
      remove(name) { if (name === "is-error") status.isError = false; },
    },
  };
  const button = { disabled: false };
  const confirmation = { checked: true };
  const account = { textContent: "Not created" };
  const sms = { textContent: "SMS: NOT QUEUED" };
  const row = {
    querySelector(selector) {
      if (selector === "[data-srl-account-status]") return account;
      if (selector === "[data-srl-sms-status]") return sms;
      return null;
    },
  };
  const form = {
    action: "https://ecolot.test/admin/staff-requests/42/provision",
    dataset: {},
    reportValidity: () => true,
    querySelector(selector) {
      if (selector === "[data-srl-stage-submit]") return button;
      if (selector === "[data-srl-stage-result]") return status;
      if (selector === 'input[name="confirm_provision"]') return confirmation;
      return null;
    },
    closest(selector) { return selector === "tr" ? row : null; },
  };
  const root = {
    contains(what) { return what === form; },
    addEventListener(kind, handler) { handlers[kind] = handler; },
  };
  class FakeFormData { constructor(item) { assert.equal(item, form); } }
  vm.runInNewContext(code, {
    document: { querySelector: () => root },
    fetch: fakeFetch,
    FormData: FakeFormData,
    Error, Number,
  });
  const event = {
    target: { closest(selector) { return selector === "form[data-srl-stage-form]" ? form : null; } },
    preventDefault() { this.prevented = true; },
  };
  return { handlers, event, form, status, button, confirmation, account, sms };
}
const jsonResponse = (status, json, contentType = "application/json; charset=utf-8") => ({
  status,
  ok: status >= 200 && status < 300,
  headers: { get: () => contentType },
  json: async () => json,
});
async function run() {
  let count = 0;
  let resolveFetch;
  const success = setup((_url, opts) => {
    count++;
    assert.equal(opts.method, "POST");
    assert.equal(opts.credentials, "same-origin");
    assert.equal(opts.redirect, "manual");
    assert.equal(opts.headers.Accept, "application/json");
    return new Promise((resolve) => { resolveFetch = resolve; });
  });
  const first = success.handlers.submit(success.event);
  const concurrent = success.handlers.submit(success.event);
  await concurrent;
  assert.equal(count, 1, "Concurrent submissions must not duplicate POST");
  resolveFetch(jsonResponse(201, {
    account_status: "PENDING", sms_outbox_status: "STAGED_NOT_SENT", user_id: 23,
    activation_code: "NEVER-EXPOSE-THIS", encryption_key: "PRIVATE-KEY",
  }));
  await first;
  assert.equal(success.button.disabled, true);
  assert.equal(success.account.textContent, "Account #23");
  assert.match(success.sms.textContent, /NOT SENT/);
  assert.equal(success.status.textContent.includes("NEVER-EXPOSE-THIS"), false);
  assert.equal(success.status.textContent.includes("PRIVATE-KEY"), false);
  assert.equal(success.confirmation.checked, false);
  await success.handlers.submit(success.event);
  assert.equal(count, 1, "Successful staging cannot be submitted again in current UI");
  console.log("PASS: Atomic visual state, safe response handling and duplicate-submit lock");

  let failures = 0;
  const denied = setup(async () => {
    failures++;
    return jsonResponse(503, { error: "Staff test provisioning is disabled." });
  });
  await denied.handlers.submit(denied.event);
  assert.equal(failures, 1);
  assert.equal(denied.button.disabled, false);
  assert.equal(denied.status.isError, true);
  assert.match(denied.status.textContent, /disabled/);
  console.log("PASS: Controlled denial restores action with safe error message");

  let requestCount = 0;
  const unchecked = setup(async () => { requestCount++; return jsonResponse(201, {}); });
  unchecked.confirmation.checked = false;
  await unchecked.handlers.submit(unchecked.event);
  assert.equal(requestCount, 0);
  console.log("PASS: Unchecked confirmation cannot initiate client POST");

  const html = setup(async () => jsonResponse(200, null, "text/html"));
  await html.handlers.submit(html.event);
  assert.equal(html.status.isError, true);
  assert.match(html.status.textContent, /session or server response/);
  console.log("PASS: Non-JSON session/redirect result rejected");
  console.log("ALL PHASE 4K-B SIMULATED UI TESTS PASSED. NO NETWORK OR SMS USED.");
}
run().catch(error => { console.error(error); process.exitCode = 1; });
