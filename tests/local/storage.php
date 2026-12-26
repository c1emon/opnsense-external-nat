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
