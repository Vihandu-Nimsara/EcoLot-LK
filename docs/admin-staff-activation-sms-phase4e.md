# EcoLot LK — Phase 4E-A: Staff activation SMS gateway contract

## Scope

This package adds an **isolated Notify.lk activation message adapter** and offline contract tests. It does **NOT** connect a real provisioning button, send a real SMS, change an Admin page, apply a migration, or modify `SmsGatewayService::sendRegistrationOtp()` (used by public-user/recycler registration). It reads the same `config/sms.php` settings and uses the existing `MobileNumber` and `SmsGatewayException` classes.

The delivery adapter deliberately refuses to send unless `ECOLOT_STAFF_SMS_SEND=1`, valid Notify.lk credentials and a non-demo Sender ID are configured. **Do not set the flag yet**. No production route/controller invokes the adapter. The test injects a fake transport, never uses the internet, and temporarily enables its flag only inside the test process.

## Tests

```bash
/opt/lampp/bin/php -l app/Services/StaffActivationSmsGateway.php
/opt/lampp/bin/php -l tests/staff-activation-sms-gateway.php
/opt/lampp/bin/php tests/staff-activation-sms-gateway.php
git diff --check
```

## Prerequisites for real delivery (not implemented)

1. Obtain and securely configure an **approved** Notify.lk Sender ID. Notify.lk forbids OTP messages using `NotifyDEMO`. Never post credentials to chat or commit them to Git.
2. Review and implement an atomic provisioning-to-send orchestration with recoverable delivery failures. Phase 4A currently returns the activation code only once after commit and stores its SHA-256 digest, so a lost/failed delivery cannot be resent without **rotating** the token and implementing a controlled reissue process.
3. Distinguish **provider accepted** from **delivered to handset**. The current request table has a `sms_delivery_status` enum, but it is NOT updated by this adapter. Do not claim delivery based only on the HTTP 200/`status:success` response.
4. Implement Admin-authorized retries/reissue with a bounded rate, token expiry, duplicate-send suppression, concurrent-send safety and auditable state changes. Avoid logging/revealing activation codes.
5. Connect account provisioning only when delivery and activation are verified together in disposable tests, apply the token migration with a verified backup, and review the currently test-only `/staff/activate` POST safety gate.

The 32-character hex token was designed as a **one-time secret**, not a six-digit OTP. Keep its format aligned with Phase 4B until provisioning, activation and SMS are migrated together; silently switching the SMS to a six-digit OTP would break activation and weaken entropy.

Notify.lk API docs: https://developer.notify.lk/api-endpoints/
