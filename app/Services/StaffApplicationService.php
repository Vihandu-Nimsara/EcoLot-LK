<?php
declare(strict_types=1);

final class StaffApplicationService
{
    public const ROLES = ['MUNICIPAL_OFFICER' => 'Municipal Officer', 'COLLECTOR' => 'Collector'];

    public static function validate(array $input): array
    {
        $errors = [];
        foreach (['full_name' => 120, 'organization_name' => 180, 'employee_reference' => 120] as $field => $limit) {
            $value = $input[$field];
            if ($value === '' || !mb_check_encoding($value, 'UTF-8') || mb_strlen($value, 'UTF-8') > $limit
                || preg_match('/[\x00-\x1F\x7F]/', $value)) {
                $errors[$field] = "Enter valid text of up to $limit characters.";
            }
        }
        $input['mobile_number'] = MobileNumber::normalize($input['mobile_number']);
        if ($input['mobile_number'] === null) {
            $errors['mobile_number'] = 'Enter a valid Sri Lankan mobile number.';
        }
        $input['email'] = strtolower($input['email']);
        if (strlen($input['email']) > 255 || !filter_var($input['email'], FILTER_VALIDATE_EMAIL)) {
            $errors['email'] = 'Enter a valid email address.';
        }
        if (!isset(self::ROLES[$input['requested_role']])) {
            $errors['requested_role'] = 'Choose Municipal Officer or Collector.';
        }
        return [$input, $errors];
    }

    public function submit(PDO $db, array $input, string $submission): void
    {
        if ($db->inTransaction()) {
            throw new LogicException('Staff intake requires autocommit.');
        }

        // Serialize native submissions on either contact, in a consistent order across workers.
        $locks = [
            hash('sha256', 'EcoLotStaffApplication:mobile:' . $input['mobile_number']),
            hash('sha256', 'EcoLotStaffApplication:email:' . $input['email']),
        ];
        sort($locks, SORT_STRING);
        $acquired = [];
        $acquire = $db->prepare('SELECT GET_LOCK(?, 5)');
        $release = $db->prepare('SELECT RELEASE_LOCK(?)');
        try {
            foreach ($locks as $lock) {
                $acquire->execute([$lock]);
                $locked = $acquire->fetchColumn();
                $acquire->closeCursor();
                if ((int) $locked !== 1) {
                    throw new RuntimeException('Staff application contact lock unavailable.');
                }
                $acquired[] = $lock;
            }

            $key = hash('sha256', 'EcoLotStaffRequest:NATIVE_WEB:' . $submission);
            $pending = $db->prepare("SELECT 1 FROM staff_account_requests
                WHERE request_status = 'PENDING' AND (mobile_number = ? OR BINARY email = ?) LIMIT 1");
            $pending->execute([$input['mobile_number'], $input['email']]);
            if ($pending->fetchColumn() !== false) {
                return;
            }

            $insert = $db->prepare("INSERT INTO staff_account_requests
                (source_system, source_response_key, submitted_at, full_name, email, mobile_number,
                 requested_role, organization_name, employee_reference, request_status)
                VALUES ('NATIVE_WEB', :response_key, CURRENT_TIMESTAMP, :full_name, :email, :mobile_number,
                 :requested_role, :organization_name, :employee_reference, 'PENDING')
                ON DUPLICATE KEY UPDATE source_response_key = source_response_key");
            $insert->execute(['response_key' => $key] + $input);
        } finally {
            foreach (array_reverse($acquired) as $lock) {
                $release->execute([$lock]);
                $release->closeCursor();
            }
        }
    }
}
