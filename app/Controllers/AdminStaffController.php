<?php
declare(strict_types=1);

final class AdminStaffController extends Controller
{
    public function show(string $id): void
    {
        Auth::requireRole('ADMIN');
        try {
            $staff = (new AdminStaffService())->editableStaff((int) Auth::id(), $this->staffId($id));
        } catch (OutOfBoundsException) {
            http_response_code(404);
            echo 'Staff account unavailable.';
            return;
        } catch (DomainException) {
            http_response_code(403);
            echo '403 Forbidden';
            return;
        }
        $this->view('admin/staff-account', [
            'currentPage' => 'users',
            'staff' => $staff,
            'error' => Session::pullFlash('staff_account_error'),
            'deactivationError' => Session::pullFlash('staff_deactivation_error'),
        ]);
    }

    public function submit(string $id): void
    {
        Auth::requireRole('ADMIN');
        if (!$this->hasValidCsrfToken()) {
            http_response_code(403);
            echo '403 Forbidden';
            return;
        }

        $operation = $this->postString('operation');
        $errorKey = $operation === 'deactivate' ? 'staff_deactivation_error' : 'staff_account_error';
        try {
            $target = $this->staffId($id);
            $admin = (int) Auth::id();
            $service = new AdminStaffService();
            if ($operation === 'edit') {
                foreach (['full_name', 'email'] as $field) {
                    if (!isset($_POST[$field]) || !is_string($_POST[$field])) {
                        throw new DomainException('Enter a valid name and email address.');
                    }
                }
                $service->edit($admin, $target, $this->postString('full_name'), $this->postString('email'));
            } elseif ($operation === 'deactivate') {
                $service->deactivate($admin, $target, $this->postString('reason'), $this->postString('confirm') === 'disable');
            } else {
                throw new DomainException('Choose a supported staff action.');
            }
        } catch (OutOfBoundsException) {
            http_response_code(404);
            echo 'Staff account unavailable.';
            return;
        } catch (DomainException $error) {
            Session::flash($errorKey, $error->getMessage());
            $this->redirect('/admin/staff/' . (int) $id);
        } catch (PDOException $error) {
            error_log('Staff account update failed: ' . $error::class);
            Session::flash($errorKey, 'Unable to save this staff account. Please try again.');
            $this->redirect('/admin/staff/' . (int) $id);
        }

        Session::flash('staff_account_success', $operation === 'edit' ? 'Staff details updated.' : 'Staff account deactivated.');
        $this->redirect('/admin/users');
    }

    private function staffId(string $id): int
    {
        $value = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($value === false) {
            throw new OutOfBoundsException('Staff account unavailable.');
        }
        return $value;
    }
}
