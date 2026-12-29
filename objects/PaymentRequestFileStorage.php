<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/signature_storage.php';

/**
 * Attachments (PDF, JPEG, PNG) outside the web root (PAYMENT_REQUEST_FILE_PATH).
 * Named like the driver documents (LegacyDocumentStorage): <unix time of upload>_<suffix>.<ext> on disk, and the
 * database keeps that name in Base64. The type comes from the bytes, never from the name or the browser; no ext-fileinfo needed.
 */
final class PaymentRequestFileStorage
{
    public const MAX_BYTES = 10485760;
    private const EXTENSIONS = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png'];
    private const NAME_PATTERN = '/\A[0-9]{10}_(?:payment|idcard|bankbook)\.(?:pdf|jpg|png)\z/';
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

    /** @return array{name:string, mime:string, size:int} name = the Base64 reference for pr_files.stored_name */
    public function write(string $bytes, string $suffix = 'payment'): array
    {
        $mime = self::detect($bytes);
        $stamp = time();
        for ($attempt = 0; $attempt < 120; $attempt++) {
            $name = base64_encode(($stamp + $attempt) . '_' . $suffix . '.' . self::EXTENSIONS[$mime]);
            $path = $this->path($name);
            $handle = @fopen($path, 'xb'); // x: never overwrites; a second file in the same second takes the next one
            if ($handle === false) {
                if (!file_exists($path)) {
                    break;
                }
                continue;
            }
            $written = fwrite($handle, $bytes);
            fclose($handle);
            if ($written !== strlen($bytes)) {
                @unlink($path);
                break;
            }
            @chmod($path, 0640);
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

    /** @param string $reference Base64 of the file name */
    private function path(string $reference): string
    {
        $name = base64_decode($reference, true);
        if (!is_string($name) || base64_encode($name) !== $reference || preg_match(self::NAME_PATTERN, $name) !== 1) {
            throw new RuntimeException('Invalid attachment name.');
        }
        return $this->root . DIRECTORY_SEPARATOR . $name;
    }
}
