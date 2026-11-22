<?php
// Admin-only UI preview. No database writes, Google API calls, or SMS requests.
?>
<section class="staff-requests-preview" data-staff-requests-preview aria-label="Staff account registration requests">
    <div class="sar-demo-notice" role="note">
        <strong>Interactive demo — no real accounts or messages</strong>
        Google Form submissions, approvals, staff provisioning, SMS and first login are simulated in this browser tab.
        Use fictional details only. Real user records remain unchanged.
    </div>

    <div class="sar-summary" aria-label="Request summary">
        <div class="sar-metric"><span>All Requests</span><strong data-sar-count="total">0</strong><small>Submitted applications</small></div>
        <div class="sar-metric"><span>Pending Review</span><strong data-sar-count="pending">0</strong><small>Awaiting CEA Admin verification</small></div>
        <div class="sar-metric"><span>Approved</span><strong data-sar-count="approved">0</strong><small>Verified requests</small></div>
        <div class="sar-metric"><span>Rejected</span><strong data-sar-count="rejected">0</strong><small>Declined applications</small></div>
    </div>

    <section class="sar-panel" aria-labelledby="sar-title">
        <div class="sar-panel-header">
            <div>
                <h2 id="sar-title">Account Requests</h2>
                <p>Review submitted staff applications before approving access.</p>
            </div>
            <div class="sar-actions">
                <button type="button" class="sar-primary" data-sar-action="new">+ Simulate Google Form</button>
                <button type="button" class="sar-secondary" data-sar-action="reset">Reset Demo</button>
            </div>
        </div>
        <div class="sar-controls">
            <label>Search requests
                <input type="search" placeholder="Name, institution, email or reference" data-sar-search>
            </label>
            <label>Role
                <select data-sar-role><option value="">All roles</option><option value="MUNICIPAL_OFFICER">Municipal Officers</option><option value="COLLECTOR">Collectors</option></select>
            </label>
            <label>Status
                <select data-sar-status><option value="">All statuses</option><option value="PENDING">Pending</option><option value="APPROVED">Approved</option><option value="REJECTED">Rejected</option></select>
            </label>
        </div>
        <div class="sar-table-wrap">
            <table class="sar-table">
                <thead><tr><th scope="col">Applicant</th><th scope="col">Requested role</th><th scope="col">Organization</th><th scope="col">Request status</th><th scope="col">Access status</th><th scope="col">Actions</th></tr></thead>
                <tbody data-sar-rows></tbody>
            </table>
        </div>
        <p class="sar-empty" data-sar-empty hidden>No requests match these filters.</p>
        <p class="sar-result" data-sar-result role="status" aria-live="polite"></p>
    </section>

    <div class="sar-steps" aria-label="Staff onboarding stages">
        <span>1. Google Form</span><span aria-hidden="true">→</span>
        <span>2. Admin Review</span><span aria-hidden="true">→</span>
        <span>3. Account Approval</span><span aria-hidden="true">→</span>
        <span>4. SMS Preview</span><span aria-hidden="true">→</span>
        <span>5. First Login</span>
    </div>

    <dialog class="sar-dialog" data-sar-dialog aria-labelledby="sar-dialog-title">
        <div class="sar-dialog-head">
            <div><span class="sar-eyebrow">STAFF ACCOUNT REQUEST</span><h2 id="sar-dialog-title" data-sar-dialog-title>Review Request</h2></div>
            <button type="button" class="sar-icon-button" data-sar-close aria-label="Close dialog">×</button>
        </div>
        <div data-sar-dialog-body></div>
    </dialog>
</section>
<script defer src="<?= htmlspecialchars(rtrim((string) $basePath, '/') . '/assets/js/admin/staff-account-requests-preview.js', ENT_QUOTES, 'UTF-8') ?>"></script>
