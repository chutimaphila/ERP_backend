<?php

declare(strict_types=1);

require_once __DIR__ . '/TripManagement.php';

/**
 * The page ลิงก์รถเสริม, 2026-12-30: attachments of the payment slip (picture or PDF, at most 5 of at most 5 MB each,
 * optional) and the outside drivers KPN DRIVER remembers from the slips (every factory sees them; OP may delete one).
 * KPN DRIVER keeps the files and the drivers; this Backend checks the request, the factory scope, and forwards it with
 * the server-side token. A file is opened by the browser from KPN DRIVER through a 5-minute link, never through here.
 */
final class TripExtraDrivers
{
    public const MAX_FILE_BYTES = 5242880;

    /** the type is read from the bytes, never from the name */
    public const FILE_TYPES = ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'];

    /** KPN DRIVER message → [HTTP status, error code] for the page */
    private const ERRORS = [
        'not_found' => [404, 'EXTRA_FILE_NOT_FOUND'],
        'too_many' => [409, 'EXTRA_FILE_TOO_MANY'],
        'bad_file' => [422, 'EXTRA_FILE_INVALID'],
        'too_big' => [422, 'EXTRA_FILE_TOO_BIG'],
    ];

    /**
     * @param mixed $body decoded JSON { id } or { company, date, busNo, id }
     * @param bool $withDay the file of one vehicle's day (checked against the OP person's factories)
     * @return array{id: int}|array{company: string, date: string, busNo: string, id: int}
     */
    public static function idRequest($body, bool $withDay): array
    {
        $keys = $withDay ? ['company', 'date', 'busNo', 'id'] : ['id'];
        if (!is_array($body) || array_diff(array_keys($body), $keys) || array_diff($keys, array_keys($body))) {
            throw new InvalidArgumentException('Invalid request body.');
        }
        $id = $body['id'];
        if (!is_int($id) || $id < 1 || $id > 2147483647) {
            throw new InvalidArgumentException('Invalid id.');
        }
        if (!$withDay) {
            return ['id' => $id];
        }

        return self::day($body) + ['id' => $id];
    }

    /**
     * @param mixed $body decoded JSON { company, date, busNo }
     * @return array{company: string, date: string, busNo: string}
     */
    public static function day($body): array
    {
        if (!is_array($body)) {
            throw new InvalidArgumentException('Invalid request body.');
        }

        return [
            'company' => TripManagement::company($body['company'] ?? null),
            'date' => TripManagement::date($body['date'] ?? null),
            'busNo' => TripManagement::busNo($body['busNo'] ?? null),
        ];
    }

    /** @param mixed $value the search box: name, plate or phone · null = everyone (newest first) */
    public static function query($value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_string($value) || preg_match('//u', $value) !== 1) {
            throw new InvalidArgumentException('Invalid search.');
        }
        $value = trim((string) preg_replace('/[\p{Cc}\p{Cf}]+/u', ' ', $value));
        if (mb_strlen($value) > 100) {
            throw new InvalidArgumentException('Invalid search.');
        }

