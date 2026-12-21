<?php

declare(strict_types=1);

require_once __DIR__ . '/fixtures/php74_test_polyfills.php';
require_once __DIR__ . '/../objects/ErpFileClient.php';
require_once __DIR__ . '/fixtures/synthetic_employee_files.php';

function erpFileAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function erpFileFails(string $reason, callable $action, array $forbidden = []): void
{
    try {
        $action();
    } catch (ErpFileException $exception) {
        erpFileAssert($exception->reason() === $reason, 'Unexpected safe file error reason.');
        foreach ($forbidden as $secret) {
            erpFileAssert(!str_contains($exception->getMessage(), $secret), 'Sensitive file data leaked in exception.');
        }
        return;
    }
    throw new RuntimeException('Expected ERP file error was not thrown.');
}

$pdf = safeopSyntheticPdf();
$request = [];
$healthClient = new ErpFileClient(static function (string $url, array $options) use (&$request, $pdf): array {
    $request = ['url' => $url, 'options' => $options];
    return ['status' => 200, 'content_type' => 'application/pdf', 'body' => $pdf];
});
$health = $healthClient->healthCheckDocument('A B/é+?');
erpFileAssert($health->body() === $pdf && $health->contentType() === 'application/pdf', 'Valid synthetic PDF was not returned.');
erpFileAssert($health->filename() === 'employee-health-check.pdf' && $health->disposition() === 'attachment', 'Health document response metadata was not generated safely.');
erpFileAssert($request['url'] === 'https://www.kpattgroup.com/api/download/employee_healthcheckup?healthcheck_file=A%20B%2F%C3%A9%2B%3F', 'Health endpoint, confirmed host, parameter, or RFC 3986 encoding changed.');
erpFileAssert($request['options']['connect_timeout'] === 5 && $request['options']['timeout'] === 30 && $request['options']['max_response_bytes'] === 20 * 1024 * 1024, 'Health transport bounds changed.');
erpFileAssert($request['options']['verify_peer'] === true && $request['options']['verify_host'] === 2 && $request['options']['follow_redirects'] === false, 'TLS/redirect controls are unsafe.');

$images = [
    ['image/jpeg', safeopSyntheticImage('image/jpeg'), 'employee-profile-image.jpg'],
    ['image/png', safeopSyntheticImage('image/png'), 'employee-profile-image.png'],
    ['image/webp', safeopSyntheticImage('image/webp'), 'employee-profile-image.webp'],
];
foreach ($images as [$mime, $bytes, $filename]) {
    if (function_exists('getimagesizefromstring')) {
        erpFileAssert(getimagesizefromstring($bytes) !== false, 'Synthetic image fixture is not decodable.');
    }
    $imageRequest = [];
    $client = new ErpFileClient(static function (string $url, array $options) use (&$imageRequest, $mime, $bytes): array {
        $imageRequest = ['url' => $url, 'options' => $options];
        return ['status' => 200, 'content_type' => $mime, 'body' => $bytes];
    });
    $image = $client->profileImage('profile/+ ref');
    erpFileAssert($image->contentType() === $mime && $image->filename() === $filename, 'Supported synthetic image was rejected or filename was unsafe.');
    erpFileAssert($image->disposition() === 'inline', 'Profile image disposition changed.');
    erpFileAssert($imageRequest['url'] === 'https://www.kpattgroup.com/api/download/employee_profile?profile=profile%2F%2B%20ref', 'Profile endpoint, confirmed host, or query encoding changed.');
    erpFileAssert($imageRequest['options']['timeout'] === 15 && $imageRequest['options']['max_response_bytes'] === 10 * 1024 * 1024, 'Profile image transfer limits changed.');
}

$documentMappings = [
    ['criminalrecord', 'criminalRecordDocument', '/api/download/employee_criminalrecord', 'criminalrecord_file', 'employee-criminal-record.pdf'],
    ['drivinglicense', 'drivingLicenseDocument', '/api/download/employee_drivinglicense', 'drivinglicense', 'employee-driving-license.pdf'],
    ['idcard', 'idCardDocument', '/api/download/employee_idcard', 'idcard', 'employee-id-card.pdf'],
];
foreach ($documentMappings as [$type, $method, $path, $parameter, $filename]) {
    $documentRequest = [];
    $documentClient = new ErpFileClient(static function (string $url, array $options) use (&$documentRequest, $pdf): array {
        $documentRequest = ['url' => $url, 'options' => $options];
        return ['status' => 200, 'content_type' => 'application/pdf; charset=binary', 'body' => $pdf];
    });
    $document = $documentClient->{$method}('synthetic file/+ reference');
    erpFileAssert($document->body() === $pdf && $document->contentType() === 'application/pdf', 'Valid synthetic employee document was rejected.');
    erpFileAssert($document->filename() === $filename && $document->disposition() === 'attachment', 'Safe generated document response metadata changed.');
    erpFileAssert($documentRequest['url'] === 'https://www.kpattgroup.com' . $path . '?' . $parameter . '=synthetic%20file%2F%2B%20reference', 'Document endpoint mapping or RFC 3986 reference encoding changed.');
    erpFileAssert($documentRequest['options']['timeout'] === 30 && $documentRequest['options']['max_response_bytes'] === 20 * 1024 * 1024, 'Employee document transfer bounds changed.');
    erpFileAssert($documentRequest['options']['verify_peer'] === true && $documentRequest['options']['verify_host'] === 2 && $documentRequest['options']['follow_redirects'] === false, 'Employee document TLS/redirect controls are unsafe.');
}

