<?php

declare(strict_types=1);

final class VehicleDocumentStorage
{
    public const COLUMNS = [
        'registration' => 'VH_REGIS_FILENAME',
        'insurance' => 'INRC_FILENAME',
        'act' => 'ACT_FILENAME',
        'tax' => 'TAX_FILENAME',
    ];
    private const EXTENSIONS = ['application/pdf' => 'pdf', 'image/png' => 'png', 'image/jpeg' => 'jpg'];
    private const MAX_BYTES = 10485760;
    private string $directory;

    public function __construct()
    {
        $public = realpath($_SERVER['DOCUMENT_ROOT'] ?? '');
        if (!$public || empty($_SERVER['DOCUMENT_ROOT'])) {
            throw new RuntimeException('Private storage root is unavailable.');
        }
        $parent = $_ENV['VEHICLE_DOCUMENT_PRIVATE_PARENT'] ?? dirname($public);
        $parent = realpath($parent);
        if (!$parent || !is_dir($parent)) {
            throw new RuntimeException('Private storage parent is unavailable.');
        }
        $directory = $parent . DIRECTORY_SEPARATOR . 'newerp-private-vehicle-documents';
        $normalized = strtolower(str_replace('\\', '/', $directory)) . '/';
        $webRoot = rtrim(strtolower(str_replace('\\', '/', $public)), '/') . '/';
        if (strpos($normalized, $webRoot) === 0 || is_link($directory)) {
            throw new RuntimeException('Vehicle storage must be private.');
        }
        if (!is_dir($directory) && !mkdir($directory, 0700) && !is_dir($directory)) {
            throw new RuntimeException('Vehicle storage unavailable.');
        }
        $this->directory = $directory;
    }

    public static function isPrivateReference(string $name): bool
    {
        return preg_match('/\Avdoc-[a-f0-9]{32}\.(?:pdf|png|jpg)\z/', $name) === 1;
    }

    public function store(array $uploads): array
    {
        $references = [];
        try {
            foreach ($uploads as $type => $upload) {
                if (!isset(self::COLUMNS[$type]) || !is_array($upload)
                    || ($upload['error'] ?? null) !== UPLOAD_ERR_OK
                    || !is_string($upload['tmp_name'] ?? null) || !is_uploaded_file($upload['tmp_name'])) {
                    throw new InvalidArgumentException('Invalid vehicle document upload.');
                }
                $tmp = $upload['tmp_name'];
                $size = filesize($tmp);
                if (!$size || $size > self::MAX_BYTES) {
                    throw new InvalidArgumentException('Document exceeds the size limit or is empty.');
                }
                $mime = (new finfo(FILEINFO_MIME_TYPE))->file($tmp);
                if (!isset(self::EXTENSIONS[$mime])) {
                    throw new InvalidArgumentException('Document must be PDF, JPEG or PNG.');
                }
                $name = 'vdoc-' . bin2hex(random_bytes(16)) . '.' . self::EXTENSIONS[$mime];
                if (!move_uploaded_file($tmp, $this->directory . DIRECTORY_SEPARATOR . $name)) {
                    throw new RuntimeException('Unable to store vehicle document.');
                }
                $references[self::COLUMNS[$type]] = $name;
            }
            return $references;
        } catch (Throwable $error) {
            $this->discard($references);
            throw $error;
        }
    }

    public function discard(array $references): void
    {
        foreach ($references as $name) {
            if (self::isPrivateReference($name)) {
                unlink($this->directory . DIRECTORY_SEPARATOR . $name);
            }
        }
    }

    public function read(string $name): ErpFileResponse
    {
        if (!self::isPrivateReference($name)) {
            throw new InvalidArgumentException('Invalid document reference.');
        }
        $path = $this->directory . DIRECTORY_SEPARATOR . $name;
        if (is_link($path) || !is_file($path) || filesize($path) > self::MAX_BYTES) {
            throw new RuntimeException('Stored document unavailable.');
        }
        $body = file_get_contents($path);
        $mime = array_search(pathinfo($name, PATHINFO_EXTENSION), self::EXTENSIONS, true);
        if ($body === false || $body === '' || !$mime) {
            throw new RuntimeException('Stored document unavailable.');
        }
        return new ErpFileResponse($body, $mime, $name, 'inline');
    }
}
