<?php

declare(strict_types=1);

/**
 * The menu "เช็คความพร้อมคนขับ" (2026-12-30): KPN DRIVER's OP readiness board (/kpndriver/opcheck) shown inside the
 * ERP. This Backend asks KPN DRIVER for a 12-hour pass for the user who clicked, so the board needs no second login.
 * An Operation user's pass carries only the factories assigned to them (OpAccessScope); AdminIT's carries all of them.
 */
final class DriverReadinessPass
{
    /**
     * @param list<string> $allowed OpAccessScope::allowedCompanies() of an Operation user
     * @return list<string> the factories to put in the pass
     */
    public static function factories(array $allowed): array
    {
        $names = [];
        foreach ($allowed as $name) {
            $name = strtoupper(trim((string) $name));
            if ($name !== '' && $name !== '*' && !in_array($name, $names, true)) {
                $names[] = $name;
            }
        }

        return $names;
    }

    /**
     * KPN DRIVER's answer to GET /companies → every factory, spelled as KPN DRIVER knows it.
     *
     * @param array{status: int, data: array} $answer
     * @return list<string>
     */
    public static function allFactories(array $answer): array
    {
        $names = self::names($answer['data']['companies'] ?? null);
        if ($answer['status'] !== 200 || $names === []) {
            throw new UnexpectedValueException('Invalid factory list.');
        }

        return $names;
    }

    /**
     * KPN DRIVER's answer → what the page shows. The address must be KPN DRIVER's own board.
     *
     * @param array{status: int, data: array} $answer
     * @return array{url: string, expiresAt: string, factories: list<string>, unknown: list<string>}|null null = no factory KPN DRIVER knows
     */
    public static function result(array $answer, string $kpnBaseUrl): ?array
    {
        if ($answer['status'] === 422 && ($answer['data']['message'] ?? null) === 'no_factories') {
            return null;
        }
        $data = $answer['data'];
        $url = $data['url'] ?? null;
        if ($answer['status'] !== 200 || !is_string($url) || !is_string($data['expiresAt'] ?? null)) {
            throw new UnexpectedValueException('Invalid readiness pass answer.');
        }
        $base = (string) preg_replace('#/api/partner/v1/?\z#', '', rtrim($kpnBaseUrl, '/'));
        if (strpos($url, $base . '/opcheck#pass=') !== 0 || preg_match('#\Ahttps://#', $url) !== 1) {
            throw new UnexpectedValueException('Unexpected readiness board address.');
        }

        return [
            'url' => $url,
            'expiresAt' => $data['expiresAt'],
            'factories' => self::names($data['factories'] ?? null),
            'unknown' => self::names($data['unknown'] ?? null),
        ];
    }

    /**
     * @param mixed $value
     * @return list<string>
     */
    private static function names($value): array
    {
        return is_array($value) ? array_values(array_filter($value, 'is_string')) : [];
    }
}
