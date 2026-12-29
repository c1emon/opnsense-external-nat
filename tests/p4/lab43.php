<?php
namespace Clemon\ExternalNat;
require __DIR__ . '/https.php';

function current(): object
{
    global $store;
    return (object)['expectedRevision' => $store->mappings()['revision']];
}

configure($store, $service, ['rules' => [rule()], 'maxMappings' => 2, 'maxEndpoints' => 2]);
$op = example('create-delete')[1]->request->body->upsert[0];
applyBatch($store, $service, [$op]);
foreach (['read', 'write', 'settings', 'limited'] as $role) {
    callApi($role, 'maintenance/disable', (object)[], 403);
}
callApi('maintenance', 'v1/apply', (object)[], 403);
callApi('maintenance', 'maintenance/disable', current(), 400);
verify((bool)StaticAnchor::read($store->mappings()['records'])['live']);
echo "Guest separate Maintenance, managed Write and native readonly checks passed\n";
$store->locked(function () use ($store) {
    $state = $store->mappings();
    $state['audit'] = str_repeat('a', 64);
    $state['rollbackId'] = str_repeat('b', 32);
    return $store->saveMappings($state);
});
$old = current();
$reply = callApi('maintenance', 'maintenance/disable', (object)[]);
verify($reply['accepted'] && $reply['protection']['emergencyDisabled'] && !$reply['risks']);
callApi('maintenance', 'maintenance/enable', $old, 409);
$body = current();
$row = $store->mappings()['records']['@m-a'];
unset($row['entry']['metadata']);
$body->mapping = (object)$row['entry'];
$body->mappingVersion = $row['mappingVersion'];
verify(callApi('maintenance', 'maintenance/cleanup', $body)['accepted']);
verify(!$store->mappings()['records']);
callApi('maintenance', 'maintenance/cleanup', $body, 409);
verify(callApi('maintenance', 'maintenance/enable', current())['accepted']);
$rollback = $store->mappings()['rollbackId'];
verify($rollback !== null);
$body = current();
$body->confirmRetire = true;
callApi('maintenance', 'maintenance/retire', $body, 409);
verify(!$store->mappings()['retiring']);
verify($service->acknowledgeRollback($body->expectedRevision, $rollback)['acknowledged'] === $rollback);
$history = file_get_contents('/usr/local/var/external-nat/state.sqlite');
function retire(): void
{
    $body = current();
    $body->confirmRetire = true;
    verify(callApi('maintenance', 'maintenance/retire', $body)['protection']['retiring']);
}
retire();
echo "Guest HTTPS maintenance under native rollback, stale requests and irreversible retirement confirmed\n";
// In this isolated guest only, simulate the administrator restoring a pre-retirement database.
$worker = fopen('/var/run/external-nat.worker', 'c+');
verify(flock($worker, LOCK_SH));
$store->locked(function () use ($history) {
    verify(file_put_contents('/usr/local/var/external-nat/state.sqlite', $history) === strlen($history));
    return [];
});
verify(!$store->mappings()['retiring']);
verify(callApi('maintenance', 'maintenance/disable', (object)[])['accepted']);
retire();
verify($store->mappings()['emergencyDisabled'] && $store->mappings()['retiring']);
echo "Isolated historical restore re-applied both administrative restrictions\n";
