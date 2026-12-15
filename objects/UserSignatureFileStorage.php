<?php

declare(strict_types=1);

final class UserSignatureFileStorage
{
    private const MAX_BYTES = 1048576;
    private const NAME_PATTERN = '/\A[a-f0-9]{32}\.(?:png|jpg)\z/';
    private string $root;

    public function __construct(string $root)
    {
        if ($root === '' || !is_dir($root) || is_link($root) || !is_readable($root) || !is_writable($root)) {
            throw new RuntimeException('Signature storage is unavailable.');
        }
        $real = realpath($root);
        if (!is_string($real)) throw new RuntimeException('Signature storage is unavailable.');
        $this->root = rtrim($real, DIRECTORY_SEPARATOR);
    }

    public function write(string $bytes, string $mime): string
    {
        if (strlen($bytes) > self::MAX_BYTES || !in_array($mime, ['image/png', 'image/jpeg'], true)) throw new RuntimeException('Invalid signature file.');
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        if ($finfo->buffer($bytes) !== $mime || @getimagesizefromstring($bytes)['mime'] !== $mime) throw new RuntimeException('Invalid signature file.');
        $extension = $mime === 'image/png' ? 'png' : 'jpg';
        for ($i = 0; $i < 5; $i++) {
            $name = bin2hex(random_bytes(16)) . '.' . $extension;
            $temp = $this->root . DIRECTORY_SEPARATOR . '.' . bin2hex(random_bytes(16)) . '.tmp';
            $handle = @fopen($temp, 'xb');
            if ($handle === false) continue;
            @chmod($temp, 0600);
            $offset = 0; $length = strlen($bytes);
            while ($offset < $length) { $written = fwrite($handle, substr($bytes, $offset)); if ($written === false || $written === 0) break; $offset += $written; }
            fflush($handle); fclose($handle);
            if ($offset !== $length || file_get_contents($temp) !== $bytes || file_exists($this->path($name))) { @unlink($temp); continue; }
            // link() atomically creates the destination without overwriting an existing file on supported local filesystems.
            if (@link($temp, $this->path($name))) { @unlink($temp); return $name; }
            @unlink($temp);
        }
        throw new RuntimeException('Unable to persist signature file.');
    }

    public function read(string $name, int $expectedSize, string $mime): string
    {
        $result = $this->inspect($name, $expectedSize, $mime);
        if (($result['status'] ?? null) !== 'valid' || !is_string($result['bytes'] ?? null)) throw new RuntimeException('Signature file integrity check failed.');
        return $result['bytes'];
    }

    /** Classifies integrity failures for maintenance tools without relaxing read validation. */
    public function inspect(string $name, int $expectedSize, string $mime): array
    {
        try { $path = $this->path($name); }
        catch (Throwable $compatException) { return ['status' => 'invalid_metadata']; }
        if (is_link($path)) return ['status' => 'unsafe_file'];
        if (!is_file($path)) return ['status' => 'missing'];
        if ($expectedSize < 1 || $expectedSize > self::MAX_BYTES) return ['status' => 'invalid_metadata'];
        $actualSize = @filesize($path);
        if (!is_int($actualSize) || $actualSize !== $expectedSize) return ['status' => 'size_mismatch'];
        $bytes = @file_get_contents($path, false, null, 0, self::MAX_BYTES + 1);
        if (!is_string($bytes)) return ['status' => 'missing'];
        if (strlen($bytes) !== $expectedSize) return ['status' => 'size_mismatch'];
        $detectedMime = (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        if (!in_array($detectedMime, ['image/png', 'image/jpeg'], true)) return ['status' => 'corrupted_image'];
        if ($detectedMime !== $mime) return ['status' => 'mime_mismatch'];
        $info = @getimagesizefromstring($bytes);
        if (!is_array($info) || !is_string($info['mime'] ?? null)) return ['status' => 'corrupted_image'];
        if ($info['mime'] !== $detectedMime) return ['status' => 'corrupted_image'];
        return ['status' => 'valid', 'bytes' => $bytes];
    }

    public function delete(string $name): bool { $path = $this->path($name); return !file_exists($path) || (!is_link($path) && @unlink($path)); }
    private function path(string $name): string
    {
        if (preg_match(self::NAME_PATTERN, $name) !== 1) throw new RuntimeException('Invalid signature filename.');
        $path = $this->root . DIRECTORY_SEPARATOR . $name;
        if (dirname($path) !== $this->root) throw new RuntimeException('Invalid signature filename.');
        return $path;
    }
}
