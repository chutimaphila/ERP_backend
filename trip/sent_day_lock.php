<?php

declare(strict_types=1);

// Shared by the trip routes that change rounds: a day sent to Account can't change any more (user decision 2027-01-01).
require_once __DIR__ . '/../config/erp_database.php';
require_once __DIR__ . '/../objects/TripSubmissionStore.php';

/**
 * Which of the rounds count on a day already sent. Answers 503 when that can't be read: better no change than a changed total.
 * @param list<array{date:string, roundTime:string, direction:string}> $rounds at least one
 * @return list<bool> in the order of $rounds
 */
function tripSentRounds(string $company, array $rounds): array
{
    try {
        $dates = array_column($rounds, 'date');
        $sentDays = (new TripSubmissionStore(Database::connectAccount()))->sentDays($company, TripSubmissionStore::dayBefore(min($dates)), max($dates));
    } catch (Throwable $exception) {
        error_log('[Trip Management] Submissions are unavailable: ' . get_class($exception));
        sendResponse(503, 'error', 'Trip management is unavailable.', ['code' => 'TRIP_SERVICE_UNAVAILABLE']);
    }
    return array_map(static function (array $round) use ($sentDays): bool {
        return TripSubmissionStore::isSent($sentDays, $round['date'], $round['roundTime'], $round['direction']);
    }, $rounds);
}

/** @param array{company:string, date:string, roundTime:string, direction:string} $request */
function tripRefuseSentRound(array $request): void
{
    if (tripSentRounds($request['company'], [$request]) === [true]) {
        sendResponse(409, 'error', 'The totals of this day were sent to Account.', ['code' => 'TRIP_DAY_ALREADY_SENT']);
    }
}
