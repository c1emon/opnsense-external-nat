<?php
namespace Clemon\ExternalNat;

require __DIR__ . '/../support/simulation.php';

$op = example('create-delete')[1]->request->body->upsert[0];
$seen = [];
$boundary = function () use ($store, $dir, &$seen) {
    // The business lock spans PF, but an independent SQLite writer must find no open transaction.
    try {
        $store->locked(static fn() => []);
        throw new \LogicException('Lock released before PF');
    } catch (\RuntimeException $error) {
        verify($error->getMessage() === 'State operation unavailable');
    }
    $db = new \SQLite3("$dir/state.sqlite", SQLITE3_OPEN_READWRITE);
    $db->enableExceptions(true);
    $db->exec('BEGIN IMMEDIATE');
    $db->exec('ROLLBACK');
    $db->close();
    $row = $store->mappings()['records']['@m-a'];
    $seen[] = [$row['phase'], $row['result'], $row['withdraw']];
};
StaticAnchor::$beforeLoad = $boundary;
StaticAnchor::$afterLoad = $boundary;
$created = applyBatch($store, $service, [$op]);
verify($created['results'][0]['outcome'] === 'Accepted');
verify($seen === [['Active', 'Pending', false], ['Active', 'Pending', false]]);
StaticAnchor::$beforeLoad = $boundary;
$deleted = applyBatch($store, $service, [], ['m-a']);
verify($deleted['results'][0]['outcome'] === 'Deleted' && !StaticAnchor::$live);
verify($seen[2] === ['Deleting', 'Succeeded', true]);

// A pending follow-up is not an authorization. Re-read a peer's change under a fresh lock.
configure($store, $service, ['maxEndpoints' => 0]);
$receipt = applyBatch($store, $service, [$op]);
verify($receipt['results'][0]['reason'] === 'CapacityExceeded');
configure($store, $service, ['maxEndpoints' => 1]);
verify($service->needsRebind());
$other = new MappingService($store);
configure($store, $other, ['rules' => []]);
$writes = StaticAnchor::$writes;
$service->execute('rebind', (object)[]);
verify(!$service->needsRebind() && StaticAnchor::$writes === $writes);
verify($store->mappings()['records']['@m-a']['phase'] === 'Stopped');

configure($store, $service, ['rules' => [rule()]]);
applyBatch($store, $service, [], ['m-a']);
applyBatch($store, $service, [$op]);
StaticAnchor::$live = [];
$service->execute('observe', (object)[]);
verify($service->needsRebind());
$store->locked(function () use ($service) {
    rejects(fn() => $service->execute('rebind', (object)[]));
    return [];
});
verify(!$service->needsRebind() && !StaticAnchor::$live);
$service->execute('mappings', (object)[]);
verify(!$service->needsRebind() && !StaticAnchor::$live);
$service->inspectCycle();
verify(isset(StaticAnchor::$live['@m-a']));
