<?php
namespace Clemon\ExternalNat;

require __DIR__ . '/../support/simulation.php';
$op = example('create-delete')[1]->request->body->upsert[0];
$peer = (object)['intent' => 'Create', 'mapping' => example('check-association')[0]->request->body->candidates[2]];
StaticAnchor::$foreign = true;
$db = new \SQLite3("$dir/state.sqlite");
$db->exec('UPDATE gateway SET register_anchors=0');
$service->execute('observe', (object)[]);
verify(!StaticAnchor::$writes);
$db->exec('UPDATE gateway SET register_anchors=1');
$db->close();
StaticAnchor::$missingHooksAt = 1;
$service->execute('observe', (object)[]);
verify(!StaticAnchor::$writes);
StaticAnchor::$foreign = false;
StaticAnchor::$missingHooksAt = 1;
$reply = applyBatch($store, $service, [$op, $peer]);
verify(array_column($reply['results'], 'outcome') === ['Rejected', 'Rejected'] && !StaticAnchor::$writes);
applyBatch($store, $service, [$op]);
StaticAnchor::$missingHooksAt = 2;
$reply = applyBatch($store, $service, [$peer], ['m-a']);
verify(array_column($reply['results'], 'outcome') === ['Deleted', 'Rejected'] && !StaticAnchor::$live);
applyBatch($store, $service, [$op]);
$observe = fn() => $service->execute('observe', (object)[])['changeToken'];
$token = $observe();
$denied = clone $peer;
$denied->mapping = clone $peer->mapping;
$denied->mapping->externalPort = 8888;
InterfaceFacts::$addresses[] = '10.40.0.4';
verify(applyBatch($store, $service, [$denied])['results'][0]['outcome'] === 'Rejected');
array_pop(InterfaceFacts::$addresses);
verify($token && $observe() !== $token);
$token = $observe();
InterfaceFacts::$failBinding = true;
verify(applyBatch($store, $service, [$denied])['results'][0]['outcome'] === 'Rejected');
verify(!InterfaceFacts::$failBinding && $token && $observe() !== $token);
$token = $observe();
RuntimeReader::$failOn = 1;
$service->inspectCycle();
verify($token && $observe() !== $token);
$token = $observe();
$live = StaticAnchor::$live;
StaticAnchor::$live = [];
mkdir($dir . '.lock.hint.new');
try {
    applyBatch($store, $service, [$denied]);
    verify($token && !$store->hint->token($store->snapshot()['revision']));
} finally {
    rmdir($dir . '.lock.hint.new');
}
StaticAnchor::$live = $live;
$service->inspectCycle();
verify($observe() !== $token);
echo "Shared outage latch, partial observations and failed hint writes passed\n";

$db = new \SQLite3("$dir/state.sqlite");
$db->exec("CREATE TRIGGER fail_retry BEFORE INSERT ON declarations WHEN instr(NEW.payload, 'retry') > 0
    BEGIN SELECT RAISE(ABORT, 'retry'); END");
StaticAnchor::$live = [];
StaticAnchor::$failLoads = 1;
rejects(fn() => $service->inspectCycle());
verify($store->hint->get()['failure'] && $store->mappings()['records']['@m-a']['withdraw']);
$db->exec('DROP TRIGGER fail_retry');
$service = new MappingService($store);
$writes = StaticAnchor::$writes;
$service->inspectCycle();
$row = $store->mappings()['records']['@m-a'];
verify(!$row['withdraw'] && $row['retry']['failures'] === 1 && $row['retry']['due'] >= time() + 59);
verify(StaticAnchor::$writes === $writes && !$store->hint->get()['failure']);
applyBatch($store, $service, [], ['m-a']);
configure($store, $service, ['maxEndpoints' => 0]);
applyBatch($store, $service, [$op]);
configure($store, $service, ['maxEndpoints' => 2]);
StaticAnchor::$disableAfterLoad = true;
rejects(fn() => $service->inspectCycle());
verify(!StaticAnchor::$disableAfterLoad && $store->hint->get()['failure'] && !$store->hint->get()['token']);
applyBatch($store, $service, [], ['m-a']);
echo "Failed repair settlement, restart and recalculation failure passed\n";

applyBatch($store, $service, [$op, $peer]);
$state = $store->mappings();
$state['audit'] = str_repeat('a', 64);
$state['rollbackId'] = str_repeat('b', 32);
$state = $store->locked(fn() => $store->saveMappings($state));
StaticAnchor::$modified['@m-a'] = [[
    'protocol' => 'TCP', 'kind' => 'Rdr', 'destination' => '10.40.0.2', 'destinationPort' => 9443,
    'device' => 'vtnet2', 'translation' => ['address' => '10.50.0.10', 'port' => 443],
]];
$db->exec("CREATE TRIGGER outage BEFORE UPDATE ON gateway BEGIN SELECT RAISE(ABORT, 'outage'); END");
StaticAnchor::$failLoads = 1;
rejects(fn() => $service->acknowledgeRollback($state['revision'], $state['rollbackId']));
verify(!StaticAnchor::$failLoads && StaticAnchor::$modified && $store->mappings() === $state);
rejects(fn() => (new MappingService($store))->retryWithdrawals());
verify(!StaticAnchor::$modified && array_keys(StaticAnchor::$live) === ['@m-c'] && $store->mappings() === $state);
$db->exec('DROP TRIGGER outage');
$db->close();
verify(!$service->retryWithdrawals()['risks']);
$after = $store->mappings();
verify(count($after['incidents']) === 1 && $after['rollbackId'] === $state['rollbackId']
    && $after['records']['@m-a']['phase'] === 'Stopped' && !$after['records']['@m-a']['withdraw']);
echo "Acknowledgement incident and manual withdrawal through SQLite outage passed\n";
