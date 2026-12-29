<?php
namespace Clemon\ExternalNat;

require __DIR__ . '/../support/simulation.php';

$root = "$dir-copies";
verify(mkdir($root, 0700));
$copy = "$root/backup";
$file = "$copy/state.sqlite";
$stage = "$root/stage";

// After loading the first pair but before confirming the batch, the database alone is insufficient.
$first = example('create-delete')[1]->request->body->upsert[0];
$second = clone $first;
$second->mapping = clone $first->mapping;
$second->mapping->mappingId = 'm-b';
$second->mapping->externalPort = 8445;
$second->mapping->targetPort = 444;
$blocked = false;
StaticAnchor::$afterLoad = static function () use ($store, $copy, &$blocked) {
    rejects(fn() => LifecycleBackup::create($store, $copy));
    $blocked = !file_exists($copy);
};
$reply = applyBatch($store, $service, [$first, $second]);
$state = $store->mappings();
verify($blocked && count($state['records']) === 2 && count(StaticAnchor::$live) === 2);
$before = hash_file('sha256', "$dir/state.sqlite");
$summary = LifecycleBackup::create($store, $copy);
verify($summary === ['revision' => $reply['revision'], 'bytes' => filesize($file)]);
verify($before === hash_file('sha256', "$dir/state.sqlite") && (new StateStore($copy))->mappings() === $state);
verify(fileperms($file) === 0100600 && fileperms($copy) === 0040700);
verify(LifecycleBackup::compare($store, $copy)['stateUnchanged']);
$db = new \SQLite3($file);
$db->enableExceptions(true);
$db->exec('UPDATE protection SET retiring=1');
rejects(fn() => LifecycleBackup::compare($store, $copy));
$db->exec('UPDATE protection SET retiring=0');
$db->close();
$hash = hash_file('sha256', $file);
applyBatch($store, $service, [], ['m-a', 'm-b']);
rejects(fn() => LifecycleBackup::compare($store, $copy));
verify(!$store->mappings()['records'] && LifecycleBackup::verify($copy) === $summary);
rejects(fn() => LifecycleBackup::create($store, $copy));
verify(LifecycleBackup::stage($copy, $stage) === $summary && (new StateStore($stage))->mappings() === $state);
rejects(fn() => LifecycleBackup::stage($copy, $stage));
verify(hash_file('sha256', $file) === $hash);

verify(file_put_contents("$dir.lock", "\0") === 1);
rejects(fn() => LifecycleBackup::create($store, "$root/pending"));
verify(file_put_contents("$dir.lock", '') === 0 && !file_exists("$root/pending"));
verify(symlink($root, "$root-link"));
rejects(fn() => LifecycleBackup::create($store, "$root-link/other"));
rejects(fn() => LifecycleBackup::create($store, "$root/../other"));
verify(unlink("$root-link") && symlink("$root/missing", "$root/link"));
rejects(fn() => LifecycleBackup::create($store, "$root/link"));
verify(unlink("$root/link") && chmod($root, 0755));
rejects(fn() => LifecycleBackup::create($store, "$root/other"));
verify(chmod($root, 0700) && chmod($file, 0644));
rejects(fn() => LifecycleBackup::verify($copy));
verify(chmod($file, 0600) && link($file, "$root/alias"));
rejects(fn() => LifecycleBackup::verify($copy));
verify(unlink("$root/alias") && touch("$file-journal"));
rejects(fn() => LifecycleBackup::verify($copy));
verify(unlink("$file-journal"));
$wal = new \SQLite3("$stage/state.sqlite");
verify($wal->querySingle('PRAGMA journal_mode=WAL') === 'wal' && $wal->close());
rejects(fn() => LifecycleBackup::verify($stage));
verify(scandir($stage) === ['.', '..', 'state.sqlite']);
$db = new \SQLite3($file);
$db->enableExceptions(true);
$db->exec('CREATE TRIGGER extra AFTER DELETE ON declarations BEGIN DELETE FROM gateway; END');
rejects(fn() => LifecycleBackup::stage($copy, "$root/unsafe"));
verify(!file_exists("$root/unsafe"));
$db->exec("DROP TRIGGER extra; UPDATE declarations SET payload='{}'");
rejects(fn() => LifecycleBackup::verify($copy));
$db->close();
verify(file_put_contents($file, 'bad') === 3);
rejects(fn() => LifecycleBackup::verify($copy));
foreach ([$stage, $copy] as $path) {
    verify(unlink("$path/state.sqlite") && rmdir($path));
}
verify(rmdir($root));
echo "Lifecycle backup and offline verification OK\n";
