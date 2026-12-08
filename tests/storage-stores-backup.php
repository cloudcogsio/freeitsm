<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Backups and the stores of System -> Storage (#284, fork-only: includes/backup/s3_stores.php),
 * against a real S3-compatible server: a store kept in S3 is backed up from the store (an
 * unchanged object is not downloaded again), a store moving is backed up from both places, the
 * command-line restore writes it back where the RESTORED settings say, and a rollback writes it
 * back where it is kept NOW and deletes what the backup does not hold. Memory stays bounded
 * however many objects a store holds.
 *
 * ⚠️ The rollback and the command-line restore REPLACE the test database. Run against a scratch
 * database, as the web server's user:
 *   FREEITSM_TEST_DATABASE=<db> FREEITSM_TEST_S3_ENDPOINT=... FREEITSM_TEST_S3_KEY=... \
 *   FREEITSM_TEST_S3_SECRET=... FREEITSM_TEST_S3_BUCKET=<an existing bucket> php tests/storage-stores-backup.php
 */

$root = dirname(__DIR__);
require_once "$root/config.php";
require_once "$root/includes/functions.php";
require_once "$root/includes/storage/stores.php";
require_once "$root/includes/storage/store_migration.php";
require_once "$root/includes/services/backups.php";
require_once "$root/includes/backup/runner.php";
require_once "$root/includes/backup/restore.php";
require_once "$root/includes/backup/rollback.php";
require_once "$root/includes/backup/restore_cli.php";

// Never email anyone (tests/README).
BackupNotify::$mailer = function (string $to, string $subject, string $html): void {};

$pass = 0; $fail = 0;
function ok(string $label, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; printf("  PASS %-70s\n", $label); }
    else       { $fail++; printf("  FAIL %-70s %s\n", $label, $detail); }
}
function section(string $t): void { echo "\n$t\n" . str_repeat('-', 72) . "\n"; }

/** A store's real driver, counting what is downloaded from it. */
final class ZzBkCounting implements StorageDriver, StorageLister
{
    /** @var array<string, int> store => downloads */
    public static array $reads = [];
    public function __construct(private StorageDriver&StorageLister $d, private string $store) {}
    public function putFile(string $key, string $localPath, bool $move = false): void { $this->d->putFile($key, $localPath, $move); }
    public function readRange(string $key, int $start, int $end, callable $sink): void { self::$reads[$this->store] = (self::$reads[$this->store] ?? 0) + 1; $this->d->readRange($key, $start, $end, $sink); }
    public function readTo(string $key, string $localPath): void { self::$reads[$this->store] = (self::$reads[$this->store] ?? 0) + 1; $this->d->readTo($key, $localPath); }
    public function size(string $key): ?int { return $this->d->size($key); }
    public function delete(string $key): void { $this->d->delete($key); }
    public function listKeys(string $prefix): array { return $this->d->listKeys($prefix); }
    public function listObjects(string $prefix): array { return $this->d->listObjects($prefix); }
    public function eachObject(string $prefix, callable $fn): void { $this->d->eachObject($prefix, $fn); }
    public function label(): string { return $this->d->label(); }
    public static function total(): int { return array_sum(self::$reads); }
}

/** A store of $n objects that exist only in its listing (the memory check). */
final class ZzBkMany implements StorageDriver, StorageLister
{
    public function __construct(private int $from, private int $n) {}
    public function eachObject(string $prefix, callable $fn): void
    {
        for ($i = $this->from; $i < $this->from + $this->n; $i++) $fn(sprintf('%03d/%07d-a-longer-name-like-real-attachments.pdf', $i % 1000, $i), 1000 + $i, 1700000000);
    }
    public function listObjects(string $prefix): array { throw new LogicException('a backup must not hold the whole listing'); }
    public function listKeys(string $prefix): array { throw new LogicException('a backup must not hold the whole listing'); }
    public function putFile(string $key, string $localPath, bool $move = false): void { throw new LogicException('not here'); }
    public function readRange(string $key, int $start, int $end, callable $sink): void { throw new LogicException('not here'); }
    public function readTo(string $key, string $localPath): void { throw new LogicException('not here'); }
    public function size(string $key): ?int { return null; }
    public function delete(string $key): void { throw new LogicException('not here'); }
    public function label(): string { return 'zz-many'; }
}

