<?php
declare(strict_types=1);

/**
 * Phase 4E-A: isolated Notify.lk adapter for staff activation.
 *
 * IMPORTANT: Not connected to provisioning, routes or cron. Sending is explicitly
 * opt-in and must not be enabled until reviewed account provisioning and resends
 * are implemented. Never log messages, API credentials or activation codes.
 *
 * Reuses the project's MobileNumber normalization, SmsGatewayException and
 * config/sms.php settings without altering the existing registration OTP sender.
 */
final class StaffActivationSmsGateway
{
    private const ENDPOINT = 'https://app.notify.lk/api/v1/send';
    private array $config;
    private ?Closure $transport;

    /** @param ?callable(array<string,mixed>,array<string,string>):array{http_status:int,body:string} $transport */
    public function __construct(?array $config = null, ?callable $transport = null)
    {
        $rootPath = defined('APP_ROOT') ? APP_ROOT : dirname(__DIR__, 2);
        $this->config = $config ?? require $rootPath . '/config/sms.php';
        $this->transport = $transport === null ? null : Closure::fromCallable($transport);
    }

    /**
     * Prepare the transient SMS without sending or persisting it.
     * Do not echo/log the output, as it contains a one-time secret.
     * @return array{to:string,message:string}
     */
    public static function prepare(string $mobile, string $activationCode): array
    {
        $normalized = MobileNumber::normalize($mobile);
        if ($normalized === null) {
            throw new InvalidArgumentException('Invalid staff mobile number.');
        }
        if (preg_match('/^[a-f0-9]{32}$/Di', $activationCode) !== 1) {
            throw new InvalidArgumentException('Invalid staff activation credential.');
        }
        $message = 'EcoLot LK staff activation code: ' . strtolower($activationCode)
            . '. Expires in 24 hours. Use the EcoLot LK staff activation page. Never share this code.';

        if (strlen($message) > 160 || preg_match('/[^\x20-\x7E]/D', $message) === 1) {
            throw new LogicException('Unexpected staff SMS template format.');
        }
        return ['to' => $normalized, 'message' => $message];
    }

    /**
     * Submit an activation SMS to Notify.lk. A successful result means the
     * provider ACCEPTED the request, NOT that the handset received the SMS.
     * No retries here: an unknown delivery outcome needs explicit reconciliation.
     */
    public function sendActivationCode(string $mobile, string $activationCode): void
    {
        $payload = self::prepare($mobile, $activationCode);
        if (getenv('ECOLOT_STAFF_SMS_SEND') !== '1') {
            throw new SmsGatewayException('Staff SMS delivery is disabled.');
        }
        foreach (['endpoint', 'user_id', 'api_key', 'sender_id'] as $key) {
            if (!isset($this->config[$key]) || trim((string) $this->config[$key]) === '') {
                throw new SmsGatewayException('Notify.lk staff delivery is not configured.');
            }
        }
        if ((string) $this->config['endpoint'] !== self::ENDPOINT) {
            throw new SmsGatewayException('Unapproved SMS gateway endpoint.');
        }
        if (strcasecmp(trim((string) $this->config['sender_id']), 'NotifyDEMO') === 0) {
            throw new SmsGatewayException('Staff activation requires an approved non-demo Sender ID.');
        }

        $result = $this->transport !== null
            ? ($this->transport)($this->config, $payload)
            : $this->sendHttp($payload);

        $body = json_decode((string) ($result['body'] ?? ''), true);
        $status = (int) ($result['http_status'] ?? 0);
        if ($status < 200 || $status >= 300 || !is_array($body)
            || ($body['status'] ?? null) !== 'success') {
            throw new SmsGatewayException('Notify.lk did not accept the staff activation SMS.');
        }
    }

    /** @param array{to:string,message:string} $payload
     * @return array{http_status:int,body:string}
     */
    private function sendHttp(array $payload): array
    {
        if (!function_exists('curl_init')) {
            throw new SmsGatewayException('PHP cURL is required for SMS delivery.');
        }
        $handle = curl_init(self::ENDPOINT);
        if ($handle === false) {
            throw new SmsGatewayException('Could not initialize the SMS gateway.');
        }
        curl_setopt_array($handle, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query([
                'user_id' => $this->config['user_id'],
                'api_key' => $this->config['api_key'],
                'sender_id' => $this->config['sender_id'],
                'to' => $payload['to'],
                'message' => $payload['message'],
            ], '', '&', PHP_QUERY_RFC3986),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => min(10, max(1, (int) ($this->config['connect_timeout_seconds'] ?? 5))),
            CURLOPT_TIMEOUT => min(30, max(2, (int) ($this->config['timeout_seconds'] ?? 12))),
            CURLOPT_HTTPHEADER => ['Accept: application/json', 'Content-Type: application/x-www-form-urlencoded'],
        ]);
        try {
            $response = curl_exec($handle);
            $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        } finally {
            curl_close($handle);
        }
        if (!is_string($response)) {
            // Transport ambiguity: provider may or may not have accepted a request.
            throw new SmsGatewayException('SMS gateway response unavailable; delivery outcome unknown.');
        }
        return ['http_status' => $status, 'body' => $response];
    }
}