$vehicleDocumentMappings = [
    ['vehicleRegistrationDocument', '/api/download/vehicle_registor', 'registor', 'vehicle-registration.pdf'],
    ['vehicleInsuranceDocument', '/api/download/vehicle_insurace', 'insurace', 'vehicle-insurance.pdf'],
    ['vehicleActDocument', '/api/download/vehicle_act', 'act', 'vehicle-act.pdf'],
    ['vehicleTaxDocument', '/api/download/vehicle_tax', 'tax', 'vehicle-tax.pdf'],
];
foreach ($vehicleDocumentMappings as [$method, $path, $parameter, $filename]) {
    $vehicleRequest = [];
    $vehicleClient = new ErpFileClient(static function (string $url, array $options) use (&$vehicleRequest, $pdf): array {
        $vehicleRequest = ['url' => $url, 'options' => $options];
        return ['status' => 200, 'content_type' => 'application/pdf', 'body' => $pdf];
    }, 'https://kpattgroup.com');
    $vehicleFile = $vehicleClient->{$method}('registration ref/+ 01.pdf');
    erpFileAssert($vehicleFile->contentType() === 'application/pdf' && $vehicleFile->disposition() === 'inline', 'Vehicle document was not returned inline with validated MIME.');
    erpFileAssert($vehicleFile->filename() === $filename, 'Vehicle document filename was not generated safely.');
    erpFileAssert($vehicleRequest['url'] === 'https://kpattgroup.com' . $path . '?' . $parameter . '=registration%20ref%2F%2B%2001.pdf', 'Vehicle upstream path, query name, or RFC 3986 encoding changed.');
    erpFileAssert($vehicleRequest['options']['verify_peer'] === true && $vehicleRequest['options']['verify_host'] === 2 && $vehicleRequest['options']['follow_redirects'] === false, 'Vehicle document TLS/redirect controls are unsafe.');
    erpFileAssert($vehicleRequest['options']['timeout'] === 30 && $vehicleRequest['options']['max_response_bytes'] === 20 * 1024 * 1024, 'Vehicle document transfer bounds changed.');
}

$configuredOriginRequest = null;
$configuredOriginClient = new ErpFileClient(static function (string $url, array $options) use (&$configuredOriginRequest, $pdf): array {
    $configuredOriginRequest = $url;
    return ['status' => 200, 'content_type' => 'application/pdf', 'body' => $pdf];
}, 'https://erp.example.test/');
$configuredOriginClient->criminalRecordDocument('synthetic-ref');
erpFileAssert($configuredOriginRequest === 'https://erp.example.test/api/download/employee_criminalrecord?criminalrecord_file=synthetic-ref', 'Configured ERP origin was not reused for document retrieval.');
foreach (['http://erp.example.test', 'https://erp.example.test/path', 'https://user@erp.example.test', 'https://erp.example.test?redirect=1'] as $invalidOrigin) {
    try {
        new ErpFileClient(null, $invalidOrigin);
        throw new RuntimeException('Unsafe ERP file origin was accepted.');
    } catch (InvalidArgumentException $exception) {
    }
}

foreach ([['criminalRecordDocument', 'application/pdf'], ['drivingLicenseDocument', 'image/png'], ['idCardDocument', 'image/png']] as [$method, $mime]) {
    $body = $mime === 'application/pdf' ? $pdf : safeopSyntheticImage('image/png');
    $imageOrPdf = (new ErpFileClient(static fn() => ['status' => 200, 'content_type' => $mime, 'body' => $body]))->{$method}('synthetic-ref');
    erpFileAssert($imageOrPdf->contentType() === $mime && $imageOrPdf->disposition() === 'attachment', 'Employee document did not support a verified PDF/image format.');
}

