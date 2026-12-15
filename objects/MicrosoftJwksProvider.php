<?php

declare(strict_types=1);

use MiladRahimi\Jwt\Cryptography\Keys\RsaPublicKey;
use Strobotti\JWK\KeyConverter;
use Strobotti\JWK\KeyFactory;

/** Retrieves and persistently caches RSA signing keys from one trusted JWKS URI. */
final class MicrosoftJwksProvider
{
    private string $jwksUri;
    private string $cacheDirectory;
    private int $cacheTtl;
    private int $refreshInterval;
    private int $timeout;
    private int $maxResponseBytes;
    private $fetcher;
    private string $cacheNamespace;

    public function __construct(
        string $jwksUri,
        string $cacheDirectory,
        int $cacheTtl = 21600,
        int $refreshInterval = 60,
        int $timeout = 5,
        int $maxResponseBytes = 1048576,
        ?callable $fetcher = null
    ) {
        $parts = parse_url($jwksUri);
        if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            throw new InvalidArgumentException('A trusted HTTPS JWKS URI is required.');
        }
        if ($cacheDirectory === '' || $cacheTtl < 1 || $refreshInterval < 1 || $timeout < 1 || $timeout > 30 || $maxResponseBytes < 1024) {
            throw new InvalidArgumentException('Invalid JWKS provider configuration.');
        }

