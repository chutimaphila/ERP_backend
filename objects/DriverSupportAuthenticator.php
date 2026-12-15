<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/driver_support.php';

final class DriverSupportServiceIdentity
{
    public const SERVICE_ID = 'driver-support';

    private function __construct()
    {
    }

    public static function fromCredential(
        DriverSupportConfig $configuration,
        string $credential
    ): ?self {
        return $configuration->matchesApiKey($credential) ? new self() : null;
    }

    public function serviceId(): string
    {
        return self::SERVICE_ID;
    }

    /** Driver Support is approved for all factories. */
    public function factoryScope(): string
    {
        return 'all';
    }
}

final class DriverSupportAuthenticationResult
{
    private int $statusCode;
    private string $message;
    private ?DriverSupportServiceIdentity $identity;

    private function __construct(
        int $statusCode,
        string $message,
        ?DriverSupportServiceIdentity $identity
    ) {
        $this->statusCode = $statusCode;
        $this->message = $message;
        $this->identity = $identity;
    }

    public static function success(DriverSupportServiceIdentity $identity): self
    {
        return new self(200, 'Service authenticated.', $identity);
    }

    public static function failure(int $statusCode, string $message): self
    {
        return new self($statusCode, $message, null);
    }

    public function statusCode(): int
    {
        return $this->statusCode;
    }

    public function message(): string
    {
        return $this->message;
    }

    public function identity(): ?DriverSupportServiceIdentity
    {
        return $this->identity;
    }

    public function isAuthenticated(): bool
    {
        return $this->identity !== null;
    }
}

/** Validates only the dedicated X-API-Key service credential. */
final class DriverSupportAuthenticator
{
    private const HEADER_NAME = 'x-api-key';
    private const API_KEY_PATTERN = '/\A[a-f0-9]{64}\z/';

    private DriverSupportConfig $configuration;

    public function __construct(DriverSupportConfig $configuration)
    {
        $this->configuration = $configuration;
    }

    /** @param array<string, mixed> $headers Raw request header map. */
    public function authenticate(array $headers): DriverSupportAuthenticationResult
    {
        if ($this->configuration->status() !== 'ready') {
            return DriverSupportAuthenticationResult::failure(
                503,
                'Driver Support integration is unavailable.'
            );
        }

        $matches = [];
        foreach ($headers as $name => $value) {
            if (is_string($name) && strtolower($name) === self::HEADER_NAME) {
                $matches[] = $value;
            }
        }

        if (count($matches) !== 1 || !is_string($matches[0])) {
            return DriverSupportAuthenticationResult::failure(
                401,
                'Service authentication failed.'
            );
        }

        $candidate = $matches[0];
        if (preg_match(self::API_KEY_PATTERN, $candidate) !== 1) {
            return DriverSupportAuthenticationResult::failure(
                401,
                'Service authentication failed.'
            );
        }

        $identity = DriverSupportServiceIdentity::fromCredential($this->configuration, $candidate);
        if ($identity === null) {
            return DriverSupportAuthenticationResult::failure(
                401,
                'Service authentication failed.'
            );
        }

        return DriverSupportAuthenticationResult::success($identity);
    }

    /** Read HTTP headers from the current SAPI without consulting query parameters. */
    public function authenticateFromGlobals(?array $server = null): DriverSupportAuthenticationResult
    {
        $server ??= $_SERVER;
        $headers = [];
        if (function_exists('getallheaders')) {
            $sapiHeaders = getallheaders();
            if (is_array($sapiHeaders)) {
                $headers = $sapiHeaders;
            }
        }

        $headerValue = $this->singleHeaderValue($headers);
        if ($headerValue['ambiguous']) {
            return $this->authenticate(['X-API-Key' => []]);
        }

        $serverHasHeader = array_key_exists('HTTP_X_API_KEY', $server);
        if ($serverHasHeader) {
            $serverValue = $server['HTTP_X_API_KEY'];
            if (!is_string($serverValue)) {
                return $this->authenticate(['X-API-Key' => []]);
            }
            if ($headerValue['present'] && !hash_equals($headerValue['value'], $serverValue)) {
                return $this->authenticate([
                    'X-API-Key' => $headerValue['value'],
                    'x-api-key' => $serverValue,
                ]);
            }
            if (!$headerValue['present']) {
                $headers['X-API-Key'] = $serverValue;
            }
        }

        return $this->authenticate($headers);
    }

    /** @return array{present: bool, ambiguous: bool, value: string} */
    private function singleHeaderValue(array $headers): array
    {
        $values = [];
        foreach ($headers as $name => $value) {
            if (is_string($name) && strtolower($name) === self::HEADER_NAME) {
                $values[] = $value;
            }
        }

        if ($values === []) {
            return ['present' => false, 'ambiguous' => false, 'value' => ''];
        }
        if (count($values) !== 1 || !is_string($values[0])) {
            return ['present' => true, 'ambiguous' => true, 'value' => ''];
        }

        return ['present' => true, 'ambiguous' => false, 'value' => $values[0]];
    }
}
