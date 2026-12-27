<?php
namespace Clemon\ExternalNat;
require __DIR__ . '/../support/simulation.php';

$op = example('create-delete')[1]->request->body->upsert[0];
$peer = (object)['intent' => 'Create', 'mapping' => example('check-association')[0]->request->body->candidates[2]];
applyBatch($store, $service, [$op, $peer]);
$observe = fn() => (new MappingService($store))->execute('observe', (object)[]);
foreach ($store->mappings()['records'] as $key => $row) {
    $entry = $row['entry'];
    $bad[$key] = [['protocol' => 'TCP', 'kind' => 'Rdr', 'destination' => $entry['externalAddress'],
        'destinationPort' => $entry['externalPort'] + 1000, 'device' => 'vtnet2',
        'translation' => ['address' => $entry['targetAddress'], 'port' => $entry['targetPort']]]];
}
$bad['@m-a'][] = array_replace($bad['@m-a'][0], ['destinationPort' => 9555, 'device' => 'vtnet3']);
StaticAnchor::$modified['@m-c'] = [['protocol' => 'TCP', 'kind' => 'Filter', 'destination' => '10.50.0.99', 'destinationPort' => 443]];
$observe();
$row = $store->mappings()['records']['@m-c'];
verify($row['reason'] === 'TargetMismatch' && $row['deviations'][0]['targetAddress'] === '10.50.0.99'
    && $row['deviations'][0]['address'] === null && $row['deviations'][0]['withdrawal'] === 'Verified');
StaticAnchor::$modified = $bad;
StaticAnchor::$failLoads = 5;
$events = $observe()['protection']['incidents'];
verify(count($events) === 2 && $events[0]['mappingIds'] === ['m-a', 'm-c']
    && $events[1]['mappingIds'] === ['m-a'] && $events[1]['reason'] === 'IsolationViolation');
$revision = $store->mappings()['revision'];
StaticAnchor::$modified['@m-a'] = array_reverse($bad['@m-a']);
verify($observe()['protection']['incidents'] === $events);
verify($store->mappings()['revision'] === $revision && $store->mappings()['records']['@m-c']['reason'] === 'TargetMismatch');
StaticAnchor::$failLoads = 0;
verify($observe()['protection']['incidents'] === $events && !StaticAnchor::$live);
$state = $store->mappings();
$items = $state['incidents'][$events[0]['eventId']]['items'];
verify(count($items) === 3 && array_column($items, 'verified') === [true, true, true]);
StaticAnchor::$modified = $bad;
verify(count($observe()['protection']['incidents']) === 4);
StaticAnchor::$foreign = true;
StaticAnchor::$foreignRules = [
    ['protocol' => 'TCP', 'kind' => 'Rdr', 'device' => 'vtnet2', 'tag' => 'extra', 'source' => 'any',
        'destination' => '10.40.0.3', 'destinationPort' => 8443, 'translation' => ['address' => '10.50.0.99', 'port' => 443]],
    ['protocol' => 'TCP', 'kind' => 'Filter', 'device' => 'vtnet2', 'label' => 'another', 'tagged' => 'extra', 'quick' => true,
        'source' => '192.0.2.1', 'destination' => '10.50.0.99', 'destinationPort' => 443],
];
StaticAnchor::$foreignRules[] = array_replace(StaticAnchor::$foreignRules[1], ['source' => '192.0.2.2']);
StaticAnchor::$failLoads = 5;
$observe();
$all = $store->mappings()['incidents'];
verify(count($all) === 5 && end($all)['items'][0]['pass'] === StaticAnchor::$foreignRules[1]);
verify(count(end($all)['items']) === 2);
$revision = $store->mappings()['revision'];
StaticAnchor::$foreignRules = array_reverse(StaticAnchor::$foreignRules);
$observe();
verify($store->mappings()['revision'] === $revision && $store->mappings()['incidents'] === $all);
StaticAnchor::$failLoads = 0;
StaticAnchor::$foreign = false;
StaticAnchor::$foreignRules = [];
applyBatch($store, $service, [], ['m-a', 'm-c']);
verify(!$store->mappings()['records'] && count($observe()['protection']['incidents']) === 5);
echo "Grouped incidents, split reasons, reordered evidence, recurrence and last deletion passed\n";
StaticAnchor::$foreign = true;
StaticAnchor::$foreignRules = [['protocol' => 'TCP', 'kind' => 'Filter', 'destination' => '10.50.0.99', 'destinationPort' => 443]];
StaticAnchor::$failLoads = 4;
$view = $observe();
$orphan = $store->mappings()['orphans'][0];
verify($orphan['targetAddress'] === '10.50.0.99' && $orphan['externalPort'] === null
    && $view['risks'][0]['deviations'] === [$orphan] && count($view['protection']['incidents']) === 5);
StaticAnchor::$foreign = false;
StaticAnchor::$foreignRules = [];
verify(!$observe()['risks'] && !$store->mappings()['orphans']);
echo "Orphan filter risk retained while unresolved and cleared after verification\n";
$db = new \SQLite3("$dir/state.sqlite");
$db->exec("UPDATE protection SET orphans='[42]'");
rejects(fn() => $store->mappings());
$db->exec("UPDATE protection SET orphans='[]'");
$broken = $store->mappings()['incidents'];
$broken[array_key_first($broken)]['items'][0]['expected'] = 'invalid';
rejects(fn() => StateStore::publicIncidents($broken));
$db->exec("CREATE TRIGGER outage BEFORE UPDATE ON gateway BEGIN SELECT RAISE(ABORT, 'outage'); END");
StaticAnchor::$foreign = true;
foreach (['10.50.0.88', '10.50.0.89'] as $target) {
    StaticAnchor::$foreignRules = [['protocol' => 'TCP', 'kind' => 'Filter', 'destination' => $target, 'destinationPort' => 443]];
    $view = $observe();
}
verify(count($view['risks'][0]['deviations']) === 2);
$db->exec('DROP TRIGGER outage');
$db->close();
echo "Invalid evidence rejected, both volatile targets retained during storage outage\n";
