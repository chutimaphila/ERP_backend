<?php

declare(strict_types=1);

require_once __DIR__ . '/PhpCompatibility.php';

require_once __DIR__ . '/../config/erp_api.php';

class ErpApiClient
{
    private const MAX_RESPONSE_BYTES = 1048576;

    private string $baseUrl;
    private int $timeout;
    /** @var callable|null */
    private $transport;

    /** @param callable|null $transport Test seam: ($url, $method, $headers, $body, $options, $write): array{body:string,status:int} */
    public function __construct(
        ?callable $transport = null,
        ?string $baseUrlOverride = null,
        ?int $timeoutOverride = null
    )
    {
        $this->baseUrl = rtrim($baseUrlOverride ?? ErpApiConfig::getBaseUrl(), '/');
        $this->timeout = $timeoutOverride ?? ErpApiConfig::getTimeout();
        $this->transport = $transport;

        if ($this->timeout < 1 || $this->timeout > 300) {
            throw new InvalidArgumentException('Invalid ERP API timeout.');
        }

        self::validateBaseUrl($this->baseUrl);
    }

    /** Validate a candidate ERP origin without creating a client or making a request. */
    public static function isValidBaseUrl(string $baseUrl): bool
    {
        try {
            self::validateBaseUrl($baseUrl);
            return true;
        } catch (RuntimeException $e) {
            return false;
        }
    }

    private static function validateBaseUrl(string $baseUrl): void
    {
        if ($baseUrl === '' || preg_match('/[\x00-\x20\x7f]/', $baseUrl) || strpbrk($baseUrl, "\\") !== false) {
            throw new RuntimeException('ERP API base URL must be a valid HTTPS origin.');
        }
        $parts = parse_url($baseUrl);
        if (
            !is_array($parts) ||
            strtolower((string) ($parts['scheme'] ?? '')) !== 'https' ||
            !isset($parts['host']) || !self::isValidHost((string) $parts['host']) ||
            isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment']) ||
            isset($parts['query']) || (isset($parts['port']) && ($parts['port'] < 1 || $parts['port'] > 65535)) ||
            (isset($parts['path']) && $parts['path'] !== '' && $parts['path'] !== '/')
        ) {
            throw new RuntimeException('ERP API base URL must be a valid HTTPS origin.');
        }
    }

