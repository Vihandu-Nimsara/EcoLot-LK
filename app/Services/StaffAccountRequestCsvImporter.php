<?php
declare(strict_types=1);

/**
 * Safe staging import of Google Forms spreadsheet CSV exports.
 * This class cannot approve applications, create users, or send SMS.
 */
final class StaffAccountRequestCsvImporter
{
    private const MAX_BYTES = 2_000_000;
    private const MAX_ROWS = 5000;
    private const REQUIRED_HEADERS = [
        'timestamp',
        'full name',
        'email address',
        'mobile number',
        'requested role',
        'local authority / organization',
        'employee / appointment reference',
    ];

    /** @return array{records:array,duplicates_in_file:int,errors:array} */
    public function preview(string $path): array
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new InvalidArgumentException('CSV file could not be read.');
        }
        $size = filesize($path);
        if ($size === false || $size === 0 || $size > self::MAX_BYTES) {
            throw new InvalidArgumentException('CSV file must be between 1 byte and 2 MB.');
        }

        $stream = fopen($path, 'rb');
        if ($stream === false) {
            throw new RuntimeException('Could not open CSV file.');
        }

        try {
            $header = fgetcsv($stream, null, ',', '"', '');
            if (!is_array($header)) {
                throw new InvalidArgumentException('CSV header is missing.');
            }
            $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) ($header[0] ?? ''));
            $names = array_map(static fn ($h): string => strtolower(trim((string) $h)), $header);
            if (count(array_unique($names)) !== count($names)) {
                throw new InvalidArgumentException('CSV contains duplicate column names.');
            }
            foreach (self::REQUIRED_HEADERS as $name) {
                if (!in_array($name, $names, true)) {
                    throw new InvalidArgumentException("Required CSV column is missing: {$name}");
                }
            }
            $index = array_flip($names);
            $records = [];
            $errors = [];
            $seen = [];
            $duplicates = 0;
            $line = 1;

            while (($cells = fgetcsv($stream, null, ',', '"', '')) !== false) {
                $line++;
                if (count($cells) === 1 && ($cells[0] === null || trim((string) $cells[0]) === '')) {
                    continue;
                }
                if ($line > self::MAX_ROWS + 1) {
                    $errors[] = 'More than 5,000 CSV rows are not supported.';
                    break;
                }
                if (count($cells) !== count($names)) {
                    $errors[] = "Row {$line}: field count does not match the header.";
                    continue;
                }
                $get = static fn (string $column): string => isset($index[$column])
                    ? trim((string) $cells[$index[$column]]) : '';

                $name = $get('full name');
                $email = strtolower($get('email address'));
                $mobile = MobileNumber::normalize($get('mobile number'));
                $roleInput = strtoupper(str_replace(' ', '_', $get('requested role')));
                $role = in_array($roleInput, ['MUNICIPAL_OFFICER', 'COLLECTOR'], true)
                    ? $roleInput : null;
                $organization = $get('local authority / organization');
                $employeeRef = $get('employee / appointment reference');
                $timestamp = $get('timestamp');
                $date = DateTimeImmutable::createFromFormat(
                    '!Y-m-d H:i:s', $timestamp, new DateTimeZone('Asia/Colombo')
                );
                $dateValid = $date instanceof DateTimeImmutable
                    && $date->format('Y-m-d H:i:s') === $timestamp;

                $validText = static function (string $value, int $max): bool {
                    $length = function_exists('mb_strlen')
                        ? mb_strlen($value, 'UTF-8') : strlen($value);
                    return $value !== '' && $length <= $max
                        && preg_match('//u', $value) === 1
                        && preg_match('/[\x00-\x1F\x7F]/', $value) !== 1;
                };

                if (!$dateValid) {
                    $errors[] = "Row {$line}: timestamp must be YYYY-MM-DD HH:MM:SS in Sri Lanka local time.";
                } elseif (!$validText($name, 120)) {
                    $errors[] = "Row {$line}: invalid full name.";
                } elseif (strlen($email) > 255 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                    $errors[] = "Row {$line}: invalid email address.";
                } elseif ($mobile === null) {
                    $errors[] = "Row {$line}: invalid Sri Lankan mobile number.";
                } elseif ($role === null) {
                    $errors[] = "Row {$line}: role must be Municipal Officer or Collector.";
                } elseif (!$validText($organization, 180)) {
                    $errors[] = "Row {$line}: invalid organization name.";
                } elseif (!$validText($employeeRef, 120)) {
                    $errors[] = "Row {$line}: invalid employee or appointment reference.";
                } else {
                    // Google Forms CSV does not normally contain a response ID.
                    // If a stable Response ID column is provided, prefer it.
                    // Otherwise use timestamp + normalized contact data as a best-effort key.
                    $responseId = $get('response id');
                    $identity = $responseId !== ''
                        ? 'response-id|' . $responseId
                        : 'fallback|' . implode('|', [$timestamp, $mobile, $email]);
                    $key = hash('sha256', 'EcoLotLKStaffRequestV1|' . $identity);
                    if (isset($seen[$key])) {
                        $duplicates++;
                        continue;
                    }
                    $seen[$key] = true;
                    $records[] = [
                        'source_response_key' => $key,
                        'submitted_at' => $timestamp,
                        'full_name' => $name,
                        'email' => $email,
                        'mobile_number' => $mobile,
                        'requested_role' => $role,
                        'organization_name' => $organization,
                        'employee_reference' => $employeeRef,
                    ];
                }
            }
            return ['records' => $records, 'duplicates_in_file' => $duplicates, 'errors' => $errors];
        } finally {
            fclose($stream);
        }
    }

    /**
     * Atomic and idempotent import. Existing approvals are NEVER overwritten.
     * Caller must explicitly choose a safe database connection.
     * @return array{inserted:int,already_imported:int,duplicates_in_file:int}
     */
    public function import(string $path, PDO $db): array
    {
        $parsed = $this->preview($path);
        if ($parsed['errors'] !== []) {
            throw new InvalidArgumentException('CSV contains invalid rows. Nothing imported.');
        }
        if ($db->inTransaction()) {
            throw new LogicException('Importer requires its own transaction.');
        }
        $inserted = 0;
        $existing = 0;
        $db->beginTransaction();
        try {
            $lookup = $db->prepare(
                'SELECT request_id FROM staff_account_requests WHERE source_response_key = :source_response_key LIMIT 1'
            );
            $create = $db->prepare(
                'INSERT INTO staff_account_requests
                    (source_system, source_response_key, submitted_at, full_name, email,
                     mobile_number, requested_role, organization_name, employee_reference)
                 VALUES (\'GOOGLE_FORMS_CSV\', :source_response_key, :submitted_at, :full_name, :email,
                         :mobile_number, :requested_role, :organization_name, :employee_reference)'
            );
            foreach ($parsed['records'] as $record) {
                $lookup->execute(['source_response_key' => $record['source_response_key']]);
                if ($lookup->fetchColumn() !== false) {
                    $existing++;
                    continue;
                }
                $create->execute($record);
                $inserted++;
            }
            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
        return [
            'inserted' => $inserted,
            'already_imported' => $existing,
            'duplicates_in_file' => $parsed['duplicates_in_file'],
        ];
    }
}