erpFileFails('empty_response', static function (): void {
    (new ErpFileClient(static fn() => ['status' => 200, 'content_type' => 'application/pdf', 'body' => '']))->criminalRecordDocument('safe-ref');
});
foreach ([401, 403, 500] as $status) {
    try {
        (new ErpFileClient(static fn() => ['status' => $status, 'content_type' => 'application/pdf', 'body' => 'private upstream response']))->drivingLicenseDocument('safe-ref');
        throw new RuntimeException('Expected upstream HTTP error was not thrown.');
    } catch (ErpFileException $exception) {
        erpFileAssert($exception->reason() === 'upstream_http_error', 'Unexpected safe upstream error reason.');
        erpFileAssert($exception->upstreamStatus() === $status, 'Safe upstream HTTP status was not retained for server diagnostics.');
        erpFileAssert(!str_contains($exception->getMessage(), 'private upstream response'), 'Upstream body leaked through exception.');
    }
}
erpFileFails('unsupported_content_type', static function (): void {
    (new ErpFileClient(static fn() => ['status' => 200, 'content_type' => 'text/html', 'body' => '<html>login</html>']))->drivingLicenseDocument('safe-ref');
}, ['<html>']);
try {
    (new ErpFileClient(static fn() => ['status' => 200, 'content_type' => 'text/html; charset=UTF-8', 'body' => '<html>synthetic login</html>']))->criminalRecordDocument('safe-ref');
    throw new RuntimeException('Unsupported upstream MIME type was accepted.');
} catch (ErpFileException $exception) {
    erpFileAssert($exception->reason() === 'unsupported_content_type', 'Unsupported MIME type used an unexpected reason.');
    erpFileAssert($exception->upstreamContentType() === 'text/html', 'Safe upstream MIME diagnostic was not normalized.');
    erpFileAssert(!str_contains($exception->getMessage(), 'synthetic login'), 'Upstream body leaked through the MIME diagnostic.');
}
erpFileFails('file_too_large', static function (): void {
    (new ErpFileClient(static fn() => ['status' => 200, 'content_type' => 'application/pdf', 'body' => "%PDF-1.7\n" . str_repeat('x', 20 * 1024 * 1024)]))->criminalRecordDocument('safe-ref');
});

$reference = 'synthetic-secret-reference';
erpFileFails('unsupported_content_type', static function () use ($reference): void {
    (new ErpFileClient(static fn() => ['status' => 200, 'content_type' => 'image/svg+xml', 'body' => '<svg/>']))->profileImage($reference);
}, [$reference, '<svg']);
foreach ([
    ['text/html', '<html>synthetic</html>'],
    ['application/json', '{"error":"synthetic"}'],
    ['application/x-msdownload', "MZ\x00synthetic"],
] as [$mime, $body]) {
    erpFileFails('unsupported_content_type', static function () use ($mime, $body): void {
        (new ErpFileClient(static fn() => ['status' => 200, 'content_type' => $mime, 'body' => $body]))->profileImage('safe-ref');
    }, [$body]);
}
erpFileFails('content_type_mismatch', static function (): void {
    (new ErpFileClient(static fn() => ['status' => 200, 'content_type' => 'application/pdf', 'body' => '<html>']))->healthCheckDocument('safe-ref');
}, ['<html>']);
erpFileFails('content_type_mismatch', static function (): void {
    (new ErpFileClient(static fn() => ['status' => 200, 'content_type' => 'image/png', 'body' => "\xFF\xD8\xFFjpeg"]))->profileImage('safe-ref');
});
erpFileFails('unsupported_content_type', static function (): void {
    $activePdf = "%PDF-1.4\n1 0 obj << /OpenAction << /S /JavaScript >> >> endobj\n%%EOF";
    (new ErpFileClient(static fn() => ['status' => 200, 'content_type' => 'application/pdf', 'body' => $activePdf]))->healthCheckDocument('safe-ref');
}, ['/JavaScript', 'OpenAction']);
foreach ([
    "%PDF-1.4\n1 0 obj << /AA << /O << /S /Launch /F (synthetic.exe) >> >> >> endobj\n%%EOF",
    "%PDF-1.4\n1 0 obj << /OpenAction 2 0 R >> endobj\n2 0 obj << /S /JS /JS (app.alert(1)) >> endobj\n%%EOF",
    "%PDF-1.4\n1 0 obj << /Names << /EmbeddedFiles 2 0 R >> >> endobj\n%%EOF",
] as $activePdf) {
    erpFileFails('unsupported_content_type', static function () use ($activePdf): void {
        (new ErpFileClient(static fn() => ['status' => 200, 'content_type' => 'application/pdf', 'body' => $activePdf]))->criminalRecordDocument('safe-ref');
    });
}
// Random bytes of a scanned image are not a JavaScript action.
$scannedPdf = "%PDF-1.3\n1 0 obj << /Filter /DCTDecode >> stream\n\x8f/js \x02\nendstream endobj\n%%EOF";
$scannedResponse = (new ErpFileClient(static function () use ($scannedPdf): array {
    return ['status' => 200, 'content_type' => 'application/pdf', 'body' => $scannedPdf];
}))->idCardDocument('synthetic-reference');
erpFileAssert($scannedResponse->body() === $scannedPdf, 'A scanned PDF with random lowercase bytes was rejected.');
$viewOnlyPdf = "%PDF-1.4\n1 0 obj << /Type /Catalog /OpenAction [3 0 R /Fit] /AA << >> >> endobj\n%%EOF";
$viewOnlyResponse = (new ErpFileClient(static fn() => ['status' => 200, 'content_type' => 'application/pdf', 'body' => $viewOnlyPdf]))->criminalRecordDocument('safe-ref');
erpFileAssert($viewOnlyResponse->body() === $viewOnlyPdf, 'A view-only /OpenAction PDF was rejected.');
erpFileFails('file_too_large', static function (): void {
    $large = "%PDF-1.7\n" . str_repeat('x', 20 * 1024 * 1024);
    (new ErpFileClient(static fn() => ['status' => 200, 'content_type' => 'application/pdf', 'body' => $large]))->healthCheckDocument('safe-ref');
});
erpFileFails('file_too_large', static function (): void {
    $large = "\x89PNG\r\n\x1a\n" . str_repeat('x', 10 * 1024 * 1024);
    (new ErpFileClient(static fn() => ['status' => 200, 'content_type' => 'image/png', 'body' => $large]))->profileImage('safe-ref');
});
erpFileFails('file_not_found', static function (): void {
    (new ErpFileClient(static fn() => ['status' => 404, 'content_type' => 'text/plain', 'body' => 'private upstream body']))->profileImage('safe-ref');
}, ['private upstream body']);
foreach ([302, 403, 500] as $status) {
    erpFileFails('upstream_http_error', static function () use ($status): void {
        (new ErpFileClient(static fn() => ['status' => $status, 'content_type' => 'application/pdf', 'body' => 'private body']))->healthCheckDocument('safe-ref');
    }, ['private body']);
}
erpFileFails('upstream_unavailable', static function (): void {
    (new ErpFileClient(static function (): array { throw new RuntimeException('secret reference and response'); }))->healthCheckDocument('safe-ref');
}, ['secret reference and response']);
$transportDiagnostic = new ErpFileException('upstream_unavailable', null, null, 28);
erpFileAssert($transportDiagnostic->transportErrorCode() === 28, 'Safe cURL transport error code was not retained.');
erpFileAssert((new ErpFileException('upstream_unavailable', null, null, -1))->transportErrorCode() === null, 'Invalid cURL error code was retained.');
erpFileFails('invalid_reference', static function (): void {
    (new ErpFileClient(static fn() => []))->profileImage("bad\nreference");
});

