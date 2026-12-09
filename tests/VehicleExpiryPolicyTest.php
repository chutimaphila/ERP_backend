<?php

declare(strict_types=1);

require_once __DIR__ . '/../objects/VehicleExpiryPolicy.php';

function vehicleExpiryAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$today = new DateTimeImmutable('2026-12-09', new DateTimeZone('Asia/Bangkok'));
$cases = [
    ['2026-12-08', 'EXPIRED', 'EXPIRED', -1],
    ['2026-12-09', 'EXPIRING_SOON', '1_WEEK', 0],
    ['2026-12-16', 'EXPIRING_SOON', '1_WEEK', 7],
    ['2026-12-17', 'EXPIRING_SOON', '30_DAYS', 8],
    ['2027-01-08', 'EXPIRING_SOON', '30_DAYS', 30],
    ['2027-01-09', 'VALID', 'NONE', 31],
];
foreach ($cases as [$date, $code, $level, $days]) {
    $status = VehicleExpiryPolicy::evaluate($date, $today);
    vehicleExpiryAssert($status === ['code' => $code, 'alertLevel' => $level, 'daysLeft' => $days], 'Expiry boundary mismatch for ' . $date . '.');
}
vehicleExpiryAssert(VehicleExpiryPolicy::normalizeDate('2569-12-09') === '2026-12-09', 'Buddhist Era date was not normalized.');
vehicleExpiryAssert(VehicleExpiryPolicy::normalizeDate('2026-12-09') === '2026-12-09', 'Gregorian year was incorrectly shifted.');
vehicleExpiryAssert(VehicleExpiryPolicy::normalizeDate('2567-02-29') === '2024-02-29', 'Valid Buddhist Era leap date was rejected.');
vehicleExpiryAssert(VehicleExpiryPolicy::normalizeDate('2569-02-29') === null, 'Buddhist Era date invalid after Gregorian normalization was accepted.');
vehicleExpiryAssert(VehicleExpiryPolicy::normalizeDate('0000-00-00') === null, 'Zero date was not treated as missing.');
vehicleExpiryAssert(VehicleExpiryPolicy::normalizeDate('2026-02-30') === null, 'Invalid calendar date was accepted.');
vehicleExpiryAssert(VehicleExpiryPolicy::normalizeDate(null) === null, 'Missing date was not treated as missing.');
vehicleExpiryAssert(VehicleExpiryPolicy::normalizeDate('2569-02-30') === null, 'Invalid Buddhist Era calendar date was accepted.');
vehicleExpiryAssert(VehicleExpiryPolicy::TIMEZONE === 'Asia/Bangkok', 'Application date-only timezone changed.');

echo "VehicleExpiryPolicy tests passed (16 assertions).\n";
