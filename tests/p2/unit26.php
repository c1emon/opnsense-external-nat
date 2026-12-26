<?php
namespace Clemon\ExternalNat;
require __DIR__ . '/../support/simulation.php';
$first = example('create-delete')[1]->request->body->upsert[0];
$second = (object)['intent' => 'Create', 'mapping' => example('check-association')[0]->request->body->candidates[2]];
$conflict = ['rdr on vtnet2 inet proto tcp from any to 10.40.0.2 port = 8443 -> 10.50.0.12 port 443'];
$observe = fn() => $service->execute('observe', (object)[]);
$inspect = fn() => $service->execute('mappings', (object)[]);

applyBatch($store, $service, [$first]);
StaticAnchor::$live = [];
StaticAnchor::$nat = $conflict;
InterfaceFacts::$link = 'Down';
$before = $store->mappings();
$view = $inspect();
verify($view['risks'] && !$view['coverage']['risks'] && $view['mappings'][0]['endpoints'][0]['runtime']['result'] === 'Missing'
    && $before === $store->mappings());
$row = $observe()['mappings'][0];
verify($row['phase'] === 'Stopped' && $row['reasons'] === ['AdminConflict']);
StaticAnchor::$nat = [];
InterfaceFacts::$link = 'Up';
$service->execute('rebind', (object)[]);
verify(!StaticAnchor::$live);
applyBatch($store, $service, [], ['m-a']);

applyBatch($store, $service, [$first, $second]);
StaticAnchor::$natAfterLoad = $conflict;
$reply = applyBatch($store, $service, [], ['m-c']);
$row = $store->mappings()['records']['@m-a'];
verify($reply['results'][0]['outcome'] === 'Deleted' && !$reply['risks'] && !StaticAnchor::$live
    && $row['phase'] === 'Stopped' && $row['reason'] === 'AdminConflict' && !$row['withdraw']);
StaticAnchor::$nat = [];
applyBatch($store, $service, [], ['m-a']);

applyBatch($store, $service, [$first, $second]);
$before = $store->mappings();
InterfaceFacts::$link = 'Unknown';
RuntimeReader::$local[] = '10.50.0.10';
$view = $inspect();
verify($view['risks'] && !$view['coverage']['risks'] && $store->mappings() === $before && count(StaticAnchor::$live) === 2);
InterfaceFacts::$link = 'Up';
StaticAnchor::$nat = $conflict;
array_pop(RuntimeReader::$local);
$db = new \SQLite3($dir . '/state.sqlite');
$db->exec("CREATE TRIGGER fail_stop BEFORE UPDATE ON gateway BEGIN SELECT RAISE(ABORT, 'test'); END");
try {
    $view = $observe();
    verify($view['risks'] && array_keys(StaticAnchor::$live) === ['@m-c'] && $store->mappings() === $before);
} finally {
    $db->exec('DROP TRIGGER fail_stop');
    $db->close();
}
StaticAnchor::$nat = [];
verify(!empty($inspect()['risks']));
verify($observe()['mappings'][0]['phase'] === 'Stopped' && array_keys(StaticAnchor::$live) === ['@m-c']);
applyBatch($store, $service, [], ['m-a', 'm-c']);

applyBatch($store, $service, [$first, $second]);
StaticAnchor::$nat = $conflict;
StaticAnchor::$natAfterLoad = [str_replace('8443', '8445', $conflict[0])];
$db = new \SQLite3($dir . '/state.sqlite');
$db->exec("CREATE TRIGGER fail_stop BEFORE UPDATE ON gateway BEGIN SELECT RAISE(ABORT, 'test'); END");
try {
    verify(!empty($observe()['risks']) && !StaticAnchor::$live);
} finally {
    $db->exec('DROP TRIGGER fail_stop');
    $db->close();
}
StaticAnchor::$nat = [];
verify(array_column($observe()['mappings'], 'phase') === ['Stopped', 'Stopped']);
applyBatch($store, $service, [], ['m-a', 'm-c']);

configure($store, $service, ['maxEndpoints' => 0]);
applyBatch($store, $service, [$first]);
configure($store, $service, ['maxEndpoints' => 1]);
$before = $store->mappings();
$row = $inspect()['mappings'][0];
verify(!isset($row['waiting']) && !$row['reasons'] && $before === $store->mappings() && !StaticAnchor::$live);
verify(!isset($observe()['mappings'][0]['waiting']) && $service->needsRebind());
echo "P2 conflict timing, storage outage, independent local evidence and released slot passed\n";
