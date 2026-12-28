<?php
namespace Clemon\ExternalNat;

require __DIR__ . '/../support/sharing.php';

$dynamic = ['addressTypes' => ['Dynamic']] + rule();
$op = example('create-delete')[1]->request->body->upsert[0];
unset($op->mapping->externalAddress);
$op->mapping->addressType = 'Dynamic';
configure($store, $service, ['rules' => [$dynamic]]);
$read = static function () use ($service): array {
    $view = $service->execute('observe', (object)[]);
    verify($view['coverage']['runtime'] && count($view['mappings']) === 1 && !$view['risks']);
    $mapping = $view['mappings'][0];
    verify(!isset($mapping['mapping']['externalAddress']));
    return $mapping;
};
$poll = static function (int $ms = 0) use ($service): void {
    InterfaceFacts::$monotonic += $ms;
    $service->inspectCycle();
};
InterfaceFacts::$addresses = [];
$accepted = applyBatch($store, $service, [$op])['results'][0];
verify($accepted['outcome'] === 'Accepted' && $accepted['reason'] === 'WaitingForAddress');
verify(!$read()['endpoints'] && !StaticAnchor::$live);
InterfaceFacts::$addresses = ['10.40.0.2'];
// A display-only update cannot start the address wait before the first poll.
$update = ['intent' => 'Update', 'mapping' => ['metadata' => ['owner' => 'lab']] + (array)$op->mapping];
verify(applyBatch($store, $service, [$update])['results'][0]['outcome'] === 'Updated');
verify(!$service->needsRebind());
$poll(1);
$poll(59999);
verify(!$read()['endpoints'] && $read()['reasons'] === ['Stabilizing']);
$poll(1);
$one = $read();
verify($one['endpoints'][0]['runtime']['result'] === 'Match' && count(StaticAnchor::$live) === 1);
InterfaceFacts::$addresses[] = '10.40.0.3';
$poll(1000);
verify(!$read()['endpoints'] && $read()['reasons'] === ['AddressAmbiguous'] && !StaticAnchor::$live);
array_pop(InterfaceFacts::$addresses);
verify($read()['reasons'] === ['Stabilizing'] && $store->mappings()['records']['@m-a']['reset'] === true);
$poll(1000);
// A v10 reset survives a session change, never a change in boot or configured device.
$state = $store->mappings();
verify($state['records']['@m-a']['reset']['binding'] === ['boot1', 'vtnet2']);
$bad = $state;
$bad['records']['@m-a']['reset']['binding'] = json_encode(['boot1', 'vtnet2', 'vtnet2/instance1']);
rejects(fn() => $store->locked(fn() => $store->saveMappings($bad)));
verify($store->mappings() === $state);
$facts = InterfaceFacts::current('wan') + ['dynamic' => ['IPv4' => ['10.40.0.2' => 'Available']]];
$facts['monotonic'] += 60000;
foreach ([['boot' => 'boot2'], ['device' => 'vtnet3']] as $change) {
    $copy = $state['records']['@m-a'];
    verify(DynamicFollow::select($state, $copy, $change + $facts, [], true) === ['10.40.0.2' => 'Stabilizing']);
    verify($copy['reset']['since'] === $facts['monotonic']);
}
InterfaceFacts::$instance = 'during-ambiguity-recovery';
$poll(59000);
verify(!$read()['endpoints'] && $read()['reasons'] === ['Stabilizing']);
// A mature interface address cannot finish the mapping's wait on a read.
$waiting = $store->mappings();
InterfaceFacts::$monotonic += 1000;
verify($read()['reasons'] === ['Stabilizing'] && !StaticAnchor::$live && $store->mappings() === $waiting);
$poll();
$back = $read();
verify($back['mappingVersion'] === $one['mappingVersion']
    && $back['endpoints'][0]['endpointVersion'] > $one['endpoints'][0]['endpointVersion']);
InterfaceFacts::$instance = 'rebuilt';
$poll();
verify($read()['endpoints'][0]['endpointVersion'] === $back['endpoints'][0]['endpointVersion']);
// Even when both addresses once matured together, switching the sole address
// cannot revive either from the previous ambiguous set.
InterfaceFacts::$addresses[] = '10.40.0.3';
$poll();
$poll(60000);
verify($read()['reasons'] === ['AddressAmbiguous']);
InterfaceFacts::$addresses = ['10.40.0.2'];
$poll();
$poll(60000);
verify(count(StaticAnchor::$live) === 1);
foreach (['10.40.0.3', '10.40.0.2'] as $ip) {
    InterfaceFacts::$addresses = [$ip];
    $poll(1000);
    verify(!StaticAnchor::$live && $read()['reasons'] === ['Stabilizing']);
    $poll(59999);
    verify(!StaticAnchor::$live);
    $poll(1);
    verify($read()['endpoints'][0]['address'] === $ip);
}
$back = $read();
InterfaceFacts::$boot = 'boot2';
$poll();
verify(!StaticAnchor::$live && $read()['reasons'] === ['Stabilizing']);
$poll(60000);
verify(count(StaticAnchor::$live) === 1
    && $read()['endpoints'][0]['endpointVersion'] > $back['endpoints'][0]['endpointVersion']);
verify(applyBatch($store, $service, [], ['m-a'])['results'][0]['outcome'] === 'Deleted');
verify(!StaticAnchor::$live && !$store->mappings()['records']);
// A new mapping may reuse the proven stable interval. No observation triggers a load.
verify(applyBatch($store, $service, [$op])['results'][0]['outcome'] === 'Accepted');
$service->dispatch('observe', '{}', static fn() => null);
verify(!StaticAnchor::$live);
$poll();
verify(count(StaticAnchor::$live) === 1);
StaticAnchor::$failLoads = 1;
verify(applyBatch($store, $service, [], ['m-a'])['results'][0]['outcome'] === 'Unknown');
verify($store->mappings()['records']['@m-a']['phase'] === 'Deleting');
$poll();
verify(!StaticAnchor::$live && !$store->mappings()['records']);

// If recording an exit fails, the handoff marker must prevent ordinary same-version repair.
applyBatch($store, $service, [$op]);
$poll();
verify(count(StaticAnchor::$live) === 1);
$db = new \SQLite3("$dir/state.sqlite");
$db->enableExceptions(true);
$db->exec("CREATE TRIGGER outage BEFORE UPDATE ON gateway BEGIN SELECT RAISE(ABORT, 'outage'); END");
InterfaceFacts::$addresses[] = '10.40.0.3';
$failure = $service->execute('observe', (object)[]);
verify(!StaticAnchor::$live && $failure['risks'] && !$failure['protection']['complete']);
$db->exec('DROP TRIGGER outage');
$db->close();
array_pop(InterfaceFacts::$addresses);
$service = new MappingService(simulatedStore($dir));
$service->inspectCycle();
$stopped = $service->execute('observe', (object)[])['mappings'][0];
verify($stopped['phase'] === 'Stopped' && !StaticAnchor::$live);
verify($service->maintenance('disable', '{}')['accepted']);
$cleanup = ['expectedRevision' => $store->snapshot()['revision'], 'mapping' => $stopped['mapping'],
    'mappingVersion' => $stopped['mappingVersion']];
verify($service->maintenance('cleanup', json_encode($cleanup))['accepted']);
verify(!$store->mappings()['records']);
