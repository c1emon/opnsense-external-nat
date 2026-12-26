<?php
namespace Clemon\ExternalNat;
require __DIR__ . '/../support/simulation.php';
require __DIR__ . '/lifecycle.php';
verify(StaticAnchor::$writes === 1 && !$service->needsRebind());
foreach ([null, [], (object)['owner' => str_repeat('测', 43)], (object)['description' => "a\nb"], (object)['extra' => 'x']] as $meta) {
    $op->mapping->metadata = $meta;
    rejects(fn() => applyBatch($store, $service, [$op]));
}
unset($op->mapping->metadata);
InterfaceFacts::$link = 'Unknown';
$unknown = $service->execute('observe', (object)[]);
verify($unknown['mappings'][0]['phase'] === 'Active' && !$unknown['coverage']['runtime']
    && $unknown['mappings'][0]['endpoints'][0]['runtime']['result'] === 'Unknown');
InterfaceFacts::$link = 'Up';
RuntimeReader::$readable = false;
verify(!$service->execute('observe', (object)[])['coverage']['runtime'] && StaticAnchor::$live);
RuntimeReader::$readable = true;
InterfaceFacts::$link = 'Down';
$paused = $service->execute('observe', (object)[])['mappings'][0];
verify($paused['phase'] === 'Paused' && !$service->execute('rebind', (object)[])['risks'] && !StaticAnchor::$live);
InterfaceFacts::$link = 'Up';
InterfaceFacts::$addresses = ['10.40.0.3'];
$service->execute('rebind', (object)[]);
verify(!StaticAnchor::$live);
InterfaceFacts::$addresses[] = '10.40.0.2';
$service->execute('rebind', (object)[]);
$next = $store->mappings()['records']['@m-a'];
verify($next['phase'] === 'Active' && $next['endpointVersion'] > $initial['endpointVersion']);
InterfaceFacts::$device = 'vtnet3';
verify($service->execute('observe', (object)[])['mappings'][0]['phase'] === 'Paused');
$service->execute('rebind', (object)[]);
$bound = $store->mappings()['records']['@m-a'];
verify($bound['endpointVersion'] > $next['endpointVersion'] && $bound['device'] === 'vtnet3');
configure($store, $service, ['rules' => []]);
$op->mapping->metadata = (object)['description' => 'stopped'];
verify(applyBatch($store, $service, [$op])['results'][0]['outcome'] === 'Updated');
$state = $store->mappings();
verify($state['records']['@m-a']['reason'] === 'LocalDenied' && !StaticAnchor::$live);
$state['records']['@m-a']['phase'] = 'Deleting';
$store->locked(fn() => $store->saveMappings($state));
$rejected = applyBatch($store, $service, [$op])['results'][0];
verify($rejected['outcome'] === 'Rejected' && $rejected['mappingVersion'] === $bound['mappingVersion']);
$deleted = applyBatch($store, $service, [], ['m-a'])['results'][0];
verify($deleted['outcome'] === 'Deleted' && $deleted['mappingVersion'] === $bound['mappingVersion']);
$missing = applyBatch($store, $service, [$op])['results'][0];
verify($missing['reason'] === 'NotFound' && $missing['mappingVersion'] === null);
$absent = applyBatch($store, $service, [], ['m-a'])['results'][0];
verify($absent['mappingVersion'] === null && $absent['effects'] === ['RevisionAdvanced', 'WithdrawalVerified']);
echo "P2.3 metadata, pause, link, binding, stopped, deletion passed\n";

$mixed = example('apply-versions')[0];
$base = $mixed->request->body->expectedRevision;
$reply = $mixed->response->body;
verify(validVersions($base, $reply->revision, $reply->results));
foreach ($reply->results as $item) {
    if (in_array($item->outcome, ['Failed', 'Unknown'], true)) {
        $invalid = clone $item;
        $invalid->mappingVersion = $reply->revision;
        verify(!validVersions($base, $reply->revision, [$invalid]));
    }
}
