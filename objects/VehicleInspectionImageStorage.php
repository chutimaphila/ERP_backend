<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/signature_storage.php';

/**
 * Inspection photos as JPEG files outside the web root (VEHICLE_INSPECTION_IMAGE_PATH).
 * Validation avoids ext-fileinfo and gd: neither is confirmed on Production (docs/php74-compatibility-implementation.md).
 */
final class VehicleInspectionImageStorage
{
    public const MAX_BYTES = 1048576;
    private const MAX_PIXELS = 8000000;
    private const NAME_PATTERN = '/\A[a-f0-9]{32}\.jpg\z/';
    /** @var string */
    private $root;

    public function __construct(string $root)
    {
        $real = realpath($root);
        if (!is_string($real) || !is_dir($real) || !is_writable($real)) {
            throw new RuntimeException('Inspection image storage is unavailable.');
        }
        $this->root = rtrim($real, '/\\');
    }

    public static function fromEnv(?array $env = null): self
    {
        $env = $env ?? $_ENV;
        // Same rules as the signature folder: absolute, no control characters, never under public_html.
        return new self(SignatureStorageConfig::path(['SIGNATURE_STORAGE_PATH' => $env['VEHICLE_INSPECTION_IMAGE_PATH'] ?? null]));
    }

    /** Throws InvalidArgumentException for anything that is not a sane JPEG. */
    public static function assertJpeg(string $bytes): void
    {
        if ($bytes === '' || strlen($bytes) > self::MAX_BYTES) {
            throw new InvalidArgumentException('Image must be a JPEG up to 1 MB.');
        }
        $info = @getimagesizefromstring($bytes);
        if (strncmp($bytes, "\xFF\xD8\xFF", 3) !== 0 || !is_array($info) || ($info['mime'] ?? null) !== 'image/jpeg'
            || $info[0] < 1 || $info[1] < 1 || $info[0] * $info[1] > self::MAX_PIXELS) {
            throw new InvalidArgumentException('Image must be a JPEG up to 1 MB.');
        }
    }

    /** @return string the new random file name */
    public function write(string $bytes): string
    {
        self::assertJpeg($bytes);
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $name = bin2hex(random_bytes(16)) . '.jpg';
            $handle = @fopen($this->path($name), 'xb'); // x: never overwrites an existing file
            if ($handle === false) {
                continue;
            }
            $written = fwrite($handle, $bytes);
            fclose($handle);
            if ($written !== strlen($bytes)) {
                @unlink($this->path($name));
                break;
            }
            @chmod($this->path($name), 0640);
            return $name;
        }
        throw new RuntimeException('Unable to store inspection image.');
    }

    public function read(string $name): string
    {
        $bytes = @file_get_contents($this->path($name), false, null, 0, self::MAX_BYTES + 1);
        if (!is_string($bytes) || $bytes === '' || strlen($bytes) > self::MAX_BYTES) {
            throw new RuntimeException('Inspection image is missing.');
        }
        return $bytes;
    }

    /** Best effort: a file left behind only wastes space, so failures are logged, not thrown. */
    public function deleteAll(array $names): void
    {
        foreach ($names as $name) {
            $path = $this->path((string) $name);
            if (file_exists($path) && !@unlink($path)) {
                error_log('[Vehicle Inspection] Could not delete an image file.');
            }
        }
    }

    private function path(string $name): string
    {
        if (preg_match(self::NAME_PATTERN, $name) !== 1) {
            throw new RuntimeException('Invalid inspection image name.');
        }
        return $this->root . DIRECTORY_SEPARATOR . $name;
    }
}
