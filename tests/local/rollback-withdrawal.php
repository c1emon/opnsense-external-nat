<?php
namespace Clemon\ExternalNat;

require __DIR__ . '/../support/simulation.php';

// A damaged rollback must block recovery without blocking a verified withdrawal.
$op = example('create-delete')[1]->request->body->upsert[0];
$peer = (object)['intent' => 'Create', 'mapping' => example('check-association')[0]->request->body->candidates[2]];
verify(array_column(applyBatch($store, $service, [$op, $peer])['results'], 'outcome') === ['Accepted', 'Accepted']);

// A failed deletion remains actionable. Neither retry path may settle it or disturb its live peer.
StaticAnchor::$failLoads = 1;
applyBatch($store, $service, [], ['m-c']);
$deleting = $store->mappings();
$live = StaticAnchor::$live;
verify($deleting['records']['@m-c']['withdraw'] && count($live) === 2);
$writes = StaticAnchor::$writes;
$unknown = ['status' => 503, 'code' => 'EvidenceIncomplete'];
$restriction = MappingRecovery::restriction($deleting['records']['@m-c']);
$stale = ['mappingVersion' => '0'] + $restriction;
$active = MappingRecovery::restriction($deleting['records']['@m-a']);
// Only an isolated rollback error qualifies. Incomplete or unresolved handoffs must still block.
foreach (['{', '{"incomplete":true,"rollback":[]}', '{"unexpected":{},"rollback":[]}',
    '{"@m-a":{"deviations":[]},"rollback":[]}', json_encode(['rollback' => [], '@m-c' => $stale]),
    json_encode(['rollback' => [], '@m-a' => $active])] as $raw) {
    file_put_contents("$dir.lock", $raw);
    verify(ManagementRequest::execute($store, 'retry', '{}')['error'] === $unknown);
    rejects($service->inspectCycle(...));
    verify(StaticAnchor::$writes === $writes && StaticAnchor::$live === $live);
    verify($store->mappings() === $deleting && file_get_contents("$dir.lock") === $raw);
}
file_put_contents("$dir.lock", '{"rollback":[]}');
verify(ManagementRequest::execute($store, 'status', '')['error'] === ['status' => 503, 'code' => 'StateInvalid']);
verify(StaticAnchor::$writes === $writes && StaticAnchor::$live === $live);
StaticAnchor::$failLoads = 1;
verify(ManagementRequest::execute($store, 'retry', '{}')['error'] === $unknown);
verify(StaticAnchor::$writes === $writes + 1 && StaticAnchor::$live === $live);
verify($store->mappings() === $deleting && file_get_contents("$dir.lock") === '{"rollback":[]}');
foreach ([$service->retryWithdrawals(...), $service->inspectCycle(...)] as $retry) {
    StaticAnchor::$live = $live;
    $raw = json_encode(['rollback' => [], '@m-c' => $restriction], JSON_THROW_ON_ERROR);
    file_put_contents("$dir.lock", $raw);
    try {
        $retry();
        verify(false, 'Unconfirmed withdrawal accepted');
    } catch (StateInvalid) {
        verify(StaticAnchor::$live === ['@m-a' => $live['@m-a']]);
        verify($store->mappings() === $deleting && file_get_contents("$dir.lock") === $raw);
    }
}
file_put_contents("$dir.lock", '');
$service->inspectCycle();
verify(!isset($store->mappings()['records']['@m-c']));

// Once the disable is durable there is no signal file to drive the next withdrawal.
StaticAnchor::$failLoads = 1;
verify($service->maintenance('disable', '{}')['accepted']);
$disabled = $store->mappings();
verify($disabled['emergencyDisabled'] && !$store->disabling() && StaticAnchor::$live !== []);
file_put_contents("$dir.lock", '{"rollback":[]}');
try {
    $service->inspectCycle();
    verify(false, 'Invalid rollback consumed');
} catch (StateInvalid) {
    verify(!StaticAnchor::$live && $store->mappings() === $disabled);
    verify(file_get_contents("$dir.lock") === '{"rollback":[]}');
}

// Reset the synthetic fault and restore the mapping for a fresh disable request.
file_put_contents("$dir.lock", '');
$service->inspectCycle();
verify($service->maintenance('enable', json_encode(['expectedRevision' => $store->snapshot()['revision']]))['accepted']);
verify(applyBatch($store, $service, [['intent' => 'Restore', 'mapping' => $op->mapping]])['results'][0]['outcome'] === 'Accepted');
StaticAnchor::$modified['@m-a'] = [['protocol' => 'TCP', 'kind' => 'Rdr', 'destination' => '10.40.0.2',
    'destinationPort' => 9443, 'device' => 'vtnet2', 'translation' => ['address' => '10.50.0.10', 'port' => 443]]];
// Even an existing durable rollback cannot replace the unconfirmed handoff.
$before = $store->locked(fn() => $store->saveMappings(array_replace(
    $store->mappings(), ['audit' => str_repeat('a', 64), 'rollbackId' => str_repeat('b', 32)]
)));
file_put_contents("$dir.lock", '{"rollback":[]}');
try {
    $service->maintenance('disable', '{}');
    verify(false, 'Unconfirmed disable accepted');
} catch (StateInvalid) {
    verify($store->disabling() && !StaticAnchor::$live && $store->mappings() === $before);
}
$pending = json_decode(file_get_contents("$dir.lock"), true, 16, JSON_THROW_ON_ERROR);
verify($pending['rollback'] === [] && array_column($pending['incidents'], 'reason') === ['PortViolation']);
try {
    $service->inspectCycle();
    verify(false, 'Invalid rollback consumed');
} catch (StateInvalid) {
    verify($store->disabling() && !StaticAnchor::$live && $store->mappings() === $before);
    verify(json_decode(file_get_contents("$dir.lock"), true, 16, JSON_THROW_ON_ERROR) === $pending);
}
