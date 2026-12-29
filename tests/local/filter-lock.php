<?php
namespace Clemon\ExternalNat;

require __DIR__ . '/../support/simulation.php';

$path = simulatedFilterFile();
$core = fopen($path, 'r+e');
verify(flock($core, LOCK_EX | LOCK_NB));
$before = $store->mappings();
$op = example('create-delete')[1]->request->body->upsert[0];
$busy = static function (callable $call): void {
    try {
        $call();
    } catch (FilterBusy) {
        return;
    }
    verify(false, 'Expected reload contention');
};

// A signal during main rule generation does not authorize an inspection or a write.
$pending = "$dir/pending";
$worker = tmpfile();
verify(flock($worker, LOCK_EX | LOCK_NB));
verify(touch($pending));
$busy(fn() => InspectionWorker::inspect($store, $pending, $worker, 0));
verify(file_exists($pending));
$busy($service->inspectCycle(...));
$busy(fn() => applyBatch($store, $service, [$op]));
$busy(fn() => InterfaceQuery::snapshot($store));
verify(!$store->mappings()['records'] && $before === $store->mappings() && StaticAnchor::$writes === 0);
verify(flock($core, LOCK_UN));
InspectionWorker::inspect($store, $pending, $worker, 0);
verify(!file_exists($pending));

$attempts = 0;
$exclude = static function () use ($core, &$attempts): void {
    verify(!flock($core, LOCK_EX | LOCK_NB, $busy) && $busy === 1);
    ++$attempts;
};
StaticAnchor::$beforeLoad = $exclude;
StaticAnchor::$afterLoad = $exclude;
verify(applyBatch($store, $service, [$op])['results'][0]['outcome'] === 'Accepted');
$service->inspectCycle();
verify($attempts === 2 && count(StaticAnchor::$live) === 1);
verify(flock($core, LOCK_EX | LOCK_NB));
$busy(fn() => applyBatch($store, $service, [], ['m-a']));
verify(count(StaticAnchor::$live) === 1);
verify(flock($core, LOCK_UN));
StaticAnchor::$beforeLoad = $exclude;
verify(applyBatch($store, $service, [], ['m-a'])['results'][0]['outcome'] === 'Deleted');
verify($attempts === 3 && !StaticAnchor::$live);

// A child still capable of writing must keep both locks after parent handles close.
$store->firewallLocked(static function ($operation, $filter) use (&$child, &$pipes): array {
    $child = proc_open([PHP_BINARY, '-r', 'echo "ready\n"; fgets(STDIN);'], [
        0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 3 => $operation, 4 => $filter,
    ], $pipes);
    verify(is_resource($child) && fgets($pipes[1]) === "ready\n");
    return [];
});
$exclude();
rejects(fn() => $store->locked(static fn() => []));
fclose($pipes[0]);
fclose($pipes[1]);
verify(proc_close($child) === 0);
verify(flock($core, LOCK_EX | LOCK_NB));
fclose($core);
$service->inspectCycle();

rejects(fn() => FilterLock::acquire("$dir/missing"));
verify(!file_exists("$dir/missing"));
verify(symlink($path, "$dir/alias"));
rejects(fn() => FilterLock::acquire("$dir/alias"));
unlink("$dir/alias");
verify(chmod($path, 0666));
rejects(fn() => FilterLock::acquire($path));
verify(chmod($path, 0600));

// Emergency intent must survive a reboot even when no PF writer can run.
verify(applyBatch($store, $service, [$op])['results'][0]['outcome'] === 'Accepted');
$service->inspectCycle();
$core = fopen($path, 'r+e');
verify(flock($core, LOCK_EX | LOCK_NB));
$busy(fn() => $service->maintenance('disable', '{}'));
$state = $store->mappings();
verify($state['emergencyDisabled'] && $store->disabling() && count(StaticAnchor::$live) === 1);
verify($state['records']['@m-a']['phase'] === 'Stopped' && $state['records']['@m-a']['withdraw']);
verify(touch($pending));
$busy(fn() => InspectionWorker::inspect($store, $pending, $worker, 0));
verify(file_exists($pending) && $state === $store->mappings());
fclose($core);
InspectionWorker::inspect($store, $pending, $worker, 0);
verify(!file_exists($pending) && !$store->disabling() && !StaticAnchor::$live);
verify($store->mappings()['emergencyDisabled']);
