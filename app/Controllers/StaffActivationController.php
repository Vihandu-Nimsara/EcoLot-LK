<?php
declare(strict_types=1);

/**
 * Phase 4J: guarded staff first-login activation endpoint.
 * Default OFF. Disposable testing keeps its own path; optional live mode
 * additionally requires explicit release flags, HTTPS and accepted SMS proof.
 * DO NOT enable live flags until migrations, delivery operations and release review.
 */
final class StaffActivationController extends Controller
{
    private const GENERIC_FAILURE = 'Activation could not be completed. Please check the details or contact the administrator.';

    public function show(): void
    {
        header('Cache-Control: no-store, private');
        header('Referrer-Policy: no-referrer');
        $this->render();
    }

    public function submit(): void
    {
        header('Cache-Control: no-store, private');
        header('Referrer-Policy: no-referrer');

        // Default OFF. Test mode retains the legacy disposable-DB gate.
        // Live mode requires explicit, independent release sign-off, exact DB
        // binding, and direct HTTPS (never trust arbitrary proxy headers).
        $testRequested = getenv('ECOLOT_TEST_STAFF_ACTIVATION') === '1';
        $liveRequested = getenv('ECOLOT_STAFF_ACTIVATION_LIVE') === '1';
        if (!$testRequested && !$liveRequested) {
            http_response_code(503);
            $this->render('Staff activation is not yet available. Contact your administrator.');
            return;
        }
        $configured = getenv('DB_DATABASE');
        $disposable = is_string($configured)
            && preg_match('/^ecolot_test_[a-z0-9_]+$/D', $configured) === 1;
        $testMode = $testRequested && !$liveRequested && $disposable;
        $secureTransport = isset($_SERVER['HTTPS'])
            && is_string($_SERVER['HTTPS'])
            && $_SERVER['HTTPS'] !== ''
            && strtolower($_SERVER['HTTPS']) !== 'off';
        $expectedDb = getenv('ECOLOT_STAFF_ONBOARDING_DB');
        $liveMode = $liveRequested && !$testRequested && !$disposable
            && is_string($configured) && $configured !== ''
            && getenv('ECOLOT_STAFF_ACTIVATION_REVIEWED') === '1'
            && is_string($expectedDb) && $expectedDb === $configured
            && $secureTransport;
        if (!$testMode && !$liveMode) {
            http_response_code(503);
            $this->render($testRequested
                ? 'Staff activation is only available in an isolated test environment.'
                : 'Staff activation is not enabled for this environment.');
            return;
        }

        if (!$this->hasValidCsrfToken()) {
            http_response_code(403);
            $this->render('Your session expired. Reload this page and try again.');
            return;
        }

        $mobile = $this->postString('mobile_number');
        $code = $this->postString('activation_code');
        $password = $this->postString('new_password', false);
        $confirm = $this->postString('confirm_password', false);

        if (strlen($mobile) > 32 || strlen($code) > 100 || strlen($password) > 255
            || strlen($confirm) > 255 || $password !== $confirm) {
            http_response_code(422);
            $this->render('Please check your mobile number, code and matching passwords.');
            return;
        }

        try {
            // Never trust a config filename alone: confirm the active PDO database.
            $db = Database::connection();
            $actual = $db->query('SELECT DATABASE()')->fetchColumn();
            if ($actual !== $configured) {
                throw new RuntimeException('Unexpected database selected.');
            }

            // Separate per-IP and per-mobile attempts, shared by Apache workers.
            $normal = MobileNumber::normalize($mobile) ?? 'invalid';
            $retryAfter = (new LoginRateLimiter())->consume(
                (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown'),
                'staff-activation:' . $normal
            );
            if ($retryAfter > 0) {
                http_response_code(429);
                header('Retry-After: ' . $retryAfter);
                $this->render('Too many attempts. Try again later.');
                return;
            }

            $activation = new StaffFirstLoginActivationService($db);
            if ($liveMode) {
                $activation->activateWithAcceptedSms($mobile, $code, $password);
            } else {
                $activation->activate($mobile, $code, $password);
            }
            Csrf::regenerate();
            Session::flash('auth_success', 'Staff account activated. You can now sign in with your new password.');
            $this->redirect('/login');
        } catch (DomainException | InvalidArgumentException $exception) {
            // Do not leak account existence, code validity, or account state.
            http_response_code(422);
            $this->render(self::GENERIC_FAILURE);
        } catch (Throwable $exception) {
            error_log('Staff activation endpoint failure: ' . $exception::class);
            http_response_code(503);
            $this->render('Activation is temporarily unavailable. Please try again later.');
        }
    }

    private function render(?string $error = null): void
    {
        $this->view('auth/staff-activation', [
            'csrfToken' => Csrf::token(),
            'error' => $error,
        ]);
    }
}
