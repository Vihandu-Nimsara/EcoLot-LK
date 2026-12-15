<?php
declare(strict_types=1);

final class PublicRegistrationService
{
    private const POSTAL_CODES = [
        '11100',
        '10800',
        '10600',
        '10500',
        '00800',
        '00700',
    ];

    // Rough bounding box around Sri Lanka, used to reject impossible pins.
    private const LAT_MIN = 5.85;
    private const LAT_MAX = 9.90;
    private const LNG_MIN = 79.50;
    private const LNG_MAX = 81.95;

    public function validate(array $input): array
    {
        $validator = new Validator();
        $validator->validate($input, [
            'first_name' => ['required', 'min:2', 'max:60'],
            'last_name' => ['required', 'min:2', 'max:60'],
            'contact_number' => ['required', 'max:20'],
            'email' => ['email', 'max:255'],
            'password' => ['required', 'min:8', 'max:128'],
            'password_confirmation' => ['required', 'max:128'],
            'postal_code' => [
                'required',
                'in:' . implode(',', self::POSTAL_CODES),
            ],
            'address' => ['required', 'min:5', 'max:500'],
        ]);

        $errors = $validator->errors();
        $mobileNumber = MobileNumber::normalize($input['contact_number']);

        if ($mobileNumber === null) {
            $errors['contact_number'][] =
                'Enter a valid Sri Lankan mobile number.';
        }

        $postalArea = null;

        if (!isset($errors['postal_code'])) {
            $postalArea = (new PostalCodeArea())->findActiveByPostalCode(
                $input['postal_code']
            );

            if ($postalArea === null) {
                $errors['postal_code'][] =
                    'The selected postal area is not currently available.';
            }
        }

        $this->validateMapLocation($input, $errors);

        PasswordPolicy::validate($input['password'], $input['password_confirmation'], $errors, 'password', 'password_confirmation');
        $this->validateUniqueness($input, $mobileNumber, $errors);

        return [
            'errors' => $errors,
            'mobile_number' => $mobileNumber,
            'postal_area_id' => $postalArea === null
                ? null
                : (int) $postalArea['postal_area_id'],
        ];
    }

    public function createPendingUser(
        array $input,
        string $mobileNumber,
        int $postalAreaId
    ): int {
        $connection = Database::connection();

        try {
            $connection->beginTransaction();
            $userId = (new User($connection))->create([
                'full_name' => trim(
                    $input['first_name'] . ' ' . $input['last_name']
                ),
                'mobile_number' => $mobileNumber,
                'email' => $input['email'] === '' ? null : $input['email'],
                'password_hash' => password_hash(
                    $input['password'],
                    PASSWORD_DEFAULT
                ),
                'role' => 'PUBLIC_USER',
                'account_status' => 'PENDING',
            ]);

            (new PublicProfile($connection))->create([
                'user_id' => $userId,
                'postal_area_id' => $postalAreaId,
                'address' => $input['address'],
                'latitude' => round((float) $input['latitude'], 7),
                'longitude' => round((float) $input['longitude'], 7),
            ]);

            $connection->commit();

            return $userId;
        } catch (Throwable $exception) {
            if ($connection->inTransaction()) {
                $connection->rollBack();
            }

            throw $exception;
        }
    }

    private function validateMapLocation(array $input, array &$errors): void
    {
        $latitude = $input['latitude'] ?? '';
        $longitude = $input['longitude'] ?? '';

        if ($latitude === '' || $longitude === '') {
            $errors['latitude'][] =
                'Select your location on the map or enter its latitude and longitude.';

            return;
        }

        if (!is_numeric($latitude) || !is_numeric($longitude)) {
            $errors['latitude'][] = 'The selected map location is invalid.';

            return;
        }

        $lat = (float) $latitude;
        $lng = (float) $longitude;

        if (
            $lat < self::LAT_MIN || $lat > self::LAT_MAX
            || $lng < self::LNG_MIN || $lng > self::LNG_MAX
        ) {
            $errors['latitude'][] =
                'The selected location must be within Sri Lanka.';
        }
    }

    private function validateUniqueness(
        array $input,
        ?string $mobileNumber,
        array &$errors
    ): void {
        $userModel = new User();

        if (
            $mobileNumber !== null
            && $userModel->findByMobileNumber($mobileNumber) !== null
        ) {
            $errors['contact_number'][] =
                'An account already exists with this mobile number.';
        }

        if (
            $input['email'] !== ''
            && $userModel->findByEmail($input['email']) !== null
        ) {
            $errors['email'][] =
                'An account already exists with this email address.';
        }
    }
}
