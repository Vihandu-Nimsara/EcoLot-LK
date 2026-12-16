<?php
/* Admin-only, database-backed staff requests; provisioning UI is guarded and default-OFF. */
$data = is_array($requestData ?? null) ? $requestData : [];
$state = (string) ($data['state'] ?? 'error');
$summary = is_array($data['summary'] ?? null) ? $data['summary'] : [];
$listing = is_array($data['listing'] ?? null) ? $data['listing'] : [];
$filters = is_array($listing['filters'] ?? null)
    ? $listing['filters'] : ['q' => '', 'role' => '', 'status' => ''];
$rows = is_array($listing['rows'] ?? null) ? $listing['rows'] : [];
$page = max(1, (int) ($listing['page'] ?? 1));
$pages = max(1, (int) ($listing['pages'] ?? 1));
$makePageUrl = static function (int $targetPage) use ($userUrl, $filters): string {
    return $userUrl . '?' . http_build_query([
        'view' => 'requests',
        'q' => $filters['q'] ?? '',
        'role' => $filters['role'] ?? '',
        'status' => $filters['status'] ?? '',
        'page' => $targetPage,
    ]);
};
?>
<section class="staff-requests-live" data-staff-requests-live aria-label="Staff account applications">
    <?php $reviewNotice = Session::pullFlash('staff_request_review_notice'); ?>
    <?php if (is_array($reviewNotice) && isset($reviewNotice['message'])): ?>
        <div class="srl-review-notice <?= ($reviewNotice['type'] ?? '') === 'error' ? 'is-error' : '' ?>" role="status"><?= $h($reviewNotice['message']) ?></div>
    <?php endif; ?>

    <?php if ($state === 'not_migrated'): ?>
        <div class="srl-message" role="status">
            <strong>Account requests database is not initialized.</strong>
            The migration has only been tested in a disposable database. No production migration or import has been run.
        </div>
    <?php elseif ($state !== 'ready'): ?>
        <div class="srl-message srl-error" role="alert">
            <strong>Unable to load staff requests.</strong>
            Please check the application log. Existing staff accounts are unaffected.
        </div>
    <?php else: ?>
        <div class="staff-summary" aria-label="Real account request counts">
            <div class="staff-summary-card"><span class="staff-summary-icon" aria-hidden="true">📋</span><div><span>All Requests</span><strong><?= (int) ($summary['total'] ?? 0) ?></strong><small>Online and imported applications</small></div></div>
            <div class="staff-summary-card"><span class="staff-summary-icon" aria-hidden="true">⏳</span><div><span>Pending Review</span><strong><?= (int) ($summary['pending'] ?? 0) ?></strong><small>Awaiting verification</small></div></div>
            <div class="staff-summary-card"><span class="staff-summary-icon" aria-hidden="true">✅</span><div><span>Approved</span><strong><?= (int) ($summary['approved'] ?? 0) ?></strong><small>Reviewed applications</small></div></div>
            <div class="staff-summary-card"><span class="staff-summary-icon" aria-hidden="true">❌</span><div><span>Rejected</span><strong><?= (int) ($summary['rejected'] ?? 0) ?></strong><small>Declined applications</small></div></div>
        </div>
        <section class="users-card users-list-card" aria-labelledby="srl-requests-heading">
            <div class="users-list-heading staff-list-heading">
                <div>
                    <h2 id="srl-requests-heading">Account Requests</h2>
                    <p>Review online and imported applications. Appointment reviews are audited. Account staging and SMS delivery are separate, guarded steps.</p>
                </div>
            </div>
            <form class="light-filter srl-filters" method="get" action="<?= $h($userUrl) ?>">
                <input type="hidden" name="view" value="requests">
                <div class="light-filter-controls">
                    <label class="filter-field">Search requests
                        <input name="q" maxlength="120" type="search" value="<?= $h($filters['q'] ?? '') ?>" placeholder="Name, organization, email or reference">
                    </label>
                    <label class="filter-field">Role
                        <select name="role">
                            <option value="">All roles</option>
                            <option value="MUNICIPAL_OFFICER" <?= ($filters['role'] ?? '') === 'MUNICIPAL_OFFICER' ? 'selected' : '' ?>>Municipal Officers</option>
                            <option value="COLLECTOR" <?= ($filters['role'] ?? '') === 'COLLECTOR' ? 'selected' : '' ?>>Collectors</option>
                        </select>
                    </label>
                    <label class="filter-field">Request status
                        <select name="status">
                            <option value="">All statuses</option>
                            <?php foreach (['PENDING' => 'Pending', 'APPROVED' => 'Approved', 'REJECTED' => 'Rejected'] as $statusValue => $statusLabel): ?>
                                <option value="<?= $h($statusValue) ?>" <?= ($filters['status'] ?? '') === $statusValue ? 'selected' : '' ?>><?= $h($statusLabel) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <button type="submit" class="action-btn approve-btn">Apply filters</button>
                </div>
            </form>
            <?php if ($rows === []): ?>
                <p class="sar-empty">No staff requests match these filters.</p>
            <?php else: ?>
                <div class="sar-table-wrap">
                    <table class="sar-table directory-table">
                        <thead><tr>
                            <th scope="col">Applicant</th><th scope="col">Requested role</th>
                            <th scope="col">Organization</th><th scope="col">Request status</th>
                            <th scope="col">Access status</th><th scope="col">Actions</th>
                        </tr></thead>
                        <tbody>
                        <?php foreach ($rows as $request): ?>
                            <?php
                            $status = (string) $request['request_status'];
                            $roleLabel = $request['requested_role'] === 'MUNICIPAL_OFFICER' ? 'Municipal Officer' : 'Collector';
                            $accountStatus = empty($request['created_user_id']) ? 'Not created' : 'Account #' . (int) $request['created_user_id'];
                            $smsStatus = (string) ($request['sms_delivery_status'] ?? 'NOT_QUEUED');
                            $reviewUrl = rtrim((string) $basePath, '/') . '/admin/staff-requests/' . (int) $request['request_id'] . '/review';
                            $provisionUrl = rtrim((string) $basePath, '/') . '/admin/staff-requests/' . (int) $request['request_id'] . '/provision';
                            ?>
                            <tr>
                                <td data-label="Applicant"><strong><?= $h($request['full_name']) ?></strong><small>Request #<?= (int) $request['request_id'] ?> · <?= $h($request['email']) ?></small></td>
                                <td data-label="Requested role"><?= $h($roleLabel) ?></td>
                                <td data-label="Organization"><?= $h($request['organization_name']) ?></td>
                                <td data-label="Request status"><span class="sar-status sar-<?= $h(strtolower($status)) ?>"><?= $h(ucfirst(strtolower($status))) ?></span></td>
                                <td data-label="Access status"><span data-srl-account-status><?= $h($accountStatus) ?></span><small data-srl-sms-status>SMS: <?= $h($smsStatus === 'ACCEPTED' ? 'Accepted by provider' : ucfirst(strtolower(str_replace('_', ' ', $smsStatus)))) ?></small></td>
                                <td data-label="Actions">
                                    <button type="button" class="sar-table-btn" data-srl-open="<?= (int) $request['request_id'] ?>" aria-haspopup="dialog">Review Details</button>
                                    <dialog class="srl-review-dialog" data-srl-dialog="<?= (int) $request['request_id'] ?>" aria-label="Review staff request #<?= (int) $request['request_id'] ?>">
                                        <div class="srl-review-header">
                                            <h3>Staff Request #<?= (int) $request['request_id'] ?></h3>
                                            <button type="button" class="srl-close" data-srl-close>Close</button>
                                        </div>
                                        <dl class="sar-details">
                                            <dt>Source</dt><dd><?= ($request['source_system'] ?? '') === 'NATIVE_WEB' ? 'Online application' : 'Imported application' ?></dd>
                                            <dt>Submitted</dt><dd><?= $h($request['submitted_at']) ?></dd>
                                            <dt>Full Name</dt><dd><?= $h($request['full_name']) ?></dd>
                                            <dt>Mobile</dt><dd><?= $h($request['mobile_number']) ?></dd>
                                            <dt>Email</dt><dd><?= $h($request['email']) ?></dd>
                                            <dt>Requested Role</dt><dd><?= $h($roleLabel) ?></dd>
                                            <dt>Organization</dt><dd><?= $h($request['organization_name']) ?></dd>
                                            <dt>Employee / Appointment Reference</dt><dd><?= $h($request['employee_reference']) ?></dd>
                                            <dt>Review status</dt><dd><span class="sar-status sar-<?= $h(strtolower($status)) ?>"><?= $h(ucfirst(strtolower($status))) ?></span></dd>
                                            <dt>Account access</dt><dd><span class="sar-status"><?= $h($accountStatus) ?></span></dd>
                                            <dt>Review note</dt><dd><?= $h($request['review_note'] ?: 'Not reviewed') ?></dd>
                                        </dl>
                                        <?php if ($status === 'PENDING'): ?>
                                            <p class="sar-guidance">Applicants provide these details. Contact the issuing institution through its official channels to independently verify the appointment and contact details before approving.</p>
                                            <form class="srl-review-form" method="post" action="<?= $h($reviewUrl) ?>">
                                                <h4>Approve request</h4>
                                                <input type="hidden" name="_csrf_token" value="<?= $h(Csrf::token()) ?>">
                                                <input type="hidden" name="decision" value="APPROVE">
                                                <label>Official verification note (10–500 characters)
                                                    <textarea name="review_note" minlength="10" maxlength="500" required placeholder="Verified with [official office/contact], on [date]; appointment reference confirmed"></textarea>
                                                </label>
                                                <label class="srl-review-confirm"><input type="checkbox" name="verified" value="1" required> I independently verified this applicant's identity and official appointment with the institution.</label>
                                                <div class="srl-form-actions"><button type="submit" class="sar-primary">Approve Request</button></div>
                                            </form>
                                            <form class="srl-review-form" method="post" action="<?= $h($reviewUrl) ?>">
                                                <h4>Reject request</h4>
                                                <input type="hidden" name="_csrf_token" value="<?= $h(Csrf::token()) ?>">
                                                <input type="hidden" name="decision" value="REJECT">
                                                <label>Reason for rejection (10–500 characters)
                                                    <textarea name="review_note" minlength="10" maxlength="500" required placeholder="State why the appointment or identity could not be verified"></textarea>
                                                </label>
                                                <div class="srl-form-actions"><button type="submit" class="srl-reject-btn">Reject Request</button></div>
                                            </form>