// Local uploads are read from disk; Production and missing files still go to the ERP (closed port here).
$root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'newerp-read-' . bin2hex(random_bytes(6));
foreach (['employee/profile', 'venhicles/tax'] as $folder) mkdir($root . '/' . $folder, 0700, true);
$jpeg = "\xFF\xD8\xFFsynthetic";
file_put_contents($root . '/employee/profile/1700000000_profile.jpg', $jpeg);
file_put_contents($root . '/employee/profile/1700000001_profile.jpg', '<html>');
file_put_contents($root . '/venhicles/tax/1700000000_tax.pdf', $pdf);
$previousEnvironment = $_ENV;
$_ENV['ERP_DOCUMENT_ROOT'] = $root;
$_ENV['APP_ENV'] = 'local';
try {
    $diskClient = new ErpFileClient(null, 'https://127.0.0.1:1');
    $profileReference = base64_encode('1700000000_profile.jpg');
    erpFileAssert($diskClient->profileImage($profileReference)->body() === $jpeg, 'Local profile upload was not served from disk.');
    erpFileAssert($diskClient->vehicleTaxDocument(base64_encode('1700000000_tax.pdf'))->body() === $pdf, 'Local vehicle upload was not served from disk.');
    erpFileFails('unsupported_content_type', static fn() => $diskClient->profileImage(base64_encode('1700000001_profile.jpg')));
    erpFileFails('upstream_unavailable', static fn() => $diskClient->profileImage(base64_encode('1700000002_profile.jpg')));
    erpFileFails('upstream_unavailable', static fn() => $diskClient->profileImage(base64_encode('../profile/1700000000_profile.jpg')));
    $_ENV['APP_ENV'] = 'production';
    erpFileFails('upstream_unavailable', static fn() => $diskClient->profileImage($profileReference));
} finally {
    $_ENV = $previousEnvironment;
    foreach (['employee/profile/1700000000_profile.jpg', 'employee/profile/1700000001_profile.jpg', 'venhicles/tax/1700000000_tax.pdf'] as $file) unlink($root . '/' . $file);
    foreach (['employee/profile', 'employee', 'venhicles/tax', 'venhicles', ''] as $folder) rmdir($root . '/' . $folder);
}

echo "ERP file client tests passed.\n";
