<?php
namespace Clemon\ExternalNat;
require __DIR__ . '/../support/simulation.php';

$op = example('create-delete')[1]->request->body->upsert[0];
$peer = (object)['intent' => 'Create', 'mapping' => example('check-association')[0]->request->body->candidates[2]];
applyBatch($store, $service, [$op, $peer]);
function identity(array $state, string $id): array
{
    $row = $state['records']['@' . $id];
    unset($row['entry']['metadata']);
    return ['mapping' => $row['entry'], 'mappingVersion' => $row['mappingVersion'], 'expectedRevision' => $state['revision']];
}
$clean = fn($data) => $service->maintenance('cleanup', json_encode($data));
rejects(fn() => $clean(identity($store->mappings(), 'm-a')));
StaticAnchor::$failLoads = 2;
verify((bool)$service->maintenance('disable', '{}')['risks']);
$a = identity($store->mappings(), 'm-a');
rejects(fn() => $clean(['mappingVersion' => '123456'] + $a));
rejects(fn() => $clean(['expectedRevision' => '0'] + $a));
foreach (['metadata' => (object)[], 'targetPort' => 1, 'mappingId' => '*'] as $field => $value) {
    $bad = $a;
    $bad['mapping'][$field] = $value;
    rejects(fn() => $clean($bad));
}
$db = new \SQLite3("$dir/state.sqlite");
$rules = $db->querySingle('SELECT rules FROM authorization');
$db->exec("UPDATE authorization SET rules='broken'");
$db->exec("CREATE TRIGGER outage BEFORE UPDATE ON gateway BEGIN SELECT RAISE(ABORT, 'outage'); END");
$writes = StaticAnchor::$writes;
rejects(fn() => $clean($a));
verify($writes === StaticAnchor::$writes);
$db->exec('DROP TRIGGER outage');
$db->exec("UPDATE authorization SET rules='" . \SQLite3::escapeString($rules) . "'");
$db->close();
unset(StaticAnchor::$live['@m-a']);
$reply = $clean($a);
verify($reply['accepted'] && $reply['risks'] && array_keys($store->mappings()['records']) === ['@m-c']
    && array_keys(StaticAnchor::$live) === ['@m-c']);
rejects(fn() => $clean($a));
$reply = $clean(identity($store->mappings(), 'm-c'));
verify($reply['accepted'] && $reply['risks'] && $store->mappings()['records']['@m-c']['phase'] === 'Deleting');
StaticAnchor::$failLoads = 0;
(new MappingService($store))->inspectCycle();
verify(!$store->mappings()['records'] && !StaticAnchor::$live);
$service->maintenance('enable', json_encode(['expectedRevision' => $store->mappings()['revision']]));
applyBatch($store, $service, [$op]);
$service->maintenance('disable', '{}');
rejects(fn() => $clean(['expectedRevision' => $store->mappings()['revision']] + $a));
verify(isset($store->mappings()['records']['@m-a']));
echo "Stale identity, scoped orphan cleanup, pending peer and failed removal passed\n";
$service->maintenance('enable', json_encode(['expectedRevision' => $store->mappings()['revision']]));
applyBatch($store, $service, [$peer]);
$service->maintenance('disable', '{}');
StaticAnchor::$modified['@m-c'] = [[
    'protocol' => 'TCP', 'kind' => 'Rdr', 'destination' => '10.40.0.2', 'destinationPort' => 9443,
    'device' => 'vtnet2', 'translation' => ['address' => '10.50.0.10', 'port' => 443],
]];
$reply = $clean(identity($store->mappings(), 'm-a'));
verify($reply['risks'] && count($reply['protection']['incidents']) === 1
    && array_keys($store->mappings()['records']) === ['@m-c']);
StaticAnchor::$modified['@m-c'][0]['destinationPort'] = 9999;
StaticAnchor::$modifyAt = 2;
StaticAnchor::$lateRules = [];
$reply = $clean(identity($store->mappings(), 'm-c'));
verify(count($reply['protection']['incidents']) === 2 && !$store->mappings()['records']);
echo "First-sample peer and transient target violations survived cleanup\n";
