<?php

declare(strict_types=1);

require_once __DIR__ . '/PhpCompatibility.php';

/** Strict request parser for the fixed employee file endpoints. */
final class DriverFileRequest
{
    /** Parse a fixed route parameter containing a document reference previously returned from Driver Search/Detail. */
    public static function databaseReference(array $query, string $rawQuery, string $parameterName): string
    {
        $parts = explode('&', $rawQuery);
        if (count($parts) !== 1 || !PhpCompatibility::contains($parts[0], '=')) {
            throw new InvalidArgumentException('Invalid request parameters.');
        }

        [$rawName] = explode('=', $parts[0], 2);
        if ($rawName !== $parameterName ||
            array_keys($query) !== [$parameterName] ||
            !is_string($query[$parameterName])) {
            throw new InvalidArgumentException('Invalid request parameters.');
        }

        $reference = $query[$parameterName];
        if ($reference === '' || trim($reference) === '' || preg_match('//u', $reference) !== 1 ||
            preg_match('/[\x00-\x1F\x7F]/', $reference) === 1 || mb_strlen($reference, 'UTF-8') > 100) {
            throw new InvalidArgumentException('Invalid document reference.');
        }

        return $reference;
    }

    /** @return array{employeeCode:string,type:string} */
    public static function employeeDocument(array $query, string $rawQuery): array
    {
        $expected = ['employeeCode', 'type'];
        $seen = [];
        foreach (explode('&', $rawQuery) as $part) {
            if ($part === '' || !PhpCompatibility::contains($part, '=')) {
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

        if (!is_string($query['employeeCode'])) {
            throw new InvalidArgumentException('Invalid request parameters.');
        }
        $employeeCode = trim($query['employeeCode']);
        if ($employeeCode === '' || preg_match('//u', $employeeCode) !== 1 ||
            mb_strlen($employeeCode, 'UTF-8') > 6 || preg_match('/[\x00-\x1F\x7F]/', $employeeCode) === 1) {
            throw new InvalidArgumentException('Invalid employee code.');
        }
        $type = $query['type'] ?? null;
        if (!is_string($type) || !in_array($type, ['criminalrecord', 'drivinglicense', 'idcard'], true)) {
            throw new InvalidArgumentException('Unsupported employee document type.');
        }
        return ['employeeCode' => $employeeCode, 'type' => $type];
    }

    /** @param list<string> $allowedParameterNames */
    public static function code(array $query, string $rawQuery, array $allowedParameterNames = ['code']): string
    {
        $parts = explode('&', $rawQuery);
        if (count($parts) !== 1 || !PhpCompatibility::contains($parts[0], '=')) {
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
