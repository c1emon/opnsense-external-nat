<?php
namespace Clemon\ExternalNat;
function time(): int
{
    return $GLOBALS['now'];
}
$now = \time();
require __DIR__ . '/../p2/simulation.php';

$op = example('create-delete')[1]->request->body->upsert[0];
$peer = (object)['intent' => 'Create', 'mapping' => example('check-association')[0]->request->body->candidates[2]];
$run = function () use ($store) {
    $worker = new MappingService($store);
    $worker->execute('inspect', (object)[]);
    if ($worker->needsRebind()) {
        $worker->execute('rebind', (object)[]);
    }
};
$row = fn() => $store->mappings()['records']['@m-a'];
StaticAnchor::$failLoads = 7;
applyBatch($store, $service, [$op]);
$logical = $row()['mappingVersion'];
$version = 0;
foreach ([60, 120, 240, 480, 960, 1800, 1800] as $n => $delay) {
    $r = $row();
    verify($r['result'] === 'Failed' && $r['mappingVersion'] === $logical && $r['endpointVersion'] > $version);
    verify($r['retry'] === ['failures' => $n + 1, 'due' => $now + $delay]);
    $version = $r['endpointVersion'];
    $now += $delay - 1;
    $run();
    applyBatch($store, $service, [$op]);
    verify($row() === $r);
    ++$now;
    $run();
}
verify(!isset($row()['retry']) && $row()['result'] === 'Succeeded' && $row()['endpointVersion'] > $version);
applyBatch($store, $service, [], ['m-a']);
StaticAnchor::$failLoads = 1;
applyBatch($store, $service, [$op, $peer]);
verify($row()['retry']['failures'] === 1 && array_keys(StaticAnchor::$live) === ['@m-c']);
StaticAnchor::$disabled = true;
rejects($run);
StaticAnchor::$disabled = false;
StaticAnchor::$failLoads = 1;
$run();
verify($row()['retry'] === ['failures' => 2, 'due' => $now + 120]);
$version = $row()['endpointVersion'];
$run();
verify($row()['endpointVersion'] === $version);
$now -= 3600;
$run();
verify($row()['retry']['due'] === $now + 120);
applyBatch($store, $service, [], ['m-a', 'm-c']);
StaticAnchor::$preflightFailure = true;
$reply = applyBatch($store, $service, [$op, $peer]);
verify(!isset($row()['retry']) && $reply['results'][1]['reason'] === 'ExecutionBlocked');
StaticAnchor::$preflightFailure = false;
$run();
verify($row()['result'] === 'Succeeded');
echo "Independent retries, cap, restart, clock rollback, early recovery and shared preflight passed\n";
applyBatch($store, $service, [], ['m-a']);
StaticAnchor::$disabled = true;
rejects($run);
StaticAnchor::$disabled = false;
StaticAnchor::$failLoads = 1;
applyBatch($store, $service, [$op]);
$before = $row();
$run();
verify($before === $row() && $before['result'] === 'Failed');
applyBatch($store, $service, [], ['m-a']);
StaticAnchor::$disableAfterLoad = true;
$reply = applyBatch($store, $service, [$op, $peer]);
verify($reply['results'][1]['reason'] === 'ExecutionBlocked' && !StaticAnchor::$live);
