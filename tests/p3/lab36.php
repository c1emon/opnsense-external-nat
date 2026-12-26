<?php
namespace Clemon\ExternalNat;
require __DIR__ . '/../support/common.php';

function proc_open($command, $spec, &$pipes, $cwd, $env)
{
    global $fail;
    if ($fail && $command === ['/sbin/pfctl', '-a', 'external-nat', '-f', '-']) {
        $fail = false;
        $command = ['/usr/bin/false'];
    }
    return \proc_open($command, $spec, $pipes, $cwd, $env);
}

$fail = false;
[$store, $service] = guest();
$worker = fopen('/var/run/external-nat.worker', 'c+');
verify($worker && flock($worker, LOCK_SH));
$op = example('create-delete')[1]->request->body->upsert[0];
$peer = (object)['intent' => 'Create', 'mapping' => example('check-association')[0]->request->body->candidates[2]];
configure($store, $service, ['rules' => [rule()], 'maxMappings' => 2, 'maxEndpoints' => 2]);
applyBatch($store, $service, [$op, $peer]);
$rows = $store->mappings()['records'];
verify(count(StaticAnchor::read($rows)['live']) === 2);
$load = fn($rules) => $store->locked(function ($lock) use ($rules) {
    StaticAnchor::load($rules, $lock);
    return [];
});
$stray = $rows['@m-a'];
$stray['entry']['mappingId'] = 'foreign';
$stray['entry']['externalPort'] = 8446;
$stray['entry']['targetPort'] = 446;
$load($rows + ['foreign' => $stray]);
$pf = StaticAnchor::read($rows);
verify(!$pf['complete'] && $pf['removable']);
verify(applyBatch($store, $service, [], ['m-a'])['results'][0]['outcome'] === 'Deleted');
$keep = ['@m-c' => $rows['@m-c']];
$pf = StaticAnchor::read($keep);
verify($pf['complete'] && $pf['live'] === $keep && $store->mappings()['records'] === $keep);
echo "Guest foreign pair removed, deletion verified, peer preserved\n";
$load([]);
$fail = true;
$service->inspectCycle();
$row = $store->mappings()['records']['@m-c'];
verify(!$fail && !$row['withdraw'] && $row['retry']['failures'] === 1 && $row['retry']['due'] > time());
(new MappingService($store))->inspectCycle();
verify(PfObservation::emptyAnchor(RuntimeReader::pf(...)) && $store->mappings()['records']['@m-c'] === $row);
echo "Guest same-version repair failure retained backoff\n";
applyBatch($store, $service, [], ['m-c']);
applyBatch($store, $service, [$op]);
$state = $store->mappings();
$state['audit'] = str_repeat('a', 64);
$state['rollbackId'] = str_repeat('b', 32);
$state = $store->locked(fn() => $store->saveMappings($state));
$rules = $state['records'];
$rules['@m-a']['entry']['externalPort'] = 9443;
$load($rules);
rejects(fn() => $service->acknowledgeRollback($state['revision'], $state['rollbackId']));
$after = $store->mappings();
verify($after['rollbackId'] === $state['rollbackId'] && count($after['incidents']) === 1
    && $after['records']['@m-a']['phase'] === 'Stopped' && !$after['records']['@m-a']['withdraw']
    && PfObservation::emptyAnchor(RuntimeReader::pf(...)));
verify(applyBatch($store, $service, [], ['m-a'])['results'][0]['outcome'] === 'Deleted');
verify(!$store->mappings()['records'] && PfObservation::emptyAnchor(RuntimeReader::pf(...)));
echo "Guest rollback acknowledgement rejected, incident withdrawn and verified before cron\n";
