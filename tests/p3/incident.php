<?php
namespace Clemon\ExternalNat;
require __DIR__ . '/../support/simulation.php';

$op = example('create-delete')[1]->request->body->upsert[0];
$peer = (object)['intent' => 'Create', 'mapping' => example('check-association')[0]->request->body->candidates[2]];
applyBatch($store, $service, [$op, $peer]);
StaticAnchor::$modified['@m-a'] = [[
    'protocol' => 'TCP', 'kind' => 'Rdr', 'destination' => '10.40.0.2', 'destinationPort' => 9443,
    'device' => 'vtnet2', 'translation' => ['address' => '10.50.0.10', 'port' => 443],
]];
$db = new \SQLite3("$dir/state.sqlite");
$db->exec("CREATE TRIGGER outage BEFORE UPDATE ON gateway BEGIN SELECT RAISE(ABORT, 'outage'); END");
$observe = fn() => (new MappingService($store))->execute('observe', (object)[]);
$view = $observe();
$events = $view['protection']['incidents'];
verify(count($events) === 1 && $events[0]['reason'] === 'PortViolation' && $events[0]['mappingIds'] === ['m-a']);
verify($view['mappings'][0]['phase'] === 'Active' && $view['mappings'][0]['reasons'] === ['PortViolation', 'RecoveryBlocked']);
verify($view['mappings'][0]['deviations'][0]['externalPort'] === 9443);
verify(in_array('SaveFailed', array_column($view['risks'], 'reason'), true));
verify(array_keys(StaticAnchor::$live) === ['@m-c'] && $observe()['protection']['incidents'] === $events);
$db->exec('DROP TRIGGER outage');
$db->close();
$view = $observe();
verify($view['mappings'][0]['phase'] === 'Stopped' && $view['protection']['incidents'] === $events);
applyBatch($store, $service, [], ['m-a', 'm-c']);
verify(!$store->mappings()['records'] && $observe()['protection']['incidents'] === $events);
verify(applyBatch($store, $service, [$op])['results'][0]['outcome'] === 'Rejected' && !StaticAnchor::$live);
echo "Incident survived failed persistence, retry and last declaration deletion\n";
