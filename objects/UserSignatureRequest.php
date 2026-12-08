<?php

declare(strict_types=1);

require_once __DIR__ . '/PhpCompatibility.php';

final class UserSignatureRequestException extends RuntimeException
{
    private int $httpStatus;
    private string $errorCode;

    public function __construct(int $httpStatus, string $errorCode)
    {
        $this->httpStatus = $httpStatus;
        $this->errorCode = $errorCode;
        parent::__construct($errorCode);
    }

    public function __get(string $name)
    {
        if ($name === 'httpStatus' || $name === 'errorCode') {
            return $this->{$name};
        }

        throw new LogicException('Unknown signature request error property.');
    }

    public function __set(string $name, $value): void
    {
        throw new LogicException('Signature request error properties are immutable.');
    }
}

/** Bounded and content-validated signature payload parser. */
final class UserSignatureRequest
{
    public const MAX_IMAGE_BYTES = 1048576;
    public const MAX_BODY_BYTES = 1450000;
    public const MAX_IMAGE_PIXELS = 8000000;

    public static function parse(string $body): array
    {
        if (strlen($body) > self::MAX_BODY_BYTES) {
            throw new UserSignatureRequestException(413, 'REQUEST_TOO_LARGE');
        }
        try {
            $payload = json_decode($body, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException $compatException) {
            throw new UserSignatureRequestException(400, 'INVALID_REQUEST');
        }
        if (!is_array($payload) || PhpCompatibility::isList($payload) ||
            array_diff(array_keys($payload), ['signature_name', 'signature_image']) !== [] ||
            !array_key_exists('signature_name', $payload) || !array_key_exists('signature_image', $payload)) {
            throw new UserSignatureRequestException(400, 'INVALID_REQUEST');
        }

        $name = $payload['signature_name'];
        if (!is_string($name) || !mb_check_encoding($name, 'UTF-8')) {
            throw new UserSignatureRequestException(422, 'INVALID_SIGNATURE_NAME');
        }
        $name = trim($name);
        if ($name === '' || mb_strlen($name, 'UTF-8') > 300 || preg_match('/\p{Cc}/u', $name) === 1) {
            throw new UserSignatureRequestException(422, 'INVALID_SIGNATURE_NAME');
        }

        $dataUri = $payload['signature_image'];
        if (!is_string($dataUri) || preg_match('/\Adata:image\/(png|jpeg);base64,(.*)\z/Ds', $dataUri, $matches) !== 1) {
            throw new UserSignatureRequestException(415, 'UNSUPPORTED_IMAGE_TYPE');
        }
        $declaredMime = $matches[1] === 'png' ? 'image/png' : 'image/jpeg';
        $encoded = $matches[2];
        if ($encoded === '' || strlen($encoded) > (int) ceil(self::MAX_IMAGE_BYTES * 4 / 3) + 4) {
            throw new UserSignatureRequestException(413, 'IMAGE_TOO_LARGE');
        }
        $image = base64_decode($encoded, true);
        if (!is_string($image) || $image === '') {
            throw new UserSignatureRequestException(422, 'INVALID_SIGNATURE_IMAGE');
        }
        if (strlen($image) > self::MAX_IMAGE_BYTES) {
            throw new UserSignatureRequestException(413, 'IMAGE_TOO_LARGE');
        }

        $info = @getimagesizefromstring($image);
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $actualMime = $finfo->buffer($image);
        if (!is_array($info) || !is_int($info[0] ?? null) || !is_int($info[1] ?? null) ||
            $info[0] < 1 || $info[1] < 1 || $info[0] * $info[1] > self::MAX_IMAGE_PIXELS ||
            !in_array($actualMime, ['image/png', 'image/jpeg'], true) || $actualMime !== $declaredMime ||
            ($info['mime'] ?? null) !== $actualMime || !self::hasExactEndMarker($image, $actualMime)) {
            throw new UserSignatureRequestException(422, 'INVALID_SIGNATURE_IMAGE');
        }
        if (!function_exists('imagecreatefromstring')) {
            throw new RuntimeException('Image decoder is unavailable.');
        }
        $decoded = @imagecreatefromstring($image);
        if ($decoded === false) {
            throw new UserSignatureRequestException(422, 'INVALID_SIGNATURE_IMAGE');
        }
        imagedestroy($decoded);

        return ['signature_name' => $name, 'signature_image' => $image, 'mime_type' => $actualMime];
    }

    private static function hasExactEndMarker(string $image, string $mimeType): bool
    {
        if ($mimeType === 'image/png') {
            return strlen($image) >= 12 && substr($image, -12) === "\x00\x00\x00\x00IEND\xaeB`\x82";
        }
        return strlen($image) >= 4 && substr($image, -2) === "\xFF\xD9";
    }
}
