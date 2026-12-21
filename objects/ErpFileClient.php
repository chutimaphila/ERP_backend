<?php

declare(strict_types=1);

require_once __DIR__ . '/PhpCompatibility.php';
require_once __DIR__ . '/LegacyDocumentStorage.php';

/** Binary-only client for fixed ERP employee file endpoints. */
final class ErpFileClient
{
    private const UPSTREAM_ORIGIN = 'https://www.kpattgroup.com';
    private const CONNECT_TIMEOUT_SECONDS = 5;

    private $transport;
    private string $upstreamOrigin;

    /** @param callable|null $transport Test seam: ($url, $options): array */
    public function __construct(?callable $transport = null, ?string $baseUrl = null)
    {
        $this->transport = $transport;
        $this->upstreamOrigin = $baseUrl === null ? self::UPSTREAM_ORIGIN : self::validateBaseUrl($baseUrl);
    }

    public function healthCheckDocument(string $reference): ErpFileResponse
    {
        return $this->download(
            $reference,
            '/api/download/employee_healthcheckup',
            'healthcheck_file',
            ['application/pdf'],
            20 * 1024 * 1024,
            30,
            'application/pdf',
            'employee-health-check.pdf',
            'attachment'
        );
    }

    public function profileImage(string $reference): ErpFileResponse
    {
        return $this->download(
            $reference,
            '/api/download/employee_profile',
            'profile',
            ['image/jpeg', 'image/png', 'image/webp'],
            10 * 1024 * 1024, // same limit as the upload form
            15,
            null,
            null,
            'inline'
        );
    }

    /** Retrieve a criminal record file from the fixed ERP route. */
    public function criminalRecordDocument(string $reference): ErpFileResponse
    {
        return $this->download(
            $reference,
            '/api/download/employee_criminalrecord',
            'criminalrecord_file',
            ['application/pdf', 'image/jpeg', 'image/png', 'image/webp'],
            20 * 1024 * 1024,
            30,
            null,
            null,
            'attachment',
            'employee-criminal-record'
        );
    }

    /** Retrieve a driving license file from the fixed ERP route. */
    public function drivingLicenseDocument(string $reference): ErpFileResponse
    {
        return $this->download(
            $reference,
            '/api/download/employee_drivinglicense',
            'drivinglicense',
            ['application/pdf', 'image/jpeg', 'image/png', 'image/webp'],
            20 * 1024 * 1024,
            30,
            null,
            null,
            'attachment',
            'employee-driving-license'
        );
    }

    /** Retrieve an employee ID card file from the fixed ERP route. */
    public function idCardDocument(string $reference): ErpFileResponse
    {
        return $this->download(
            $reference,
            '/api/download/employee_idcard',
            'idcard',
            ['application/pdf', 'image/jpeg', 'image/png', 'image/webp'],
            20 * 1024 * 1024,
            30,
            null,
            null,
            'attachment',
            'employee-id-card'
        );
    }

    /** Retrieve a vehicle registration document from the fixed ERP route. */
    public function vehicleRegistrationDocument(string $reference): ErpFileResponse
    {
        return $this->vehicleDocument($reference, '/api/download/vehicle_registor', 'registor', 'vehicle-registration');
    }

    /** Retrieve a vehicle insurance document from the fixed ERP route. */
    public function vehicleInsuranceDocument(string $reference): ErpFileResponse
    {
        return $this->vehicleDocument($reference, '/api/download/vehicle_insurace', 'insurace', 'vehicle-insurance');
    }

    /** Retrieve a vehicle compulsory insurance (ACT) document from the fixed ERP route. */
    public function vehicleActDocument(string $reference): ErpFileResponse
    {
        return $this->vehicleDocument($reference, '/api/download/vehicle_act', 'act', 'vehicle-act');
    }

    /** Retrieve a vehicle tax document from the fixed ERP route. */
    public function vehicleTaxDocument(string $reference): ErpFileResponse
    {
        return $this->vehicleDocument($reference, '/api/download/vehicle_tax', 'tax', 'vehicle-tax');
    }

    private function vehicleDocument(string $reference, string $path, string $parameter, string $filenamePrefix): ErpFileResponse
    {
        return $this->download(
            $reference,
            $path,
            $parameter,
            ['application/pdf', 'image/jpeg', 'image/png', 'image/webp'],
            20 * 1024 * 1024,
            30,
            null,
            null,
            'inline',
            $filenamePrefix
        );
    }