echo "\nBackups and the stores kept in S3\n" . str_repeat('=', 72) . "\n";
$conn = connectToDatabase();
$dbName = (string)$conn->query('SELECT DATABASE()')->fetchColumn();
if (getenv('FREEITSM_TEST_DATABASE') !== $dbName) {
    echo "\nSKIPPED: set FREEITSM_TEST_DATABASE to a database this may REPLACE (this one is $dbName).\n\n$pass passed, $fail failed\n";
    exit(0);
}
$ep = getenv('FREEITSM_TEST_S3_ENDPOINT') ?: '';
if ($ep === '' || (getenv('FREEITSM_TEST_S3_BUCKET') ?: '') === '') {
    echo "\nSKIPPED: set FREEITSM_TEST_S3_ENDPOINT, _KEY, _SECRET and _BUCKET (an existing bucket).\n\n$pass passed, $fail failed\n";
    exit(0);
}
require_once "$root/includes/self_service_email.php";
if (ssGetSendingMailbox($conn) !== null) {
    echo "\nREFUSED: a mailbox on this database can send email. Use a database without one.\n\n$pass passed, 1 failed\n";
    exit(1);
}

$work = sys_get_temp_dir() . '/zz-sb-' . bin2hex(random_bytes(4));
mkdir($work);
$app = "$work/app";
mkdir($app);
$admin = (int)$conn->query('SELECT id FROM analysts ORDER BY id LIMIT 1')->fetchColumn();
$like = "setting_key LIKE 'backup\\_%' OR setting_key LIKE 'storage\\_%'";
$snap = $conn->query("SELECT setting_key, setting_value FROM system_settings WHERE $like")->fetchAll(PDO::FETCH_KEY_PAIR);
$firstRun = (int)$conn->query('SELECT COALESCE(MAX(id), 0) FROM backup_runs')->fetchColumn();
$epochFile = backupSessionEpochFile();
$epochBefore = is_file($epochFile) ? file_get_contents($epochFile) : null;
$prefix = 'zz-sb-' . bin2hex(random_bytes(4));
$s3cfg = ['driver' => 's3', 'endpoint' => $ep, 'region' => getenv('FREEITSM_TEST_S3_REGION') ?: 'us-east-1',
          'bucket' => getenv('FREEITSM_TEST_S3_BUCKET'), 'access_key_id' => getenv('FREEITSM_TEST_S3_KEY'),
          'secret' => getenv('FREEITSM_TEST_S3_SECRET'), 'prefix' => $prefix, 'path_style' => true];
$rm = function (string $d) use (&$rm) {
    foreach (glob("$d/{,.}*", GLOB_BRACE) ?: [] as $f) {
        if (in_array(basename($f), ['.', '..'], true)) continue;
        is_dir($f) && !is_link($f) ? $rm($f) : @unlink($f);
    }
    @rmdir($d);
};
$s3 = fn(string $store) => storageDriver($s3cfg, $store);   // the bucket itself, not counted
$pass1 = 'stores backup passphrase';

