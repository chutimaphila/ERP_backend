<?php

declare(strict_types=1);

// POST /api/trip/extra-slip/file (multipart: company, date, busNo, bankBookFor?, file) (2026-12-30): attach a picture or
// PDF (at most 5 MB, 5 per slip) to the payment slip of one extra vehicle's day; the slip must be made first. With
// bankBookFor = a saved driver's id, the file also becomes that driver's bank book page.
require_once __DIR__ . '/../config/core.php';
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    sendResponse(405, 'error', 'Method not allowed.');
}
require_once __DIR__ . '/extra_slip_common.php';
$user = requireTripPermission(Permission::TRIP_CONFIRM);
extraSlipRequireBrowser();
try {
    $day = TripExtraDrivers::day($_POST);
    $bankBookFor = $_POST['bankBookFor'] ?? '';
    if ($bankBookFor !== '' && (!is_string($bankBookFor) || preg_match('/\A[1-9]\d{0,9}\z/', $bankBookFor) !== 1)) {
        throw new InvalidArgumentException('Invalid driver.');
    }
    $file = TripExtraDrivers::upload($_FILES['file'] ?? null);
} catch (LengthException $exception) {
    sendResponse(422, 'error', 'The file is too big.', ['code' => 'EXTRA_FILE_TOO_BIG']);
} catch (InvalidArgumentException $exception) {
    extraSlipInvalid($exception);
}
extraSlipRequireFactory($user, $day['company']);
$client = requireKpnDriverService();
extraDriverForward($client, 'POST', '/extra-vehicles/slip/file', [], $day + $file + [
    'by' => TripManagement::unlockedBy($user),
    'bankBookFor' => $bankBookFor === '' ? null : (int) $bankBookFor,
], 'File attached.', static function (array $data): ?array {
    $file = TripExtraDrivers::fileRow($data['file'] ?? null);

    return $file === null ? null : ['file' => $file];
});
