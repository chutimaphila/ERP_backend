<?php

declare(strict_types=1);

require_once __DIR__ . '/../objects/UserSignatureRequest.php';
require_once __DIR__ . '/../objects/UserSignatureRepository.php';

function signatureAssert(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); }
function signaturePayload(string $mime, string $bytes, string $name = 'ลายเซ็น ผู้ใช้'): string
{
    return json_encode(['signature_name' => $name, 'signature_image' => 'data:' . $mime . ';base64,' . base64_encode($bytes)], JSON_THROW_ON_ERROR);
}
function signatureReject(int $status, string $code, string $body): void
{
    try { UserSignatureRequest::parse($body); } catch (UserSignatureRequestException $e) {
        signatureAssert($e->httpStatus === $status && $e->errorCode === $code, 'Unexpected request validation response.');
        return;
    }
    throw new RuntimeException('Invalid signature request was accepted.');
}

$canvas = imagecreatetruecolor(32, 24);
$white = imagecolorallocate($canvas, 255, 255, 255);
imagefill($canvas, 0, 0, $white);
ob_start(); imagepng($canvas); $png = (string) ob_get_clean(); imagedestroy($canvas);
$valid = UserSignatureRequest::parse(signaturePayload('image/png', $png));
signatureAssert($valid['signature_name'] === 'ลายเซ็น ผู้ใช้' && $valid['signature_image'] === $png && $valid['mime_type'] === 'image/png', 'Valid Thai signature payload was changed.');
signatureReject(422, 'INVALID_SIGNATURE_NAME', signaturePayload('image/png', $png, "bad\nname"));
signatureReject(422, 'INVALID_SIGNATURE_NAME', signaturePayload('image/png', $png, '   '));
signatureReject(415, 'UNSUPPORTED_IMAGE_TYPE', json_encode(['signature_name' => 'X', 'signature_image' => 'data:image/svg+xml;base64,PHN2Zz4=']));
signatureReject(422, 'INVALID_SIGNATURE_IMAGE', json_encode(['signature_name' => 'X', 'signature_image' => 'data:image/png;base64,' . base64_encode('not image')]));
signatureReject(422, 'INVALID_SIGNATURE_IMAGE', json_encode(['signature_name' => 'X', 'signature_image' => 'data:image/png;base64,' . base64_encode($png . '<?php echo 1; ?>')]));
signatureReject(413, 'IMAGE_TOO_LARGE', signaturePayload('image/png', str_repeat('x', UserSignatureRequest::MAX_IMAGE_BYTES + 1)));
signatureReject(422, 'INVALID_SIGNATURE_IMAGE', json_encode(['signature_name' => 'X', 'signature_image' => 'data:image/jpeg;base64,' . base64_encode($png)]));
signatureReject(422, 'INVALID_SIGNATURE_IMAGE', json_encode(['signature_name' => 'X', 'signature_image' => 'data:image/png;base64,%%%']));
signatureReject(400, 'INVALID_REQUEST', '{');
signatureReject(400, 'INVALID_REQUEST', json_encode(['signature_name' => 'X', 'signature_image' => 'data:image/png;base64,' . base64_encode($png), 'm365_oid' => 'spoofed']));
signatureReject(413, 'REQUEST_TOO_LARGE', str_repeat('x', UserSignatureRequest::MAX_BODY_BYTES + 1));

final class SignatureFixtureStatement extends PDOStatement
{
    public array $bindings = [];
    public function __construct(private SignatureFixturePdo $db, public string $sql) {}
    public function bindValue(string|int $param, mixed $value, int $type = PDO::PARAM_STR): bool { $this->bindings[$param] = [$value, $type]; return true; }
    public function execute(?array $params = null): bool { $this->db->executions[] = ['sql' => $this->sql, 'bindings' => $this->bindings]; return true; }
    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed { return $this->db->row; }
}
final class SignatureFixturePdo extends PDO
{
    public array $executions = [];
    public function __construct(public mixed $row = false) {}
    public function prepare(string $query, array $options = []): PDOStatement|false { return new SignatureFixtureStatement($this, $query); }
}
$db = new SignatureFixturePdo(['signature_name' => 'Old', 'signature_image' => $png, 'mime_type' => 'image/png']);
$repository = new UserSignatureRepository($db);
signatureAssert($repository->findByObjectId('aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee')['signature_name'] === 'Old', 'Signature lookup failed.');
signatureAssert(str_contains($db->executions[0]['sql'], 'WHERE m365_oid = :oid') && $db->executions[0]['bindings'][':oid'][0] === 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee', 'Signature lookup did not bind only the verified OID ownership key.');
$repository->upsert('new@example.test', 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee', 'New', $png, 'image/png');
$repository->deleteByObjectId('aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee');
signatureAssert(str_contains($db->executions[1]['sql'], 'ON DUPLICATE KEY UPDATE') && str_contains($db->executions[1]['sql'], 'UDATE = CURRENT_TIMESTAMP'), 'Signature write is not an atomic upsert.');
signatureAssert(!str_contains($db->executions[1]['sql'], 'CDATE ='), 'Signature update does not preserve CDATE.');
signatureAssert($db->executions[1]['bindings'][':email'][0] === 'new@example.test', 'Changed verified email was not saved with the same OID.');
signatureAssert(str_contains($db->executions[2]['sql'], 'WHERE m365_oid = :oid') && !str_contains($db->executions[2]['sql'], 'users'), 'Delete is not ownership-scoped.');

echo "User signature request/repository tests passed.\n";