<?php else: ?>
    <p class="sar-guidance">Decision recorded. Review and account creation are separate steps; approval alone does not issue credentials or SMS.</p>
    <?php if ($status === 'APPROVED'): ?>
        <section class="srl-provision-readiness" aria-label="Staff account provisioning status">
            <h4>Create Staff Account</h4>
            <?php if ($request['created_user_id'] !== null): ?>
                <p>Account #<?= (int) $request['created_user_id'] ?> is already linked. Check its activation status and SMS dispatch separately; staging is not delivery.</p>
                <a class="sar-secondary" href="<?= $h(rtrim((string) $basePath, '/') . '/admin/staff-requests/' . (int) $request['request_id'] . '/activation-management') ?>">Activation Management</a>
            <?php else: ?>
                <p>Readiness is informational only and cannot authorize provisioning. No SMS is sent by account staging.</p>
                <button type="button" class="sar-secondary" data-srl-readiness-url="<?= $h(rtrim((string) $basePath, '/') . '/admin/staff-requests/' . (int) $request['request_id'] . '/provision-readiness') ?>">Check account eligibility</button>
                <div class="srl-readiness-result" data-srl-readiness-result aria-live="polite"></div>
                <?php if (!empty($staffProvisionTestUiEnabled)): ?>
                    <form method="post" action="<?= $h($provisionUrl) ?>" class="srl-stage-test-form" data-srl-stage-form>
                        <input type="hidden" name="_csrf_token" value="<?= $h(Csrf::token()) ?>">
                        <p class="srl-test-warning"><strong>Disposable database TEST only.</strong> This stages one PENDING account, a one-time activation code token and an encrypted SMS outbox job. It does not send an SMS or activate the account.</p>
                        <label class="srl-stage-confirm"><input type="checkbox" name="confirm_provision" value="PROVISION_TEST_STAFF" required> I confirm this is a verified fictional test request in an isolated test database.</label>
                        <div class="srl-form-actions"><button type="submit" class="sar-primary" data-srl-stage-submit>Stage Test Staff Account</button></div>
                        <div class="srl-stage-result" data-srl-stage-result role="status" aria-live="polite"></div>
                    </form>
                <?php elseif (!empty($staffProvisionLiveUiEnabled)): ?>
                    <form method="post" action="<?= $h($provisionUrl) ?>" class="srl-stage-test-form" data-srl-stage-form>
                        <input type="hidden" name="_csrf_token" value="<?= $h(Csrf::token()) ?>">
                        <p class="srl-test-warning"><strong>Official staff account.</strong> This stages a PENDING account and encrypted One-Time Activation Code. No SMS is sent by this action.</p>
                        <label class="srl-stage-confirm"><input type="checkbox" name="confirm_provision" value="PROVISION_LIVE_STAFF" required> I confirm the official appointment has been independently verified and authorize creation of this staff account.</label>
                        <div class="srl-form-actions"><button type="submit" class="sar-primary" data-srl-stage-submit>Create Staff Account</button></div>
                        <div class="srl-stage-result" data-srl-stage-result role="status" aria-live="polite"></div>
                    </form>
                <?php else: ?>
                    <p class="srl-test-unavailable">Production staff account provisioning is not enabled. Complete release checks before using this action.</p>
                    <button type="button" class="sar-primary srl-provision-disabled" disabled title="Production provisioning requires a separately reviewed release">Create Staff Account (Unavailable)</button>
                <?php endif; ?>
            <?php endif; ?>
        </section>
    <?php endif; ?>
<?php endif; ?>
                                    </dialog>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
            <div class="srl-pagination">
                <span><?= (int) ($listing['filtered_total'] ?? 0) ?> matching request(s), page <?= $page ?> of <?= $pages ?></span>
                <div>
                    <?php if ($page > 1): ?><a href="<?= $h($makePageUrl($page - 1)) ?>">Previous</a><?php endif; ?>
                    <?php if ($page < $pages): ?><a href="<?= $h($makePageUrl($page + 1)) ?>">Next</a><?php endif; ?>
                </div>
            </div>
        </section>
    <?php endif; ?>
</section>
<script defer src="<?= $h(rtrim((string) $basePath, '/') . '/assets/js/admin/staff-account-review.js') ?>"></script>
<script defer src="<?= $h(rtrim((string) $basePath, '/') . '/assets/js/admin/staff-provisioning-readiness.js') ?>"></script>
<script defer src="<?= $h(rtrim((string) $basePath, '/') . '/assets/js/admin/staff-admin-provision-phase4k.js') ?>"></script>
