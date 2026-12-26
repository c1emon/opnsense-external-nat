<?php
namespace Clemon\ExternalNat;
require __DIR__ . '/../support/common.php';
[$store, $service] = guest();
$worker = fopen('/var/run/external-nat.worker', 'c+');
verify($worker && flock($worker, LOCK_SH));
configure($store, $service, ['rules' => [rule()], 'maxMappings' => 2, 'maxEndpoints' => 1]);
$op = example('create-delete')[1]->request->body->upsert[0];
$peer = (object)['intent' => 'Create', 'mapping' => example('check-association')[0]->request->body->candidates[2]];
applyBatch($store, $service, [$op, $peer]);
verify(count(StaticAnchor::read($store->mappings()['records'])['live']) === 1);
$admin = '/usr/local/opnsense/scripts/external-nat/admin.php';
$disable = "echo '{}' | php $admin emergency-disable";
$store->locked(function () use ($disable, $store) {
    exec($disable . ' 2>/dev/null', $out, $code);
    verify($code !== 0 && $store->disabling() && !$store->mappings()['emergencyDisabled']);
    return [];
});
fclose($worker);
exec('php /usr/local/opnsense/scripts/external-nat/inspect.php', $out, $code);
// A successful trigger can coalesce into another running worker. Wait for its durable result.
for ($i = 0; $i < 100; ++$i) {
    $state = $store->mappings();
    if (!$store->disabling() && $state['emergencyDisabled'] && !array_filter(array_column($state['records'], 'withdraw'))) {
        break;
    }
    usleep(200000);
}
verify(flock($worker = fopen('/var/run/external-nat.worker', 'c+'), LOCK_SH));
verify(!$code && !$store->disabling() && $state['emergencyDisabled']);
verify(array_column($state['records'], 'phase') === ['Stopped', 'Stopped']);
verify(PfObservation::emptyAnchor(RuntimeReader::pf(...)));
echo "Guest busy disable survived caller exit and independent inspection stopped live and waiting entries\n";
$body = json_encode(['expectedRevision' => $state['revision']]);
$service->maintenance('enable', $body);
verify(!count(StaticAnchor::read($state['records'])['live']));
$body = json_encode(['expectedRevision' => $store->mappings()['revision'], 'confirmRetire' => true]);
verify($service->maintenance('retire', $body)['accepted']);
clearLab($store, $service);
verify($store->mappings()['retiring'] && !$store->mappings()['records']);
echo "Guest enable preserved stops, irreversible retirement survived last deletion\n";
