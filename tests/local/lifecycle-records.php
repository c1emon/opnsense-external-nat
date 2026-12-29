<?php
namespace Clemon\ExternalNat;

require __DIR__ . '/../support/simulation.php';

$op = example('create-delete')[1]->request->body->upsert[0];
verify(applyBatch($store, $service, [$op])['results'][0]['outcome'] === 'Accepted');
$previous = StaticAnchor::$live;
$retire = ['expectedRevision' => $store->snapshot()['revision'], 'confirmRetire' => true];
verify($service->maintenance('retire', json_encode($retire))['accepted']);
$state = $store->mappings();
verify($state['retiring'] && $state['records'] && !StaticAnchor::$live);
$job = new LifecycleRetirement($store);
rejects(fn() => $job->detach($state['revision'], true, true));
rejects($job->verify(...));
verify($store->mappings() === $state);

// Even after deletion, an unrelated rule can leave an unresolved incident.
verify(applyBatch($store, $service, [], ['m-a'])['results'][0]['outcome'] === 'Deleted');
StaticAnchor::$live = $previous;
$service->execute('observe', (object)[]);
$service->inspectCycle();
$state = $store->mappings();
verify(!$state['records'] && !$state['orphans'] && $state['incidents'] && !StaticAnchor::$live);
rejects(fn() => $job->detach($state['revision'], true, true));
rejects($job->verify(...));
verify($store->mappings() === $state);
