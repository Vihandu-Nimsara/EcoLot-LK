<?php
declare(strict_types=1);

class AdminController extends Controller
{
    public function dashboard(): void
    {
        Auth::requireRole('ADMIN');
        $this->view('admin/dashboard', ['currentPage' => 'dashboard']);
    }
    
    public function Users(): void
    {
        Auth::requireRole('ADMIN');

        $users = [];
        $userLoadError = false;

        try {
            $users = (new AdminUserDirectory())->listForAdmin();
        } catch (PDOException $e) {
            error_log('Admin user listing failed: ' . $e->getMessage());
            $userLoadError = true;
        }

        // Only fetch request records for the real Account Requests tab.
        // The browser-only demo stays isolated at ?view=requests&demo=1.
        $requestData = null;
        if (($_GET['view'] ?? null) === 'requests' && ($_GET['demo'] ?? null) !== '1') {
            $requestData = ['state' => 'error'];
            try {
                $filters = [
                    'q' => is_string($_GET['q'] ?? null) ? $_GET['q'] : '',
                    'role' => is_string($_GET['role'] ?? null) ? $_GET['role'] : '',
                    'status' => is_string($_GET['status'] ?? null) ? $_GET['status'] : '',
                ];
                $page = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT);
                $directory = new AdminStaffRequestDirectory();
                $requestData = [
                    'state' => 'ready',
                    'summary' => $directory->summary(),
                    'listing' => $directory->search($filters, $page === false ? 1 : $page),
                ];
            } catch (PDOException $e) {
                $driverCode = (int) ($e->errorInfo[1] ?? 0);
                $sqlState = (string) ($e->errorInfo[0] ?? $e->getCode());
                $requestData = ['state' => $driverCode === 1146 || $sqlState === '42S02'
                    ? 'not_migrated' : 'error'];
                if ($requestData['state'] === 'error') {
                    error_log('Admin staff request directory failed: ' . $e->getMessage());
                }
            }
        }

