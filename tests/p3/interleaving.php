<?php
namespace Clemon\ExternalNat;

function fileperms(string $path): int|false
{
    global $fault;
    if (!empty($fault) && str_ends_with($path, '/state.sqlite') && --$fault === 0) {
        throw new \RuntimeException('Independent read unavailable');
    }
    return \fileperms($path);
}
require __DIR__ . '/../support/simulation.php';
$op = example('create-delete')[1]->request->body->upsert[0];
$peer = (object)['intent' => 'Create', 'mapping' => example('check-association')[0]->request->body->candidates[2]];
applyBatch($store, $service, [$op]);
$db = new \SQLite3("$dir/state.sqlite");
$db->exec("CREATE TRIGGER abort_delete BEFORE UPDATE ON gateway BEGIN SELECT RAISE(ABORT, 'delete'); END");
$base = $store->snapshot()['revision'];
$fault = 3;
$reply = $service->execute('apply', (object)['expectedRevision' => $base, 'delete' => ['m-a'], 'upsert' => []]);
verify(!$fault && !StaticAnchor::$live && $reply['risks'] && $reply['results'][0]['outcome'] === 'Unknown');
$db->exec('DROP TRIGGER abort_delete');
$db->close();
$service->execute('inspect', (object)[]);
$service->execute('rebind', (object)[]);
verify(!StaticAnchor::$live && $store->mappings()['records']['@m-a']['phase'] === 'Stopped');
applyBatch($store, $service, [], ['m-a']);
applyBatch($store, $service, [$op]);
$token = $service->execute('observe', (object)[])['changeToken'];
StaticAnchor::$readable = false;
applyBatch($store, $service, [$peer]);
verify($token && !$store->hint->token($store->snapshot()['revision']));
StaticAnchor::$readable = true;
$token = $service->execute('observe', (object)[])['changeToken'];
$rules = StaticAnchor::$live;
StaticAnchor::$live = [];
$denied = clone $peer;
$denied->mapping = clone $peer->mapping;
$denied->mapping->externalPort = 8888;
verify(applyBatch($store, $service, [$denied])['results'][0]['outcome'] === 'Rejected');
verify($token && !$store->hint->token($store->snapshot()['revision']));
StaticAnchor::$live = $rules;
StaticAnchor::$modifyAt = 2;
StaticAnchor::$lateRules = ['@m-a' => [[
    'protocol' => 'TCP', 'kind' => 'Rdr', 'destination' => '10.40.0.2', 'destinationPort' => 9443,
    'device' => 'vtnet2', 'translation' => ['address' => '10.50.0.10', 'port' => 443],
]]];
verify(applyBatch($store, $service, [$peer])['results'][0]['outcome'] === 'Rejected');
verify(!StaticAnchor::$live && !$store->mappings()['records']['@m-a']['withdraw'] && count($store->mappings()['incidents']) === 1);
$state = $store->mappings();
$state['audit'] = str_repeat('a', 64);
$state['rollbackId'] = str_repeat('b', 32);
$state = $store->locked(fn() => $store->saveMappings($state));
StaticAnchor::$live = $rules;
rejects(fn() => $service->acknowledgeRollback($state['revision'], $state['rollbackId']));
verify($store->mappings() === $state && StaticAnchor::$live === $rules);
echo "Uncertain revocation, intermediate token, late incident and rollback protection passed\n";