    private function download(
        string $reference,
        string $path,
        string $parameter,
        array $allowedMimeTypes,
        int $maximumBytes,
        int $timeout,
        ?string $fixedMimeType,
        ?string $fixedFilename,
        string $disposition,
        ?string $generatedFilenamePrefix = null
    ): ErpFileResponse {
        self::validateReference($reference);

        $query = http_build_query([$parameter => $reference], '', '&', PHP_QUERY_RFC3986);
        $url = $this->upstreamOrigin . $path . '?' . $query;
        $options = [
            'accept' => implode(', ', $allowedMimeTypes),
            'connect_timeout' => self::CONNECT_TIMEOUT_SECONDS,
            'timeout' => $timeout,
            'max_response_bytes' => $maximumBytes,
            'verify_peer' => true,
            'verify_host' => 2,
            'follow_redirects' => false,
        ];

        try {
            $result = $this->transport === null
                ? (self::localUpload($reference) ?? $this->request($url, $options))
                : ($this->transport)($url, $options);
        } catch (ErpFileException $exception) {
            throw $exception;
        } catch (Throwable $compatException) {
            throw new ErpFileException('upstream_unavailable');
        }

        if (
            !is_array($result) ||
            !is_int($result['status'] ?? null) ||
            !is_string($result['content_type'] ?? null) ||
            !is_string($result['body'] ?? null)
        ) {
            throw new ErpFileException('upstream_invalid_response');
        }
        if (strlen($result['body']) > $maximumBytes) {
            throw new ErpFileException('file_too_large');
        }
        if ($result['status'] === 404) {
            throw new ErpFileException('file_not_found');
        }
        if ($result['status'] < 200 || $result['status'] >= 300) {
            throw new ErpFileException('upstream_http_error', $result['status']);
        }

        if ($result['body'] === '') {
            throw new ErpFileException('empty_response');
        }

        $mimeType = strtolower(trim(explode(';', $result['content_type'], 2)[0]));
        if (!in_array($mimeType, $allowedMimeTypes, true)) {
            throw new ErpFileException('unsupported_content_type', null, $mimeType);
        }

        $signatureMimeType = self::detectMimeType($result['body']);
        if ($signatureMimeType === null || $signatureMimeType !== $mimeType) {
            throw new ErpFileException('content_type_mismatch', null, $mimeType);
        }
        if (
            $signatureMimeType === 'application/pdf' &&
            // /OpenAction and /AA alone only set view behaviour (common in scanned PDFs);
            // whatever they would run is still caught by the executable tokens below.
            // PDF names are case-sensitive; ignoring case matched random "/js" bytes inside scanned images.
            preg_match('/\/(?:JS|JavaScript|Launch|EmbeddedFile|EmbeddedFiles)\b/', $result['body']) === 1
        ) {
            throw new ErpFileException('unsupported_content_type');
        }

        if ($fixedMimeType !== null && $signatureMimeType !== $fixedMimeType) {
            throw new ErpFileException('unsupported_content_type', null, $mimeType);
        }

        if ($signatureMimeType === 'application/pdf') {
            $extension = '.pdf';
        } elseif ($signatureMimeType === 'image/jpeg') {
            $extension = '.jpg';
        } elseif ($signatureMimeType === 'image/png') {
            $extension = '.png';
        } elseif ($signatureMimeType === 'image/webp') {
            $extension = '.webp';
        } else {
            throw new ErpFileException('unsupported_content_type');
        }
        $filename = $fixedFilename ?? ($generatedFilenamePrefix !== null
            ? $generatedFilenamePrefix . $extension
            : self::profileFilename($signatureMimeType));

        return new ErpFileResponse($result['body'], $signatureMimeType, $filename, $disposition);
    }

    /** Local uploads stay on this machine, so the remote ERP cannot serve them. */
    private static function localUpload(string $reference): ?array
    {
        if (($_ENV['APP_ENV'] ?? 'production') !== 'local') return null;
        $path = LegacyDocumentStorage::uploadedPath($reference);
        $body = $path === null ? false : file_get_contents($path);
        if ($body === false) return null;
        return ['status' => 200, 'content_type' => self::detectMimeType($body) ?? '', 'body' => $body];
    }

    private static function validateReference(string $reference): void
    {
        if (
            $reference === '' ||
            trim($reference) === '' ||
            !mb_check_encoding($reference, 'UTF-8') ||
            mb_strlen($reference, 'UTF-8') > 100 ||
            preg_match('/[\x00-\x1f\x7f]/', $reference) === 1
        ) {
            throw new ErpFileException('invalid_reference');
        }
    }

    private static function validateBaseUrl(string $baseUrl): string
    {
        if ($baseUrl === '' || trim($baseUrl) !== $baseUrl || preg_match('/[\x00-\x20\x7f]/', $baseUrl) === 1) {
            throw new InvalidArgumentException('Invalid ERP file service origin.');
        }
        $parts = parse_url($baseUrl);
        if (!is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https' ||
            !is_string($parts['host'] ?? null) || $parts['host'] === '' ||
            isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment']) ||
            (isset($parts['path']) && !in_array($parts['path'], ['', '/'], true)) ||
            (isset($parts['port']) && ($parts['port'] < 1 || $parts['port'] > 65535))) {
            throw new InvalidArgumentException('Invalid ERP file service origin.');
        }
        return rtrim($baseUrl, '/');
    }

    private static function detectMimeType(string $body): ?string
    {
        if (PhpCompatibility::startsWith($body, "%PDF-")) {
            return 'application/pdf';
        }
        if (PhpCompatibility::startsWith($body, "\xFF\xD8\xFF")) {
            return 'image/jpeg';
        }
        if (PhpCompatibility::startsWith($body, "\x89PNG\r\n\x1a\n")) {
            return 'image/png';
        }
        if (strlen($body) >= 12 && substr($body, 0, 4) === 'RIFF' && substr($body, 8, 4) === 'WEBP') {
            return 'image/webp';
        }

        return null;
    }

