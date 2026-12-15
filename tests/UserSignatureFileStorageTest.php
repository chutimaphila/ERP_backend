<?php

declare(strict_types=1);

require_once __DIR__ . '/../objects/UserSignatureFileStorage.php';
require_once __DIR__ . '/../config/signature_storage.php';
$root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'signature-storage-test-' . bin2hex(random_bytes(8));
mkdir($root, 0700);
try {
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/p8sAAAAASUVORK5CYII=', true);
    $storage = new UserSignatureFileStorage($root);
    $name = $storage->write($png, 'image/png');
    if (preg_match('/\A[a-f0-9]{32}\.png\z/', $name) !== 1 || $storage->read($name, strlen($png), 'image/png') !== $png) throw new RuntimeException('PNG storage round-trip failed.');
    if (($storage->inspect($name, strlen($png), 'image/png')['status'] ?? null) !== 'valid') throw new RuntimeException('Valid file inspection failed.');
    if (($storage->inspect($name, strlen($png) + 1, 'image/png')['status'] ?? null) !== 'size_mismatch') throw new RuntimeException('File-size mismatch classification failed.');
    if (($storage->inspect($name, strlen($png), 'image/jpeg')['status'] ?? null) !== 'mime_mismatch') throw new RuntimeException('MIME mismatch classification failed.');
    if (($storage->inspect('../escape.png', strlen($png), 'image/png')['status'] ?? null) !== 'invalid_metadata') throw new RuntimeException('Unsafe filename classification failed.');
    $path = $root . DIRECTORY_SEPARATOR . $name;
    if (file_put_contents($path, str_repeat('x', strlen($png)), LOCK_EX) !== strlen($png) || ($storage->inspect($name, strlen($png), 'image/png')['status'] ?? null) !== 'corrupted_image') throw new RuntimeException('Corrupted image classification failed.');
    if (file_put_contents($path, $png, LOCK_EX) !== strlen($png)) throw new RuntimeException('Could not restore PNG fixture.');
    if ($storage->delete($name) !== true || $storage->delete($name) !== true) throw new RuntimeException('Idempotent file deletion failed.');
    if (($storage->inspect($name, strlen($png), 'image/png')['status'] ?? null) !== 'missing') throw new RuntimeException('Missing file classification failed.');
    try { $storage->read('../escape.png', strlen($png), 'image/png'); throw new RuntimeException('Traversal filename was accepted.'); } catch (RuntimeException $e) { if ($e->getMessage() === 'Traversal filename was accepted.') throw $e; }
    if (SignatureStorageConfig::mode([]) !== 'blob' || SignatureStorageConfig::mode(['SIGNATURE_STORAGE_MODE'=>'blob']) !== 'blob') throw new RuntimeException('BLOB mode default failed.');
    if (SignatureStorageConfig::mode(['SIGNATURE_STORAGE_MODE'=>'file_only']) !== 'file_only' || SignatureStorageConfig::fileOnlyEnabled([]) || !SignatureStorageConfig::fileOnlyEnabled(['SIGNATURE_STORAGE_FILE_ONLY_ENABLED'=>'true'])) throw new RuntimeException('Guarded file-only configuration failed.');
    try { SignatureStorageConfig::mode(['SIGNATURE_STORAGE_MODE'=>'file']); throw new RuntimeException('Unsupported mode was accepted.'); } catch (RuntimeException $e) { if ($e->getMessage() === 'Unsupported mode was accepted.') throw $e; }
    try { SignatureStorageConfig::path(['SIGNATURE_STORAGE_PATH'=>'relative']); throw new RuntimeException('Relative path was accepted.'); } catch (RuntimeException $e) { if ($e->getMessage() === 'Relative path was accepted.') throw $e; }
} finally {
    foreach (scandir($root) ?: [] as $entry) if ($entry !== '.' && $entry !== '..') @unlink($root . DIRECTORY_SEPARATOR . $entry);
    @rmdir($root);
}
echo "User signature file storage tests passed.\n";