    private static function isValidHost(string $host): bool
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return true;
        }
        if (strlen($host) > 253 || filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false) {
            return false;
        }
        return true;
    }

    public function request(
        string $method,
        string $endpoint,
        ?array $payload = null,
        ?string $accessToken = null
    ): array {
        $method = strtoupper(trim($method));
        if (!in_array($method, ['GET', 'POST'], true)) {
            throw new InvalidArgumentException('Unsupported HTTP method.');
        }
        $this->validateEndpoint($endpoint);
        if ($method === 'POST' && $payload === null) {
            throw new InvalidArgumentException('POST request requires a payload.');
        }
        $body = null;
        if ($method === 'POST') {
            try {
                $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            } catch (JsonException $e) {
                throw new InvalidArgumentException('Invalid JSON request payload.', 0, $e);
            }
        }
        return $this->execute($method, $endpoint, $body, 'application/json', $accessToken);
    }

    public function get(string $endpoint, ?string $accessToken = null): array
    {
        return $this->request('GET', $endpoint, null, $accessToken);
    }

    public function post(string $endpoint, array $payload, ?string $accessToken = null): array
    {
        return $this->request('POST', $endpoint, $payload, $accessToken);
    }

    public function postRaw(
        string $endpoint,
        string $body,
        string $contentType,
        ?string $accessToken = null
    ): array {
        $this->validateEndpoint($endpoint);
        if (!in_array($contentType, ['application/json', 'application/x-www-form-urlencoded'], true)) {
            throw new InvalidArgumentException('Unsupported ERP request content type.');
        }
        return $this->execute('POST', $endpoint, $body, $contentType, $accessToken);
    }

    private function validateEndpoint(string $endpoint): void
    {
        if (
            $endpoint === '' || $endpoint[0] !== '/' || PhpCompatibility::startsWith($endpoint, '//') ||
            PhpCompatibility::contains($endpoint, '://') || strpbrk($endpoint, "\\\r\n\t") !== false || preg_match('/[\x00-\x20\x7f]/', $endpoint)
        ) {
            throw new InvalidArgumentException('Invalid ERP API endpoint.');
        }
    }

    private static function accumulateResponse(string &$response, string $chunk): bool
    {
        if (strlen($response) + strlen($chunk) > self::MAX_RESPONSE_BYTES) {
            return false;
        }
        $response .= $chunk;
        return true;
    }

    private static function securityOptions(int $timeout): array
    {
        return [
            'connect_timeout' => 5,
            'timeout' => $timeout,
            'verify_peer' => true,
            'verify_host' => 2,
            'follow_redirects' => false,
        ];
    }

    private function execute(
        string $method,
        string $endpoint,
        ?string $body,
        string $contentType,
        ?string $accessToken
    ): array {
        if ($accessToken !== null && ($accessToken === '' || preg_match('/[\x00-\x20\x7f]/', $accessToken))) {
            throw new InvalidArgumentException('Invalid ERP access token header value.');
        }
        $headers = ['Accept: application/json', 'Content-Type: ' . $contentType];
        if ($accessToken !== null) {
            $headers[] = 'Authorization: Bearer ' . $accessToken;
        }
        $url = $this->baseUrl . $endpoint;
        $options = self::securityOptions($this->timeout);
        $options['max_response_bytes'] = self::MAX_RESPONSE_BYTES;
        if ($this->transport !== null) {
            try {
                $result = ($this->transport)(
                    $url,
                    $method,
                    $headers,
                    $body,
                    $options,
                    static function (string $chunk, string &$buffer): bool {
                        return self::accumulateResponse($buffer, $chunk);
                    }
                );
            } catch (Throwable $e) {
                if ($e instanceof ResponseTooLargeException) {
                    throw new RuntimeException('ERP API response exceeded the configured size limit.');
                }
                throw new RuntimeException('ERP API transport failed.');
            }
            if (!is_array($result) || !isset($result['body'], $result['status']) || !is_string($result['body']) || !is_int($result['status'])) {
                throw new RuntimeException('ERP API transport returned an invalid result.');
            }
            $response = $result['body'];
            $status = $result['status'];
        } else {
            $response = '';
            $overflow = false;
            $curl = curl_init();
            if ($curl === false) {
                throw new RuntimeException('Unable to initialize ERP API transport.');
            }
            $curlOptions = [
                CURLOPT_URL => $url,
                CURLOPT_CUSTOMREQUEST => $method,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_CONNECTTIMEOUT => $options['connect_timeout'],
                CURLOPT_TIMEOUT => $options['timeout'],
                CURLOPT_SSL_VERIFYPEER => $options['verify_peer'],
                CURLOPT_SSL_VERIFYHOST => $options['verify_host'],
                CURLOPT_FOLLOWLOCATION => $options['follow_redirects'],
                CURLOPT_RETURNTRANSFER => false,
                CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$response, &$overflow): int {
                    if (!self::accumulateResponse($response, $chunk)) {
                        $overflow = true;
                        return 0;
                    }
                    return strlen($chunk);
                },
            ];
            if ($body !== null) {
                $curlOptions[CURLOPT_POSTFIELDS] = $body;
            }
            try {
                if (!curl_setopt_array($curl, $curlOptions)) {
                    throw new RuntimeException('Unable to configure ERP API transport.');
                }
                $executed = curl_exec($curl);
                $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
            } catch (Throwable $e) {
                throw new RuntimeException('ERP API transport failed.');
            } finally {
                curl_close($curl);
            }
            if ($overflow) {
                throw new RuntimeException('ERP API response exceeded the configured size limit.');
            }
            if ($executed === false) {
                throw new RuntimeException('ERP API transport failed.');
            }
        }
        if (strlen($response) > self::MAX_RESPONSE_BYTES) {
            throw new RuntimeException('ERP API response exceeded the configured size limit.');
        }
        if ($status < 200 || $status >= 300) {
            throw new RuntimeException('ERP API request failed with HTTP ' . $status, $status);
        }
        try {
            $decoded = json_decode($response, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException('ERP API returned invalid JSON.', $status);
        }
        if (!is_array($decoded)) {
            throw new RuntimeException('ERP API response format is invalid.');
        }
        return $decoded;
    }
}

final class ResponseTooLargeException extends RuntimeException
{
}
