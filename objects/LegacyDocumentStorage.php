<?php

declare(strict_types=1);

final class LegacyDocumentStorage
{
    private const TYPES = [
        'employee' => [
            'profile' => ['profile', 'profile', 'PROFILEIMAGE_NAME'],
            'idcard' => ['idcard', 'idcard', 'IDCARD_NAME'],
            // The legacy ERP names health check files *_healthcheck inside the healthcheckup folder.
            'healthcheckup' => ['healthcheckup', 'healthcheck', 'HEALTHCHECKUP_NAME'],
            'drivinglicense' => ['drivinglicense', 'drivinglicense', 'DRIVINGLICENSE_NAME'],
            'criminalrecord' => ['criminalrecord', 'criminalrecord', 'CRIMINALRECORD_NAME'],
        ],
        'vehicles' => [
            'registration' => ['registor', 'registor', 'VH_REGIS_FILENAME'],
            'insurance' => ['insurance', 'insurace', 'INRC_FILENAME'],
            'act' => ['act', 'act', 'ACT_FILENAME'],
            'tax' => ['tax', 'tax', 'TAX_FILENAME'],
        ],
    ];
    // On-disk group folders under ERP_DOCUMENT_ROOT; the legacy vehicle folder is spelled "venhicles".
    private const DIRECTORIES = ['employee' => 'employee', 'vehicles' => 'venhicles'];
    private array $created = [];
    private string $group;
    private string $root;

    public function __construct(string $group)
    {
        $configured = $_ENV['ERP_DOCUMENT_ROOT'] ?? '';
        $root = is_string($configured) && $configured !== '' ? realpath($configured) : false;
        if (!$root || !is_dir($root) || !isset(self::TYPES[$group])) {
            throw new RuntimeException('ERP document storage is unavailable.');
        }
        $this->root = $root;
        $this->group = $group;
    }

    public static function validReference(string $group, string $column, string $ref): bool
    {
        $name = base64_decode($ref, true);
        if (!$name || base64_encode($name) !== $ref) return false;
        foreach (self::TYPES[$group] as [, $suffix, $field]) {
            if ($field === $column && preg_match('/\A[0-9]{10}_' . $suffix . '\.(pdf|jpg|png)\z/', $name)) return true;
        }
        return false;
    }

    /** Path of a file saved by store() on this machine, or null when it is not here. */
    public static function uploadedPath(string $reference): ?string
    {
        foreach (self::TYPES as $group => $types) {
            foreach ($types as [$folder, , $column]) {
                if (!self::validReference($group, $column, $reference)) continue;
                try {
                    $root = (new self($group))->root;
                } catch (RuntimeException $unavailable) {
                    return null;
                }
                $path = $root . '/' . self::DIRECTORIES[$group] . '/' . $folder . '/' . base64_decode($reference, true);
                return is_file($path) && !is_link($path) ? $path : null;
            }
        }
        return null;
    }

    public function store(array $uploads): array
    {
        $refs = [];
        try {
            foreach ($uploads as $type => $file) {
                if (!isset(self::TYPES[$this->group][$type]) || !is_array($file)
                    || ($file['error'] ?? null) !== UPLOAD_ERR_OK || !is_string($file['tmp_name'] ?? null)
                    || !is_uploaded_file($file['tmp_name'])) throw new InvalidArgumentException('Invalid upload.');
                [$folder, $suffix, $field] = self::TYPES[$this->group][$type];
                $tmp = $file['tmp_name'];
                $size = filesize($tmp);
                if (!$size || $size > 10485760) throw new InvalidArgumentException('Invalid file size.');
                $extensions = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png'];
                $mime = (new finfo(FILEINFO_MIME_TYPE))->file($tmp);
                if (!isset($extensions[$mime]) || ($type === 'profile' && $mime !== 'image/jpeg')) {
                    throw new InvalidArgumentException('Unsupported document format.');
                }
                $dir = realpath($this->root . '/' . self::DIRECTORIES[$this->group] . '/' . $folder);
                if (!$dir || strpos($dir . DIRECTORY_SEPARATOR, $this->root . DIRECTORY_SEPARATOR) !== 0 || !is_writable($dir)) {
                    throw new RuntimeException('Document folder unavailable.');
                }
                $out = false;
                $stamp = time();
                for ($n = 0; $n < 120; $n++) {
                    $name = ($stamp + $n) . '_' . $suffix . '.' . $extensions[$mime];
                    $path = $dir . DIRECTORY_SEPARATOR . $name;
                    $out = @fopen($path, 'xb');
                    if ($out || !file_exists($path)) break;
                }
                if (!$out) throw new RuntimeException('Unable to reserve document name.');
                $this->created[] = $path;
                try {
                    $input = fopen($tmp, 'rb');
                    if (!$input) throw new RuntimeException('Cannot read uploaded document.');
                    try { $copied = stream_copy_to_stream($input, $out); }
                    finally { fclose($input); }
                    if ($copied !== $size || !fflush($out)) throw new RuntimeException('Incomplete document.');
                } finally { fclose($out); }
                $refs[$field] = base64_encode($name);
            }
        } catch (Throwable $error) {
            $this->discard();
            throw $error;
        }
        return $refs;
    }

    /** Upload type for a stored column, or null when the column holds no document of this group. */
    public static function typeForColumn(string $group, string $column): ?string
    {
        foreach (self::TYPES[$group] ?? [] as $type => [, , $field]) {
            if ($field === $column) return $type;
        }
        return null;
    }

    /** Column that stores the reference for an upload type, or null for an unknown type. */
    public static function columnForType(string $group, string $type): ?string
    {
        return self::TYPES[$group][$type][2] ?? null;
    }

    /**
     * Delete a replaced document. Accepts any legacy base64 reference, but only a plain file name
     * inside its own type folder. Returns false when nothing was deleted.
     */
    public function remove(string $type, string $reference): bool
    {
        if (!isset(self::TYPES[$this->group][$type])) return false;
        $name = base64_decode($reference, true);
        if (!is_string($name) || !preg_match('/\A[0-9A-Za-z_-]{1,90}\.(pdf|jpe?g|png)\z/i', $name)) return false;
        $dir = realpath($this->root . '/' . self::DIRECTORIES[$this->group] . '/' . self::TYPES[$this->group][$type][0]);
        if (!$dir || strpos($dir . DIRECTORY_SEPARATOR, $this->root . DIRECTORY_SEPARATOR) !== 0) return false;
        $path = $dir . DIRECTORY_SEPARATOR . $name;
        return is_file($path) && !is_link($path) && @unlink($path);
    }

    public function discard(): void
    {
        foreach ($this->created as $path) unlink($path);
        $this->created = [];
    }
}
