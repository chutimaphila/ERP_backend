<?php

declare(strict_types=1);

require_once __DIR__ . '/KpnDriverClient.php';
require_once __DIR__ . '/PaymentApprovers.php';

/** The booking system could not answer; the message is the error code the page shows a text for. */
final class ArrangeStatusUnavailable extends RuntimeException
{
}

/** "สถานะจัดรถ": which factories have their vehicles arranged for a day (docs/arrange-status-api.md). */
final class ArrangeStatus
{
    private const COUNTS = ['factories', 'mustArrange', 'arranged', 'partial', 'waitingConfirm', 'notArranged', 'noWork', 'notStarted', 'unknown'];
    private const COUNT_OF_STATUS = [
        'arranged' => 'arranged', 'partial' => 'partial', 'waiting_confirm' => 'waitingConfirm', 'not_arranged' => 'notArranged',
        'no_work' => 'noWork', 'not_started' => 'notStarted',
    ];
    // booking system factory code => ERP short name, where they differ (confirmed by the user 2027-01-01). By code, not name:
    // the site "archem" is named ACT there, but ERP's ACT is the site "arakawa".
    private const ERP_NAMES = [
        'arakawa' => 'ACT', 'bipt' => 'BSNCR', 'essilor' => 'EOLT', 'exedy-thai' => 'EXEDY', 'gkn-ra' => 'GKN', 'gkn-rt' => 'GKN',
        'lcmt' => 'LCB,LCMT', 'micheline' => 'MICHELIN-RY', 'micheline-laemchabang' => 'MICHELIN-LA', 'moly' => 'MOLNLYCKE',
        'posco-rayong' => 'POSCO', 'posco-wellgrow' => 'POSCO', 'srk-er' => 'SRK-RCT', 'thaitoken' => 'THAI TOHKEN', 'vitorial' => 'VITTORIA',
    ];

    /**
     * The highest position anyone holds in Operation now (user decision 2026-12-29), so it moves on when somebody higher
     * joins. Accounts without a name are unused leftovers.
     * @param mixed $role
     * @param mixed $posit
     * @param callable():PDO $userDb
     */
    public static function isOperationHead($role, $posit, callable $userDb): bool
    {
        if ($role !== 'Operation' || !PaymentApprovers::isSenior($posit)) {
            return false;
        }
        $positions = $userDb()->query(
            "SELECT DISTINCT TRIM(posit) FROM users WHERE TRIM(role) = 'Operation' AND TRIM(COALESCE(fullname, '')) <> ''"
        )->fetchAll(PDO::FETCH_COLUMN);
        $held = array_values(array_intersect(PaymentApprovers::SENIOR_POSITIONS, $positions));
        return ($held[0] ?? null) === trim((string) $posit);
    }

    /**
     * @param ?string $date Y-m-d, null = today
     * @return array{date:string, asOf:?string, summary:array<string,int>, factories:list<array>}
     * @throws ArrangeStatusUnavailable
     */
    public static function fetch(KpnDriverClient $client, ?string $date): array
    {
        try {
            $data = $client->request('GET', '/arrange-status', $date === null ? [] : ['date' => $date])['data'];
        } catch (KpnDriverUnavailableException $exception) {
            $status = $exception->getCode();
            if ($status === 429) {
                throw new ArrangeStatusUnavailable('BOOKING_STATUS_BUSY');
            }
            throw new ArrangeStatusUnavailable(in_array($status, [401, 403, 503], true) ? 'BOOKING_STATUS_NOT_READY' : 'BOOKING_STATUS_UNAVAILABLE');
        }
        // an incomplete answer is an error, never "0 factories"
        $valid = is_string($data['date'] ?? null) && ($date === null || $data['date'] === $date)
            && is_array($data['summary'] ?? null) && is_array($data['factories'] ?? null);
        foreach (self::COUNTS as $count) {
            $valid = $valid && is_int($data['summary'][$count] ?? null);
        }
        foreach ($valid ? $data['factories'] : [] as $factory) {
            $valid = $valid && is_array($factory) && is_string($factory['factory'] ?? null) && is_string($factory['name'] ?? null)
                && is_string($factory['status'] ?? null) && is_array($factory['rounds'] ?? null);
        }
        if (!$valid) {
            throw new ArrangeStatusUnavailable('BOOKING_STATUS_UNAVAILABLE');
        }
        return [
            'date' => $data['date'],
            'asOf' => is_string($data['asOf'] ?? null) ? $data['asOf'] : null,
            'summary' => $data['summary'],
            'factories' => array_values($data['factories']),
        ];
    }

    /**
     * Only the given factories, with the counts of those.
     * @param array{date:string, asOf:?string, summary:array<string,int>, factories:list<array>} $status
     * @param list<string>|null $allowed OpAccessScope::companiesWithHead(); null = every factory
     */
    public static function onlyFactories(array $status, ?array $allowed): array
    {
        if ($allowed === null) {
            return $status;
        }
        $status['factories'] = array_values(array_filter($status['factories'], static function (array $row) use ($allowed): bool {
            $code = strtolower(trim($row['factory']));
            return in_array(self::ERP_NAMES[$code] ?? strtoupper($code), $allowed, true);
        }));
        $summary = array_fill_keys(self::COUNTS, 0);
        $summary['factories'] = count($status['factories']);
        foreach ($status['factories'] as $row) {
            $summary[self::COUNT_OF_STATUS[$row['status']] ?? 'unknown']++;
        }
        $summary['mustArrange'] = $summary['arranged'] + $summary['partial'] + $summary['waitingConfirm'] + $summary['notArranged'];
        $status['summary'] = $summary;
        return $status;
    }
}
