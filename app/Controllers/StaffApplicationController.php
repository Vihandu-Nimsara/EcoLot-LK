<?php
declare(strict_types=1);

final class StaffApplicationController extends Controller
{
    private const FORM = '/register/staff';
    private const SUBMISSIONS = 'staff_application_submissions';
    private const FIELDS = ['full_name', 'mobile_number', 'email', 'requested_role', 'organization_name', 'employee_reference'];

    public function show(): void
    {
        if (Session::pullFlash('staff_application_received')) {
            $this->view('auth/register-staff', ['received' => true]);
            return;
        }
        $this->renderForm();
    }

    public function submit(): void
    {
        $submission = $this->postString('submission');
        $submissions = Session::get(self::SUBMISSIONS, []);
        if (!$this->hasValidCsrfToken() || !array_key_exists($submission, $submissions)) {
            http_response_code(403);
            $this->renderForm(['general' => 'This form has expired. Please submit it again.']);
            return;
        }
        if ($submissions[$submission]) {
            $this->confirm();
        }

        $input = [];
        foreach (self::FIELDS as $field) {
            $input[$field] = $this->postString($field);
        }
        [$normalized, $errors] = StaffApplicationService::validate($input);
        $old = array_map(static fn (string $value): string => mb_substr($value, 0, 255, 'UTF-8'), $input);

        try {
            $address = (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
            $retry = (new LoginRateLimiter())->consume(
                'staff-application:' . $address,
                'staff-application:' . ($normalized['mobile_number'] ?? 'invalid:' . $address)
            );
            if ($retry > 0) {
                http_response_code(429);
                header('Retry-After: ' . $retry);
                $this->renderForm(['general' => 'Too many attempts. Please try again later.'], $old, $submission);
                return;
            }
            if ($errors) {
                http_response_code(422);
                $this->renderForm($errors, $old, $submission);
                return;
            }

            (new StaffApplicationService())->submit(Database::connection(), $normalized, $submission);
        } catch (Throwable $error) {
            error_log('Staff application failed: ' . $error::class);
            http_response_code(503);
            $this->renderForm(['general' => 'The application could not be processed. Please try again later.'], $old, $submission);
            return;
        }

        $submissions[$submission] = true;
        Session::put(self::SUBMISSIONS, $submissions);
        $this->confirm();
    }

    private function confirm(): never
    {
        Session::flash('staff_application_received', true);
        $this->redirect(self::FORM);
    }

    private function renderForm(array $errors = [], array $old = [], ?string $submission = null): void
    {
        if ($submission === null) {
            $submission = bin2hex(random_bytes(32));
            $submissions = Session::get(self::SUBMISSIONS, []);
            $submissions[$submission] = false;
            Session::put(self::SUBMISSIONS, array_slice($submissions, -16, null, true));
        }
        $this->view('auth/register-staff', [
            'errors' => $errors, 'old' => $old, 'submission' => $submission, 'csrfToken' => Csrf::token(),
        ]);
    }
}
