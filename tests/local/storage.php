<?php
namespace Clemon\ExternalNat;

require __DIR__ . '/../support/simulation.php';
$op = example('create-delete')[1]->request->body->upsert[0];
StaticAnchor::$failLoads = 1;
applyBatch($store, $service, [$op]);
$state = $store->mappings();
$row = $state['records']['@m-a'];
verify(isset($row['retry']));
$retry = $row['retry'];
unset($row['retry']);
$row['retry'] = $retry;
$state['records']['@m-a'] = $row;
$write = fn($data) => $store->locked(fn() => $store->saveMappings($data));
$confirmed = $write($state);
$state['revision'] = (string)((int)$state['revision'] + 1);
verify(MappingRecord::confirms($confirmed, $state) && $confirmed === $store->mappings());
foreach (['mappingVersion' => 1, 'endpointVersion' => '999999', 'result' => 'other'] as $field => $value) {
    $bad = $state;
    $bad['records']['@m-a'][$field] = $value;
    verify(!MappingRecord::confirms($confirmed, $bad));
    rejects(fn() => $write($bad));
}
$bad = $state;
unset($bad['records']['@m-a']['appliedAt']);
rejects(fn() => $write($bad));
verify($store->mappings() === $confirmed);

// No attempt row is stored while capacity is zero. The decoder supplies nulls in schema order.
applyBatch($store, $service, [], ['m-a']);
configure($store, $service, ['maxEndpoints' => 0]);
applyBatch($store, $service, [$op]);
$waiting = $store->mappings();
verify($waiting['records']['@m-a']['endpointVersion'] === null);
$waiting['records']['@m-a'] = array_reverse($waiting['records']['@m-a'], true);
$verified = $write($waiting);
$waiting['revision'] = (string)((int)$waiting['revision'] + 1);
verify(MappingRecord::confirms($verified, $waiting) && $verified === $store->mappings());
$changed = $waiting;
unset($changed['records']['@m-a']['device']);
verify(!MappingRecord::confirms($verified, $changed));
$changed = $waiting;
$changed['records']['@m-a']['withdraw'] = 0;
verify(!MappingRecord::confirms($verified, $changed));
$changed = $waiting;
$changed['rules'][0]['externalPorts'] = array_reverse($changed['rules'][0]['externalPorts']);
verify(!MappingRecord::confirms($verified, $changed));