try {
    // Backups to a folder; tickets and recordings in S3; documents on the server folder.
    $conn->exec("DELETE FROM system_settings WHERE $like");
    BackupsService::$kdfOps = SODIUM_CRYPTO_PWHASH_OPSLIMIT_INTERACTIVE;
    BackupsService::$kdfMem = SODIUM_CRYPTO_PWHASH_MEMLIMIT_INTERACTIVE;
    mkdir("$work/target");
    BackupsService::saveTarget($conn, ['type' => 'folder', 'folder' => "$work/target"], $admin);
    BackupsService::setPassphrase($conn, $pass1, $pass1, $admin);
    $target = backupTargetDriver(backupTargetConfig($conn));

    // Each store's server folder is where a backup of an install at $app walks (its default folder).
    foreach (STORAGE_STORES as $s => $fs) StoreCache::$roots[$s] = "$app/" . FILE_STORES[$fs]['folder'];
    StoreCache::$factory = fn(array $cfg, string $store) => ($cfg['driver'] ?? 'local') === 's3'
        ? new ZzBkCounting(storageDriver($cfg, $store), $store) : new LocalDriver((string)$cfg['root']);
    foreach (['endpoint' => $ep, 'bucket' => $s3cfg['bucket'], 'access_key_id' => $s3cfg['access_key_id'],
              'secret' => encryptValue((string)$s3cfg['secret']), 'region' => $s3cfg['region'], 'prefix' => $prefix, 'path_style' => '1'] as $k => $v) {
        storeSaveSetting($conn, "storage_s3_$k", $v);
    }
    storeSaveSetting($conn, 'storage_tickets_location', 's3');
    storeSaveSetting($conn, 'storage_recordings_location', 's3');
    storeReset();
    $put = function (string $store, string $key, string $bytes) use ($conn) {
        $tmp = tempnam(sys_get_temp_dir(), 'zzb');
        file_put_contents($tmp, $bytes);
        storePutFile($conn, $store, $key, $tmp, true);
    };
    $put('tickets', '0/1/kept.pdf', 'ticket kept');
    $put('tickets', '0/1/deleted later.pdf', 'ticket deleted later');
    $put('tickets', '0/1/.dot name.pdf', 'an older attachment kept its sender\'s own name');
    $put('recordings', '2026/11/rec.webm', 'a recording');
    $put('recordings', 'pending/half.webm', 'still being recorded');   // recordings/pending is never backed up
    $put('documents', 'doc-kept.pdf', 'document kept');
    @mkdir("$app/tickets/attachments/0/1", 0777, true);
    file_put_contents("$app/tickets/attachments/0/1/stale.pdf", 'an old copy left in the folder');   // not the store any more
    $runner = fn() => new BackupRunner($conn, $target, $app, fn() => null, ENCRYPTION_KEY_PATH);
    $entries = function (string $set) use ($target, $pass1): array {
        $open = backupOpenSet($target, $set, $pass1);
        $out = [];
        foreach (backupSetFiles($open) as $f) $out[$f['store'] . ':' . $f['path']] = $f;
        backupCloseSet($open);
        return $out;
    };

    section('Backing up stores kept in S3');
    ZzBkCounting::$reads = [];
    $b1 = $runner()->run('manual', $admin);
    ok('the backup succeeds, with no warning', $b1['status'] === 'ok' && $b1['warning'] === null, (string)($b1['error'] ?? $b1['warning']));
    $e1 = $entries((string)$b1['set']);
    ok('the S3 store\'s files are in it, named as on its folder (dir:<default folder>, key)',
       isset($e1['dir:tickets/attachments:0/1/kept.pdf'], $e1['dir:tickets/attachments:0/1/deleted later.pdf'], $e1['dir:tickets/attachments:0/1/.dot name.pdf'], $e1['dir:recordings:2026/11/rec.webm']),
       json_encode(array_keys($e1)));
    ok('a stale copy in the folder of a store kept in S3 is not', !isset($e1['dir:tickets/attachments:0/1/stale.pdf']));
    ok('recordings/pending is left out, as on the folder', !isset($e1['dir:recordings:pending/half.webm']));
    ok('a store on its server folder is backed up as before', isset($e1['dir:uploads/documents:doc-kept.pdf']));
    ok('...and its checksum is the object\'s', ($e1['dir:tickets/attachments:0/1/kept.pdf']['sha256'] ?? '') === hash('sha256', 'ticket kept'));
    ok('each S3 object was downloaded once', ZzBkCounting::total() === 4, json_encode(ZzBkCounting::$reads));
    ok('its checksums are remembered by size and modified time',
       (int)$conn->query("SELECT COUNT(*) FROM storage_object_hashes WHERE store IN ('tickets', 'recordings')")->fetchColumn() === 4);

    ZzBkCounting::$reads = [];
    $b2 = $runner()->run('manual', $admin);
    ok('the next backup downloads nothing from S3 (unchanged objects)', $b2['status'] === 'ok' && ZzBkCounting::total() === 0, json_encode(ZzBkCounting::$reads));
    $e2 = $entries((string)$b2['set']);
    ok('...and still lists every file, with the same checksums', ($e2['dir:tickets/attachments:0/1/kept.pdf']['pool'] ?? '') === ($e1['dir:tickets/attachments:0/1/kept.pdf']['pool'] ?? 'x')
       && count($e2) === count($e1), json_encode(array_keys($e2)));

    sleep(1);   // a new modified time, whatever the store's clock resolution
    $put('tickets', '0/1/kept.pdf', 'ticket kept, then edited');
    ZzBkCounting::$reads = [];
    $b3 = $runner()->run('manual', $admin);
    $e3 = $entries((string)$b3['set']);
    ok('a changed object is downloaded again (and only that one)', $b3['status'] === 'ok' && ZzBkCounting::total() === 1, json_encode(ZzBkCounting::$reads));
    ok('...and the backup holds the new bytes', ($e3['dir:tickets/attachments:0/1/kept.pdf']['sha256'] ?? '') === hash('sha256', 'ticket kept, then edited'));
    $put('tickets', '0/1/kept.pdf', 'ticket kept');   // as in the first backup again

    section('A store that cannot be read');
    storeSaveSetting($conn, 'storage_s3_endpoint', 'http://127.0.0.1:9');   // nothing listens there
    storeReset();
    $bad = $runner()->run('manual', $admin);
    ok('the backup fails, naming the storage problem (not a silent gap)', $bad['status'] === 'failed' && str_contains((string)$bad['error'], 'could not be reached'), (string)$bad['error']);
    storeSaveSetting($conn, 'storage_s3_endpoint', $ep);
    storeReset();

    section('Memory: a store of 200,000 objects, moving');
    // Listed through backupInventoryStore() as a run does: streamed to the inventory file, never held
    // whole. While moving, the keys already seen in the new place are kept as 64-bit hashes.
    StoreCache::$drivers['warroom'] = ['active' => new ZzBkMany(0, 100000), 'previous' => new ZzBkMany(50000, 100000)];
    $inv = fopen("$work/inventory.jsonl", 'w+b');
    gc_collect_cycles();
    $before = memory_get_usage();
    memory_reset_peak_usage();
    backupInventoryStore($conn, 'warroom', $inv);
    $peak = memory_get_peak_usage() - $before;
    rewind($inv);
    $lines = 0;
    $firstLine = null;
    while (($l = fgets($inv)) !== false) { $lines++; $firstLine ??= json_decode($l, true); }
    fclose($inv);
    ok('every object once: the new place, then what only the old one holds', $lines === 150000, (string)$lines);
    ok('an inventory line names the file as on its folder, and how to read it', ($firstLine['store'] ?? '') === 'dir:war-room/attachments' && ($firstLine['via'] ?? '') === 'warroom'
       && isset($firstLine['listed_size'], $firstLine['mtime']), json_encode($firstLine));
    ok('memory stays bounded (under 16 MB for 200,000 listed objects)', $peak < 16 * 1048576, round($peak / 1048576, 1) . ' MB');
    unset(StoreCache::$drivers['warroom']);
    storeReset();

    section('Backing up a store that is moving');
    @mkdir("$app/war-room/attachments", 0777, true);
    file_put_contents("$app/war-room/attachments/w-old.txt", 'only in the old place');
    storeMoveStart($conn, 'warroom', 's3', $admin);
    storeReset();
    $put('warroom', 'w-new.txt', 'written since the move began');
    $bm = $runner()->run('manual', $admin);
    $em = $entries((string)$bm['set']);
    ok('both places are in the backup, under the store\'s usual name', $bm['status'] === 'ok' && isset($em['dir:war-room/attachments:w-old.txt'], $em['dir:war-room/attachments:w-new.txt']),
       json_encode([$bm['error'], array_keys($em)]));

    section('No rollback while a store is moving');
    backupMaintenanceStart($admin, (string)$b1['set']);
    $rb = new BackupRollback($conn, $target, (string)$b1['set'], $pass1, $admin, $app, ENCRYPTION_KEY_PATH, new LocalDriver("$work/files"), fn() => null);
    $rb->verifySchema = fn() => true;
    $res = $rb->run();
    ok('refused before anything changes', $res['state'] === 'failed' && $res['safety_set'] === null && $res['error'] === backupT('err_store_moving'), json_encode($res));
    $e = null;
    try { BackupsService::restoreStart($conn, (int)$b1['run_id'], $pass1, BackupsService::RESTORE_CONFIRM, $admin); } catch (BackupsInputError $x) { $e = $x->getMessage(); }
    ok('...and the page refuses to start one', $e === 'err_store_moving', (string)$e);
    for ($n = 0; $n < 10 && storesMoving($conn); $n++) {   // let the move finish: war-room is now in S3
        storeMoveBatch($conn, 'warroom', time() + 30);
        storeMoveEnd($conn, 'warroom', 'test');
        storeReset();
    }
    ok('(the move has finished)', !storesMoving($conn) && storeLocation($conn, 'warroom') === 's3' && $s3('warroom')->size('w-old.txt') !== null);

    section('Rolling back');
    storeDelete($conn, 'tickets', '0/1/deleted later.pdf');
    $put('tickets', '0/2/added later.pdf', 'added after the backup');
    $put('documents', 'doc-added.pdf', 'document added after');
    storeSaveSetting($conn, 'storage_changes_location', 's3');   // a setting changed since: this install's, kept
    storeReset();
    backupMaintenanceStart($admin, (string)$b1['set']);
    $rb = new BackupRollback($conn, $target, (string)$b1['set'], $pass1, $admin, $app, ENCRYPTION_KEY_PATH, new LocalDriver("$work/files"), fn() => null);
    $rb->verifySchema = fn() => true;
    $rb->jobWaitSeconds = 5;
    $res = $rb->run();
    storeReset();
    $t = $s3('tickets');
    ok('rollback: done', $res['state'] === 'done', json_encode($res));
    ok('a file deleted since is back - in S3, where the store is kept', $t->size('0/1/deleted later.pdf') === strlen('ticket deleted later')
       && !is_file("$app/tickets/attachments/0/1/deleted later.pdf"));
    ok('a file added since is gone from S3', $t->size('0/2/added later.pdf') === null);
    ok('...in every store kept in S3 now (war-room moved there after the backup)', $s3('warroom')->size('w-old.txt') === null && $s3('warroom')->size('w-new.txt') === null);
    ok('files the backup holds are still in S3', $t->size('0/1/kept.pdf') !== null && $t->size('0/1/.dot name.pdf') !== null && $s3('recordings')->size('2026/11/rec.webm') !== null);
    ok('a file the backup leaves out on purpose is not removed (recordings/pending)', $s3('recordings')->size('pending/half.webm') !== null);
    ok('a document added since is gone from the server folder', !is_file("$app/uploads/documents/doc-added.pdf") && is_file("$app/uploads/documents/doc-kept.pdf"));
    ok('the folder of a store kept in S3 is left alone', is_file("$app/tickets/attachments/0/1/stale.pdf"));
    ok('this install\'s storage settings are kept', storeLocation($conn, 'tickets') === 's3' && storeLocation($conn, 'changes') === 's3'
       && storeSetting($conn, 'storage_s3_prefix') === $prefix);

    section('Command-line restore: the restored settings say where each store goes');
    storeSaveSetting($conn, 'storage_changes_location', null);
    storeReset();
    $t->delete('0/1/kept.pdf');
    $put('tickets', '0/3/after.pdf', 'added after the backup');
    putenv('FREEITSM_BACKUP_PASSPHRASE=' . $pass1);
    $out = fopen('php://memory', 'w+b');
    $in = fopen('php://memory', 'r');
    $code = backupRestoreCli(['backup_restore.php', '--folder=' . "$work/target", '--set=' . $b1['set'], '--force', '--yes',
                              '--app-root=' . $app, '--no-verify-schema'], $in, $out);
    putenv('FREEITSM_BACKUP_PASSPHRASE');
    rewind($out);
    $said = (string)stream_get_contents($out);
    storeReset();
    ok('the restore succeeds', $code === 0, $said);
    ok('a file deleted since is back in S3 (the backup\'s settings keep tickets there)', $t->size('0/1/kept.pdf') === strlen('ticket kept'), $said);
    ok('nothing is deleted by a command-line restore', $t->size('0/3/after.pdf') !== null);
    ok('...and nothing was written to the store\'s folder instead', !is_file("$app/tickets/attachments/0/1/kept.pdf"));

    section('Command-line restore into another install: every store stays under --app-root');
    $trialRoot = "$work/trial";
    $trialKey = "$work/trial.key";
    $scratch = $dbName . '_zzrestore_sb';
    try {
        $conn->exec('CREATE DATABASE IF NOT EXISTS ' . backupIdent($scratch));
        $haveScratch = true;
    } catch (PDOException $e) {
        $haveScratch = false;
    }
    if ($haveScratch) {
        $t->delete('0/1/kept.pdf');
        putenv('FREEITSM_BACKUP_PASSPHRASE=' . $pass1);
        $out = fopen('php://memory', 'w+b');
        $code = backupRestoreCli(['backup_restore.php', '--folder=' . "$work/target", '--set=' . $b1['set'], '--force', '--yes',
                                  '--database=' . $scratch, '--app-root=' . $trialRoot, '--key-path=' . $trialKey, '--no-verify-schema'], $in, $out);
        putenv('FREEITSM_BACKUP_PASSPHRASE');
        rewind($out);
        $said = (string)stream_get_contents($out);
        ok('the trial restore succeeds', $code === 0, $said);
        ok('the S3 store\'s files go under --app-root, not into the bucket', is_file("$trialRoot/tickets/attachments/0/1/kept.pdf") && $t->size('0/1/kept.pdf') === null, $said);
        $conn->exec('DROP DATABASE IF EXISTS ' . backupIdent($scratch));
    } else {
        echo "  (skipped: no rights to create $scratch)\n";
    }
} catch (Throwable $e) {
    ok('no unexpected error', false, get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    try { backupMaintenanceEnd(['state' => 'abandoned']); } catch (Throwable $ignored) {}
    @unlink(backupMaintenanceLastFile());
    try { $conn->exec("DELETE FROM storage_migration_items WHERE store <> 'files'"); } catch (Throwable $ignored) {}
    try { $conn->prepare('DELETE FROM backup_runs WHERE id > ?')->execute([$firstRun]); } catch (Throwable $ignored) {}
    $conn->exec("DELETE FROM system_settings WHERE $like");
    $i = $conn->prepare('INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?)');
    foreach ($snap as $k => $v) $i->execute([$k, $v]);
    try { $conn->exec("DELETE FROM storage_object_hashes WHERE store IN ('tickets', 'changes', 'documents', 'recordings', 'warroom')"); } catch (Throwable $ignored) {}
    if ($epochBefore === null) @unlink($epochFile); else file_put_contents($epochFile, $epochBefore);
    foreach (array_keys(STORAGE_STORES) as $s) {   // everything this test put under its own prefix
        try {
            $d = $s3($s);
            foreach ($d->listKeys('') as $k) $d->delete($k);
        } catch (Throwable $ignored) {}
    }
    StoreCache::$roots = [];
    StoreCache::$factory = null;
    storeReset();
    $rm($work);
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
