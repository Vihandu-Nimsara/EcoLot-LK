# Phase 4E-B — Delivery simulation (not production)

This integration exercise validates the transition from an approved, audited staff request to a PENDING account, transient activation code, simulated submission outcome, and a manual rejection-only token reissue. Tests use injected fake transport and disposable databases. There are no HTTP routes or real SMS sends.

### Hard stop before production

A provider-accepted response does not prove handset delivery. A timeout is ambiguous and must not be treated as a definite rejection. To prevent account lockout or duplicate SMS and permit safe recovery after a crash, production needs a persisted dispatch/outbox state machine before enabling any Admin provisioning button. Reusing the raw `AdminStaffService::createStaff` is prohibited because it immediately activates users.

The current `staff_account_requests.sms_delivery_status` is suitable for a simple display, not a complete multi-attempt delivery ledger. Do not claim this simulation is the finished delivery integration.
