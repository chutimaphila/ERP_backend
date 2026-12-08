<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

/** Feature gate for Local and Production employee document proxy endpoints. */
final class DriverFileConfig
{
    private string $status;

    private function __construct(string $status)
    {
        $this->status = $status;
    }

    public static function fromEnvironment(
        ?array $environment = null,
        ?array $processEnvironment = null
    ): self {
        $names = ['APP_ENV', 'DRIVER_FILE_INTEGRATION_ENABLED'];
        $applicationSources = $environment === null ? [$_ENV, $_SERVER] : [$environment];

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

        $resolved = [];
        foreach ($names as $name) {
            $values = [];
            foreach (array_merge($applicationSources, [$processEnvironment]) as $source) {
                if (!array_key_exists($name, $source)) {
                    continue;
                }
                if (!is_string($source[$name])) {
                    return new self('unavailable');
                }
                $values[] = $source[$name];
            }
            if ($values !== [] && count(array_unique($values, SORT_STRING)) !== 1) {
                return new self('unavailable');
            }
            if ($values !== []) {
                $resolved[$name] = $values[0];
            }
        }

        $environmentName = $resolved['APP_ENV'] ?? null;
        if (!is_string($environmentName) || !in_array($environmentName, ['local', 'production'], true)) {
            return new self('unavailable');
        }

        $enabled = $resolved['DRIVER_FILE_INTEGRATION_ENABLED'] ?? 'false';
        if (!in_array(strtolower(trim($enabled)), ['true', 'false'], true)) {
            return new self('unavailable');
        }
        if (strtolower(trim($enabled)) !== 'true') {
            return new self('disabled');
        }

        return new self($environmentName === 'local' ? 'enabled_local' : 'enabled_production');
    }

    public function status(): string
    {
        return $this->status;
    }

    public function isEnabledLocally(): bool
    {
        return $this->status === 'enabled_local';
    }

    public function isEnabledInProduction(): bool
    {
        return $this->status === 'enabled_production';
    }
}
