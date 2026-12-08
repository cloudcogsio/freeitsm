<?php
/**
 * Backups of the stores System -> Storage keeps in S3 (#284, includes/storage/stores.php).
 * Fork-only (cloudcogs): the stores layer is not upstream.
 *
 * A store kept on its server folder is walked like any other upload folder (runner.php). A store
 * kept in S3, or moving between the two, is not: its folder holds an old copy or nothing. Such a
 * store is listed through the store (streamed) and each file read through storeHolder(). Its
 * manifest entries are named exactly as when the store is on its folder - 'dir:<default folder>'
 * (FILE_STORES) and the store's key as the path - so a set restores whichever way the store is
 * kept when it is restored.
 *
 * Unchanged objects are not downloaded again: storage_object_hashes remembers each object's
 * SHA-256 by size and modified time, and an object whose checksum is known and already pooled
 * is referenced without being read.
 */

require_once __DIR__ . '/../storage/stores.php';
require_once __DIR__ . '/../storage/store_migration.php';

/** This install's settings for the stores and the one S3 connection: a rollback puts them back. */
const BACKUP_STORE_KEEP_SETTINGS = [
    'storage_s3_endpoint', 'storage_s3_region', 'storage_s3_bucket', 'storage_s3_access_key_id',
    'storage_s3_secret', 'storage_s3_prefix', 'storage_s3_path_style', 'storage_s3_sse',
    'storage_tickets_location', 'storage_tickets_previous', 'storage_tickets_cleanup', 'storage_tickets_cleanup_held',
    'storage_changes_location', 'storage_changes_previous', 'storage_changes_cleanup', 'storage_changes_cleanup_held',
    'storage_documents_location', 'storage_documents_previous', 'storage_documents_cleanup', 'storage_documents_cleanup_held',
    'storage_recordings_location', 'storage_recordings_previous', 'storage_recordings_cleanup', 'storage_recordings_cleanup_held',
    'storage_warroom_location', 'storage_warroom_previous', 'storage_warroom_cleanup', 'storage_warroom_cleanup_held',
];

/** A store's name in a manifest: 'dir:' and its default folder, as when it is kept on the server. */
function backupStoreManifestName(string $store): string
{
    storeCheckId($store);
    return 'dir:' . FILE_STORES[STORAGE_STORES[$store]]['folder'];
}

/** The store a manifest entry belongs to (its key is the entry's path), or null for any other file. */
function backupStoreOfEntry(string $manifestStore, string $path): ?string
{
    foreach (array_keys(STORAGE_STORES) as $s) {
        if (backupStoreManifestName($s) === $manifestStore) return storeKeyIsValid($path) ? $s : null;
    }
    return null;
}

/**
 * The stores a backup of this install reads through the store: kept in S3, or moving.
 *
 * @return array<string, string>  store id => its FILE_STORES id (whose folder the walk skips)
 * @throws StorageUnavailable when a store's settings cannot be read (an S3 store without a connection)
 */
function backupStoresViaStore(PDO $conn): array
{
    $out = [];
    foreach (STORAGE_STORES as $store => $fileStore) {
        if (!storeIsPlainLocal($conn, $store)) $out[$store] = $fileStore;
    }
    return $out;
}

/**
 * Calls $fn(string $key, int $size, int $mtime) for every file in the store, streamed. While the
 * store moves: the new place, then what only the old place still holds (the keys already seen are
 * kept as 64-bit hashes, not strings).
 *
 * @throws StorageUnavailable
 */
function backupEachStoreObject(PDO $conn, string $store, callable $fn): void
{
    $active = storeActive($conn, $store);
    $prev = storePrevious($conn, $store);
    $seen = [];
    $h = fn(string $k): int => unpack('J', hash('sha256', $k, true))[1];
    foreach ($prev !== null ? [$active, $prev] : [$active] as $i => $d) {
        if (!$d instanceof StorageLister) throw new StorageUnavailable("The $store store cannot be listed.");
        $d->eachObject('', function (string $k, int $size, int $mtime) use ($fn, $i, $prev, &$seen, $h) {
            if (!storeListedKeyIsFile($k)) return;
            if ($prev !== null) {
                if ($i === 0) $seen[$h($k)] = true;
                elseif (isset($seen[$h($k)])) return;   // already listed in the new place
            }
            $fn($k, $size, $mtime);
        });
    }
}

