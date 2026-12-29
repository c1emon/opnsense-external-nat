<?php
namespace Clemon\ExternalNat;

require __DIR__ . '/../support/sharing.php';

$steps = example('static-multiple-entries');
sharedConfig($store, $service, $steps[0]->response->body);
[, $d, $c, $b, $a] = $steps[2]->request->body->upsert;
$c->mapping->targetAddress = '10.92.0.41';
$fresh = fn() => new MappingService(simulatedStore($dir));
$apply = fn($ops = [], $remove = []) => applyBatch($store, $fresh(), $ops, $remove)['results'];
$observe = fn() => $fresh()->execute('observe', (object)[]);
$inspect = fn() => $fresh()->inspectCycle();

// Platform coverage can change without a local commit or loss of sharing.
verify(array_column($apply([$a, $b, $c]), 'reason') === [null, null, null]);
verify(is_string($observe()['changeToken']));
$before = $store->mappings();
$pairs = StaticAnchor::$live;
$baseline = Snapshot::local($store);
verify(DeviceCapabilities::platformCoverage($baseline) === 'baseline');
SimulatedBuild::$platform = '26.8';
$changed = Snapshot::local(simulatedStore($dir));
verify(DeviceCapabilities::platformCoverage($changed) === 'unlisted');
verify(Snapshot::capabilities($changed) === array_replace(Snapshot::capabilities($baseline), ['platformVersion' => '26.8']));
verify($changed['changeToken'] === $baseline['changeToken'] && $changed['runtimeKnown']);
unset(StaticAnchor::$live['@m-a']);
$inspect();
verify(StaticAnchor::$live == $pairs && $store->mappings() === $before);

// An incompatible build must close sharing even before another PF sample.
SimulatedBuild::$architecture = 'other';
$snapshot = Snapshot::local($store);
verify(DeviceCapabilities::platformCoverage($snapshot) === 'incompatible');
$cap = Snapshot::capabilities($snapshot);
verify($cap['compatibility'] === 'Unsupported' && !$cap['profiles']
    && $snapshot['changeToken'] === null && !$snapshot['runtimeKnown']);

// A live unqualified pair cannot be reloaded as part of an independent repair.
unset(StaticAnchor::$live['@m-c']);
$writes = StaticAnchor::$writes;
rejects($inspect);
verify(StaticAnchor::$writes === $writes && $store->mappings() === $before);

// Cold start with an empty anchor. Missing device evidence still blocks the
// entire inspection. Once verified, only the independent C can be repaired.
StaticAnchor::$live = [];
$store->locked(static function () use ($store) {
    $store->hint->reset();
    return [];
});
StaticAnchor::$readable = false;
rejects($inspect);
StaticAnchor::$readable = true;
RuntimeReader::$readable = false;
rejects($inspect);
RuntimeReader::$readable = true;
verify(StaticAnchor::$writes === $writes && !StaticAnchor::$live);
for ($round = 0; $round < 2; ++$round) {
    $inspect();
    verify(StaticAnchor::$live === ['@m-c' => $pairs['@m-c']] && StaticAnchor::$writes === $writes + 1);
    verify(!$store->hint->get()['failure'] && $store->mappings() === $before);
}
$view = $observe();
verify($view['coverage']['runtime'] && !$view['risks'] && $view['changeToken'] === null);
foreach ($view['mappings'] as $item) {
    $shared = $item['mapping']['mappingId'] !== 'm-c';
    verify($item['reasons'] === ($shared ? ['EvidenceIncomplete'] : []));
    verify($item['endpoints'][0]['runtime']['result'] === ($shared ? 'Missing' : 'Match'));
}

// Re-evaluate on every independent operation, including when the build cannot
// be read at all. Neither another admission nor repair may widen the group.
$blocked = static function () use ($fresh, $apply, $d, $store, $before, $writes) {
    $fresh()->execute('rebind', (object)[]);
    verify($apply([$d])[0]['reason'] === 'EntryConflict');
    verify($store->mappings() === $before && StaticAnchor::$writes === $writes + 1);
};
$blocked();
SimulatedBuild::$architecture = 'amd64';
SimulatedBuild::$plugin = 'unverified';
$blocked();
SimulatedBuild::$plugin = VerifiedBuild::FULL_VERSION;
SimulatedBuild::$readable = false;
rejects(fn() => Snapshot::local($store));
$blocked();
SimulatedBuild::$readable = true;
$inspect();
verify(StaticAnchor::$live == $pairs && $store->mappings() === $before);
SimulatedBuild::$readable = false;
StaticAnchor::$failLoads = 1;
verify($apply([], ['m-a'])[0]['outcome'] === 'Unknown');
verify($store->mappings()['records']['@m-a']['phase'] === 'Deleting' && StaticAnchor::$live == $pairs);
$inspect();
verify(!isset($store->mappings()['records']['@m-a']));
verify(StaticAnchor::$live == array_diff_key($pairs, ['@m-a' => true]));
verify(array_column($apply([], ['m-b', 'm-c']), 'outcome') === ['Deleted', 'Deleted']);
SimulatedBuild::$readable = true;

// A and B shared a target at admission. B waits while A uses the sole slot.
configure($store, $service, ['maxEndpoints' => 1]);
verify(array_column($apply([$b, $a]), 'reason') === ['CapacityExceeded', null]);
$waiting = $store->mappings()['records']['@m-b'];
SimulatedBuild::$plugin = 'unverified';
configure($store, $service, ['maxEndpoints' => 2]);
$fresh()->execute('rebind', (object)[]);
verify(array_keys(StaticAnchor::$live) === ['@m-a'] && $store->mappings()['records']['@m-b'] === $waiting);
configure($store, $service, ['maxEndpoints' => 1]);

// Verified deletion makes B a single owner again. It outranks Z, but cannot
// open inside the remote batch. X may not reuse A's ingress in the same batch.
SimulatedBuild::$plugin = VerifiedBuild::FULL_VERSION;
$c->mapping->mappingId = 'm-z';
$reuse = (object)['intent' => 'Create', 'mapping' => (object)([
    'mappingId' => 'm-x', 'targetAddress' => '10.92.0.42',
] + (array)$a->mapping)];
$raw = json_encode(['expectedRevision' => $store->snapshot()['revision'],
    'delete' => ['m-a'], 'upsert' => [$c, $reuse]], JSON_THROW_ON_ERROR);
$revision = null;
$fresh()->dispatch('apply', $raw, static function ($reply) use ($store, $waiting, &$revision) {
    $revision = $reply['revision'];
    $items = array_column($reply['results'], null, 'mappingId');
    verify(!$reply['risks'] && $items['m-a']['outcome'] === 'Deleted');
    verify($items['m-z']['outcome'] === 'Accepted' && $items['m-z']['reason'] === 'CapacityExceeded');
    verify($items['m-x']['outcome'] === 'Rejected' && $items['m-x']['reason'] === 'EntryConflict');
    verify(!StaticAnchor::$live && $store->mappings()['records']['@m-b'] === $waiting);
});
$rows = $store->mappings()['records'];
verify($revision !== null && array_keys(StaticAnchor::$live) === ['@m-b']);
verify($rows['@m-b']['mappingVersion'] === $waiting['mappingVersion']
    && $rows['@m-b']['endpointVersion'] > $revision && $rows['@m-z']['endpointVersion'] === null);
