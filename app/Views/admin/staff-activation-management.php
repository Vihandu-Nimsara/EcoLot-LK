<?php
$h = static fn($v): string => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
$back = rtrim((string)$basePath, '/') . '/admin/users?view=requests';
$live = !empty($activationData['live']);
$self = rtrim((string)$basePath, '/') . '/admin/staff-requests/' . (int)$requestId . '/activation-management';
?>
<section class="staff-requests-live" aria-label="Staff activation management">
    <div class="srl-intro"><div><h1>Activation Management — Request #<?= (int)$requestId ?></h1><p><?= $live ? 'Official staff recovery. Replacement staging does not send SMS.' : 'Isolated test mode only. Replacement staging does not send SMS.' ?></p></div><a class="sar-secondary" href="<?= $h($back) ?>">Back to Account Requests</a></div>
    <?php if ($notice !== null): ?><p class="srl-review-notice <?= $activationData === null ? 'is-error' : '' ?>" role="status"><?= $h($notice) ?></p><?php endif; ?>
    <?php if (is_array($activationData)): $account=$activationData['account']; $jobs=$activationData['jobs']; $reasons=$activationData['reasons']; ?>
        <section class="srl-provision-readiness">
            <h3>Account #<?= (int)$account['user_id'] ?></h3>
            <dl><dt>Account status</dt><dd><?= $h($account['account_status']) ?></dd><dt>Code expires (database local time)</dt><dd><?= $h($account['expires_at']) ?></dd><dt>Code consumed</dt><dd><?= $account['consumed_at']===null?'No':'Yes' ?></dd><dt>Failed attempts</dt><dd><?= (int)$account['attempt_count'] ?></dd><dt>Replacements used</dt><dd><?= max(0,count($jobs)-1) ?> / 2</dd></dl>
            <h3>SMS dispatch history</h3>
            <p>ACCEPTED means provider acceptance, not handset delivery. UNKNOWN, SENDING or CLAIMED require operational reconciliation; never automatically resend.</p>
            <?php if (!$jobs): ?><p>No outbox history found.</p><?php else: ?>
                <table><thead><tr><th>Dispatch</th><th>State</th><th>Staged at</th><th>Finished at</th></tr></thead><tbody>
                <?php foreach ($jobs as $job): ?><tr><td>#<?= (int)$job['dispatch_id'] ?></td><td><?= $h($job['state']) ?></td><td><?= $h($job['created_at']) ?></td><td><?= $h($job['finished_at'] ?? 'Not finalized') ?></td></tr><?php endforeach; ?>
                </tbody></table>
            <?php endif; ?>
            <?php if ($live && !empty($activationData['canReconcile']) && ($jobs[0]['state'] ?? null)==='UNKNOWN'): ?>
                <form method="post" action="<?= $h($self) ?>" class="srl-review-form">
                    <h3>Record Verified Provider Outcome</h3>
                    <p>Only use independently confirmed evidence for this exact dispatch. A timeout, missing log entry or staff report of nonreceipt is not proof of rejection. If evidence is ambiguous, leave UNKNOWN unchanged.</p>
                    <input type="hidden" name="_csrf_token" value="<?= $h(Csrf::token()) ?>">
                    <input type="hidden" name="expected_dispatch_id" value="<?= (int)$jobs[0]['dispatch_id'] ?>">
                    <label>Provider outcome <select name="provider_outcome" required><option value="">Select confirmed outcome</option><option value="ACCEPTED">Confirmed provider acceptance</option><option value="REJECTED">Confirmed provider rejection / no acceptance</option></select></label>
                    <label>Restricted provider evidence case reference <input name="provider_evidence_ref" required maxlength="49" pattern="PROVIDER-[A-Z0-9\-]{8,40}" placeholder="PROVIDER-CASE123456"></label>
                    <label class="srl-stage-confirm"><input type="checkbox" name="confirm_reconcile" value="RECONCILE_LIVE_PROVIDER" required> I independently matched definitive provider evidence to this dispatch and authorize recording this outcome. No SMS will be sent.</label>
                    <button type="submit" class="sar-primary">Record Provider Outcome</button>
                </form>
            <?php endif; ?>
            <?php if ($reasons): ?>
                <form method="post" action="<?= $h($self) ?>" class="srl-review-form">
                    <h3>Reissue Activation Code<?= $live ? '' : ' (TEST)' ?></h3>
                    <p>Replacement invalidates the previous code. A 15-minute cooldown and two-replacement limit apply. The server rechecks eligibility.</p>
                    <input type="hidden" name="_csrf_token" value="<?= $h(Csrf::token()) ?>">
                    <input type="hidden" name="expected_dispatch_id" value="<?= (int)$jobs[0]['dispatch_id'] ?>">
                    <label>Reason <select name="reason" required><option value="">Select a reason</option><?php foreach ($reasons as $value=>$label): ?><option value="<?= $h($value) ?>"><?= $h($label) ?></option><?php endforeach; ?></select></label>
                    <?php if ($live): ?>
                        <label>Independent identity verification case reference
                            <input name="verification_ref" required maxlength="47" pattern="VERIFY-[A-Z0-9\\-]{8,40}" placeholder="VERIFY-CASE123456">
                        </label>
                        <p>Contact the institution using its official contact details, independently verify the staff member and their registered mobile number, and record the verification in the restricted case system. Enter only the opaque case ID, never personal details or credentials.</p>
                        <label class="srl-stage-confirm"><input type="checkbox" name="confirm_reissue" value="REISSUE_LIVE_CODE" required> I independently verified the staff member and authorize replacing the official activation code.</label>
                    <?php else: ?>
                        <label class="srl-stage-confirm"><input type="checkbox" name="confirm_reissue" value="REISSUE_TEST_CODE" required> I verified this fictional applicant and authorize replacement in the isolated test database.</label>
                    <?php endif; ?>
                    <button type="submit" class="sar-primary">Stage Replacement Code</button>
                </form>
            <?php else: ?><p>No replacement action currently available. Check account state, cooldown, remaining limit and SMS history.</p><?php endif; ?>
        </section>
    <?php endif; ?>
    <p><a href="<?= $h($self) ?>">Reload current status</a></p>
</section>