        $this->jwksUri = $jwksUri;
        $this->cacheDirectory = rtrim($cacheDirectory, DIRECTORY_SEPARATOR);
        $this->cacheTtl = $cacheTtl;
        $this->refreshInterval = $refreshInterval;
        $this->timeout = $timeout;
        $this->maxResponseBytes = $maxResponseBytes;
        $this->fetcher = $fetcher ?? [$this, 'fetch'];
        $this->cacheNamespace = hash('sha256', $jwksUri . '|' . $cacheDirectory);
    }

    public function getKey(string $kid): ?RsaPublicKey
    {
        if (!$this->isValidKid($kid)) {
            self::diagnostic('key_rejected');
            return null;
        }
        $cacheFile = $this->cacheFile();
        if ($cacheFile === null) {
            self::diagnostic('cache_directory_failure');
            return null;
        }

        $cached = $this->readCache($cacheFile);
        if ($cached !== null) {
            $keys = $this->parseValidatedKeySet($cached['jwks'], 'cache');
            if ($keys !== null && isset($keys[$kid])) {
                return $keys[$kid];
            }
        }

        $fresh = $this->refresh($cacheFile);
        if ($fresh === null) {
            return null;
        }
        $keys = $this->parseValidatedKeySet($fresh['jwks'], 'refreshed_cache');
        return $keys[$kid] ?? null;
    }

    private function cacheFile(): ?string
    {
        if (!is_dir($this->cacheDirectory) && !@mkdir($this->cacheDirectory, 0700, true) && !is_dir($this->cacheDirectory)) {
            return null;
        }
        if (is_link($this->cacheDirectory) || !is_writable($this->cacheDirectory)) {
            return null;
        }
        @chmod($this->cacheDirectory, 0700);
        return $this->cacheDirectory . DIRECTORY_SEPARATOR . $this->cacheNamespace . '.json';
    }

    private function refresh(string $cacheFile): ?array
    {
        $lock = @fopen($cacheFile . '.lock', 'c');
        if ($lock === false) {
            self::diagnostic('lock_open_failure');
            return null;
        }

        try {
            if (!flock($lock, LOCK_EX)) {
                self::diagnostic('lock_acquire_failure');
                return null;
            }

            // Another request may have refreshed while this request waited for the lock.
            $existing = $this->readCache($cacheFile);
            $now = time();
            if ($existing !== null && $existing['fetched_at'] + $this->refreshInterval > $now) {
                return $existing;
            }
            $attemptState = $this->readAttempt($cacheFile . '.attempt');
            if ($attemptState['status'] === 'invalid') {
                // Repair corrupted state once under the lock; future requests throttle against this persisted time.
                if (!$this->writeAttempt($cacheFile . '.attempt', $now)) {
                    self::diagnostic('attempt_recovery_write_failure');
                    return null;
                }
                self::diagnostic('attempt_state_recovered');
                return $existing;
            }
            $lastAttempt = $attemptState['timestamp'];
            if (is_int($lastAttempt) && $lastAttempt + $this->refreshInterval > $now) {
                self::diagnostic('refresh_throttled');
                return $existing;
            }

            // Persist before network I/O so failed attempts are throttled across requests.
            if (!$this->writeAttempt($cacheFile . '.attempt', $now)) {
                self::diagnostic('attempt_write_failure');
                return null;
            }

            try {
                $body = call_user_func($this->fetcher, $this->jwksUri, $this->timeout, $this->maxResponseBytes);
            } catch (Throwable $exception) {
                self::diagnostic('fetch_exception', get_class($exception));
                return null;
            }
            if (!is_string($body) || strlen($body) > $this->maxResponseBytes) {
                self::diagnostic('fetch_failure');
                return null;
            }

            try {
                $document = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
            } catch (JsonException $exception) {
                self::diagnostic('invalid_jwks_json');
                return null;
            }
            if (!is_array($document) || !is_array($document['keys'] ?? null) || count($document['keys']) < 1 || count($document['keys']) > 100) {
                self::diagnostic('invalid_jwks_shape');
                return null;
            }

            $validatedJwks = $this->validatedJwks($document, 'fresh_jwks');
            if ($validatedJwks === null) {
                return null;
            }
            $cache = ['fetched_at' => $now, 'jwks' => $validatedJwks];
            try {
                $serialized = json_encode($cache, JSON_THROW_ON_ERROR);
            } catch (JsonException $exception) {
                self::diagnostic('cache_encode_failure');
                return null;
            }
            if (strlen($serialized) > $this->maxResponseBytes + 128) {
                self::diagnostic('cache_document_oversized');
                return null;
            }
            if (!$this->atomicWrite($cacheFile, $serialized, 0600)) {
                self::diagnostic('cache_write_failure');
                return null;
            }
            return $cache;
        } catch (Throwable $exception) {
            // Unexpected dependency/runtime failures stay fail-closed and are distinguishable in server logs.
            self::diagnostic('unexpected_refresh_failure', get_class($exception));
            return null;
        } finally {
            @flock($lock, LOCK_UN);
            @fclose($lock);
        }
    }

    private function validatedJwks(array $document, string $context): ?array
    {
        if (!is_array($document['keys'] ?? null) || count($document['keys']) < 1 || count($document['keys']) > 100) {
            self::diagnostic('invalid_jwks_shape', $context);
            return null;
        }
        $valid = [];
        foreach ($document['keys'] as $jwk) {
            if (!is_array($jwk) || !$this->isRsaSigningJwk($jwk)) {
                continue;
            }
            $normalized = [
                'kty' => 'RSA',
                'kid' => $jwk['kid'],
                'n' => $jwk['n'],
                'e' => $jwk['e'],
            ];
            foreach (['use', 'alg', 'key_ops'] as $policyField) {
                if (array_key_exists($policyField, $jwk)) {
                    $normalized[$policyField] = $jwk[$policyField];
                }
            }
            try {
                $key = $this->publicKeyFromJwk($normalized);
                $details = $key instanceof RsaPublicKey ? openssl_pkey_get_details($key->getResource()) : false;
                if ($key instanceof RsaPublicKey && is_array($details) && ($details['type'] ?? null) === OPENSSL_KEYTYPE_RSA && ($details['bits'] ?? 0) >= 2048) {
                    $valid[$jwk['kid']][] = $normalized;
                } else {
                    self::diagnostic('rsa_key_too_weak_or_invalid');
                }
            } catch (Throwable $exception) {
                self::diagnostic('jwk_parse_failure', get_class($exception));
                continue;
            }
        }

        $unique = [];
        foreach ($valid as $kid => $candidates) {
            if (count($candidates) !== 1) {
                self::diagnostic('duplicate_signing_kid', $context);
                continue;
            }
            $unique[] = $candidates[0];
        }
        if ($unique === []) {
            self::diagnostic('no_usable_signing_keys', $context);
            return null;
        }
        return ['keys' => $unique];
    }

    private function isRsaSigningJwk(array $jwk): bool
    {
        if (($jwk['kty'] ?? null) !== 'RSA' || !is_string($jwk['kid'] ?? null) || !$this->isValidKid($jwk['kid'])) {
            return false;
        }
        if (array_key_exists('use', $jwk) && (!is_string($jwk['use']) || $jwk['use'] !== 'sig')) {
            return false;
        }
        if (array_key_exists('alg', $jwk) && (!is_string($jwk['alg']) || $jwk['alg'] !== 'RS256')) {
            return false;
        }
        if (!is_string($jwk['n'] ?? null) || !is_string($jwk['e'] ?? null) || !$this->isBase64UrlUInt($jwk['n']) || !$this->isBase64UrlUInt($jwk['e'])) {
            return false;
        }
        foreach (['d', 'p', 'q', 'dp', 'dq', 'qi', 'oth'] as $privateParameter) {
            if (array_key_exists($privateParameter, $jwk)) {
                return false;
            }
        }
        if (array_key_exists('key_ops', $jwk) && (!is_array($jwk['key_ops']) || array_filter($jwk['key_ops'], 'is_string') !== $jwk['key_ops'] || !in_array('verify', $jwk['key_ops'], true))) {
            return false;
        }
        if (array_key_exists('x5c', $jwk) && (!is_array($jwk['x5c']) || array_filter($jwk['x5c'], 'is_string') !== $jwk['x5c'])) {
            return false;
        }
        return true;
    }

    private function isBase64UrlUInt(string $value): bool
    {
        if ($value === '' || !preg_match('/^[A-Za-z0-9_-]+$/', $value)) {
            return false;
        }
        $decoded = base64_decode(strtr($value, '-_', '+/') . str_repeat('=', (4 - strlen($value) % 4) % 4), true);
        return is_string($decoded) && $decoded !== '' && $decoded[0] !== "\0" && $this->base64Url($decoded) === $value;
    }

    private function parseValidatedKeySet(array $jwks, string $context): ?array
    {
        $validated = $this->validatedJwks($jwks, $context);
        if ($validated === null) {
            return null;
        }
        $keys = [];
        foreach ($validated['keys'] as $jwk) {
            try {
                $key = $this->publicKeyFromJwk($jwk);
            } catch (Throwable $exception) {
                self::diagnostic('jwk_parse_failure', get_class($exception));
                return null;
            }
            if (!$key instanceof RsaPublicKey) {
                self::diagnostic('jwk_parse_failure');
                return null;
            }
            $keys[$jwk['kid']] = $key;
        }
        return $keys;
    }

    private function publicKeyFromJwk(array $jwk): RsaPublicKey
    {
        $json = json_encode($jwk, JSON_THROW_ON_ERROR);
        $key = (new KeyFactory())->createFromJson($json);
        $pem = (new KeyConverter())->keyToPem($key);
        return new RsaPublicKey($pem, $jwk['kid']);
    }

    private function base64Url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private function readCache(string $cacheFile): ?array
    {
        $raw = $this->readBoundedFile($cacheFile, $this->maxResponseBytes + 128, 'cache_read_failure');
        if ($raw === null) {
            return null;
        }
        try {
            $cache = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            self::diagnostic('cache_corrupt');
            return null;
        }
        $now = time();
        if (!is_array($cache) || !is_int($cache['fetched_at'] ?? null) || $cache['fetched_at'] < 1 || $cache['fetched_at'] > $now || !is_array($cache['jwks'] ?? null)) {
            self::diagnostic('cache_timestamp_or_shape_invalid');
            return null;
        }
        if ($cache['fetched_at'] + $this->cacheTtl <= $now) {
            self::diagnostic('cache_expired');
            return null;
        }
        $validated = $this->validatedJwks($cache['jwks'], 'cached_jwks');
        if ($validated === null) {
            self::diagnostic('cache_keys_invalid');
            return null;
        }
        $cache['jwks'] = $validated;
        return $cache;
    }

    /** @return array{status: 'missing'|'valid'|'invalid', timestamp: ?int} */
    private function readAttempt(string $path): array
    {
        if (!file_exists($path) && !is_link($path)) {
            return ['status' => 'missing', 'timestamp' => null];
        }
        $raw = $this->readBoundedFile($path, 64, 'attempt_read_failure');
        if ($raw === null) {
            self::diagnostic('attempt_state_unreadable');
            return ['status' => 'invalid', 'timestamp' => null];
        }
        try {
            $data = json_decode($raw, true, 4, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            self::diagnostic('attempt_state_corrupt');
            return ['status' => 'invalid', 'timestamp' => null];
        }
        $timestamp = is_array($data) ? ($data['attempted_at'] ?? null) : null;
        if (!is_int($timestamp) || $timestamp < 1 || $timestamp > time()) {
            self::diagnostic('attempt_state_invalid');
            return ['status' => 'invalid', 'timestamp' => null];
        }
        return ['status' => 'valid', 'timestamp' => $timestamp];
    }

    private function readBoundedFile(string $path, int $maxBytes, string $failureCode): ?string
    {
        if (is_link($path) || !is_file($path)) {
            return null;
        }
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            self::diagnostic($failureCode);
            return null;
        }
        try {
            $raw = stream_get_contents($handle, $maxBytes + 1);
            if (!is_string($raw) || strlen($raw) > $maxBytes) {
                self::diagnostic('file_oversized');
                return null;
            }
            return $raw;
        } finally {
            fclose($handle);
        }
    }

    private function writeAttempt(string $path, int $timestamp): bool
    {
        try {
            $serialized = json_encode(['attempted_at' => $timestamp], JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            return false;
        }
        return $this->atomicWrite($path, $serialized, 0600);
    }

    private function atomicWrite(string $path, string $contents, int $permissions): bool
    {
        $temporary = $path . '.' . bin2hex(random_bytes(8)) . '.tmp';
        $handle = @fopen($temporary, 'xb');
        if ($handle === false) {
            return false;
        }
        $written = 0;
        $length = strlen($contents);
        $success = true;
        try {
            while ($written < $length) {
                $count = fwrite($handle, substr($contents, $written));
                if (!is_int($count) || $count < 1) {
                    $success = false;
                    break;
                }
                $written += $count;
            }
            if (!$success || !fflush($handle) || $written !== $length || !@chmod($temporary, $permissions)) {
                $success = false;
            }
        } finally {
            fclose($handle);
        }
        if (!$success) {
            @unlink($temporary);
            return false;
        }
        if (!@rename($temporary, $path)) {
            @unlink($temporary);
            return false;
        }
        return true;
    }

    private function isValidKid(string $kid): bool
    {
        return $kid !== '' && strlen($kid) <= 256 && preg_match('/^[A-Za-z0-9._-]+$/', $kid) === 1;
    }

    private static function diagnostic(string $code, ?string $detail = null): void
    {
        $message = '[MicrosoftJwksProvider] ' . $code;
        if ($detail !== null && preg_match('/^[A-Za-z0-9_\\\\]+$/', $detail) === 1) {
            $message .= ' (' . $detail . ')';
        }
        error_log($message);
    }

    private function fetch(string $uri, int $timeout, int $maxBytes): ?string
    {
        $curl = curl_init($uri);
        if ($curl === false) {
            return null;
        }
        $body = '';
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => min(3, $timeout),
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body, $maxBytes): int {
                if (strlen($body) + strlen($chunk) > $maxBytes) {
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            }
        ]);
        $ok = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);
        return $ok === true && $status === 200 ? $body : null;
    }
}