        $this->view('admin/users', [
            'currentPage' => 'users',
            'users' => $users,
            'userLoadError' => $userLoadError,
            'requestData' => $requestData,
        ]);
    }

    /** Admin-only POST: record an official staff-request verification decision. */
    public function reviewStaffRequest(string $id): void
    {
        Auth::requireRole('ADMIN');

        $requestId = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $adminId = filter_var(Auth::id(), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($requestId === false) {
            http_response_code(404);
            echo '404 Staff request not found.';
            return;
        }
        if ($adminId === false) {
            http_response_code(403);
            echo '403 Forbidden';
            return;
        }
        if (!$this->hasValidCsrfToken()) {
            http_response_code(403);
            echo '403 Invalid or expired form. Reload the page and try again.';
            return;
        }

        $decision = $_POST['decision'] ?? null;
        $note = $_POST['review_note'] ?? null;
        $verified = ($_POST['verified'] ?? null) === '1';
        try {
            if (!is_string($decision) || !is_string($note)) {
                throw new InvalidArgumentException('Invalid review form.');
            }
            (new AdminStaffRequestReviewService())->review(
                $requestId, $adminId, $decision, $note, $verified
            );
            Session::flash('staff_request_review_notice', [
                'type' => 'success',
                'message' => $decision === 'APPROVE'
                    ? 'Request approved. No staff account or SMS has been created.'
                    : 'Request rejected. The review decision was recorded.',
            ]);
        } catch (InvalidArgumentException | DomainException $error) {
            Session::flash('staff_request_review_notice', [
                'type' => 'error', 'message' => $error->getMessage(),
            ]);
        } catch (Throwable $error) {
            error_log('Staff request review failed: ' . $error::class);
            Session::flash('staff_request_review_notice', [
                'type' => 'error', 'message' => 'Review could not be saved. Please try again.',
            ]);
        }
        $this->redirect('admin/users?view=requests', 303);
    }

/** CEA Admin only: read-only staff provisioning readiness report. */
public function staffProvisionReadiness(string $id): void
{
    Auth::requireRole('ADMIN');
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, private');
    $requestId = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $adminId = filter_var(Auth::id(), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($requestId === false || $adminId === false) {
        http_response_code(400);
        echo json_encode(['error' => 'Invalid request or administrator.']);
        return;
    }
    try {
        $result = (new AdminStaffProvisioningReadiness())->check((int) $requestId, (int) $adminId);
        echo json_encode($result, JSON_THROW_ON_ERROR);
    } catch (DomainException $error) {
        http_response_code(404);
        echo json_encode(['error' => 'Staff request unavailable.']);
    } catch (Throwable $error) {
        error_log('Staff provisioning readiness failed: ' . $error::class);
        http_response_code(503);
        echo json_encode(['error' => 'Readiness check unavailable. Please try again later.']);
    }
}

    public function recyclerVerification(): void
    {
        Auth::requireRole('ADMIN');
        $recyclerProfiles = (new AuthorizedRecycler())->verificationList(); 
        $this->view('admin/recycler-verification', 
        ['currentPage' => 'recycler-verification',
        'recyclerProfiles' => $recyclerProfiles,
        ]);
    }

    public function recyclerDetails(string $id): void
    {
        Auth::requireRole('ADMIN');
        $recyclerId = filter_var($id, FILTER_VALIDATE_INT);
        if ($recyclerId === false || $recyclerId <= 0) {
            http_response_code(404);
            $this->view('admin/recycler-details', [
                'currentPage' => 'recycler-verification',
                'pageStylePage' => 'recycler-details',
                'recycler' => null,
                'license' => null,
                'capabilities' => [],
                'activities' => [],
            ]);
            return;
        }
                
        $model = new AuthorizedRecycler();
        $recycler = $model->verificationDetails($recyclerId);
        
        if ($recycler === null) {
            http_response_code(404);
            $this->view('admin/recycler-details', [
                'currentPage' => 'recycler-verification',
                'pageStylePage' => 'recycler-details',
                'recycler' => null,
                'license' => null,
                'capabilities' => [],
                'activities' => [],
            ]);
            return;
        }
            
        $license =$model->latestLicenseForRecycler($recyclerId);
        $capabilities = $model->capabilitiesForRecycler($recyclerId);
        $activityModel = new RecyclerAuthorizedActivity();
        $activities = $activityModel->forRecycler($recyclerId);

        $this->view('admin/recycler-details', [
            'currentPage' => 'recycler-verification',
            'pageStylePage' => 'recycler-details',
            'recycler' => $recycler,
            'license' => $license,
            'capabilities' => $capabilities,
            'activities' => $activities,
            'csrfToken' => Csrf::token(),
        ]);
    }

    public function reviewRecycler(string $id): void
    {
        Auth::requireRole('ADMIN');

        $adminId = Auth::id();

        if ($adminId === null) {
            http_response_code(403);
            return;
        }

        $recyclerId = filter_var($id, FILTER_VALIDATE_INT);

        if ($recyclerId === false || $recyclerId <= 0) {
            http_response_code(404);
            return;
        }

        if (!$this->hasValidCsrfToken()) {
            http_response_code(403);
            echo '403 Invalid or expired form. Please reload the page and try again.';
            return;
        }

        $decision = strtoupper(
            trim((string) ($_POST['decision'] ?? ''))
        );

        if (!in_array($decision, ['APPROVE', 'REJECT'], true)) {
            http_response_code(422);
            return;
        }

        $rejectionReason = trim(
            (string) ($_POST['rejection_reason'] ?? '')
        );

        if ($decision === 'REJECT' && $rejectionReason === '') {
            http_response_code(422);
            return;
        }

        try {
            $service = new RecyclerApprovalService();

            $service->review(
                $recyclerId,
                $adminId,
                $decision,
                $rejectionReason
            );

            $_SESSION['success'] = $decision === 'APPROVE' 
                ? 'Recycler verified successfully.'
                : 'Recycler application rejected.';

        } catch (PDOException $e) {
            $_SESSION['error'] = 'Recycler review could not be completed.';
        } catch (InvalidArgumentException | RuntimeException $e) {
            $_SESSION['error'] = $e->getMessage();
        } catch (Throwable $e) {
            $_SESSION['error'] = 'Recycler review could not be completed.';
        }

        $basePath = rtrim(
            str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'])), '/'
        );

        header('Location: ' . $basePath . '/admin/recycler-verification/' . $recyclerId, true, 303);

        exit;
    }

    public function reviewRecyclerLicense(string $id): void
    {
        Auth::requireRole('ADMIN');

        $adminId = Auth::id();

        if ($adminId === null) {
            http_response_code(403);
            return;
        }

        $recyclerId = filter_var($id, FILTER_VALIDATE_INT);

        if ($recyclerId === false || $recyclerId <= 0) {
            http_response_code(404);
            return;
        }

        if (!$this->hasValidCsrfToken()) {
            http_response_code(403);
            echo '403 Invalid or expired form. Please reload the page.';
            return;
        }

        $rawLicenseId = $_POST['license_id'] ?? null;

        if (!is_string($rawLicenseId) || preg_match('/^[1-9][0-9]*$/', $rawLicenseId) !== 1)
        {
            http_response_code(422);
            return;
        }

        $licenseId = filter_var($rawLicenseId, FILTER_VALIDATE_INT);

        if ($licenseId === false || $licenseId <= 0) {
            http_response_code(422);
            return;
        }

        $rawDecision = $_POST['decision'] ?? null;
        $rawReviewNote = $_POST['review_note'] ?? '';

        if (!is_string($rawDecision) || !is_string($rawReviewNote)) {
            http_response_code(422);
            return;
        }

        $decision = strtoupper(trim($rawDecision));
        $reviewNote = trim($rawReviewNote);

        if (!in_array($decision, ['APPROVE', 'REJECT'], true)) {
            http_response_code(422);
            return;
        }

        if ($decision === 'REJECT' && $reviewNote === '') {
            http_response_code(422);
            return;
        }

        try {
            $service = new RecyclerLicenseReviewService();

            $service->review(
                $recyclerId,
                $adminId,
                $licenseId,
                $decision,
                $reviewNote
            );

            $_SESSION['success'] = $decision === 'APPROVE' 
                ? 'CEA license approved successfully.'
                : 'CEA license rejected successfully.';
        } catch (PDOException $e) {
            error_log('Recycler license review databse error: ' . $e->getMessage());

            $_SESSION['error'] = 'License review could not be completed.';
        
        } catch (InvalidArgumentException | RuntimeException $e) {
            $_SESSION['error'] = $e->getMessage();
        
        } catch (Throwable $e) {
            error_log('Recycler license review error: '. $e->getMessage());

            $_SESSION['error'] = 'License review could not be completed.';
        }

        $basePath = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'])), '/');

        header(
            'Location: ' . $basePath . 
            '/admin/recycler-verification/' . $recyclerId,
            true,
            303
        );

        exit;
    }

    public function reviewRecyclerCapability(string $id): void
    {
        Auth::requireRole('ADMIN');

        $adminId = Auth::id();

        if ($adminId === null) {
            http_response_code(403);
            return;
        }

        $recyclerId = filter_var($id, FILTER_VALIDATE_INT);

        if ($recyclerId === false || $recyclerId <= 0) {
            http_response_code(404);
            return;
        }

        if (!$this->hasValidCsrfToken()) {
            http_response_code(403);
            echo '403 Invalid or expired form. Please reload the page.';
            return;
        }

        // Validate the selected waste category.
        $rawCategoryId = $_POST['category_id'] ?? null;

        if (
            !is_string($rawCategoryId) ||
            preg_match('/^[1-9][0-9]*$/', $rawCategoryId) !== 1
        ) {
            http_response_code(422);
            return;
        }

        $categoryId = filter_var(
            $rawCategoryId,
            FILTER_VALIDATE_INT
        );

        if ($categoryId === false || $categoryId <= 0) {
            http_response_code(422);
            return;
        }

        $rawDecision = $_POST['decision'] ?? null;
        $rawReviewNote = $_POST['review_note'] ?? '';

        if (
            !is_string($rawDecision) ||
            !is_string($rawReviewNote)
        ) {
            http_response_code(422);
            return;
        }

        $decision = strtoupper(trim($rawDecision));
        $reviewNote = trim($rawReviewNote);

        if (!in_array($decision, ['APPROVE', 'REJECT'], true)) {
            http_response_code(422);
            return;
        }

        if ($decision === 'REJECT' && $reviewNote === '') {
            http_response_code(422);
            return;
        }

        try {
            $service = new RecyclerCapabilityReviewService();

            $service->review(
                $recyclerId,
                $categoryId,
                $adminId,
                $decision,
                $reviewNote
            );

            $_SESSION['success'] = $decision === 'APPROVE'
                ? 'Recycler capability approved successfully.'
                : 'Recycler capability rejected successfully.';

        } catch (PDOException $e) {
            error_log(
                'Capability review database error: ' . $e->getMessage()
            );

            $_SESSION['error'] =
                'Capability review could not be completed.';

        } catch (InvalidArgumentException | RuntimeException $e) {
            $_SESSION['error'] = $e->getMessage();

        } catch (Throwable $e) {
            error_log(
                'Capability review error: ' . $e->getMessage()
            );

            $_SESSION['error'] =
                'Capability review could not be completed.';
        }

        $basePath = rtrim(
            str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'])),
            '/'
        );

        header(
            'Location: ' . $basePath .
            '/admin/recycler-verification/' . $recyclerId,
            true,
            303
        );

        exit;
    }

    public function reviewRecyclerAuthorizedActivity(string $id): void
    {
        Auth::requireRole('ADMIN');

        $adminId = Auth::id();

        if ($adminId === null) {
            http_response_code(403);
            return;
        }

        $recyclerId = filter_var($id, FILTER_VALIDATE_INT);

        if ($recyclerId === false || $recyclerId <= 0) {
            http_response_code(404);
            return;
        }

        if (!$this->hasValidCsrfToken()) {
            http_response_code(403);
            echo '403 Invalid or expired form. Please reload the page.';
            return;
        }

        // Validate the selected authorized activity.
        $rawActivityId = $_POST['activity_id'] ?? null;

        if (
            !is_string($rawActivityId) ||
            preg_match('/^[1-9][0-9]*$/', $rawActivityId) !== 1
        ) {
            http_response_code(422);
            return;
        }

        $activityId = filter_var(
            $rawActivityId,
            FILTER_VALIDATE_INT
        );

        if ($activityId === false || $activityId <= 0) {
            http_response_code(422);
            return;
        }

        $rawDecision = $_POST['decision'] ?? null;
        $rawReviewNote = $_POST['review_note'] ?? '';

        if (
            !is_string($rawDecision) ||
            !is_string($rawReviewNote)
        ) {
            http_response_code(422);
            return;
        }

        $decision = strtoupper(trim($rawDecision));
        $reviewNote = trim($rawReviewNote);

        if (!in_array($decision, ['APPROVE', 'REJECT'], true)) {
            http_response_code(422);
            return;
        }

        if ($decision === 'REJECT' && $reviewNote === '') {
            http_response_code(422);
            return;
        }

        try {
            $service = new RecyclerAuthorizedActivityReviewService();

            $service->review(
                $recyclerId,
                $activityId,
                $adminId,
                $decision,
                $reviewNote
            );

            $_SESSION['success'] = $decision === 'APPROVE'
                ? 'Recycler authorized activity approved successfully.'
                : 'Recycler authorized activity rejected successfully.';

        } catch (PDOException $e) {
            error_log(
                'Authorized activity review database error: '
                . $e->getMessage()
            );

            $_SESSION['error'] =
                'Authorized activity review could not be completed.';

        } catch (InvalidArgumentException | RuntimeException $e) {
            $_SESSION['error'] = $e->getMessage();

        } catch (Throwable $e) {
            error_log(
                'Authorized activity review error: ' . $e->getMessage()
            );

            $_SESSION['error'] =
                'Authorized activity review could not be completed.';
        }

        $basePath = rtrim(
            str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'])),
            '/'
        );

        header(
            'Location: ' . $basePath .
            '/admin/recycler-verification/' . $recyclerId,
            true,
            303
        );

        exit;
    }

    public function viewRecyclerLicense(string $id): void
    {
        Auth::requireRole('ADMIN');

        $recyclerId = filter_var($id, FILTER_VALIDATE_INT);

        if ($recyclerId === false || $recyclerId <= 0) {
            http_response_code(404);
            return;
        }

        $license = (new AuthorizedRecycler())
            ->latestLicenseForRecycler($recyclerId);

        if ($license === null) {
            http_response_code(404);
            return;
        }

        // Reuse the centralized PDF document validator.
        $validator = new RecyclerLicenseDocumentValidator();

        $filePath = $validator->validatedPath(
            $license['document_path'] ?? null
        );

        if ($filePath === null) {
            http_response_code(404);
            return;
        }

        $fileSize = filesize($filePath);

        if ($fileSize === false) {
            http_response_code(404);
            return;
        }

        header('Content-Type: application/pdf');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, no-store');
        header(
            'Content-Disposition: inline; filename="cea-license.pdf"'
        );
        header('Content-Length: ' . $fileSize);

        readfile($filePath);
        exit;
    }

    public function categoriesAndItems(): void
    {
        Auth::requireRole('ADMIN');
        $this->view('admin/categories-items', ['currentPage' => 'categories-items']);

    }

    public function riskRules(): void
    {
        Auth::requireRole('ADMIN');
        $this->view('admin/risk-rules', ['currentPage' => 'risk-rules']);
    }

    public function reports(): void
    {
        Auth::requireRole('ADMIN');
        $this->view('admin/reports', ['currentPage' => 'reports']);
    }

}
