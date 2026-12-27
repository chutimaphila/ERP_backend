<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/signature_storage.php';

/**
 * Attachments (PDF, JPEG, PNG) outside the web root (PAYMENT_REQUEST_FILE_PATH).
 * The type comes from the bytes, never from the name or the browser; no ext-fileinfo needed.
 */
final class PaymentRequestFileStorage
{
    public const MAX_BYTES = 10485760;
    private const EXTENSIONS = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png'];
    private const NAME_PATTERN = '/\A[a-f0-9]{32}\.(?:pdf|jpg|png)\z/';
    /** @var string */
    private $root;

    public function __construct(string $root)
    {
        $real = realpath($root);
        if (!is_string($real) || !is_dir($real) || !is_writable($real)) {
            throw new RuntimeException('Payment request file storage is unavailable.');
        }
        $this->root = rtrim($real, '/\\');
    }

    public static function fromEnv(?array $env = null): self
    {
        $env = $env ?? $_ENV;
        // Same rules as the signature folder: absolute, no control characters, never under public_html.
        return new self(SignatureStorageConfig::path(['SIGNATURE_STORAGE_PATH' => $env['PAYMENT_REQUEST_FILE_PATH'] ?? null]));
    }

    /** @return string the MIME type; throws InvalidArgumentException for anything but a PDF, JPEG or PNG */
    public static function detect(string $bytes): string
    {
        if ($bytes !== '' && strlen($bytes) <= self::MAX_BYTES) {
            if (strncmp($bytes, '%PDF-', 5) === 0) {
                return 'application/pdf';
            }
            $info = @getimagesizefromstring($bytes);
            if (is_array($info) && in_array($info['mime'] ?? null, ['image/jpeg', 'image/png'], true)) {
                return $info['mime'];
            }
        }
        throw new InvalidArgumentException('The file must be a PDF, JPEG or PNG up to 10 MB.');
    }

    /** @return array{name:string, mime:string, size:int} */
    public function write(string $bytes): array
    {
        $mime = self::detect($bytes);
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $name = bin2hex(random_bytes(16)) . '.' . self::EXTENSIONS[$mime];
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
            return ['name' => $name, 'mime' => $mime, 'size' => strlen($bytes)];
        }
        throw new RuntimeException('Unable to store the attachment.');
    }

    public function read(string $name): string
    {
        $bytes = @file_get_contents($this->path($name), false, null, 0, self::MAX_BYTES + 1);
        if (!is_string($bytes) || $bytes === '' || strlen($bytes) > self::MAX_BYTES) {
            throw new RuntimeException('The attachment file is missing.');
        }
        return $bytes;
    }

    /** Best effort: a file left behind only wastes space, so failures are logged, not thrown. */
    public function deleteAll(array $names): void
    {
        foreach ($names as $name) {
            $path = $this->path((string) $name);
            if (file_exists($path) && !@unlink($path)) {
                error_log('[Payment Request] Could not delete an attachment file.');
            }
        }
    }

    private function path(string $name): string
    {
        if (preg_match(self::NAME_PATTERN, $name) !== 1) {
            throw new RuntimeException('Invalid attachment name.');
        }
        return $this->root . DIRECTORY_SEPARATOR . $name;
    }
}