/**
 * Writes the backup's inventory lines for a store read through the store (see poolFile()):
 * {store: 'dir:<default folder>', path: key, via: store id, listed_size, mtime}. BackupRunner::SKIP_DIRS
 * are left out, as on the server folder.
 *
 * @param resource $inv
 */
function backupInventoryStore(PDO $conn, string $store, $inv): void
{
    $name = backupStoreManifestName($store);
    $rel = substr($name, 4);
    try {
        backupEachStoreObject($conn, $store, function (string $k, int $size, int $mtime) use ($inv, $store, $name, $rel) {
            foreach (BackupRunner::SKIP_DIRS as $d) if (str_starts_with("$rel/$k", $d . '/')) return;
            fwrite($inv, json_encode(['store' => $name, 'path' => $k, 'via' => $store, 'listed_size' => $size, 'mtime' => $mtime], JSON_UNESCAPED_SLASHES) . "\n");
        });
    } catch (StorageUnavailable $e) {
        throw new RuntimeException(backupT('err_store_unreadable', ['store' => $store, 'error' => $e->getMessage()]));
    }
}

/** The SHA-256 recorded for this object at this size and modified time, or null. */
function backupStoreKnownHash(PDO $conn, string $store, string $key, int $size, int $mtime): ?string
{
    try {
        $s = $conn->prepare('SELECT sha256 FROM storage_object_hashes WHERE store = ? AND object_key = ? AND size_bytes = ? AND mtime = ?');
        $s->execute([$store, $key, $size, $mtime]);
        $sha = $s->fetchColumn();
        return is_string($sha) && preg_match('/^[0-9a-f]{64}$/', $sha) ? $sha : null;
    } catch (PDOException $e) {
        return null;   // before Database Verification: the object is read
    }
}

/** Records an object's SHA-256 at its size and modified time (a cache: losing it costs one read). */
function backupStoreRememberHash(PDO $conn, string $store, string $key, int $size, int $mtime, string $sha): void
{
    try {
        $conn->prepare('INSERT INTO storage_object_hashes (store, object_key, size_bytes, mtime, sha256, updated_datetime)
                        VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP())
                        ON DUPLICATE KEY UPDATE size_bytes = VALUES(size_bytes), mtime = VALUES(mtime), sha256 = VALUES(sha256),
                                                updated_datetime = VALUES(updated_datetime)')
             ->execute([$store, $key, $size, $mtime, $sha]);
    } catch (PDOException $e) {
        // the next backup reads it again
    }
}

/**
 * Where a restore writes a store back by the RESTORED settings (a new server, the command-line
 * restore): the store in S3 (its secret read with the restored key), or null for its folder.
 */
function backupRestoredStoreDriver(PDO $db, string $store, string $keyHex): ?StorageDriver
{
    $get = function (string $k) use ($db): string {
        try {
            $s = $db->prepare('SELECT setting_value FROM system_settings WHERE setting_key = ?');
            $s->execute([$k]);
            $v = $s->fetchColumn();
            return $v === false || $v === null ? '' : (string)$v;
        } catch (PDOException $e) {
            return '';
        }
    };
    if ($get("storage_{$store}_location") !== 's3') return null;
    $p = $get('storage_s3_bucket') !== '' ? 'storage_s3_' : 'files_s3_';   // as storageS3Connection()
    if ($get($p . 'bucket') === '') return null;
    return storeMakeDriver([
        'driver' => 's3', 'endpoint' => $get($p . 'endpoint'), 'region' => $get($p . 'region') ?: 'us-east-1',
        'bucket' => $get($p . 'bucket'), 'access_key_id' => $get($p . 'access_key_id'),
        'secret' => backupDecryptWithKey($get($p . 'secret'), $keyHex),
        'prefix' => $get($p . 'prefix'), 'path_style' => $get($p . 'path_style') === '1',
        'sse' => $p === 'storage_s3_' && $get('storage_s3_sse') === 'AES256' ? 'AES256' : '',
    ], $store);
}

/**
 * Where each store is kept NOW on this install, for a rollback: the store's driver when it is in
 * S3, null for its folder. Call only when no store is moving (storesMoving()).
 *
 * @return array<string, ?StorageDriver>
 */
function backupCurrentStoreDrivers(PDO $conn): array
{
    storeReset();
    $out = [];
    foreach (array_keys(STORAGE_STORES) as $s) $out[$s] = storeIsPlainLocal($conn, $s) ? null : storeActive($conn, $s);
    return $out;
}
