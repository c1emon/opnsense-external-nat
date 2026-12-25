<?php
namespace Clemon\ExternalNat;
function candidate(string $id, string $ip, int $port, int $target): object
{
    $op = example('create-delete')[1]->request->body->upsert[0];
    $op->mapping->mappingId = $id;
    $op->mapping->externalAddress = $ip;
    $op->mapping->externalPort = $port;
    $op->mapping->targetPort = $target;
    return $op;
}

$a = candidate('a', '10.40.0.2', 8443, 443);
$b = candidate('b', '10.40.0.3', 8443, 444);
$c = candidate('c', '10.40.0.2', 8445, 445);
$outside = candidate('x', '10.40.0.2', 8443, 446);
$inside = candidate('y', '10.40.0.3', 8445, 443);
configure($store, $service, ['rules' => [rule()], 'maxMappings' => 2, 'maxEndpoints' => 1]);
$first = applyBatch($store, $service, [$outside, $a, $inside]);
verify(array_column($first['results'], 'reason') === array_fill(0, 3, 'EntryConflict') && !$store->mappings()['records']);
$batch = applyBatch($store, $service, [$c, $b, $a]);
$byId = array_column($batch['results'], null, 'mappingId');
verify($byId['c']['outcome'] === 'Rejected' && $byId['c']['reason'] === 'CapacityExceeded'
    && $byId['b']['outcome'] === 'Accepted' && $byId['b']['reason'] === 'CapacityExceeded'
    && $byId['a']['outcome'] === 'Accepted' && $byId['a']['reason'] === null);
$view = $service->execute('observe', (object)[]);
$waiting = array_column($view['mappings'], null, 'mappingVersion')[$byId['b']['mappingVersion']];
verify(!$waiting['endpoints'] && $waiting['waiting'] === [['address' => '10.40.0.3', 'reason' => 'CapacityExceeded']]);
verify(array_keys(StaticAnchor::read($store->mappings()['records'])['live']) === ['@a']);
verify(applyBatch($store, $service, [$inside])['results'][0]['reason'] === 'EntryConflict');
// b sorts before c. Deleting a releases one slot. It must stay empty until the independent operation.
$batch = applyBatch($store, $service, [$c], ['a']);
$byId = array_column($batch['results'], null, 'mappingId');
verify($byId['a']['outcome'] === 'Deleted' && $byId['c']['reason'] === 'CapacityExceeded'
    && $byId['c']['outcome'] === 'Accepted' && !$batch['risks'] && $service->needsRebind());
verify(!StaticAnchor::read($store->mappings()['records'])['live']);
$service->execute('rebind', (object)[]);
$rows = $store->mappings()['records'];
verify(array_keys(StaticAnchor::read($rows)['live']) === ['@b'] && $rows['@c']['endpointVersion'] === null);
verify($rows['@b']['mappingVersion'] === $waiting['mappingVersion'] && $rows['@b']['endpointVersion'] > $batch['revision']);
configure($store, $service, ['maxEndpoints' => 2]);
verify($service->needsRebind());
$service->execute('rebind', (object)[]);
verify(count(StaticAnchor::read($store->mappings()['records'])['live']) === 2);
configure($store, $service, ['maxMappings' => 0, 'maxEndpoints' => 0]);
verify(StaticAllocation::usage($store->mappings()['records']) === ['mappings' => 2, 'endpoints' => 2]);
