<?php
namespace Clemon\ExternalNat;
require __DIR__ . '/../support/simulation.php';

$op = example('create-delete')[1]->request->body->upsert[0];
$peer = (object)['intent' => 'Create', 'mapping' => example('check-association')[0]->request->body->candidates[2]];
$revision = fn() => json_encode(['expectedRevision' => $store->mappings()['revision']]);
$disable = fn() => $service->maintenance('disable', '{}');
$enable = fn($body) => $service->maintenance('enable', $body);
rejects(fn() => $service->maintenance('retire', $revision()));
rejects(fn() => $service->maintenance('disable', '[]'));
verify(!$store->disabling());
StaticAnchor::$beforeLoad = fn() => $store->requestDisable();
$reply = applyBatch($store, $service, [$op, $peer]);
verify(array_column($reply['results'], 'outcome') === ['Accepted', 'Rejected'] && !StaticAnchor::$writes);
$state = $store->mappings();
verify($state['emergencyDisabled'] && $state['records']['@m-a']['phase'] === 'Stopped'
    && !isset($state['records']['@m-a']['retry']));
$old = $revision();
$store->locked(function () use ($disable, $store) {
    rejects($disable);
    verify($store->disabling());
    return [];
});
$service->retryWithdrawals();
verify($store->disabling() && $revision() === $old);
(new MappingService($store))->inspectCycle();
rejects(fn() => $enable($old));
verify(!$store->disabling() && $enable($revision())['accepted'] && !StaticAnchor::$live);
applyBatch($store, $service, [], ['m-a']);
StaticAnchor::$afterLoad = fn() => $store->requestDisable();
applyBatch($store, $service, [$op, $peer]);
verify($store->mappings()['emergencyDisabled'] && !StaticAnchor::$live && count($store->mappings()['records']) === 1);
echo "Batch interruption, repeated disable and stale enable handled\n";
$enable($revision());
applyBatch($store, $service, [], ['m-a']);
applyBatch($store, $service, [$op]);
$db = new \SQLite3("$dir/state.sqlite");
$db->exec("CREATE TRIGGER outage BEFORE UPDATE ON gateway BEGIN SELECT RAISE(ABORT, 'outage'); END");
rejects($disable);
verify(!StaticAnchor::$live && $store->disabling() && !$store->mappings()['emergencyDisabled']);
$view = (new MappingService($store))->execute('observe', (object)[]);
verify(!$view['protection']['complete'] && in_array('SaveFailed', array_column($view['risks'], 'reason'), true));
$db->exec('DROP TRIGGER outage');
$db->close();
(new MappingService($store))->inspectCycle();
verify($store->mappings()['emergencyDisabled'] && !$store->disabling());
StaticAnchor::$readable = false;
rejects(fn() => $enable($revision()));
StaticAnchor::$readable = true;
$enable($revision());
applyBatch($store, $service, [], ['m-a']);
applyBatch($store, $service, [$op]);
applyBatch($store, $service, [$peer]);
unset(StaticAnchor::$live['@m-a']);
StaticAnchor::$beforeLoad = fn() => $store->requestDisable();
try {
    $service->execute('rebind', (object)[]);
} catch (\RuntimeException) {
}
verify($store->mappings()['emergencyDisabled'] && !StaticAnchor::$live);
$enable($revision());
applyBatch($store, $service, [], ['m-a', 'm-c']);
applyBatch($store, $service, [$op, $peer]);
$db = new \SQLite3("$dir/state.sqlite");
$rules = $db->querySingle('SELECT rules FROM authorization');
$db->exec("UPDATE authorization SET rules='broken'");
rejects(fn() => $store->mappings());
StaticAnchor::$readable = false;
$view = $service->execute('observe', (object)[]);
verify(count($view['mappings']) === 2 && !$view['coverage']['runtime'] && $view['changeToken'] === null);
StaticAnchor::$readable = true;
$reply = $service->execute('apply', (object)['expectedRevision' => $store->mappings(true)['revision'],
    'upsert' => [], 'delete' => ['m-c']]);
verify($reply['results'][0]['outcome'] === 'Deleted' && array_keys(StaticAnchor::$live) === ['@m-a']);
mkdir($dir . '.lock.disable');
$reply = $disable();
verify($reply['accepted'] && $reply['risks'] && !$reply['protection']['complete'] && !StaticAnchor::$live);
verify($db->querySingle('SELECT rules FROM authorization') === 'broken');
rmdir($dir . '.lock.disable');
$db->exec("UPDATE authorization SET rules='" . \SQLite3::escapeString($rules) . "'");
$db->close();
$enable($revision());
applyBatch($store, $service, [], ['m-a']);
applyBatch($store, $service, [$op]);
StaticAnchor::$failLoads = 1;
$retire = $service->maintenance('retire', json_encode(['expectedRevision' => $store->mappings()['revision'], 'confirmRetire' => true]));
verify($retire['accepted'] && $retire['risks'] && StaticAnchor::$live);
(new MappingService($store))->inspectCycle();
verify(!StaticAnchor::$live);
$disable();
StaticAnchor::$modified['@m-a'] = [[
    'protocol' => 'TCP', 'kind' => 'Rdr', 'destination' => '10.40.0.2', 'destinationPort' => 9443,
    'device' => 'vtnet2', 'translation' => ['address' => '10.50.0.10', 'port' => 443],
]];
$writes = StaticAnchor::$writes;
rejects(fn() => $enable($revision()));
verify(count($store->mappings()['incidents']) === 1 && StaticAnchor::$writes === $writes);
(new MappingService($store))->inspectCycle();
applyBatch($store, $service, [], ['m-a']);
$disable();
$enable($revision());
verify(applyBatch($store, $service, [$op])['results'][0]['outcome'] === 'Rejected' && $store->mappings()['retiring']);
echo "Storage failure, PF failure, verified empty enable and retirement passed\n";
