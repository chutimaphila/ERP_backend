<?php

declare(strict_types=1);

/** Strict request parser for the fixed employee file endpoints. */
final class DriverFileRequest
{
    /** @return array{employeeCode:string,type:string} */
    public static function employeeDocument(
        array $query,
        string $rawQuery,
        ?string $parameterName = null,
        ?string $fixedType = null
    ): array
    {
        $fixedRoutes = [
            'criminalrecord_file' => 'criminalrecord',
            'drivinglicense' => 'drivinglicense',
        ];
        if (($parameterName === null && $fixedType !== null) ||
            ($parameterName !== null && ($fixedRoutes[$parameterName] ?? null) !== $fixedType)) {
            throw new InvalidArgumentException('Invalid employee document route.');
        }
        $expected = $parameterName === null ? ['employeeCode', 'type'] : [$parameterName];
        $seen = [];
        foreach (explode('&', $rawQuery) as $part) {
            if ($part === '' || !str_contains($part, '=')) {
                throw new InvalidArgumentException('Invalid request parameters.');
            }
            $rawName = explode('=', $part, 2)[0];
            $name = urldecode($rawName);
            if (!in_array($name, $expected, true) || isset($seen[$name])) {
                throw new InvalidArgumentException('Invalid request parameters.');
            }
            $seen[$name] = true;
        }
        if (count($seen) !== count($expected) || array_diff(array_keys($query), $expected) !== [] ||
            array_diff($expected, array_keys($query)) !== []) {
            throw new InvalidArgumentException('Invalid request parameters.');
        }

        $employeeCodeParameter = $parameterName ?? 'employeeCode';
        if (!is_string($query[$employeeCodeParameter])) {
            throw new InvalidArgumentException('Invalid request parameters.');
        }
        $employeeCode = trim($query[$employeeCodeParameter]);
        if ($employeeCode === '' || preg_match('//u', $employeeCode) !== 1 ||
            mb_strlen($employeeCode, 'UTF-8') > 6 || preg_match('/[\x00-\x1F\x7F]/', $employeeCode) === 1) {
            throw new InvalidArgumentException('Invalid employee code.');
        }
        $type = $fixedType ?? ($query['type'] ?? null);
        if (!is_string($type) || !in_array($type, ['criminalrecord', 'drivinglicense'], true)) {
            throw new InvalidArgumentException('Unsupported employee document type.');
        }
        return ['employeeCode' => $employeeCode, 'type' => $type];
    }

    /** @param list<string> $allowedParameterNames */
    public static function code(array $query, string $rawQuery, array $allowedParameterNames = ['code']): string
    {
        $parts = explode('&', $rawQuery);
        if (count($parts) !== 1 || !str_contains($parts[0], '=')) {
            throw new InvalidArgumentException('Invalid request parameters.');
        }

        [$rawName] = explode('=', $parts[0], 2);
        if (!in_array($rawName, $allowedParameterNames, true) ||
            array_keys($query) !== [$rawName] ||
            !is_string($query[$rawName])) {
            throw new InvalidArgumentException('Invalid request parameters.');
        }

        $code = trim($query[$rawName]);
        if ($code === '' || strlen($code) > 64 || preg_match('/\A[a-zA-Z0-9\-_]+\z/', $code) !== 1) {
            throw new InvalidArgumentException('Invalid driver code.');
        }

        return $code;
    }
}
