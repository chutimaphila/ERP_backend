<?php

declare(strict_types=1);

/** KPN DRIVER could not answer (down, misconfigured token, invalid answer). Never carries the token or the body. */
final class KpnDriverUnavailableException extends RuntimeException
{
}

/**
 * Calls the KPN DRIVER partner API with the Bearer token (docs/trip-management-api.md);
 * also the booking system's status API, which works the same way (docs/arrange-status-api.md).
 * HTTPS only, peer verified, no redirects, the answer is capped at MAX_RESPONSE_BYTES.
 */
final class KpnDriverClient
{
    private const MAX_RESPONSE_BYTES = 2097152;

    /** @var string */
    private $baseUrl;
    /** @var string */
    private $token;
    /** @var int */
    private $timeout;
    /** @var callable|null */
    private $transport;

    /**
     * @param callable|null $transport Test seam: (string $url, string $method, array $headers, ?string $body, int $timeout): array{status:int, body:string}
     */
    public function __construct(string $baseUrl, string $token, int $timeout, ?callable $transport = null)
    {
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->token = $token;
        $this->timeout = $timeout;
        $this->transport = $transport;
    }

    public static function fromConfig(): self
    {
        require_once __DIR__ . '/../config/kpn_driver.php';

        return new self(KpnDriverConfig::getBaseUrl(), KpnDriverConfig::getToken(), KpnDriverConfig::getTimeout());
    }

    /**
     * GET or POST one partner path. 2xx/4xx answers come back as status + decoded JSON;
     * 401/403 (wrong token), 5xx, 429, a transport failure or an invalid answer throw KpnDriverUnavailableException.
     *
     * @param array<string, string> $query
     * @param array<string, mixed>|null $payload
     * @return array{status: int, data: array}
     */
    public function request(string $method, string $path, array $query = [], ?array $payload = null): array
    {
        if (!in_array($method, ['GET', 'POST'], true) || preg_match('#\A/[a-z0-9/-]+\z#', $path) !== 1) {
            throw new InvalidArgumentException('Invalid KPN DRIVER request.');
        }
        $url = $this->baseUrl . $path . ($query === [] ? '' : '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986));
        $body = null;
        if ($payload !== null) {
            $body = json_encode($payload, JSON_UNESCAPED_UNICODE);
            if (!is_string($body)) {
                throw new InvalidArgumentException('Invalid KPN DRIVER request payload.');
            }
        }
        $headers = ['Accept: application/json', 'Authorization: Bearer ' . $this->token, 'User-Agent: KPATT-ERP/1.0'];
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
        }

        try {
            $result = $this->transport !== null
                ? ($this->transport)($url, $method, $headers, $body, $this->timeout)
                : $this->curl($url, $method, $headers, $body);
        } catch (Throwable $exception) {
            throw new KpnDriverUnavailableException('KPN DRIVER transport failed.');
        }
        if (!is_array($result) || !isset($result['status'], $result['body']) || !is_int($result['status']) || !is_string($result['body'])) {
            throw new KpnDriverUnavailableException('KPN DRIVER transport returned an invalid result.');
        }

        $status = $result['status'];
        if ($status === 401 || $status === 403 || $status === 429 || $status >= 500 || $status < 200 || ($status >= 300 && $status < 400)) {
            throw new KpnDriverUnavailableException('KPN DRIVER answered HTTP ' . $status . '.', $status);
        }
        $data = json_decode($result['body'], true);
        if (!is_array($data)) {
            throw new KpnDriverUnavailableException('KPN DRIVER answer is not JSON.');
        }

        return ['status' => $status, 'data' => $data];
    }

    /**
     * @param list<string> $headers
     * @return array{status: int, body: string}
     */
    private function curl(string $url, string $method, array $headers, ?string $body): array
    {
        $curl = curl_init();
        if ($curl === false) {
            throw new RuntimeException('Unable to initialize KPN DRIVER transport.');
        }
        $response = '';
        $tooLarge = false;
        $options = [
            CURLOPT_URL => $url,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$response, &$tooLarge): int {
                if (strlen($response) + strlen($chunk) > self::MAX_RESPONSE_BYTES) {
                    $tooLarge = true;
                    return 0;
                }
                $response .= $chunk;
                return strlen($chunk);
            },
        ];
        if ($body !== null) {
            $options[CURLOPT_POSTFIELDS] = $body;
        }
        curl_setopt_array($curl, $options);
        $ok = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        curl_close($curl);
        if ($ok === false || $tooLarge) {
            throw new RuntimeException('KPN DRIVER request failed.');
        }

        return ['status' => $status, 'body' => $response];
    }
}
