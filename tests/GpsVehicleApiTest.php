<?php

declare(strict_types=1);

require_once __DIR__ . '/../objects/GpsVehicleApi.php';

function assertGps(bool $passed, string $message): void
{
    if (!$passed) throw new RuntimeException('GPS vehicle API assertion failed: ' . $message);
}

$key = str_repeat('ab', 32);
$env = ['GPS_ADMIN_API_ENABLED' => 'true', 'GPS_ADMIN_API_KEY' => $key];
$calls = [];
$factory = static function (bool $write) use (&$calls) {
    // Synthetic stand-in for the repository: records calls, touches no database.
    return new class($write, $calls) {
        private $write; private $calls;
        public function __construct($write, &$calls) { $this->write = $write; $this->calls = &$calls; }
        public function page($page, $perPage) { $this->calls[] = ['page', $page, $perPage, $this->write]; return ['items' => [], 'total' => 0]; }
        public function find($id) { $this->calls[] = ['find', $id, $this->write]; return $id === 7 ? ['ID' => 7] : null; }
        public function update($id, $fields, $now) { $this->calls[] = ['update', $id, $fields, $this->write]; return $id === 7 ? ['ID' => 7] : null; }
    };
};
$get = ['REQUEST_METHOD' => 'GET', 'HTTP_X_API_KEY' => $key];
$patch = ['REQUEST_METHOD' => 'PATCH', 'HTTP_X_API_KEY' => $key, 'CONTENT_TYPE' => 'application/json'];
$run = static function (string $op, array $server, array $query = [], string $body = '', ?array $e = null) use ($env, $factory) {
    return GpsVehicleApi::handle($op, $server, $query, $body, $e ?? $env, $factory);
};

// Auth fails closed.
assertGps($run('list', $get, [], '', ['GPS_ADMIN_API_ENABLED' => 'false', 'GPS_ADMIN_API_KEY' => $key])[0] === 503, 'disabled');
assertGps($run('list', $get, [], '', ['GPS_ADMIN_API_ENABLED' => 'true', 'GPS_ADMIN_API_KEY' => 'short'])[0] === 503, 'weak key');
assertGps($run('list', ['REQUEST_METHOD' => 'GET'])[0] === 401, 'missing key');
assertGps($run('list', ['REQUEST_METHOD' => 'GET', 'HTTP_X_API_KEY' => str_repeat('cd', 32)])[0] === 401, 'wrong key');
assertGps($calls === [], 'no repository call before auth');

// Reads.
$list = $run('list', $get, ['page' => '2', 'per_page' => '50']);
assertGps($list[0] === 200 && $list[1]['data']['page'] === 2 && $calls[0] === ['page', 2, 50, false], 'list uses read connection');
assertGps($run('list', $get, ['per_page' => '501'])[0] === 400, 'per_page cap');
assertGps($run('list', $get, ['page' => '0'])[0] === 400, 'page zero');
assertGps($run('vehicle', $get, ['id' => '7'])[0] === 200, 'find');
assertGps($run('vehicle', $get, ['id' => '8'])[0] === 404, 'missing vehicle');
assertGps($run('vehicle', $get, ['id' => 'x'])[0] === 400, 'bad id');
assertGps($run('list', $patch)[0] === 405, 'list is read-only');

// Update validation.
$update = static function (array $body) use ($run, $patch) {
    return $run('vehicle', $patch, [], json_encode($body, JSON_UNESCAPED_UNICODE));
};
$calls = [];
$ok = $update(['ID' => 7, 'VH_CODE' => ' 635 ', 'VH_REGIS_PLATE' => 'นค-635', 'VH_REGIS_PROVINCE' => '', 'DRIVER_NAME' => '', 'TEL' => '092-4704804']);
assertGps($ok[0] === 200, 'valid update');
assertGps($calls[0] === ['update', 7, ['VH_CODE' => '635', 'VH_REGIS_PLATE' => 'นค-635', 'VH_REGIS_PROVINCE' => '', 'DRIVER_NAME' => null, 'TEL' => '092-4704804'], true],
    'trimmed, blanks normalized, write connection');
assertGps($update(['ID' => 7, 'DRIVER_CODE' => '000001'])[0] === 422, 'DRIVER_CODE locked');
assertGps($update(['ID' => 7, 'OWNER_TEL' => '1'])[0] === 422, 'unknown field');
assertGps($update(['ID' => 7, 'VH_REGIS_PLATE' => ' '])[0] === 422, 'plate required');
assertGps($update(['ID' => 7, 'TEL' => '012345678901'])[0] === 422, 'TEL length');
assertGps($update(['ID' => 7, 'VH_CODE' => 635])[0] === 422, 'non-string');
assertGps($update(['ID' => 7, 'DRIVER_NAME' => "a\nb"])[0] === 422, 'control char');
assertGps($update(['ID' => '7', 'VH_CODE' => 'A'])[0] === 422, 'string ID');
assertGps($update(['ID' => 7])[0] === 422, 'nothing to update');
assertGps($update(['ID' => 8, 'VH_CODE' => 'A'])[0] === 404, 'update missing vehicle');
assertGps($run('vehicle', $patch, [], '[1]')[0] === 400, 'array body');
assertGps($run('vehicle', ['CONTENT_TYPE' => 'text/plain'] + $patch, [], '{}')[0] === 415, 'content type');
assertGps($run('vehicle', $patch, [], str_repeat(' ', 16385))[0] === 413, 'body cap');
assertGps($run('vehicle', ['REQUEST_METHOD' => 'DELETE'] + $get)[0] === 405, 'method');

echo "GPS vehicle API checks passed.\n";
