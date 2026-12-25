<?php
// Run as root only in a disposable container or VM with the preview package.
use Clemon\ExternalNat\StateStore;

if (PHP_SAPI !== 'cli' || getenv('ENAT_DISPOSABLE_LAB') !== '1') {
    exit(2);
}
require_once '/usr/local/opnsense/mvc/app/library/Clemon/ExternalNat/StateStore.php';

function verify(bool $ok, string $what): void
{
    if (!$ok) {
        throw new RuntimeException($what);
    }
}

function mustReject(callable $action): void
{
    try {
        $action();
    } catch (Exception $error) {
        return;
    }
    throw new RuntimeException('Unexpected success');
}

umask(0077);
if (($argv[1] ?? null) === 'compete') {
    $dir = getcwd();
    verify(preg_match('#^/tmp/enat-db-[0-9a-f]{16}$#D', $dir) === 1, 'unexpected directory');
    $store = new StateStore("$dir/db", "$dir/operation.lock");
    try {
        is_dir("$dir/db") ? $store->enableAnchors('0') : $store->initialize();
        throw new RuntimeException('Concurrent writer entered');
    } catch (RuntimeException $error) {
        verify($error->getMessage() === 'State operation unavailable', 'wrong rejection');
    }
    exit(0);
}
if (($argv[1] ?? null) === 'interrupt') {
    $dir = getcwd();
    verify(preg_match('#^/tmp/enat-db-[0-9a-f]{16}$#D', $dir) === 1, 'unexpected directory');
    $db = new SQLite3('db/state.sqlite', SQLITE3_OPEN_READWRITE);
    $db->enableExceptions(true);
    $db->exec('BEGIN IMMEDIATE');
    $db->exec('UPDATE gateway SET revision = 2, capacity = 12');
    echo "dirty\n";
    fflush(STDOUT);
    sleep(15);
    exit(2);
}

function competingWriter(string $dir): void
{
    $lock = fopen("$dir/operation.lock", 'c');
    verify($lock && flock($lock, LOCK_EX | LOCK_NB), 'hold operation lock');
    $child = proc_open([PHP_BINARY, __FILE__, 'compete'], [], $pipes, $dir);
    verify(is_resource($child) && proc_close($child) === 0, 'competing writer not rejected');
    fclose($lock);
}

$dir = '/tmp/enat-db-' . bin2hex(random_bytes(8));
verify(mkdir($dir, 0700), 'private fixture');
$store = new StateStore("$dir/db", "$dir/operation.lock");
$file = "$dir/db/state.sqlite";
mustReject(fn() => $store->snapshot());
mustReject(fn() => $store->enableAnchors('0'));
competingWriter($dir);
verify(!file_exists("$dir/db"), 'implicit directory creation');
$initial = $store->initialize();
mustReject(fn() => $store->initialize());
competingWriter($dir);
verify($initial === ['revision' => '0', 'capacity' => 0, 'registerAnchors' => false, 'readWan' => false], 'defaults');
verify($store->snapshot() === $initial, 'concurrent mutation');
$enabled = $store->enableAnchors('0');
mustReject(fn() => $store->enableAnchors('0'));
$expected = ['revision' => '1', 'capacity' => 0, 'registerAnchors' => true, 'readWan' => false];
verify($enabled === $expected && $store->enableAnchors('1') === $expected, 'confirmed result');
verify($store->snapshot() === $expected, 'stale or idempotent write');
echo "Initialization, competing processes, stale and idempotent writes: OK\n";

$child = proc_open([PHP_BINARY, __FILE__, 'interrupt'], [1 => ['pipe', 'w']], $pipes, $dir);
verify(is_resource($child) && fgets($pipes[1]) === "dirty\n", 'writer not ready');
verify($store->snapshot() === $expected, 'dirty read');
verify(proc_terminate($child, 9), 'interrupt failed');
fclose($pipes[1]);
verify(proc_close($child) !== 0, 'unexpected child exit');
verify($store->snapshot() === $expected, 'partial commit');
echo "Interrupted transaction, committed view before and after SIGKILL: OK\n";

$db = new SQLite3($file, SQLITE3_OPEN_READWRITE);
$db->enableExceptions(true);
$db->exec('PRAGMA user_version = 2');
mustReject(fn() => $store->snapshot());
mustReject(fn() => $store->enableAnchors('1'));
$db->exec('PRAGMA user_version = 1');
$db->exec('UPDATE gateway SET revision = 0, register_anchors = 1');
mustReject(fn() => $store->snapshot());
mustReject(fn() => $store->enableAnchors('0'));
$db->exec('UPDATE gateway SET register_anchors = 0, capacity = 1');
mustReject(fn() => $store->snapshot());
echo "Non-default settings at revision zero: rejected\n";
$db->exec('DELETE FROM gateway');
mustReject(fn() => $store->snapshot());
$db->exec('DROP TABLE gateway');
$db->exec('CREATE TABLE gateway (id INTEGER, revision INTEGER, capacity INTEGER, register_anchors INTEGER) STRICT');
$db->exec('INSERT INTO gateway VALUES (1, 5, 0, 1)');
mustReject(fn() => $store->snapshot());
$db->exec('INSERT INTO gateway VALUES (1, 8, 0, 0)');
verify($db->querySingle('PRAGMA quick_check(1)') === 'ok', 'fixture must pass physical check');
mustReject(fn() => $store->snapshot());
mustReject(fn() => $store->enableAnchors('5'));
verify($db->querySingle('SELECT count(*) FROM gateway') === 2, 'changed ambiguous gateway');
$db->close();
echo "Same-version wrong schema and contradictory rows: rejected\n";
verify(unlink($file), 'remove fixture');
mustReject(fn() => $store->initialize());
mustReject(fn() => $store->snapshot());
mustReject(fn() => $store->enableAnchors('1'));
verify(!file_exists($file), 'recreated missing database');
verify(file_put_contents($file, 'damaged') === 7, 'corrupt fixture');
mustReject(fn() => $store->initialize());
mustReject(fn() => $store->snapshot());
mustReject(fn() => $store->enableAnchors('1'));
verify(file_get_contents($file) === 'damaged', 'overwrote corrupt database');
verify(unlink($file) && rmdir("$dir/db") && unlink("$dir/operation.lock") && rmdir($dir), 'cleanup');
echo "Unsupported schema, missing record, missing and corrupt database: rejected\n";
