<?php
namespace Clemon\ExternalNat;
require __DIR__ . '/../support/common.php';
[$store, $service] = guest();
$worker = fopen('/var/run/external-nat.worker', 'c+');
verify($worker && flock($worker, LOCK_SH));
configure($store, $service, ['rules' => [rule()], 'maxMappings' => 2, 'maxEndpoints' => 2]);
$op = example('create-delete')[1]->request->body->upsert[0];
$peer = (object)['intent' => 'Create', 'mapping' => example('check-association')[0]->request->body->candidates[2]];
applyBatch($store, $service, [$op, $peer]);
$rules = $store->mappings()['records'];
verify(count(StaticAnchor::read($rules)['live']) === 2);
foreach ($rules as &$row) {
    $row['entry']['externalPort'] += 1000;
}
unset($row);
$store->locked(function ($lock) use ($rules) {
    StaticAnchor::load($rules, $lock);
    return [];
});
$view = $service->execute('observe', (object)[]);
$events = $view['protection']['incidents'];
verify(count($events) === 1 && $events[0]['mappingIds'] === ['m-a', 'm-c']);
verify(PfObservation::emptyAnchor(RuntimeReader::pf(...)));
clearLab($store, $service);
verify(StateStore::publicIncidents($store->mappings()['incidents']) === $events);
echo "Guest two wrong ports grouped, withdrawn and retained after deletion\n";
$store->locked(function ($lock) use ($rules) {
    StaticAnchor::load($rules, $lock);
    return [];
});
$view = $service->execute('observe', (object)[]);
$all = $view['protection']['incidents'];
verify(count($all) === 2 && $all[1]['reason'] === 'PortViolation' && $all[1]['mappingIds'] === []);
verify(PfObservation::emptyAnchor(RuntimeReader::pf(...)));
verify($store->recoverStorage()['incidents'][$all[1]['eventId']]['items'][0]['verified']);
echo "Guest unrequested orphan pairs contained and incident retained without mapping IDs\n";
