<?php

declare(strict_types=1);

require_once __DIR__ . '/KpnDriverClient.php';
require_once __DIR__ . '/../config/driver_support_notify.php';

/**
 * Sends one contract message to Driver Support and turns the answer into a delivery status.
 * Never throws: a failed send must not undo the inspection that raised it.
 */
final class DriverSupportNotifier
{
    /** @var callable|null */
    private $transport;

    /** @param callable|null $transport test seam, see KpnDriverClient */
    public function __construct(?callable $transport = null)
    {
        $this->transport = $transport;
    }

    /** @return array{status:string, error:?string} status: SENT, FAILED, NO_DRIVER or DISABLED */
    public function deliver(array $message): array
    {
        if (($message['audience']['codes'] ?? []) === []) {
            return ['status' => 'NO_DRIVER', 'error' => null];
        }
        if (!DriverSupportNotifyConfig::isEnabled()) {
            return ['status' => 'DISABLED', 'error' => null];
        }
        try {
            $url = DriverSupportNotifyConfig::getUrl();
            $cut = strrpos($url, '/');
            $client = new KpnDriverClient(substr($url, 0, $cut), DriverSupportNotifyConfig::getToken(), DriverSupportNotifyConfig::getTimeout(), $this->transport);
            $answer = $client->request('POST', substr($url, $cut), [], $message);
        } catch (InvalidArgumentException $exception) {
            return ['status' => 'FAILED', 'error' => 'CONFIGURATION'];
        } catch (Throwable $exception) {
            // 401/403/429/5xx, timeout or no answer; the class message carries the HTTP status only
            return ['status' => 'FAILED', 'error' => substr(str_replace('KPN DRIVER', 'Driver Support', $exception->getMessage()), 0, 200)];
        }
        if ($answer['status'] === 200 || $answer['status'] === 201) {
            return ['status' => 'SENT', 'error' => null];
        }
        $code = $answer['data']['code'] ?? null;
        return ['status' => 'FAILED', 'error' => 'HTTP ' . $answer['status'] . (is_string($code) ? ' ' . substr($code, 0, 50) : '')];
    }
}
