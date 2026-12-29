<?php
namespace Clemon\ExternalNat;

require __DIR__ . '/../support/sharing.php';

$retry = static fn($raw = '{}') => ManagementRequest::execute($store, 'retry', $raw);
$maintain = static fn($action, $body = []) => $service->maintenance($action, json_encode((object)$body, JSON_THROW_ON_ERROR));
$conflict = static function ($action, $body, $code) use ($maintain): void {
    try {
        $maintain($action, $body);
    } catch (\DomainException $error) {
        verify($error->getMessage() === $code);
        return;
    }
    verify(false, 'Expected maintenance conflict');
};

InterfaceFacts::$addresses = ['10.40.0.2'];
configure($store, $service, ['rules' => [['addressTypes' => ['Static', 'Dynamic']] + rule()]]);
$static = example('create-delete')[1]->request->body->upsert[0];
$dynamic = ['mappingId' => 'orphan', 'externalPort' => 8445, 'targetPort' => 444, 'addressType' => 'Dynamic'] + (array)$static->mapping;
unset($dynamic['externalAddress'], $dynamic['metadata']);
$reply = applyBatch($store, $service, [$static, ['intent' => 'Create', 'mapping' => $dynamic]]);
verify(array_column($reply['results'], 'outcome') === ['Accepted', 'Accepted']);

// Even a stabilized address must wait for the normal inspection path.
InterfaceFacts::$monotonic += 60000;
$before = $store->mappings();
$writes = StaticAnchor::$writes;
$reads = 0;
StaticAnchor::$onRead = static function () use (&$reads) { ++$reads; };
$idle = $retry();
verify($idle['accepted'] && $idle['protection']['complete'] && $idle['revision'] === $before['revision'] && !$idle['risks']);
StaticAnchor::$onRead = null;
verify(!$reads && $store->mappings() === $before && StaticAnchor::$writes === $writes && count(StaticAnchor::$live) === 1);
$service->inspectCycle();
verify(count(StaticAnchor::$live) === 2);
$active = $store->mappings();
$cleanup = ['mapping' => $dynamic, 'mappingVersion' => $active['records']['@orphan']['mappingVersion']];
$conflict('cleanup', ['expectedRevision' => $active['revision']] + $cleanup, 'IdentityConflict');

$core = fopen(simulatedFilterFile(), 'r+e');
verify(flock($core, LOCK_EX | LOCK_NB));
try {
    $maintain('disable');
    verify(false, 'Expected reload contention');
} catch (FilterBusy) {
    $pending = $store->mappings();
    verify($pending['emergencyDisabled'] && $store->disabling() && count(StaticAnchor::$live) === 2);
    verify(count(array_filter(array_column($pending['records'], 'withdraw'))) === 2);
    verify($retry()['error']['status'] === 503);
}
fclose($core);

StaticAnchor::$readable = false;
$disabled = $maintain('disable');
verify($disabled['markerPublished'] && $disabled['accepted'] && $disabled['protection']['emergencyDisabled'] && $disabled['risks']);
$current = ['expectedRevision' => $disabled['revision']];
$conflict('enable', $current, 'PendingOperation');
$conflict('cleanup', ['expectedRevision' => $active['revision']] + $cleanup, 'RevisionConflict');
verify((int)$cleanup['mappingVersion'] > 1);
$conflict('cleanup', $current + ['mappingVersion' => '1'] + $cleanup, 'IdentityConflict');
verify($store->mappings()['records']['@orphan']['phase'] === 'Stopped');

$deleting = $maintain('cleanup', $current + $cleanup);
verify($deleting['accepted'] && $deleting['risks'] && $store->mappings()['records']['@orphan']['phase'] === 'Deleting');
foreach (['[]', '{"mappingId":"orphan"}', '{"restore":true}'] as $raw) {
    verify($retry($raw)['error']['status'] === 400);
}
$failed = $retry();
verify($failed['revision'] === $store->mappings()['revision'] && count(StaticAnchor::$live) === 2);
verify(in_array('orphan', $failed['risks'][0]['mappingIds'], true));
verify(count(array_filter(array_column($store->mappings()['records'], 'withdraw'))) === 2);

StaticAnchor::$readable = true;
$drained = $retry();
$stopped = $store->mappings();
verify($drained['accepted'] && $drained['protection']['complete'] && $drained['revision'] === $stopped['revision'] && !$drained['risks'] && !StaticAnchor::$live);
verify($stopped['emergencyDisabled'] && $stopped['records']['@m-a']['phase'] === 'Stopped');
$writes = StaticAnchor::$writes;
// Retry drains PF but only explicit cleanup removes the declaration and its child.
verify($stopped['records']['@orphan']['phase'] === 'Deleting');
$cleaned = $maintain('cleanup', ['expectedRevision' => $drained['revision']] + $cleanup);
verify($cleaned['accepted'] && !$cleaned['risks'] && array_keys($store->mappings()['records']) === ['@m-a']);
$enabled = $maintain('enable', ['expectedRevision' => $cleaned['revision']]);
verify($enabled['accepted'] && !$enabled['protection']['emergencyDisabled']);
$service->inspectCycle();
verify($store->mappings()['records']['@m-a']['phase'] === 'Stopped' && !StaticAnchor::$live && StaticAnchor::$writes === $writes);

applyBatch($store, $service, [['intent' => 'Restore', 'mapping' => $static->mapping]]);
verify(count(StaticAnchor::$live) === 1);
$retire = ['expectedRevision' => $store->snapshot()['revision']];
rejects(fn() => $maintain('retire', $retire));
verify(count(StaticAnchor::$live) === 1 && !$store->mappings()['retiring']);
$retired = $maintain('retire', $retire + ['confirmRetire' => true]);
verify($retired['accepted'] && $retired['protection']['retiring'] && !$retired['risks'] && !StaticAnchor::$live);
verify($store->mappings()['records']['@m-a']['phase'] === 'Stopped');
