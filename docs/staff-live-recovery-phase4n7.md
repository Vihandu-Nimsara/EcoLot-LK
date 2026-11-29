# Phase 4N7 — guarded production replacement staging candidate

Do not enable release flags or run migrations on the basis of this patch.
This introduces a distinct default-OFF web recovery switch
`ECOLOT_STAFF_RECOVERY_LIVE`, in addition to the release/migration/dispatch/
activation/recovery review gates. Real DB binding and HTTPS are required;
web-process dispatch flags and test flags are forbidden. Disabling new
account provisioning does not prevent independently authorized recovery.

The existing Admin session, active administrator DB check, CSRF, explicit
confirmation, latest dispatch ID and transactional token rotation remain
required. An opaque VERIFY- case reference must correspond to a restricted
institutional verification record. Format validation does not authenticate
evidence. Before enabling, define who may verify an official appointment,
identity and registered mobile via independently obtained official contacts,
where records are retained, who audits them, and how access is restricted.
Never record credentials, SMS bodies, or personal identifiers in the case ID.

No automatic resend. Existing cooldown and lifetime cap remain. Any
UNKNOWN/SENDING/CLAIMED or other unresolved dispatch blocks replacement.
Production reconciliation is NOT implemented: synthetic test references
are not sufficient. Do not override DB rows or set recovery/release approval
flags until a verified provider-evidence and crash-recovery process has been
accepted, tested and documented.

Tests: offline guard/UI contracts, followed locally by existing disposable
Phase 4N3/4N4 suites. Positive live writes, real HTTP end-to-end, concurrent
requests and provider delivery are not established by these tests.
