<?php

declare(strict_types=1);

require_once __DIR__ . '/../objects/TripExtraDrivers.php';
require_once __DIR__ . '/../objects/DriverReadinessPass.php';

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
        $check($e instanceof $class, 'Expected ' . $class . ', got ' . get_class($e) . '.');

        return;
    }
    throw new RuntimeException('Expected ' . $class . ' was not thrown.');
};

// requests
$day = ['company' => 'AFT', 'date' => '2026-12-30', 'busNo' => 'AFT12'];
$check(TripExtraDrivers::idRequest(['id' => 4], false) === ['id' => 4], 'An id request is read wrong.');
$check(TripExtraDrivers::idRequest($day + ['id' => 4], true) === $day + ['id' => 4], 'A file request is read wrong.');
foreach ([[null, false], [['id' => '4'], false], [['id' => 0], false], [['id' => 4, 'x' => 1], false], [['id' => 4], true], [$day, true], [['date' => '30/12/2026', 'id' => 1] + $day, true]] as [$bad, $withDay]) {
    $refused(InvalidArgumentException::class, static function () use ($bad, $withDay): void {
        TripExtraDrivers::idRequest($bad, $withDay);
    });
}
$check(TripExtraDrivers::query(null) === null && TripExtraDrivers::query('  ') === null && TripExtraDrivers::query(" 70\u{200B}-1234 ") === '70 -1234', 'The search box is read wrong.');
$refused(InvalidArgumentException::class, static function (): void {
    TripExtraDrivers::query(str_repeat('ก', 101));
});

// files: a picture or a PDF, at most 5 MB, the type from the bytes
$png = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');
$check(TripExtraDrivers::file("../สมุด\u{0000}.png", $png) === ['name' => '.. สมุด .png', 'data' => base64_encode($png)], 'A picture is read wrong.');
$check(TripExtraDrivers::file('', "%PDF-1.4\n1 0 obj\n")['name'] === 'file', 'A PDF without a name is read wrong.');
$refused(InvalidArgumentException::class, static function (): void {
    TripExtraDrivers::file('a.png', 'just text');
});
$refused(InvalidArgumentException::class, static function (): void {
    TripExtraDrivers::file('a.png', '');
});
$refused(LengthException::class, static function (): void {
    TripExtraDrivers::file('a.pdf', "%PDF-1.4\n" . str_repeat('x', TripExtraDrivers::MAX_FILE_BYTES));
});
$refused(InvalidArgumentException::class, static function (): void {
    TripExtraDrivers::upload(['error' => UPLOAD_ERR_NO_FILE]);
});
$refused(LengthException::class, static function (): void {
    TripExtraDrivers::upload(['error' => UPLOAD_ERR_INI_SIZE]);
});

// answers
$base = 'https://kpn.test/kpndriver/api/partner/v1';
$check(TripExtraDrivers::opened(['name' => 'a.png', 'mime' => 'image/png', 'url' => 'https://kpn.test/kpndriver/api/extra-file?t=x', 'id' => 1], $base)
    === ['name' => 'a.png', 'mime' => 'image/png', 'url' => 'https://kpn.test/kpndriver/api/extra-file?t=x'], 'A file link is passed on wrong.');
foreach (['https://evil.test/x', 'http://kpn.test/kpndriver/api/extra-file?t=x', 'javascript:alert(1)'] as $url) {
    $check(TripExtraDrivers::opened(['name' => 'a', 'mime' => 'image/png', 'url' => $url], $base) === null, 'A link to another place must be refused: ' . $url);
}
$row = ['id' => 9, 'name' => 'สมชาย', 'plate' => null, 'phone' => '0812345678', 'bank' => 'ออมสิน', 'branchCode' => null, 'accountName' => 'สมชาย',
    'accountLast4' => '6789', 'hasBankBook' => false, 'lastCompany' => 'AFT', 'lastDate' => '2026-12-28'];
$check(TripExtraDrivers::drivers([$row + ['accountNumber' => '020123456789'], ['id' => 'x'], 'y']) === [$row], 'The list must never carry the whole account number.');
$check(TripExtraDrivers::driver($row + ['accountNumber' => '020123456789'])['accountNumber'] === '020123456789', 'One driver carries the whole account number.');
$check(TripExtraDrivers::error(['status' => 409, 'data' => ['message' => 'too_many']]) === [409, 'EXTRA_FILE_TOO_MANY'], 'too_many is mapped wrong.');
$check(TripExtraDrivers::error(['status' => 422, 'data' => ['message' => 'too_big']]) === [422, 'EXTRA_FILE_TOO_BIG'], 'too_big is mapped wrong.');
$check(TripExtraDrivers::error(['status' => 422, 'data' => ['message' => 'other']]) === [422, 'INVALID_REQUEST'], 'Other errors are mapped wrong.');

// the readiness board pass: Operation users their own factories, AdminIT all of KPN DRIVER's
$check(DriverReadinessPass::factories([' aft', 'SOLSTICE', 'AFT', '*', '']) === ['AFT', 'SOLSTICE'], 'The factories of a pass are read wrong.');
$check(DriverReadinessPass::factories([]) === [], 'No factory gives an empty list.');
$check(DriverReadinessPass::allFactories(['status' => 200, 'data' => ['companies' => ['AFT', 'Solstice', 5]]]) === ['AFT', 'Solstice'], 'All factories are read wrong.');
foreach ([['status' => 503, 'data' => ['companies' => ['AFT']]], ['status' => 200, 'data' => []], ['status' => 200, 'data' => ['companies' => []]]] as $broken) {
    $refused(UnexpectedValueException::class, static function () use ($broken): void {
        DriverReadinessPass::allFactories($broken);
    });
}
$good = ['url' => 'https://kpn.test/kpndriver/opcheck#pass=abc', 'expiresAt' => '2026-12-30T12:00:00+00:00', 'factories' => ['AFT'], 'unknown' => ['X'], 'token' => 'abc'];
$check(DriverReadinessPass::result(['status' => 200, 'data' => $good], $base) === ['url' => $good['url'], 'expiresAt' => $good['expiresAt'], 'factories' => ['AFT'], 'unknown' => ['X']], 'A pass is passed on wrong (never the bare token).');
$check(DriverReadinessPass::result(['status' => 422, 'data' => ['message' => 'no_factories']], $base) === null, 'No known factory must read as null.');
foreach ([['url' => 'https://evil.test/opcheck#pass=abc'] + $good, ['url' => 'https://kpn.test/kpndriver/other#pass=abc'] + $good, ['expiresAt' => null] + $good] as $broken) {
    $refused(UnexpectedValueException::class, static function () use ($broken, $base): void {
        DriverReadinessPass::result(['status' => 200, 'data' => $broken], $base);
    });
}

echo "TripExtraDrivers tests passed ({$assertions} assertions).\n";
