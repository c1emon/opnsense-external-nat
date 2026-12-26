<?php
namespace Clemon\ExternalNat;
require __DIR__ . '/../support/simulation.php';

$op = example('create-delete')[1]->request->body->upsert[0];
$peer = (object)['intent' => 'Create', 'mapping' => example('check-association')[0]->request->body->candidates[2]];
applyBatch($store, $service, [$op, $peer]);
$state = $store->mappings();
$state['records']['@m-a']['result'] = 'Pending';
$state['records']['@m-a']['appliedAt'] = null;
$state['records']['@m-c']['phase'] = 'Deleting';
$state['records']['@m-c']['withdraw'] = true;
$store->locked(fn() => $store->saveMappings($state));
$service->execute('recover', (object)[]);
$state = $store->mappings();
verify(array_keys($state['records']) === ['@m-a'] && !StaticAnchor::$live);
verify($state['records']['@m-a']['result'] === 'Failed' && !$state['records']['@m-a']['withdraw']);
$writes = StaticAnchor::$writes;
$service->execute('recover', (object)[]);
verify($state === $store->mappings() && $writes === StaticAnchor::$writes);
echo "Startup cleaned pending and deleting without expansion\n";
