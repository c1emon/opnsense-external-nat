<?php
namespace Clemon\ExternalNat;

require __DIR__ . '/../support/sharing.php';

$steps = example('static-multiple-entries');
sharedConfig($store, $service, $steps[0]->response->body);
[, , $c, $b, $a] = $steps[2]->request->body->upsert;
configure($store, $service, ['maxEndpoints' => 0]);
$apply = fn() => applyBatch($store, $service, [$c])['results'][0];
$waiting = applyBatch($store, $service, [$b, $a])['results'];
verify(array_column($waiting, 'reason') === ['CapacityExceeded', 'CapacityExceeded']);
configure($store, $service, ['maxEndpoints' => 3]);
$state = $store->mappings();
$pf = StaticAnchor::read($state['records']);
$local = RuntimeReader::localAddresses();
$facts = InterfaceFacts::current('wan');
$now = time();

// Only the first sample qualifies. A and B already own the same target C requests.
// Arbitration, existing waiters and anchor reload must all see that one sample.
SimulatedBuild::$readableThrough = SimulatedBuild::$samples + 1;
$sharing = DeviceCapabilities::sharing($state);
$plan = fn($sharing) => StaticAllocation::plan($state, $facts + ['local' => $local, 'nat' => $pf['nat']],
    $pf, $now, $sharing, ['@m-c' => (array)$c->mapping]);
$allowed = $plan($sharing);
verify(array_keys($allowed['open']) === ['@m-a', '@m-b', '@m-c'] && !$allowed['blocked'] && !$allowed['denied']);
verify(SimulatedBuild::$samples === SimulatedBuild::$readableThrough);
$denied = $plan(DeviceCapabilities::sharing($state));
verify(!$denied['open'] && $denied['denied'] === ['@m-c' => 'EntryConflict']);
verify(count($denied['blocked']) === 2 && isset($denied['blocked']['@m-a'], $denied['blocked']['@m-b']));
verify(array_values($denied['wait']) === ['EvidenceIncomplete', 'EvidenceIncomplete']);

// Pure projections remain repeatable with the original sample after the device changes.
$samples = SimulatedBuild::$samples;
$view = MappingView::project($state, $pf, $facts, $local, [], false, $now, $sharing);
verify(!$view['sharingBlocked'] && array_column($view['mappings'], 'reasons') === [[], []]);
verify($plan($sharing) === $allowed && SimulatedBuild::$samples === $samples);

// Live views take one sample each, even without a revision change.
SimulatedBuild::$readableThrough = SimulatedBuild::$samples + 1;
$observe = fn() => $service->execute('observe', (object)[]);
verify(is_string($observe()['changeToken']) && SimulatedBuild::$samples === SimulatedBuild::$readableThrough);
SimulatedBuild::$readableThrough = SimulatedBuild::$samples + 1;
$snapshot = Snapshot::local($store);
verify(is_string($snapshot['changeToken']) && Snapshot::capabilities($snapshot)['compatibility'] === 'Full'
    && SimulatedBuild::$samples === SimulatedBuild::$readableThrough);
$view = $observe();
verify($view['changeToken'] === null && array_column($view['mappings'], 'reasons')
    === [['EvidenceIncomplete'], ['EvidenceIncomplete']]);

// Admission and independent rebind must recheck before journaling a new attempt.
SimulatedBuild::$readableThrough = SimulatedBuild::$samples + 1;
$item = $apply();
verify($item['outcome'] === 'Rejected' && $item['reason'] === 'EntryConflict' && !$item['effects']);
verify($store->mappings() === $state && !StaticAnchor::$writes);
SimulatedBuild::$readableThrough = SimulatedBuild::$samples + 1;
$service->execute('rebind', (object)[]);
verify($store->mappings() === $state && !StaticAnchor::$writes);

// If the build changes after admission, stop before PF load and settle the attempt.
SimulatedBuild::$readableThrough = SimulatedBuild::$samples + 2;
$item = $apply();
verify($item['outcome'] === 'Accepted' && $item['reason'] === 'VerifyFailed'
    && in_array('WithdrawalVerified', $item['effects'], true));
verify(!StaticAnchor::$writes && $store->mappings()['records']['@m-c']['result'] === 'Failed');
$removed = applyBatch($store, $service, [], ['m-a', 'm-b', 'm-c']);
verify(array_column($removed['results'], 'outcome') === ['Deleted', 'Deleted', 'Deleted']);
verify(!$store->mappings()['records'] && !StaticAnchor::$writes);
