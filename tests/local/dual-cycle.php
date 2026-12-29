<?php
namespace Clemon\ExternalNat;

require __DIR__ . '/../support/simulation.php';

$steps = example('static-dual-stack');
$rule = ['families' => ['IPv4', 'IPv6'], 'protocols' => ['TCP', 'UDP'], 'addressCategories' => ['Private', 'ULA'],
    'externalCIDRs' => ['10.40.0.2/32', 'fd40::2/128'], 'targetCIDRs' => ['10.92.0.40/32', 'fd92::40/128'],
    'externalPorts' => ['56301'], 'targetPorts' => ['56301']] + rule();
configure($store, $service, ['rules' => [$rule]]);
InterfaceFacts::$addresses6 = ['fd40::2'];
$again = fn() => new MappingService(simulatedStore($dir));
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
$sharing = DeviceCapabilities::sharing($ready);
$projection = MappingView::project($ready, $pf, InterfaceFacts::current('wan'), RuntimeReader::localAddresses(), [], false, time(), $sharing);
verify($projection['mappings'][0]['endpoints'][0]['runtime']['result'] === 'Match');
foreach (array_slice($projection['mappings'], 2) as $waiting) {
    verify($waiting['phase'] === 'Paused' && !$waiting['reasons'] && !isset($waiting['waiting']));
}
$delayed = $ready;
$delayed['records']['@m6-tcp']['retry'] = ['due' => 120, 'failures' => 1];
$facts = InterfaceFacts::current('wan') + ['local' => RuntimeReader::localAddresses(), 'nat' => $pf['nat']];
verify(!isset(StaticAllocation::plan($delayed, $facts, $pf, 119, $sharing)['open']['@m6-tcp']));
verify(isset(StaticAllocation::plan($delayed, $facts, $pf, 120, $sharing)['open']['@m6-tcp']));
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
    foreach ($pending['mappings'] as $m) {
        if ($m['mapping']['family'] === 'IPv4') {
            verify($m['phase'] === 'Paused' && $m['reasons'] === ['EvidenceIncomplete'] && !isset($m['waiting']));
        }
    }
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

// Leave one stopped IPv4 declaration and one active IPv6 peer.
[$tcp4, $udp4, $tcp6] = $ops;
applyBatch($store, $again(), [$tcp4]);
$again()->maintenance('disable', '{}');
$again()->maintenance('enable', json_encode(['expectedRevision' => $store->snapshot()['revision']]));
$restore = (object)['intent' => 'Restore', 'mapping' => $tcp4->mapping];
applyBatch($store, $again(), [$tcp6]);
$before = $store->mappings();
$writes = StaticAnchor::$writes;
verify($before['records']['@m4-tcp']['phase'] === 'Stopped' && count(StaticAnchor::$live) === 1);
InterfaceFacts::$addresses6 = null;
foreach ([$udp4, $restore] as $op) {
    $item = applyBatch($store, $again(), [$op])['results'][0];
    verify($item['outcome'] === 'Rejected' && $item['reason'] === 'EvidenceIncomplete' && !$item['effects']);
    verify($item['mappingVersion'] === ($before['records']['@' . $op->mapping->mappingId]['mappingVersion'] ?? null));
    verify($store->mappings() === $before && StaticAnchor::$writes === $writes);
}

// A peer may become unverifiable between batch allocation and the per-item recheck.
InterfaceFacts::$addresses6 = ['fd40::2'];
$reads = 0;
StaticAnchor::$onRead = function () use (&$reads) {
    if (++$reads === 3) {
        InterfaceFacts::$addresses6 = null;
        StaticAnchor::$onRead = null;
    }
};
$item = applyBatch($store, $again(), [$restore])['results'][0];
verify($reads === 3 && $item['reason'] === 'EvidenceIncomplete' && !$item['effects']);
verify($store->mappings() === $before && StaticAnchor::$writes === $writes);

// Capacity alone can still defer both requests without a PF reload.
configure($store, $again(), ['maxEndpoints' => 1]);
$reply = applyBatch($store, $again(), [$udp4, $restore]);
foreach ($reply['results'] as $item) {
    verify($item['outcome'] === 'Accepted' && $item['reason'] === 'CapacityExceeded');
    verify($item['effects'] === ['MappingSaved', 'RevisionAdvanced']);
}
foreach ($observe()['mappings'] as $m) {
    if ($m['mapping']['family'] === 'IPv4') {
        verify(!$m['endpoints'] && $m['waiting'][0]['reason'] === 'CapacityExceeded');
    }
}
verify(StaticAnchor::$writes === $writes);
configure($store, $again(), ['maxEndpoints' => 4]);
// Even a paused declaration without a first attempt must not advance on shared uncertainty.
InterfaceFacts::$addresses = [];
$observe();
$deferred = $store->mappings();
verify($deferred['records']['@m4-tcp']['phase'] === 'Paused' && $deferred['records']['@m4-tcp']['reason'] === 'NoAddress');
InterfaceFacts::$addresses = $addresses;
foreach (['mappings', 'observe'] as $action) {
    foreach ($again()->execute($action, (object)[])['mappings'] as $m) {
        if ($m['mapping']['family'] === 'IPv4') {
            verify(!$m['endpoints'] && $m['reasons'] === ['EvidenceIncomplete'] && !isset($m['waiting']));
        }
    }
    verify($store->mappings() === $deferred && StaticAnchor::$writes === $writes);
}
$again()->execute('rebind', (object)[]);
verify($store->mappings() === $deferred && StaticAnchor::$writes === $writes);
InterfaceFacts::$addresses6 = ['fd40::2'];
foreach ($observe()['mappings'] as $m) {
    verify(!$m['reasons'] && !isset($m['waiting']));
}
$again()->execute('rebind', (object)[]);
$live(3);