        return $value === '' ? null : $value;
    }

    /**
     * One uploaded file (multipart "file") → what KPN DRIVER takes.
     *
     * @param mixed $upload an entry of $_FILES
     * @return array{name: string, data: string}
     */
    public static function upload($upload): array
    {
        if (!is_array($upload) || ($upload['error'] ?? null) !== UPLOAD_ERR_OK || !is_string($upload['tmp_name'] ?? null)
            || !is_int($upload['size'] ?? null) || !is_uploaded_file($upload['tmp_name'])) {
            if (is_array($upload) && in_array($upload['error'] ?? null, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
                throw new LengthException('The file is too big.');
            }
            throw new InvalidArgumentException('Invalid file.');
        }

        return self::file((string) ($upload['name'] ?? ''), (string) file_get_contents($upload['tmp_name']));
    }

    /** @return array{name: string, data: string} */
    public static function file(string $name, string $bytes): array
    {
        if ($bytes === '') {
            throw new InvalidArgumentException('Invalid file.');
        }
        if (strlen($bytes) > self::MAX_FILE_BYTES) {
            throw new LengthException('The file is too big.');
        }
        $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        if (!is_string($mime) || !in_array($mime, self::FILE_TYPES, true)) {
            throw new InvalidArgumentException('Only a picture or a PDF.');
        }
        $name = preg_match('//u', $name) === 1 ? trim((string) preg_replace('/[\p{Cc}\p{Cf}\/\\\\]+/u', ' ', $name)) : '';

        return ['name' => $name === '' ? 'file' : mb_substr($name, 0, 150), 'data' => base64_encode($bytes)];
    }

    /**
     * @param mixed $value KPN DRIVER's files of a slip
     * @return list<array{id: int, name: string, mime: string, size: int, by: string|null, at: string|null}>
     */
    public static function files($value): array
    {
        if (!is_array($value)) {
            return [];
        }
        $files = [];
        foreach ($value as $file) {
            $one = self::fileRow($file);
            if ($one !== null) {
                $files[] = $one;
            }
        }

        return $files;
    }

    /**
     * @param mixed $file
     * @return array{id: int, name: string, mime: string, size: int, by: string|null, at: string|null}|null
     */
    public static function fileRow($file): ?array
    {
        if (!is_array($file) || !is_int($file['id'] ?? null) || !is_string($file['name'] ?? null) || !is_string($file['mime'] ?? null) || !is_int($file['size'] ?? null)) {
            return null;
        }

        return ['id' => $file['id'], 'name' => $file['name'], 'mime' => $file['mime'], 'size' => $file['size'], 'by' => self::text($file, 'by'), 'at' => self::text($file, 'at')];
    }

    /**
     * A 5-minute link to open the file, only to KPN DRIVER's own address.
     *
     * @param mixed $file
     * @return array{name: string, mime: string, url: string}|null
     */
    public static function opened($file, string $kpnBaseUrl): ?array
    {
        if (!is_array($file) || !is_string($file['url'] ?? null) || !is_string($file['name'] ?? null) || !is_string($file['mime'] ?? null)) {
            return null;
        }
        $origin = self::origin($kpnBaseUrl);
        if ($origin === null || self::origin($file['url']) !== $origin) {
            return null;
        }

        return ['name' => $file['name'], 'mime' => $file['mime'], 'url' => $file['url']];
    }

    /**
     * A saved driver for the page. `accountNumber` only when KPN DRIVER sent it (one driver opened to fill a slip).
     *
     * @param mixed $value
     * @return array<string, mixed>|null
     */
    public static function driver($value): ?array
    {
        if (!is_array($value) || !is_int($value['id'] ?? null) || !is_string($value['name'] ?? null) || !is_string($value['bank'] ?? null)) {
            return null;
        }
        $driver = [
            'id' => $value['id'],
            'name' => $value['name'],
            'plate' => self::text($value, 'plate'),
            'phone' => self::text($value, 'phone'),
            'bank' => $value['bank'],
            'branchCode' => self::text($value, 'branchCode'),
            'accountName' => self::text($value, 'accountName'),
            'accountLast4' => self::text($value, 'accountLast4'),
            'hasBankBook' => ($value['hasBankBook'] ?? false) === true,
            'lastCompany' => self::text($value, 'lastCompany'),
            'lastDate' => self::text($value, 'lastDate'),
        ];
        if (is_string($value['accountNumber'] ?? null)) {
            $driver['accountNumber'] = $value['accountNumber'];
        }

        return $driver;
    }

    /**
     * @param mixed $value
     * @return list<array<string, mixed>>
     */
    public static function drivers($value): array
    {
        if (!is_array($value)) {
            return [];
        }
        $drivers = [];
        foreach ($value as $one) {
            $driver = self::driver($one);
            if ($driver !== null) {
                unset($driver['accountNumber']); // the list never carries the whole number
                $drivers[] = $driver;
            }
        }

        return $drivers;
    }

    /**
     * KPN DRIVER's error answer → [HTTP status, error code].
     *
     * @param array{status: int, data: array} $answer
     * @return array{0: int, 1: string}
     */
    public static function error(array $answer): array
    {
        $message = $answer['data']['message'] ?? null;
        $error = is_string($message) ? (self::ERRORS[$message] ?? null) : null;

        return $error ?? [422, 'INVALID_REQUEST'];
    }

    private static function origin(string $url): ?string
    {
        $parts = parse_url($url);
        if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || !isset($parts['host'])) {
            return null;
        }

        return 'https://' . strtolower($parts['host']) . (isset($parts['port']) ? ':' . $parts['port'] : '');
    }

    /** @param array<mixed> $row */
    private static function text(array $row, string $key): ?string
    {
        $value = $row[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }
}