    private static function profileFilename(string $mimeType): string
    {
        if ($mimeType === 'image/jpeg') {
            return 'employee-profile-image.jpg';
        }
        if ($mimeType === 'image/png') {
            return 'employee-profile-image.png';
        }
        if ($mimeType === 'image/webp') {
            return 'employee-profile-image.webp';
        }

        throw new ErpFileException('unsupported_content_type');
    }

    private function request(string $url, array $options): array
    {
        $curl = curl_init($url);
        if ($curl === false) {
            throw new ErpFileException('transport_initialization_failed');
        }

        $body = '';
        $tooLarge = false;
        try {
            $configured = curl_setopt_array($curl, [
                CURLOPT_HTTPGET => true,
                CURLOPT_HTTPHEADER => ['Accept: ' . $options['accept']],
                CURLOPT_CONNECTTIMEOUT => $options['connect_timeout'],
                CURLOPT_TIMEOUT => $options['timeout'],
                CURLOPT_SSL_VERIFYPEER => $options['verify_peer'],
                CURLOPT_SSL_VERIFYHOST => $options['verify_host'],
                CURLOPT_FOLLOWLOCATION => $options['follow_redirects'],
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_RETURNTRANSFER => false,
                CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body, &$tooLarge, $options): int {
                    if (strlen($body) + strlen($chunk) > $options['max_response_bytes']) {
                        $tooLarge = true;
                        return 0;
                    }
                    $body .= $chunk;
                    return strlen($chunk);
                },
            ]);
            if (!$configured) {
                throw new ErpFileException('transport_configuration_failed');
            }

            $executed = curl_exec($curl);
            if ($tooLarge) {
                throw new ErpFileException('file_too_large');
            }
            if ($executed === false) {
                // Log only libcurl's numeric error code at the API boundary. Do not
                // retain or expose curl_error(), which may contain upstream details.
                throw new ErpFileException('upstream_unavailable', null, null, curl_errno($curl));
            }

            $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
            $contentType = curl_getinfo($curl, CURLINFO_CONTENT_TYPE);
            if (!is_string($contentType)) {
                $contentType = '';
            }

            return ['status' => $status, 'content_type' => $contentType, 'body' => $body];
        } finally {
            curl_close($curl);
        }
    }
}

final class ErpFileResponse
{
    private string $body;
    private string $contentType;
    private string $filename;
    private string $disposition;

    public function __construct(string $body, string $contentType, string $filename, string $disposition)
    {
        $this->body = $body;
        $this->contentType = $contentType;
        $this->filename = $filename;
        $this->disposition = $disposition;
    }

    public function body(): string { return $this->body; }
    public function contentType(): string { return $this->contentType; }
    public function filename(): string { return $this->filename; }
    public function disposition(): string { return $this->disposition; }
}

/** Contains only a safe internal reason code; never includes a reference or upstream response body. */
final class ErpFileException extends RuntimeException
{
    private const SAFE_REASONS = [
        'invalid_reference', 'upstream_unavailable', 'upstream_invalid_response',
        'file_too_large', 'file_not_found', 'upstream_http_error', 'empty_response',
        'unsupported_content_type', 'content_type_mismatch',
        'transport_initialization_failed', 'transport_configuration_failed',
    ];

    private string $reason;
    private ?int $upstreamStatus;
    private ?string $upstreamContentType;
    private ?int $transportErrorCode;

    public function __construct(
        string $reason,
        ?int $upstreamStatus = null,
        ?string $upstreamContentType = null,
        ?int $transportErrorCode = null
    )
    {
        $this->reason = $reason;
        $this->upstreamStatus = $upstreamStatus;
        if (!in_array($reason, self::SAFE_REASONS, true)) {
            $this->reason = 'upstream_unavailable';
        }
        if ($upstreamStatus !== null && ($upstreamStatus < 100 || $upstreamStatus > 599)) {
            $this->upstreamStatus = null;
        }
        $contentType = $upstreamContentType === null
            ? null
            : strtolower(trim(explode(';', $upstreamContentType, 2)[0]));
        $this->upstreamContentType = is_string($contentType) &&
            preg_match('/\A[a-z0-9!#$&^_.+-]+\/[a-z0-9!#$&^_.+-]+\z/i', $contentType) === 1
                ? $contentType
                : null;
        $this->transportErrorCode = $transportErrorCode !== null && $transportErrorCode > 0 && $transportErrorCode < 1000
            ? $transportErrorCode
            : null;
        parent::__construct($this->reason);
    }

    public function reason(): string { return $this->reason; }
    public function upstreamStatus(): ?int { return $this->upstreamStatus; }
    public function upstreamContentType(): ?string { return $this->upstreamContentType; }
    public function transportErrorCode(): ?int { return $this->transportErrorCode; }
}
