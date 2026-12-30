<?php

declare(strict_types=1);

// Signatures on the trip pages (2026-12-30): OP's saved signature checked and passed on, KPN DRIVER's signature links
// passed to the page only when they point at KPN DRIVER itself.
require_once __DIR__ . '/../objects/TripSignatures.php';
require_once __DIR__ . '/../objects/TripBilling.php';
require_once __DIR__ . '/../objects/TripExtraLinks.php';

$assertions = 0;
$check = static function (bool $ok, string $message) use (&$assertions): void {
    if (!$ok) {
        throw new RuntimeException($message);
    }
    $assertions++;
};
$refused = static function (string $class, callable $call) use ($check): void {
    try {
        $call();
    } catch (Throwable $e) {
        $check(get_class($e) === $class, 'Expected ' . $class . ', got ' . get_class($e) . '.');

        return;
    }
    throw new RuntimeException('Expected ' . $class . ' was not thrown.');
};

$canvas = imagecreatetruecolor(120, 40);
ob_start();
imagepng($canvas);
$png = (string) ob_get_clean();
imagedestroy($canvas);
$dataUri = 'data:image/png;base64,' . base64_encode($png);

// request: the signature is required, checked like a saved signature, passed on as a data URL
$check(TripSignatures::request(['signature' => $dataUri, 'signatureName' => 'OP A']) === $dataUri, 'A valid signature is passed on wrong.');
$refused(TripSignatureMissing::class, static function (): void { TripSignatures::request(['signatureName' => 'OP A']); });
$refused(TripSignatureMissing::class, static function (): void { TripSignatures::request(['signature' => '', 'signatureName' => 'OP A']); });
$refused(InvalidArgumentException::class, static function () use ($dataUri): void { TripSignatures::request(['signature' => $dataUri]); });
$refused(InvalidArgumentException::class, static function (): void { TripSignatures::request(['signature' => 'data:image/png;base64,AAAA', 'signatureName' => 'OP A']); });
$refused(InvalidArgumentException::class, static function () use ($png): void { TripSignatures::request(['signature' => 'data:image/gif;base64,' . base64_encode($png), 'signatureName' => 'OP A']); });

// without: the other parsers still allow only their own keys
$round = ['date' => '2026-12-30', 'busNo' => 'S01', 'roundTime' => '08:00', 'direction' => 'in'];
$body = ['company' => 'SOLSTICE', 'reason' => 'มือถือพัง', 'rounds' => [$round], 'signature' => $dataUri, 'signatureName' => 'OP A'];
$check(TripBilling::confirmRequest(TripSignatures::without($body))['rounds'] === [$round], 'confirm-many with a signature is read wrong.');
$check(TripManagement::actionRequest(TripSignatures::without($round + ['company' => 'SOLSTICE', 'reason' => 'x', 'signature' => $dataUri, 'signatureName' => 'OP A']))['busNo'] === 'S01', 'confirm with a signature is read wrong.');
$check(TripSignatures::without('x') === 'x', 'A body that is not an object is changed.');

// shown: only KPN DRIVER's own links
TripSignatures::useBaseUrl('https://staging.khungpattana.com/kpndriver/api/partner/v1');
$link = 'https://staging.khungpattana.com/kpndriver/api/extra-file?t=abc';
$check(TripSignatures::shown(['name' => 'สมชาย', 'at' => '2026-12-30T10:00:00Z', 'url' => $link, 'extra' => 1]) === ['name' => 'สมชาย', 'at' => '2026-12-30T10:00:00Z', 'url' => $link], 'A signature is shown wrong.');
$check(TripSignatures::shown(['name' => 'x', 'url' => 'https://evil.example/x.png']) === null, 'A link to another site is passed on.');
$check(TripSignatures::shown(['name' => 'x', 'url' => 'http://staging.khungpattana.com/kpndriver/api/extra-file?t=abc']) === null, 'A plain http link is passed on.');
$check(TripSignatures::shown(null) === null && TripSignatures::shown(['name' => 'x']) === null, 'No signature is shown wrong.');
$check(TripSignatures::shown(['url' => $link]) === ['name' => null, 'at' => null, 'url' => $link], 'A signature without a name is shown wrong.');

// billing / trips / links carry it
$billing = TripBilling::page(['cycle' => ['start' => '2026-11-26', 'end' => '2026-12-25', 'until' => '2026-12-28', 'state' => 'open', 'editable' => true], 'cycles' => [],
    'drivers' => [['state' => 'confirmed', 'name' => 'A', 'employeeCode' => 'SUB001', 'confirmed' => ['count' => 3, 'at' => '2026-12-26T02:00:00Z', 'signature' => ['name' => 'A', 'at' => '2026-12-26T02:00:00Z', 'url' => $link]], 'trips' => []]]]);
$check($billing['drivers'][0]['confirmed']['signature']['url'] === $link, 'The driver\'s cycle signature is lost.');
$row = TripManagement::rows([$round + ['status' => 'confirmed', 'opConfirm' => ['at' => 'x', 'by' => 'OP', 'reason' => 'r', 'signature' => ['name' => 'OP', 'url' => $link]]]], '2026-12-30')[0];
$check($row['opConfirm']['signature']['name'] === 'OP', 'OP\'s signature is lost on the trip row.');
$check(TripExtraLinks::link(['id' => 1, 'state' => 'active', 'signed' => true])['signed'] === true && TripExtraLinks::link(['id' => 1, 'signed' => 'yes'])['signed'] === false, 'signed is passed on wrong.');
TripSignatures::useBaseUrl(null);

echo "TripSignatures tests passed ({$assertions} assertions)." . PHP_EOL;
