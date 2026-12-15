<?php

declare(strict_types=1);

require_once __DIR__ . '/../objects/VehicleInspectionInput.php';
require_once __DIR__ . '/../objects/VehicleInspectionImageStorage.php';

function viImageAssert(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

function viImageRejects(callable $call, string $label, string $class = InvalidArgumentException::class): void
{
    try {
        $call();
    } catch (Throwable $exception) {
        if ($exception instanceof $class) {
            return;
        }
        throw $exception;
    }
    throw new RuntimeException("Accepted invalid input: {$label}");
}

// 1x1 baseline JPEG
$jpeg = base64_decode('/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////wgALCAABAAEBAREA/8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxA=', true);
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==', true);
$assertions = 0;

// Input: exactly one target, base64 body, data-URI prefix allowed
$input = VehicleInspectionInput::image(['inspectionId' => '5', 'itemNo' => 3, 'image' => 'data:image/jpeg;base64,' . base64_encode($jpeg)]);
viImageAssert($input['inspectionId'] === 5 && $input['itemNo'] === 3 && $input['additionId'] === null && $input['bytes'] === $jpeg, 'Image input shape is wrong.');
$assertions++;
$input = VehicleInspectionInput::image(['inspectionId' => 5, 'additionId' => 8, 'image' => base64_encode($jpeg)]);
viImageAssert($input['additionId'] === 8 && $input['itemNo'] === null, 'Addition target is wrong.');
$assertions++;
foreach ([
    'both targets' => ['inspectionId' => 5, 'itemNo' => 1, 'additionId' => 2, 'image' => base64_encode($jpeg)],
    'no target' => ['inspectionId' => 5, 'image' => base64_encode($jpeg)],
    'item 33' => ['inspectionId' => 5, 'itemNo' => 33, 'image' => base64_encode($jpeg)],
    'not base64' => ['inspectionId' => 5, 'itemNo' => 1, 'image' => '***'],
    'no image' => ['inspectionId' => 5, 'itemNo' => 1],
    'no inspection' => ['itemNo' => 1, 'image' => base64_encode($jpeg)],
] as $label => $body) {
    viImageRejects(static function () use ($body): void { VehicleInspectionInput::image($body); }, $label);
    $assertions++;
}

// Bytes: JPEG only, size-capped
VehicleInspectionImageStorage::assertJpeg($jpeg);
$assertions++;
foreach ([
    'png' => $png,
    'text renamed .jpg' => '<?php echo 1;',
    'jpeg magic only' => "\xFF\xD8\xFF" . str_repeat('a', 20),
    'over 1 MB' => $jpeg . str_repeat("\0", VehicleInspectionImageStorage::MAX_BYTES),
] as $label => $bytes) {
    viImageRejects(static function () use ($bytes): void { VehicleInspectionImageStorage::assertJpeg($bytes); }, $label);
    $assertions++;
}

// Storage: path rules, write/read/delete round trip in a throwaway folder
viImageRejects(static function (): void { VehicleInspectionImageStorage::fromEnv(['VEHICLE_INSPECTION_IMAGE_PATH' => '/home/x/public_html/files']); }, 'public_html path', RuntimeException::class);
viImageRejects(static function (): void { VehicleInspectionImageStorage::fromEnv([]); }, 'missing path', RuntimeException::class);
viImageRejects(static function (): void { VehicleInspectionImageStorage::fromEnv(['VEHICLE_INSPECTION_IMAGE_PATH' => 'relative/dir']); }, 'relative path', RuntimeException::class);
$assertions += 3;

$root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'vi-image-test-' . bin2hex(random_bytes(6));
mkdir($root);
try {
    $storage = VehicleInspectionImageStorage::fromEnv(['VEHICLE_INSPECTION_IMAGE_PATH' => $root]);
    $name = $storage->write($jpeg);
    viImageAssert(preg_match('/\A[a-f0-9]{32}\.jpg\z/', $name) === 1 && strlen($name) === 36, 'File name must fit CHAR(36).');
    viImageAssert($storage->read($name) === $jpeg, 'Read returns other bytes.');
    viImageRejects(static function () use ($storage): void { $storage->read('../secret.jpg'); }, 'path traversal', RuntimeException::class);
    $storage->deleteAll([$name, str_repeat('a', 32) . '.jpg']); // a missing file is fine
    viImageAssert(!file_exists($root . DIRECTORY_SEPARATOR . $name), 'File was not deleted.');
    $assertions += 4;
} finally {
    array_map('unlink', glob($root . DIRECTORY_SEPARATOR . '*') ?: []);
    rmdir($root);
}

echo "VehicleInspectionImageTest: {$assertions} assertions passed\n";
