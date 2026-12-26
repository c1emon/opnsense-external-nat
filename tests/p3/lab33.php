<?php
namespace Clemon\ExternalNat;
require __DIR__ . '/../support/common.php';
[$store, $service] = guest();
$worker = fopen('/var/run/external-nat.worker', 'r');
verify($worker && flock($worker, LOCK_SH));
$op = example('create-delete')[1]->request->body->upsert[0];
$peer = (object)['intent' => 'Create', 'mapping' => example('check-association')[0]->request->body->candidates[2]];
configure($store, $service, ['rules' => [rule()], 'maxMappings' => 2, 'maxEndpoints' => 2]);
applyBatch($store, $service, [$op, $peer]);
$rows = $store->mappings()['records'];
$target = $rows['@m-c'];
verify($target['result'] === 'Succeeded');
$store->locked(function ($lock) use ($rows) {
    StaticAnchor::load(['@m-a' => $rows['@m-a']], $lock);
    return [];
});
applyBatch($store, $service, [], ['m-a']);
verify(PfObservation::emptyAnchor(RuntimeReader::pf(...)) && $service->needsRebind());
configure($store, $service, ['maxEndpoints' => 0]);
$service->execute('rebind', (object)[]);
verify(StaticAnchor::read($store->mappings()['records'])['live'] === ['@m-c' => $target]);
echo "Delete boundary and same-version repair passed\n";
foreach (['rules', 'nat'] as $type) {
    $store->locked(function () use ($type) {
        exec('/sbin/pfctl -a external-nat -F ' . $type, $output, $code);
        verify(!$code);
        return [];
    });
    $report = StaticAnchor::read($store->mappings()['records'])['reports']['@m-c']['runtime'];
    verify($report['result'] === 'Missing' && count($report['rules']) === 1);
    $service->execute('inspect', (object)[]);
    if ($type === 'rules') {
        verify($service->needsRebind());
        $service->execute('rebind', (object)[]);
        verify(StaticAnchor::read($store->mappings()['records'])['live'] === ['@m-c' => $target]);
    } else {
        verify($store->mappings()['records']['@m-c']['phase'] === 'Stopped');
        verify(PfObservation::emptyAnchor(RuntimeReader::pf(...)));
    }
}
clearLab($store, $service);
echo "Exact RDR-only repair and orphan filter containment passed\n";
