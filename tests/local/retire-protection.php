<?php
namespace Clemon\ExternalNat;

require __DIR__ . '/../support/simulation.php';

$retire = fn() => $service->maintenance('retire', json_encode([
    'expectedRevision' => $store->snapshot()['revision'], 'confirmRetire' => true,
]));
$blocked = static function () use ($store, $retire): void {
    $before = $store->mappings();
    try {
        $retire();
        verify(false, 'Retirement must preserve the resolution path');
    } catch (\DomainException $e) {
        verify($e->getMessage() === 'PendingOperation');
    }
    verify(!$before['retiring'] && $store->mappings() === $before);
};
$op = example('create-delete')[1]->request->body->upsert[0];
verify(applyBatch($store, $service, [$op])['results'][0]['outcome'] === 'Accepted');
$rollback = str_repeat('b', 32);
$store->locked(fn() => $store->saveMappings(array_replace(
    $store->mappings(), ['audit' => str_repeat('a', 64), 'rollbackId' => $rollback]
)));
$blocked();
verify(StaticAnchor::$live !== []);
$disabled = $service->maintenance('disable', '{}');
verify($disabled['accepted'] && !StaticAnchor::$live && $store->mappings()['rollbackId'] === $rollback);
$ack = $service->acknowledgeRollback($disabled['revision'], $rollback);
verify($service->maintenance('enable', json_encode(['expectedRevision' => $ack['revision']]))['accepted']);

verify(applyBatch($store, $service, [['intent' => 'Restore', 'mapping' => $op->mapping]])['results'][0]['outcome'] === 'Accepted');
StaticAnchor::$readable = false;
$blocked();
verify(StaticAnchor::$live !== []);
$disabled = $service->maintenance('disable', '{}');
verify($disabled['accepted'] && $disabled['risks'] && !$store->mappings()['retiring']);
StaticAnchor::$readable = true;
$clean = $service->retryWithdrawals();
verify(!$clean['risks'] && !StaticAnchor::$live);
verify($service->maintenance('enable', json_encode(['expectedRevision' => $clean['revision']]))['accepted']);
verify(applyBatch($store, $service, [['intent' => 'Restore', 'mapping' => $op->mapping]])['results'][0]['outcome'] === 'Accepted');

// An emergency request arriving during preflight takes precedence even when the read fails.
StaticAnchor::$onRead = static function () use ($store): void {
    StaticAnchor::$onRead = null;
    StaticAnchor::$disabledOnce = true;
    verify($store->requestDisable());
};
try {
    $retire();
    verify(false, 'Concurrent disable lost');
} catch (\DomainException $e) {
    verify($e->getMessage() === 'RevisionConflict');
}
$disabled = $store->mappings();
verify(!$disabled['retiring'] && $disabled['emergencyDisabled'] && !$store->disabling() && !StaticAnchor::$live);
verify($service->maintenance('enable', json_encode(['expectedRevision' => $disabled['revision']]))['accepted']);
verify(applyBatch($store, $service, [['intent' => 'Restore', 'mapping' => $op->mapping]])['results'][0]['outcome'] === 'Accepted');

// Direct retirement must catch an unobserved port violation while Resume is still available.
$live = StaticAnchor::$live;
StaticAnchor::$modified['@m-a'] = [['protocol' => 'TCP', 'kind' => 'Rdr', 'destination' => '10.40.0.2',
    'destinationPort' => 9443, 'device' => 'vtnet2', 'translation' => ['address' => '10.50.0.10', 'port' => 443]]];
$detect = static function () use ($store, $retire): string {
    verify(!$store->mappings()['incidents']);
    try {
        $retire();
        verify(false, 'Retirement ignored drift');
    } catch (\DomainException $e) {
        verify($e->getMessage() === 'PendingOperation');
    }
    $state = $store->mappings();
    verify(!$state['retiring'] && !StaticAnchor::$live && count($state['incidents']) === 1);
    $id = array_key_first($state['incidents']);
    verify($state['incidents'][$id]['reason'] === 'PortViolation');
    return $id;
};
$event = $detect();
verify($store->mappings()['records']['@m-a']['phase'] === 'Stopped');
$blocked();
verify($service->maintenance('disable', '{}')['accepted']);
verify(applyBatch($store, $service, [], ['m-a'])['results'][0]['outcome'] === 'Deleted');
$blocked();
$reply = $service->execute('resume', (object)['eventId' => $event, 'expectedRevision' => $store->snapshot()['revision']]);
verify($reply['outcome'] === 'Resolved' && !$store->mappings()['incidents']);
// A stale pair left after deletion must be recorded even when the database is empty.
StaticAnchor::$live = $live;
$event = $detect();
$reply = $service->execute('resume', (object)['eventId' => $event, 'expectedRevision' => $store->snapshot()['revision']]);
verify($reply['outcome'] === 'Resolved' && !$store->mappings()['incidents']);
verify($retire()['accepted'] && $store->mappings()['retiring']);
StaticAnchor::$readable = false;
verify($retire()['accepted'] && $store->mappings()['retiring']);
