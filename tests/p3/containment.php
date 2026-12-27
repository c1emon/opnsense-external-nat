<?php
namespace Clemon\ExternalNat;
require __DIR__ . '/../support/simulation.php';
$op = example('create-delete')[1]->request->body->upsert[0];
$peer = (object)['intent' => 'Create', 'mapping' => example('check-association')[0]->request->body->candidates[2]];
applyBatch($store, $service, [$op]);
StaticAnchor::$lateRules = ['@m-a' => [[
    'protocol' => 'TCP', 'kind' => 'Rdr', 'destination' => '10.40.0.2', 'destinationPort' => 8443,
    'device' => 'vtnet2', 'translation' => ['address' => '10.50.0.11', 'port' => 443],
]]];
// After withdrawal, planning and admission, first open read discovers a changed peer.
StaticAnchor::$modifyAt = 4;
applyBatch($store, $service, [$peer]);
$records = $store->mappings()['records'];
verify($records['@m-a']['phase'] === 'Stopped' && !StaticAnchor::$live);
verify($records['@m-c']['result'] === 'Failed' && !isset($records['@m-c']['retry']));
applyBatch($store, $service, [], ['m-a', 'm-c']);
applyBatch($store, $service, [$op, $peer]);
StaticAnchor::$lateRules['@m-a'][0]['destinationPort'] = 9443;
// Withdrawal has just rewritten the retained peer. The post-load read is the first positive evidence.
StaticAnchor::$modifyAt = 2;
applyBatch($store, $service, [], ['m-c']);
$state = $store->mappings();
verify(!$state['records']['@m-a']['withdraw'] && $state['records']['@m-a']['phase'] === 'Stopped'
    && !StaticAnchor::$live && count($state['incidents']) === 1);
echo "Pre-execution peer drift and post-withdrawal incident containment passed\n";
