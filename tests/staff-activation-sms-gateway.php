<?php
declare(strict_types=1);

// No DB, internet, live credentials or real messages required.
$root = dirname(__DIR__);
require_once $root . '/app/Core/MobileNumber.php';
require_once $root . '/app/Services/SmsGatewayException.php';
require_once $root . '/app/Services/StaffActivationSmsGateway.php';

$checks = 0;
$check = static function (bool $ok, string $message) use (&$checks): void {
    if (!$ok) { throw new RuntimeException('FAIL: ' . $message); }
    ++$checks;
    echo 'PASS: ' . $message . PHP_EOL;
};
$mustThrow = static function (callable $action, string $label) use ($check): void {
    try { $action(); } catch (InvalidArgumentException | SmsGatewayException $e) {
        $check(true, $label);
        return;
    }
    throw new RuntimeException('FAIL: ' . $label . ' unexpectedly allowed');
};
$previous = getenv('ECOLOT_STAFF_SMS_SEND');
try {
    putenv('ECOLOT_STAFF_SMS_SEND');
    $code = 'a1b2c3d4e5f60718293a4b5c6d7e8f90';
    $preview = StaffActivationSmsGateway::prepare('0771234567', $code);
    $check($preview['to'] === '94771234567', 'Local mobile normalized for Notify.lk');
    $check(str_contains($preview['message'], $code), 'Transient message contains the one-time code');
    $check(strlen($preview['message']) <= 160, 'Message fits within 160 ASCII characters');
    $check(StaffActivationSmsGateway::prepare('+94771234567', $code)['to'] === '94771234567', 'International mobile accepted');
    $mustThrow(fn() => StaffActivationSmsGateway::prepare('invalid', $code), 'Invalid mobile refused');
    $mustThrow(fn() => StaffActivationSmsGateway::prepare('0771234567', '123456'), 'Wrong-length activation code refused');

    $config = [
        'endpoint' => 'https://app.notify.lk/api/v1/send',
        'user_id' => 'dummy-user', 'api_key' => 'dummy-key', 'sender_id' => 'ECOLOTLK',
    ];
    $calls = 0;
    $fake = static function (array $settings, array $payload) use (&$calls, $check): array {
        $calls++;
        $check($settings['sender_id'] === 'ECOLOTLK', 'Fake transport uses approved Sender ID');
        $check($payload['to'] === '94771234567', 'Fake transport receives normalized number');
        return ['http_status' => 200, 'body' => '{"status":"success","data":"Sent"}'];
    };
    $gateway = new StaffActivationSmsGateway($config, $fake);
    $mustThrow(fn() => $gateway->sendActivationCode('0771234567', $code), 'Sending disabled by default');
    $check($calls === 0, 'Default-off guard prevents transport use');
    putenv('ECOLOT_STAFF_SMS_SEND=1');
    $mustThrow(fn() => (new StaffActivationSmsGateway($config + [], $fake))
        ->sendActivationCode('0771234567', 'invalid'), 'Bad code cannot reach transport');
    $mustThrow(fn() => (new StaffActivationSmsGateway(array_replace($config, ['sender_id'=>'NotifyDEMO']), $fake))
        ->sendActivationCode('0771234567', $code), 'NotifyDEMO prohibited for activation');
    $mustThrow(fn() => (new StaffActivationSmsGateway(array_replace($config, ['api_key'=>'']), $fake))
        ->sendActivationCode('0771234567', $code), 'Missing credentials blocked');
    $mustThrow(fn() => (new StaffActivationSmsGateway(array_replace($config, ['endpoint'=>'http://127.0.0.1/']), $fake))
        ->sendActivationCode('0771234567', $code), 'Unexpected destination blocked');
    $check($calls === 0, 'Invalid scenarios never use the transport');
    $gateway->sendActivationCode('0771234567', $code);
    $check($calls === 1, 'Provider-accepted fake response handled');
    $failure = new StaffActivationSmsGateway($config, static fn() => ['http_status'=>503,'body'=>'{"status":"error"}']);
    $mustThrow(fn() => $failure->sendActivationCode('0771234567', $code), 'Provider failure is not reported as delivered');
    echo "ALL STAFF SMS GATEWAY CONTRACT TESTS PASSED ({$checks} assertions).\n";
    echo "NO DATABASE, NETWORK OR REAL SMS WAS USED.\n";
} finally {
    if ($previous === false) { putenv('ECOLOT_STAFF_SMS_SEND'); }
    else { putenv('ECOLOT_STAFF_SMS_SEND=' . $previous); }
}
