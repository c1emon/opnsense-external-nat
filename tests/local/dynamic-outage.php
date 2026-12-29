<?php
namespace Clemon\ExternalNat;

$now = 1800000000;
require __DIR__ . '/../support/sharing.php';

function time(): int
{
    global $now;
    return $now;
}

InterfaceFacts::$addresses = ['10.40.0.2'];
configure($store, $service, ['rules' => [['addressTypes' => ['Dynamic']] + rule()]]);
$op = example('create-delete')[1]->request->body->upsert[0];
unset($op->mapping->externalAddress);
$op->mapping->addressType = 'Dynamic';
verify(applyBatch($store, $service, [$op])['results'][0]['outcome'] === 'Accepted');
$key = '@m-a/10.40.0.2';
$row = static fn() => $store->mappings()['records'][$key];
$poll = static fn() => (new MappingService($store))->inspectCycle();

// The address is stable. Fail its first opening and leave PF empty.
InterfaceFacts::$monotonic += 60000;
StaticAnchor::$failLoads = 1;
$poll();
$first = $row();
verify(!StaticAnchor::$live && $first['result'] === 'Failed'
    && $first['retry'] === ['failures' => 1, 'due' => $now + 60]);
$writes = StaticAnchor::$writes;
$poll();
verify($row() === $first && StaticAnchor::$writes === $writes);

// Confirmed PF recovery grants this child one new attempt before the deadline.
StaticAnchor::$disabled = true;
rejects($poll);
StaticAnchor::$disabled = false;
StaticAnchor::$failLoads = 1;
$poll();
$second = $row();
verify(StaticAnchor::$writes === $writes + 1, 'PF recovery must retry the failed Dynamic child');
verify(!StaticAnchor::$live && $second['result'] === 'Failed'
    && $second['mappingVersion'] === $first['mappingVersion'] && $second['endpointVersion'] > $first['endpointVersion']
    && $second['retry'] === ['failures' => 2, 'due' => $now + 120]);

// A failed early attempt consumes the opportunity. Even the old deadline cannot reopen it.
foreach ([0, 60, 59] as $seconds) {
    $now += $seconds;
    InterfaceFacts::$monotonic += $seconds * 1000;
    $poll();
    verify($row() === $second && !StaticAnchor::$live && StaticAnchor::$writes === $writes + 1);
}
++$now;
InterfaceFacts::$monotonic += 1000;
$poll();
$last = $row();
verify(isset(StaticAnchor::$live[$key]) && $last['result'] === 'Succeeded' && !isset($last['retry'])
    && $last['mappingVersion'] === $first['mappingVersion'] && $last['endpointVersion'] > $second['endpointVersion']);
