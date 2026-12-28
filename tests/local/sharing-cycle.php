<?php
namespace Clemon\ExternalNat;

require __DIR__ . '/../support/sharing.php';

$steps = example('static-multiple-entries');
sharedConfig($store, $service, $steps[0]->response->body);
[$e, $d, $c, $b, $a] = $steps[2]->request->body->upsert;
$again = fn() => new MappingService(new StateStore($dir, "$dir.lock"));
$commit = fn(array $state) => $store->locked(fn() => $store->saveMappings($state));
$apply = fn($ops = [], $remove = []) => applyBatch($store, $again(), $ops, $remove)['results'];
$rebind = fn() => $again()->execute('rebind', (object)[]);
$observe = fn() => $again()->execute('observe', (object)[]);
$profile = (array)$steps[0]->response->body->profiles[0];
$separate = [['multipleExternalEntries' => ['Addresses', 'Ports']] + $profile];

// Reject the second address against the existing two ports before considering
// new contenders. It must not consume the last slot or block a third legal port.
$wide = ['externalPorts' => ['8443', '9443', '10443']] + rule();
configure($store, $service, ['sharing' => $separate, 'rules' => [$wide], 'maxMappings' => 3]);
$port = static fn($op, $port) => (object)['intent' => 'Create',
    'mapping' => (object)(['externalPort' => $port] + (array)$op->mapping)];
verify(array_column($apply([$port($a, 8443), $port($c, 9443)]), 'reason') === [null, null]);
$first = StaticAnchor::$live;
verify(array_column($apply([$port($b, 8443), $port($e, 10443)]), 'reason') === ['EntryConflict', null]);
verify(count(StaticAnchor::$live) === 3 && array_intersect_key(StaticAnchor::$live, $first) === $first);
verify(array_column($apply([], ['m-a', 'm-c', 'm-e']), 'outcome') === array_fill(0, 3, 'Deleted'));
sharedConfig($store, $service, $steps[0]->response->body);
configure($store, $service, ['sharing' => $separate]);
$writes = StaticAnchor::$writes;

// No tie-breaking across first contenders. A pre-existing owner wins, even
// while offline, and an unambiguously ineligible request cannot poison its peers.
foreach ([[$c, $a, $b], [$b, $c, $a]] as $order) {
    verify(array_column($apply($order), 'reason') === array_fill(0, 3, 'EntryConflict'));
}
verify(!$store->mappings()['records'] && StaticAnchor::$writes === $writes);
$bad = (object)['intent' => 'Create', 'mapping' => (object)(['targetAddress' => '10.93.0.1'] + (array)$b->mapping)];
verify(array_column($apply([$bad, $a, $c]), 'reason') === ['LocalDenied', null, null]);
$first = $store->mappings()['records'];
verify($apply([$b])[0]['reason'] === 'EntryConflict');
InterfaceFacts::$addresses = ['10.40.0.3'];
$observe();
verify(!StaticAnchor::$live && $store->mappings()['records']['@m-c']['phase'] === 'Paused');
verify($apply([$b])[0]['reason'] === 'EntryConflict');
InterfaceFacts::$addresses[] = '10.40.0.2';
// Simulate the loss of a previously valid capability outside normal admin edits.
$commit(array_replace($store->mappings(), ['sharing' => []]));
$rebind();
verify(!StaticAnchor::$live && $store->mappings()['records']['@m-c']['endpointVersion'] === $first['@m-c']['endpointVersion']);
configure($store, $service, ['sharing' => [$profile]]);
$rebind();
$active = $store->mappings()['records'];
foreach ($first as $key => $row) {
    verify($row['mappingVersion'] === $active[$key]['mappingVersion']
        && $row['endpointVersion'] < $active[$key]['endpointVersion']);
}

