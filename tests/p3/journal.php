<?php
namespace Clemon\ExternalNat;

require __DIR__ . '/../support/common.php';
classes(__DIR__ . '/../../net/external-nat/src/opnsense/mvc/app/library/Clemon/ExternalNat');

// Never open a supplied path. Use a private, disposable database even on a guest.
$dir = sys_get_temp_dir() . '/enat-journal-' . bin2hex(random_bytes(8));
$store = new StateStore($dir, "$dir.lock");
rejects(fn() => $store->recoverStorage());
verify(!file_exists($dir));
$store->initialize();
$before = $store->enableAnchors('0');
$file = "$dir/state.sqlite";
$writer = <<<'PHP'
$db = new SQLite3($argv[1], SQLITE3_OPEN_READWRITE);
$db->enableExceptions(true);
$db->exec('PRAGMA cache_size=2');
$db->exec('BEGIN IMMEDIATE');
$db->exec('UPDATE gateway SET register_anchors=0');
$db->exec('CREATE TABLE spill AS SELECT randomblob(1048576)');
echo "ready\n";
sleep(30);
PHP;
$process = proc_open([PHP_BINARY, '-r', $writer, $file], [1 => ['pipe', 'w']], $pipes);
verify(fgets($pipes[1]) === "ready\n");
verify(proc_terminate($process, 9));
fclose($pipes[1]);
proc_close($process);
verify(filesize("$file-journal") > 512);
rejects(fn() => $store->snapshot());
verify($store->recoverStorage()['revision'] === $before['revision']);
clearstatcache();
verify(!file_exists("$file-journal") && $store->snapshot() === $before);
verify($store->recoverStorage()['registerAnchors']);
unlink($file);
rmdir($dir);
unlink("$dir.lock");
echo "Hot journal blocked read-only access, rolled back and confirmed\n";
