#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/.."
PHP=${PHP_BIN:-/opt/lampp/bin/php}
CSV=${1:?Provide the previously verified fictional Google Forms CSV only}
[[ -f "$CSV" && -x "$PHP" ]]
command -v node >/dev/null
# Clear onboarding flags in this subprocess only. Never change Apache or worker configuration.
while IFS= read -r flag; do
  case "$flag" in ECOLOT_STAFF_*|ECOLOT_TEST_STAFF_*) unset "$flag";; esac
done < <(compgen -e)
plain=(
  staff-legacy-provision-guards-phase4n2.php
  staff-live-worker-guards-phase4n6.php
  staff-live-provision-guards-phase4n6b.php
  staff-live-recovery-guards-phase4n7.php
  staff-live-reconciliation-guards-phase4n8.php
  staff-admin-provision-route-phase4k.php
  staff-admin-ui-contract-phase4k.php
  staff-activation-sms-gateway.php
  staff-account-requests-provisioning.php
  staff-activation-delivery-simulation.php
  staff-atomic-provisioning.php
  staff-admin-provision-phase4k.php
  staff-release-migrations-phase4n5.php
  staff-secure-dispatch-phase4i.php
  staff-accepted-sms-activation-phase4j.php
  staff-concurrency-phase4n9.php
)
with_csv=(staff-google-form-end-to-end-phase4l.php staff-activation-reissue-phase4n1.php staff-activation-management-phase4n3.php staff-sms-reconciliation-phase4n4.php)
for file in "${plain[@]}" "${with_csv[@]}" staff-admin-provision-ui-phase4k.cjs; do
  [[ -f "tests/$file" ]] || { echo "Missing test: tests/$file" >&2; exit 2; }
done
"$PHP" -r 'if (!in_array("mysql",PDO::getAvailableDrivers(),true) || !function_exists("proc_open")) {fwrite(STDERR,"PDO MySQL and proc_open required\n"); exit(2);}'
for file in "${plain[@]}"; do
  echo "=== $file ==="
  "$PHP" "tests/$file"
done
for file in "${with_csv[@]}"; do
  echo "=== $file ==="
  "$PHP" "tests/$file" "$CSV"
done
node tests/staff-admin-provision-ui-phase4k.cjs
git --no-pager diff --check
echo '=== CONSOLIDATED ISOLATED RELEASE VALIDATION PASSED ==='
