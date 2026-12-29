<?php

declare(strict_types=1);

require_once __DIR__ . '/UserSignatureRequest.php';

/** Validates payment request bodies (docs/payment-request-api.md). Throws InvalidArgumentException with a client-safe message. */
final class PaymentRequestInput
{
    public const EXPENSE_TYPES = ['vehicle', 'allowance', 'salary', 'bonus', 'internal', 'other'];
    public const PAY_METHODS = ['cash', 'transfer'];
    public const ACTIONS = ['submit', 'head_approve', 'review', 'return', 'approve', 'assign', 'complete'];
    /** percent of withholding tax the accountant can choose */
    private const MAX_ITEMS = 100;
    private const MAX_FILES = 50;
    /** satang; keeps every amount inside DECIMAL(14,2) */
    private const MAX_TOTAL = 99999999999;

    /**
     * The form. Fields may be blank here: a draft can be saved half done, assertComplete() runs before it is sent.
     * @param mixed $body
     * @return array{id:?int, removeFileIds:list<int>, fields:array<string,?string>, items:list<array<string,?string>>}
     */
    public static function form($body): array
    {
        $body = self::object($body);
        $type = $body['expenseType'] ?? null;
        if ($type !== null && !in_array($type, self::EXPENSE_TYPES, true)) {
            throw new InvalidArgumentException('Invalid expenseType.');
        }
        $method = $body['payMethod'] ?? null;
        if (!in_array($method, self::PAY_METHODS, true)) {
            throw new InvalidArgumentException('payMethod must be cash or transfer.');
        }
        $transfer = $method === 'transfer';

        $rows = $body['items'] ?? null;
        if (!self::isList($rows) || count($rows) > self::MAX_ITEMS) {
            throw new InvalidArgumentException('Invalid items.');
        }
        $items = [];
        $total = 0;
        foreach ($rows as $row) {
            $row = self::object($row);
            $quantity = self::hundredths($row['quantity'] ?? null, 'quantity', 6);
            $price = self::hundredths($row['unitPrice'] ?? null, 'unitPrice', 8);
            // both are hundredths, so the product is 1/10000: round half up to satang
            $amount = intdiv($quantity * $price + 50, 100);
            $total += $amount;
            if ($total > self::MAX_TOTAL) {
                throw new InvalidArgumentException('The total is too large.');
            }
            $items[] = [
                'description' => self::text($row['description'] ?? null, 'description', 255),
                'quantity' => self::decimal($quantity),
                'unit_price' => self::decimal($price),
                'amount' => self::decimal($amount),
                'remark' => self::text($row['remark'] ?? null, 'remark', 255),
            ];
        }

        $removed = $body['removeFileIds'] ?? [];
        if (!self::isList($removed) || count($removed) > self::MAX_FILES) {
            throw new InvalidArgumentException('Invalid removeFileIds.');
        }
        $removeFileIds = [];
        foreach ($removed as $fileId) {
            $removeFileIds[self::id($fileId, 'removeFileIds')] = true;
        }

        return [
            'id' => isset($body['id']) ? self::id($body['id']) : null,
            'removeFileIds' => array_keys($removeFileIds),
            'fields' => [
                'title' => self::text($body['title'] ?? null, 'title', 255),
                'expense_type' => $type,
                'expense_type_other' => $type === 'other' ? self::text($body['expenseTypeOther'] ?? null, 'expenseTypeOther', 255) : null,
                'pay_method' => $method,
                // cash keeps no bank details
                'bank_name' => $transfer ? self::text($body['bankName'] ?? null, 'bankName', 100) : null,
                'account_name' => $transfer ? self::text($body['accountName'] ?? null, 'accountName', 255) : null,
                'account_number' => $transfer ? self::accountNumber($body['accountNumber'] ?? null) : null,
                'branch_code' => $transfer ? self::branchCode($body['branchCode'] ?? null) : null,
                'due_date' => self::date($body['dueDate'] ?? null, 'dueDate'),
                'total' => self::decimal($total),
            ],
            'items' => $items,
        ];
    }

