<?php

declare(strict_types=1);

// GET /api/trip/compare/companies: the factories the user may compare; sent=1 (always for Account): those with totals sent to Account.
require_once __DIR__ . '/compare_common.php';
['actor' => $actor, 'allowed' => $allowed] = tripCompareScope();

try {
    if (tripCompareSentOnly($actor)) {
        $list = (new TripSubmissionStore(Database::connectAccount()))->companies();
    } else {
        $client = requireKpnDriverService();
        $answer = $client->request('GET', '/companies');
        $list = $answer['data']['companies'] ?? null;
        if ($answer['status'] !== 200 || !is_array($list)) {
            throw new UnexpectedValueException('Invalid factory list.');
        }
    }
} catch (Throwable $exception) {
    tripCompareUnavailable($exception);
}
sendResponse(200, 'success', 'Factories retrieved successfully.', ['companies' => array_values(array_filter($list, static function ($name) use ($allowed): bool {
    return is_string($name) && OpAccessScope::companyAllowed($allowed, $name);
}))]);
