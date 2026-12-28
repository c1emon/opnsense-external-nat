<?php
namespace Clemon\ExternalNat;

require __DIR__ . '/../support/simulation.php';

$steps = example('static-dual-stack');
$rule = ['families' => ['IPv4', 'IPv6'], 'protocols' => ['TCP', 'UDP'], 'addressCategories' => ['Private', 'ULA'],
    'externalCIDRs' => ['10.40.0.2/32', 'fd40::2/128'], 'targetCIDRs' => ['10.92.0.40/32', 'fd92::40/128'],
    'externalPorts' => ['56301'], 'targetPorts' => ['56301']] + rule();
configure($store, $service, ['rules' => [$rule]]);
InterfaceFacts::$addresses6 = ['fd40::2'];
$again = fn() => new MappingService(new StateStore($dir, "$dir.lock"));
$observe = function () use ($again) {
    $view = $again()->execute('observe', (object)[]);
    verify($view['coverage']['declarations'] && $view['coverage']['risks'] && !$view['risks']);
    verify($view['protection']['complete'] && !$view['protection']['incidents']);
    return $view;
};
$live = function (int $count) use ($observe, $store) {
    $view = $observe();
    verify($view['coverage']['runtime'] && count($view['mappings']) === $count && count(StaticAnchor::$live) === $count);
    $rows = $store->mappings()['records'];
    verify(StaticAllocation::usage($rows) === ['mappings' => $count, 'endpoints' => $count]);
    $active = [];
    foreach ($view['mappings'] as $m) {
        $id = $m['mapping']['mappingId'];
        $entry = $m['mapping'];
        $endpoint = $m['endpoints'][0];
        verify($m['phase'] === 'Active' && !$m['deviations'] && count($m['endpoints']) === 1);
        verify($endpoint['runtime']['result'] === 'Match' && $endpoint['commit']['result'] === 'Succeeded');
        verify($endpoint['category'] === ($entry['family'] === 'IPv4' ? 'Private' : 'ULA'));
        $active[$id] = [$m['mappingVersion'], $endpoint['endpointVersion'], $endpoint['commit'], StaticAnchor::$live['@' . $id]];
    }
    ksort($active);
    return $active;
};
$check = clone $steps[3]->request->body;
$check->expectedRevision = $store->snapshot()['revision'];
verify(array_column($again()->execute('check', $check)['results'], 'decision') === array_fill(0, 4, 'Allow'));
$ops = $steps[4]->request->body->upsert;
$reply = applyBatch($store, $again(), $ops);
verify(array_column($reply['results'], 'outcome') === array_fill(0, 4, 'Accepted'));
$first = $live(4);
$v4 = array_intersect_key($first, array_flip(['m4-tcp', 'm4-udp']));
verify(count($v4) === 2);

// An incomplete family retains its original PF pairs. A verified address loss shrinks just that family.
InterfaceFacts::$addresses6 = null;
$before = StaticAnchor::$writes;
$view = $observe();
verify(!$view['coverage']['runtime'] && StaticAnchor::$writes === $before);
foreach ($view['mappings'] as $m) {
    verify($m['phase'] === 'Active');
    verify($m['endpoints'][0]['runtime']['result'] === ($m['mapping']['family'] === 'IPv4' ? 'Match' : 'Unknown'));
}
InterfaceFacts::$addresses6 = ['fd40::3'];
$paused = $observe();
verify(count(StaticAnchor::$live) === 2);
foreach ($paused['mappings'] as $m) {
    verify($m['phase'] === ($m['mapping']['family'] === 'IPv4' ? 'Active' : 'Paused'));
}
InterfaceFacts::$addresses6 = null;
$again()->execute('rebind', (object)[]);
verify(count(StaticAnchor::$live) === 2);
InterfaceFacts::$addresses6 = ['fd40::2'];
// A preceding IPv4 Match must not overwrite the allocation plan for the paused IPv6 peers.
$ready = $store->mappings();
ksort($ready['records']);
$pf = StaticAnchor::read($ready['records']);
$projection = MappingView::project($ready, $pf, InterfaceFacts::current('wan'), RuntimeReader::localAddresses(), [], false);
verify($projection['mappings'][0]['endpoints'][0]['runtime']['result'] === 'Match');
foreach (array_slice($projection['mappings'], 2) as $waiting) {
    verify($waiting['phase'] === 'Paused' && !$waiting['reasons'] && !isset($waiting['waiting']));
}
$again()->execute('rebind', (object)[]);
$resumed = $live(4);
verify(array_intersect_key($resumed, $v4) === $v4);
foreach (['m6-tcp', 'm6-udp'] as $id) {
    verify($resumed[$id][0] === $first[$id][0] && $resumed[$id][1] > $first[$id][1]);
}

// IPv4 returns, but the live IPv6 pairs cannot yet be verified for a shared anchor reload.
$addresses = InterfaceFacts::$addresses;
InterfaceFacts::$addresses = [];
$observe();
$paused4 = $store->mappings();
verify(count(StaticAnchor::$live) === 2 && $paused4['records']['@m4-tcp']['phase'] === 'Paused');
$writes = StaticAnchor::$writes;
InterfaceFacts::$addresses = $addresses;
InterfaceFacts::$addresses6 = null;
for ($i = 0; $i < 2; ++$i) {
    $cycle = $again();
    $pending = $cycle->execute('observe', (object)[]);
    verify(!$pending['coverage']['runtime'] && $cycle->needsRebind());
    $cycle->execute('rebind', (object)[]);
    verify($store->mappings() === $paused4 && StaticAnchor::$writes === $writes);
}
InterfaceFacts::$addresses6 = ['fd40::2'];
$again()->execute('rebind', (object)[]);
$restored = $live(4);
verify(array_diff_key($restored, $v4) === array_diff_key($resumed, $v4));
foreach ($v4 as $id => [$mapping, $endpoint]) {
    verify($restored[$id][0] === $mapping && $restored[$id][1] > $endpoint);
}
$v4 = array_intersect_key($restored, $v4);

// Lose the reply for removal of one family. A new service checks persisted rows before any further writes.
$delete = clone $steps[6]->request->body;
$delete->expectedRevision = $store->snapshot()['revision'];
$again()->execute('apply', $delete);
verify($live(2) === $v4);
verify($again()->execute('apply', $delete)['error']['code'] === 'RevisionConflict');
applyBatch($store, $again(), $steps[9]->request->body->upsert);
$reopened = $live(4);
verify(array_intersect_key($reopened, $v4) === $v4);
$v6 = array_diff_key($reopened, $v4);
foreach ($v6 as $id => [$mapping, $endpoint]) {
    verify($mapping > $resumed[$id][0] && $endpoint > $resumed[$id][1]);
}
// Unknown IPv6 eligibility must not prevent a confirmed withdrawal of IPv4.
InterfaceFacts::$addresses6 = null;
$deleted = applyBatch($store, $again(), [], $steps[11]->request->body->delete);
verify(array_column($deleted['results'], 'outcome') === ['Deleted', 'Deleted'] && count(StaticAnchor::$live) === 2);
InterfaceFacts::$addresses6 = ['fd40::2'];
verify($live(2) === $v6);
applyBatch($store, $again(), [], $steps[13]->request->body->delete);
verify(!$live(0));