    /**
     * What a request needs before it is sent, and still needs after the accountant edits it.
     * @param array<string,mixed> $fields column names of pr_requests
     * @param list<array<string,mixed>> $items column names of pr_items
     */
    public static function assertComplete(array $fields, array $items, int $fileCount): void
    {
        $required = ['title', 'expense_type'];
        if ($fields['expense_type'] === 'other') {
            $required[] = 'expense_type_other';
        }
        if ($fields['pay_method'] === 'transfer') {
            array_push($required, 'bank_name', 'account_name', 'account_number');
        }
        foreach ($required as $column) {
            if (($fields[$column] ?? null) === null || $fields[$column] === '') {
                throw new PaymentRequestIncomplete("{$column} is required.");
            }
        }
        if ($items === []) {
            throw new PaymentRequestIncomplete('At least one item is required.');
        }
        foreach ($items as $item) {
            if (($item['description'] ?? null) === null || (float) $item['amount'] <= 0) {
                throw new PaymentRequestIncomplete('Every item needs a description and an amount.');
            }
        }
        if ($fileCount < 1) {
            throw new PaymentRequestIncomplete('At least one attachment is required.');
        }
    }

    /**
     * @param mixed $body
     * @return array{id:int, action:string, note:?string, accountantId:?int, paidAmount:?string, whtRate:int, pvNo:?string, signature:?array{name:string, mime:string, bytes:string}}
     */
    public static function action($body): array
    {
        $body = self::object($body);
        $action = $body['action'] ?? null;
        if (!in_array($action, self::ACTIONS, true)) {
            throw new InvalidArgumentException('Invalid action.');
        }
        $paid = $action === 'complete' ? self::hundredths($body['paidAmount'] ?? null, 'paidAmount', 9) : null;
        if ($paid === 0) {
            throw new InvalidArgumentException('paidAmount is required to complete a request.');
        }
        $pvNo = $action === 'complete' ? self::text($body['pvNo'] ?? null, 'pvNo', 50) : null;
        if ($action === 'complete' && $pvNo === null) {
            throw new InvalidArgumentException('pvNo is required to complete a request.');
        }
        return [
            'id' => self::id($body['id'] ?? null),
            'action' => $action,
            'note' => self::text($body['note'] ?? null, 'note', 1000),
            'accountantId' => in_array($action, ['approve', 'assign'], true) ? self::id($body['accountantId'] ?? null, 'accountantId') : null,
            'paidAmount' => $paid === null ? null : self::decimal($paid),
            // hundredths of a percent: "1.5" -> 150
            'whtRate' => $action === 'complete' ? self::hundredths($body['whtRate'] ?? null, 'whtRate', 2) : 0,
            'pvNo' => $pvNo,
            'signature' => in_array($action, ['submit', 'review', 'approve'], true) && isset($body['signature']) ? self::signature($body['signature'], $body['signatureName'] ?? null) : null,
        ];
    }

    /**
     * Same checks as the stored signatures of docs/user-signature-api.md.
     * @param mixed $value data URI of a PNG or JPEG
     * @param mixed $name typed under the signature
     * @return array{name:string, mime:string, bytes:string}
     */
    private static function signature($value, $name): array
    {
        try {
            $parsed = UserSignatureRequest::parse((string) json_encode(['signature_name' => $name, 'signature_image' => $value]));
        } catch (UserSignatureRequestException $exception) {
            throw new InvalidArgumentException('Invalid signature.');
        }
        return ['name' => $parsed['signature_name'], 'mime' => $parsed['mime_type'], 'bytes' => $parsed['signature_image']];
    }

    /** @param int $rate hundredths of a percent. @return string the tax to withhold, half satang up */
    public static function withheld(string $total, int $rate): string
    {
        return self::decimal(intdiv((int) round((float) $total * 100) * $rate + 5000, 10000));
    }

