<?php
namespace Clemon\ExternalNat;
require __DIR__ . '/../support/simulation.php';

$prefix = '<171>1 2026-12-25T14:53:26+00:00 OPNsense.internal audit 29551 - [meta sequenceId="23"] ';
$attempt = $prefix . "No valid config.xml found, attempting last known config restore.\n";
$success = $prefix . "restored /conf/backup/config-1798210153.9902.xml\n";
$signal = RestoreAudit::detect($attempt . $success);
verify($signal !== null && !RestoreAudit::detect($success) && !RestoreAudit::detect($attempt));
foreach (['/conf/' => '/tmp/', '29551' => '29552', 'restored' => 'failed restoring'] as $from => $to) {
    verify(!RestoreAudit::detect($attempt . str_replace($from, $to, $success)));
}
$id = bin2hex(random_bytes(16));
$state = $store->mappings();
$state['audit'] = $signal;
$state['rollbackId'] = $id;
$state = $store->locked(fn() => $store->saveMappings($state));
file_put_contents("$dir.lock", json_encode(['rollback' => ['audit' => $signal, 'rollbackId' => $id]]));
$service->execute('recover', (object)[]);
verify(file_get_contents("$dir.lock") === '' && $state === $store->mappings());
$op = example('create-delete')[1]->request->body->upsert[0];
verify(applyBatch($store, $service, [$op])['results'][0]['outcome'] === 'Rejected');
rejects(fn() => $service->acknowledgeRollback('0', $id));
rejects(fn() => $service->acknowledgeRollback($state['revision'], 'different'));
rejects(fn() => configure($store, $service, ['maxMappings' => 5]));
InterfaceFacts::$link = 'Unknown';
rejects(fn() => $service->acknowledgeRollback($state['revision'], $id));
InterfaceFacts::$link = 'Up';
$service->acknowledgeRollback($state['revision'], $id);
verify(!$store->mappings()['rollbackId'] && $store->mappings()['audit'] === $signal && !StaticAnchor::$writes);
echo "Native restore audit matching and scoped acknowledgement passed\n";
