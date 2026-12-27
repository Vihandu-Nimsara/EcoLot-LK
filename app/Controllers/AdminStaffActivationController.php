<?php
declare(strict_types=1);

/** Admin activation status and guarded replacement staging. No dispatch. */
class AdminStaffActivationController extends Controller
{
    public function __construct(private ?PDO $testDb = null) {}

    public function show(string $id): void { $this->handle($id, false); }
    public function submit(string $id): void { $this->handle($id, true); }

    private function handle(string $id, bool $write): void
    {
        Auth::requireRole('ADMIN');
        header('Cache-Control: no-store, private');
        header('X-Content-Type-Options: nosniff');
        $requestId = filter_var($id, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
        $adminId = filter_var(Auth::id(), FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
        if ($requestId === false || $adminId === false) { http_response_code(403); echo 'Request unavailable.'; return; }
        if ($write && !$this->hasValidCsrfToken()) { http_response_code(403); echo 'Invalid or expired form.'; return; }
        $reconcile = $write && array_key_exists('confirm_reconcile', $_POST);
        $confirmation = $this->postString('confirm_reissue');
        if ($reconcile && array_key_exists('confirm_reissue', $_POST)) { http_response_code(400); echo 'Conflicting actions.'; return; }
        $outcome = $this->postString('provider_outcome');
        $evidence = $this->postString('provider_evidence_ref');
        $live = $write ? ($reconcile || $confirmation === 'REISSUE_LIVE_CODE')
            : getenv('ECOLOT_STAFF_RECOVERY_LIVE') === '1';
        $verificationRef = $live && $write ? $this->postString('verification_ref') : null;
        $reason = $this->postString('reason');
        $expectedDispatch = filter_var($this->postString('expected_dispatch_id'), FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
        if ($write && !$reconcile && ((!$live && $confirmation !== 'REISSUE_TEST_CODE') || $expectedDispatch === false
            || !in_array($reason, ['LOST_CODE','EXPIRED','LOCKED','DELIVERY_FAILED'], true))) {
            http_response_code(400); echo 'Explicit confirmation, valid reason and dispatch reference required.'; return;
        }
        if ($reconcile) {
            if ($this->postString('confirm_reconcile') !== 'RECONCILE_LIVE_PROVIDER' || $expectedDispatch === false
                || !in_array($outcome, ['ACCEPTED','REJECTED'], true)) {
                http_response_code(400); echo 'Explicit reconciliation confirmation, outcome and dispatch required.'; return;
            }
            try { StaffLiveReconciliationGuard::requireEnvironment(); }
            catch (DomainException $error) { http_response_code(503); echo 'Live reconciliation disabled.'; return; }
            try { StaffLiveReconciliationGuard::requireEvidence($evidence ?? ''); }
            catch (DomainException $error) { http_response_code(400); echo 'Provider evidence case required.'; return; }
        }
        $expected = getenv('ECOLOT_STAFF_ONBOARDING_DB');
        $key = getenv('ECOLOT_STAFF_SMS_OUTBOX_KEY_B64');
        $raw = is_string($key) ? base64_decode($key, true) : false;
        $enabled = !$live && getenv('ECOLOT_STAFF_RECOVERY_LIVE') !== '1' && getenv('ECOLOT_STAFF_REISSUE_TEST') === '1' && is_string($expected)
            && preg_match('/^ecolot_test_[a-z0-9_]+$/D', $expected) === 1
            && is_string($raw) && strlen($raw) === 32
            && getenv('ECOLOT_STAFF_SMS_SEND') !== '1'
            && getenv('ECOLOT_STAFF_DISPATCH_SEND') !== '1'
            && getenv('ECOLOT_STAFF_ACTIVATION_LIVE') !== '1';
        unset($raw);
        if ($live) {
            try {
                $key = StaffLiveRecoveryGuard::requireEnvironment();
                $enabled = true;
                if ($write && !$reconcile) StaffLiveRecoveryGuard::requireVerification($verificationRef);
            } catch (DomainException $error) {
                http_response_code($enabled ? 400 : 503);
                echo $enabled ? 'Independent identity verification reference required.' : 'Live activation management is disabled.';
                return;
            }
        }
        if (!$enabled) { http_response_code(503); $this->renderPage((int)$requestId, null, 'Activation management is not enabled for this environment.'); return; }
        $notice = null;
        try {
            $db = $this->testDb ?? Database::connection();
            if ($live) StaffLiveRecoveryGuard::requireDatabase($db);
            if ($db->query('SELECT DATABASE()')->fetchColumn() !== $expected) {
                http_response_code(503); $this->renderPage((int)$requestId, null, 'Activation management is unavailable.'); return;
            }
            $q = $db->prepare("SELECT u.user_id FROM users u JOIN administrators a ON a.user_id=u.user_id WHERE u.user_id=? AND u.role='ADMIN' AND u.account_status='ACTIVE'");
            $q->execute([$adminId]);
            if ($q->fetchColumn() === false) { http_response_code(403); echo 'Forbidden.'; return; }
            if ($write) {
                try {
                    if ($reconcile) {
                        (new StaffActivationSmsReconciliationService($db))->reconcile((int)$requestId, (int)$expectedDispatch, (int)$adminId, $outcome, $evidence, true);
                        $notice = 'Provider outcome recorded. No SMS was sent. This is not handset-delivery confirmation.';
                    } else {
                    (new StaffActivationReissueService($db, $key))->reissue((int)$requestId, (int)$adminId, $reason, (int)$expectedDispatch, $live, $verificationRef);
                    $notice = 'Replacement staged. No SMS was sent. The previous code is invalid.';
                    }
                } catch (DomainException | InvalidArgumentException $error) {
                    http_response_code(409); $notice = $reconcile ? 'Reconciliation denied. Reload and verify the current dispatch and evidence.' : 'Replacement denied. Reload and verify the current invitation and recovery requirements.';
                } catch (Throwable $error) {
                    error_log('Staff activation management write failed: ' . $error::class);
                    http_response_code(500); $notice = 'Operation could not be confirmed. Inspect current status before attempting again.';
                }
            }
            $q = $db->prepare("SELECT r.request_id, u.user_id, u.account_status, u.must_change_password, t.consumed_at, t.attempt_count, t.expires_at, (t.expires_at<=CURRENT_TIMESTAMP) AS expired FROM staff_account_requests r JOIN users u ON u.user_id=r.created_user_id JOIN staff_activation_tokens t ON t.user_id=u.user_id AND t.request_id=r.request_id WHERE r.request_id=? AND r.request_status='APPROVED' AND u.role=r.requested_role AND u.role IN ('MUNICIPAL_OFFICER','COLLECTOR')");
            $q->execute([$requestId]); $account = $q->fetch(PDO::FETCH_ASSOC);
            if (!is_array($account)) { http_response_code(404); $this->renderPage((int)$requestId, null, 'No linked staff invitation is available.'); return; }
            $q = $db->prepare("SELECT dispatch_id, state, created_at, finished_at, (finished_at IS NOT NULL AND finished_at<=DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 15 MINUTE)) AS cooled FROM staff_activation_sms_outbox WHERE request_id=? AND user_id=? ORDER BY dispatch_id DESC");
            $q->execute([$requestId, $account['user_id']]); $jobs = $q->fetchAll(PDO::FETCH_ASSOC);
            $last = $jobs[0] ?? null; $reasons = [];
            $terminal = count($jobs)>0 && count($jobs)<3;
            foreach ($jobs as $job) { if (!in_array($job['state'], ['ACCEPTED','REJECTED','CANCELLED'], true)) $terminal = false; }
            if ($account['account_status']==='PENDING' && (int)$account['must_change_password']===1 && $account['consumed_at']===null && $terminal && (int)$last['cooled']===1) {
                if ($last['state']==='ACCEPTED') $reasons['LOST_CODE']='Code not received or lost (identity independently verified)';
                if (in_array($last['state'], ['REJECTED','CANCELLED'], true)) $reasons['DELIVERY_FAILED']='Confirmed rejection or cancellation';
                if ((int)$account['expired']===1) $reasons['EXPIRED']='Expired code';
                if ((int)$account['attempt_count']>=5) $reasons['LOCKED']='Attempt limit reached';
            }
            $canReconcile = $live && getenv(StaffLiveReconciliationGuard::FLAG)==='1'
                && $account['account_status']==='PENDING' && (int)$account['must_change_password']===1
                && $account['consumed_at']===null && ($last['state']??null)==='UNKNOWN' && $last['finished_at']!==null;
            foreach (array_slice($jobs,1) as $old) {
                if (!in_array($old['state'], ['ACCEPTED','REJECTED','CANCELLED'], true)) $canReconcile=false;
            }
            $this->renderPage((int)$requestId, ['account'=>$account,'jobs'=>$jobs,'reasons'=>$reasons,'live'=>$live,'canReconcile'=>$canReconcile], $notice);
        } catch (Throwable $error) {
            error_log('Staff activation status unavailable: ' . $error::class);
            http_response_code(503); $this->renderPage((int)$requestId, null, 'Activation status unavailable. Do not retry until checked.');
        }
    }

    private function renderPage(int $requestId, ?array $activationData, ?string $notice): void
    {
        $this->view('admin/staff-activation-management', ['currentPage'=>'users','requestId'=>$requestId,'activationData'=>$activationData,'notice'=>$notice]);
    }
}
