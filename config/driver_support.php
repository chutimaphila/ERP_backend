<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

/** Fail-closed, local-development-only configuration for Driver Support. */
final class DriverSupportConfig
{
    private const API_KEY_PATTERN = '/\A[a-f0-9]{64}\z/';
    private string $status;
    private ?string $apiKey;

    private function __construct(
        string $status,
        ?string $apiKey
    ) {
        $this->status = $status;
        $this->apiKey = $apiKey;
    }

    public static function fromEnvironment(
        ?array $environment = null,
        ?array $processEnvironment = null
    ): self
    {
        $names = ['APP_ENV', 'DRIVER_SUPPORT_ENABLED', 'DRIVER_SUPPORT_API_KEY'];
        $applicationSources = $environment === null
            ? [$_ENV, $_SERVER]
            : [$environment];

        if ($processEnvironment === null) {
            $processEnvironment = [];
            if ($environment === null) {
                foreach ($names as $name) {
                    $value = getenv($name);
                    if ($value !== false) {
                        $processEnvironment[$name] = $value;
                    }
                }
            }
        }

        $resolvedEnvironment = [];
        foreach ($names as $name) {
            $values = [];
            foreach (array_merge($applicationSources, [$processEnvironment]) as $source) {
                if (!array_key_exists($name, $source)) {
                    continue;
                }

                if (!is_string($source[$name])) {
                    return new self('unavailable', null);
                }
                $values[] = $source[$name];
            }

            if ($values !== [] && count(array_unique($values, SORT_STRING)) !== 1) {
                return new self('unavailable', null);
            }
            if ($values !== []) {
                $resolvedEnvironment[$name] = $values[0];
            }
        }
        $environment = $resolvedEnvironment;

        if (!array_key_exists('DRIVER_SUPPORT_ENABLED', $environment)) {
            return new self('disabled', null);
        }

        $enabledValue = $environment['DRIVER_SUPPORT_ENABLED'];
        if (!is_string($enabledValue) || !in_array(strtolower(trim($enabledValue)), ['true', 'false'], true)) {
            return new self('unavailable', null);
        }
        if (strtolower(trim($enabledValue)) !== 'true') {
            return new self('disabled', null);
        }

        $appEnvironment = $environment['APP_ENV'] ?? null;
        if (!is_string($appEnvironment) || !in_array($appEnvironment, ['local', 'production'], true)) {
            return new self('unavailable', null);
        }

        $apiKey = $environment['DRIVER_SUPPORT_API_KEY'] ?? null;
        if (!is_string($apiKey) || preg_match(self::API_KEY_PATTERN, $apiKey) !== 1) {
            return new self('unavailable', null);
        }

        return new self('ready', $apiKey);
    }

    public function status(): string
    {
        return $this->status;
    }

    public function matchesApiKey(string $candidate): bool
    {
        return $this->status === 'ready' &&
            $this->apiKey !== null &&
            hash_equals($this->apiKey, $candidate);
    }
}
