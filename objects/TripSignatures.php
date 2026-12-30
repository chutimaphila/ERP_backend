<?php

declare(strict_types=1);

require_once __DIR__ . '/TripExtraDrivers.php';
require_once __DIR__ . '/UserSignatureRequest.php';

/** OP has no saved signature (or the page sent none): the page asks them to save one on their profile first. */
final class TripSignatureMissing extends InvalidArgumentException
{
}

/**
 * Signatures, 2026-12-30 (DRV-01/02/03):
 * - OP confirming a round for the driver signs with their own saved ERP signature (/api/user/signature, the same one
 *   the payment requests use). The page sends it with the request; it is checked like a saved signature and passed to
 *   KPN DRIVER, which keeps a copy with the round (a later profile change doesn't touch old rounds).
 * - The driver's signature of a billing cycle, the extra-vehicle driver's end-of-day signature and OP's are kept by
 *   KPN DRIVER; the page opens each picture from there through a 5-minute link, never through this Backend.
 */
final class TripSignatures
{
    /** body fields of a signed request (confirm / confirm-many) */
    public const FIELDS = ['signature', 'signatureName'];

    private static ?string $kpnBaseUrl = null;

    /** For tests: KPN DRIVER's partner API base (else read from the .env). */
    public static function useBaseUrl(?string $url): void
    {
        self::$kpnBaseUrl = $url;
    }

    /**
     * The signature of a confirm request → base64 data URL for KPN DRIVER.
     *
     * @param array<mixed> $body decoded JSON
     * @throws TripSignatureMissing no signature sent
     * @throws InvalidArgumentException a picture or name that is not a valid saved signature
     */
    public static function request(array $body): string
    {
        $image = $body['signature'] ?? null;
        if ($image === null || $image === '') {
            throw new TripSignatureMissing('A signature is required.');
        }
        try {
            $parsed = UserSignatureRequest::parse((string) json_encode([
                'signature_name' => $body['signatureName'] ?? null,
                'signature_image' => $image,
            ]));
        } catch (UserSignatureRequestException $exception) {
            throw new InvalidArgumentException('Invalid signature.');
        }

        return 'data:' . $parsed['mime_type'] . ';base64,' . base64_encode($parsed['signature_image']);
    }

    /** The body without the signature fields (for the parsers that allow only their own keys). @param mixed $body @return mixed */
    public static function without($body)
    {
        return is_array($body) ? array_diff_key($body, array_flip(self::FIELDS)) : $body;
    }

    /**
     * KPN DRIVER's signature → { name, at, url } for the page · null = none, or a link that is not KPN DRIVER's own.
     *
     * @param mixed $value
     * @return array{name: string|null, at: string|null, url: string}|null
     */
    public static function shown($value): ?array
    {
        if (!is_array($value) || !is_string($value['url'] ?? null)) {
            return null;
        }
        $base = self::$kpnBaseUrl;
        if ($base === null) {
            try {
                $base = class_exists('KpnDriverConfig') ? KpnDriverConfig::getBaseUrl() : '';
            } catch (Throwable $compatException) {
                $base = '';
            }
        }
        $file = TripExtraDrivers::opened(['url' => $value['url'], 'name' => 'signature', 'mime' => 'image/png'], $base);
        if ($file === null) {
            return null;
        }
        $name = $value['name'] ?? null;
        $at = $value['at'] ?? null;

        return [
            'name' => is_string($name) && $name !== '' ? $name : null,
            'at' => is_string($at) && $at !== '' ? $at : null,
            'url' => $file['url'],
        ];
    }
}