// A missing peer cannot be repaired after losing Combined. An independent
// withdrawal may only retain the pairs still present. Deleting the last blocker
// permits a subsequent, separately locked, same-version repair.
verify($apply([$b])[0]['reason'] === null);
$before = $store->mappings();
$aPair = StaticAnchor::$live['@m-a'];
$bPair = StaticAnchor::$live['@m-b'];
unset(StaticAnchor::$live['@m-b']);
$writes = StaticAnchor::$writes;
$commit(array_replace($before, ['sharing' => $separate]));
$view = $observe();
verify($view['coverage'] === ['declarations' => true, 'runtime' => true, 'risks' => true, 'reasons' => []]
    && !$view['risks'] && $view['changeToken'] === null);
foreach ($view['mappings'] as $item) {
    verify(in_array('EvidenceIncomplete', $item['reasons'], true));
    verify($item['endpoints'][0]['runtime']['result'] === ($item['mapping']['mappingId'] === 'm-b' ? 'Missing' : 'Match'));
}
// The same lost qualification with an unreadable anchor cannot authorize cleanup.
StaticAnchor::$readable = false;
$unknown = $observe();
verify(!$unknown['coverage']['runtime'] && !$unknown['coverage']['risks']
    && $unknown['changeToken'] === null && $unknown['risks']);
StaticAnchor::$readable = true;
verify($observe()['coverage']['runtime']);
$rebind();
verify(StaticAnchor::$writes === $writes && !isset(StaticAnchor::$live['@m-b']));
verify($apply([$e])[0]['reason'] === 'EntryConflict');
verify($apply([], ['m-c'])[0]['outcome'] === 'Deleted');
verify(StaticAnchor::$live === ['@m-a' => $aPair]);
$rebind();
verify(StaticAnchor::$live === ['@m-a' => $aPair, '@m-b' => $bPair]);
verify($store->mappings()['records']['@m-b'] === $before['records']['@m-b']);

// Stopped owners still reserve the entire target for explicit Restore.
configure($store, $service, ['rules' => []]);
verify(!StaticAnchor::$live);
configure($store, $service, ['rules' => $before['rules']]);
$commit(array_replace($store->mappings(), ['sharing' => []]));
$restore = (object)['intent' => 'Restore', 'mapping' => $a->mapping];
verify($apply([$restore])[0]['outcome'] === 'Rejected' && !StaticAnchor::$live);
[$deleted, $sameBatch] = $apply([$restore], ['m-b']);
verify($deleted['outcome'] === 'Deleted' && $sameBatch['outcome'] === 'Rejected' && !StaticAnchor::$live);
verify($apply([$restore])[0]['outcome'] === 'Accepted' && array_keys(StaticAnchor::$live) === ['@m-a']);
verify($apply([], ['m-a'])[0]['outcome'] === 'Deleted' && !StaticAnchor::$live);

// A verified failed attempt yields only its endpoint slot, not its logical
// reservation. Rebind retries that ID with a new endpoint version.
configure($store, $service, ['sharing' => [$profile]]);
StaticAnchor::$failLoads = 1;
$items = $apply([$a, $b]);
verify(array_column($items, 'outcome') === ['Accepted', 'Accepted']
    && array_column($items, 'reason') === ['VerifyFailed', null]);
$failed = $store->mappings();
verify(StaticAllocation::usage($failed['records']) === ['mappings' => 2, 'endpoints' => 1]);
$attempt = $failed['records']['@m-a'];
$survivor = StaticAnchor::$live['@m-b'];
verify($attempt['result'] === 'Failed' && isset($attempt['retry']));
$copy = (object)['intent' => 'Create', 'mapping' => (object)(['mappingId' => 'duplicate'] + (array)$a->mapping)];
verify($apply([$copy])[0]['reason'] === 'EntryConflict');
$failed['records']['@m-a']['retry']['due'] = 1;
$commit($failed);
$rebind();
$recovered = $store->mappings()['records']['@m-a'];
verify($recovered['result'] === 'Succeeded' && $recovered['mappingVersion'] === $attempt['mappingVersion']
    && $recovered['endpointVersion'] > $attempt['endpointVersion'] && StaticAnchor::$live['@m-b'] === $survivor);