    /** $a - $b, both decimal strings; $a must not be the smaller one */
    public static function subtract(string $a, string $b): string
    {
        return self::decimal((int) round((float) $a * 100) - (int) round((float) $b * 100));
    }

    /** @param mixed $value */
    public static function id($value, string $field = 'id'): int
    {
        if (is_string($value) && preg_match('/\A[0-9]{1,10}\z/', $value) === 1) {
            $value = (int) $value;
        }
        if (!is_int($value) || $value < 1 || $value > 4294967295) {
            throw new InvalidArgumentException("Invalid {$field}.");
        }
        return $value;
    }

    /** "123-4-56789-0" -> digits only. @param mixed $value */
    public static function accountNumber($value): ?string
    {
        $raw = self::text($value, 'accountNumber', 40);
        $number = $raw === null ? null : preg_replace('/[\s-]+/', '', $raw);
        if ($number !== null && preg_match('/\A[0-9]{6,20}\z/', $number) !== 1) {
            throw new InvalidArgumentException('Invalid accountNumber.');
        }
        return $number;
    }

    /** Bank branch, digits only, leading zeros kept; blank = not known. @param mixed $value */
    public static function branchCode($value): ?string
    {
        $code = self::text($value, 'branchCode', 10);
        if ($code !== null && preg_match('/\A[0-9]{1,10}\z/', $code) !== 1) {
            throw new InvalidArgumentException('Invalid branchCode.');
        }
        return $code;
    }

    /** @param mixed $value "2026-12-31"; blank = not set yet */
    private static function date($value, string $field): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_string($value) || preg_match('/\A(20[0-9]{2})-([0-9]{2})-([0-9]{2})\z/', $value, $m) !== 1
            || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            throw new InvalidArgumentException("Invalid {$field}.");
        }
        return $value;
    }

    /**
     * The name shown in the UI and the download header: no path, no control characters.
     * @param mixed $value
     */
    public static function fileName($value): string
    {
        $name = is_string($value) && mb_check_encoding($value, 'UTF-8') ? $value : '';
        $name = (string) preg_replace('/\A.*[\/\\\\]/us', '', $name);
        $name = trim((string) preg_replace('/[\p{Cc}\p{Cf}"]+/u', ' ', $name));
        return $name === '' ? 'attachment' : mb_substr($name, -255);
    }

    /** @param mixed $value */
    private static function object($value): array
    {
        if (!is_array($value) || ($value !== [] && self::isList($value))) {
            throw new InvalidArgumentException('Invalid request body.');
        }
        return $value;
    }

    /** @param mixed $value */
    private static function isList($value): bool
    {
        return is_array($value) && ($value === [] || array_keys($value) === range(0, count($value) - 1));
    }

    /**
     * "1,250.50" typed by the user arrives as "1250.50"; blank counts as 0 so a draft can be saved.
     * @param mixed $value
     */
    private static function hundredths($value, string $field, int $digits): int
    {
        if ($value === null || $value === '') {
            return 0;
        }
        if (!is_string($value) || preg_match('/\A([0-9]{1,' . $digits . '})(?:\.([0-9]{1,2}))?\z/', $value, $m) !== 1) {
            throw new InvalidArgumentException("Invalid {$field}.");
        }
        return (int) $m[1] * 100 + (int) str_pad($m[2] ?? '', 2, '0');
    }

    private static function decimal(int $hundredths): string
    {
        return intdiv($hundredths, 100) . '.' . str_pad((string) ($hundredths % 100), 2, '0', STR_PAD_LEFT);
    }

    /** @param mixed $value */
    public static function text($value, string $field, int $max): ?string
    {
        if ($value === null) {
            return null;
        }
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value) === 1) {
            throw new InvalidArgumentException("Invalid {$field}.");
        }
        $value = trim($value);
        if (mb_strlen($value) > $max) {
            throw new InvalidArgumentException("{$field} is too long.");
        }
        return $value === '' ? null : $value;
    }
}

/** The form is valid but not ready to be sent. */
final class PaymentRequestIncomplete extends RuntimeException {}
