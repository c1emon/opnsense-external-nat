<?php
namespace Clemon\ExternalNat;

require __DIR__ . '/../support/simulation.php';

function file_get_contents($path)
{
    if (dirname($path) !== '/usr/local/opnsense/version') {
        return \file_get_contents($path);
    }
    $core = basename($path) === 'core';
    return json_encode(['product_version' => $core ? '26.7' : '0.10.0',
        'product_id' => $core ? 'opnsense' : 'os-external-nat', 'product_arch' => 'amd64'], JSON_THROW_ON_ERROR);
}

$profile = (array)example('static-multiple-entries')[0]->response->body->profiles[0];
$profiles = array_map(static fn($p) => (array)$p, example('static-sharing-profiles')[0]->response->body->profiles);
$config = StateStore::configuration($store->mappings());
verify($config['sharing'] === [] && VerifiedBuild::FULL_VERSION === null && VerifiedBuild::PROFILES === []);
$parse = fn($config) => StaticPolicy::parse(json_encode($config, JSON_THROW_ON_ERROR));
$old = $config;
unset($old['sharing']);
verify($parse($old) === $config);
foreach ([null, false, (object)[], ['bad'], [$profile, $profile], [['extra' => true] + $profile],
    [['mode' => 'Firewall', 'addressType' => 'Direct', 'family' => 'IPv6'] + $profile],
    [['family' => 'IPv5'] + $profile], [['protocol' => 'SCTP'] + $profile],
    [['addressType' => 'Dynamic'] + $profile]] as $wrong) {
    rejects(fn() => $parse(['sharing' => $wrong] + $config));
}
foreach ([null, (object)[], 'Ports', ['Ports', 'Ports'], ['Mixed'], [1], [['Ports']]] as $bad) {
    rejects(fn() => $parse(['sharing' => [['multipleExternalEntries' => $bad] + $profile]] + $config));
}
verify($parse(['sharing' => $profiles] + $config)['sharing'] === $profiles);
$all = StaticProfile::COMBINATIONS;
$keys = array_slice($all, 0, 4);
$combined = array_map(static fn($p) => ['multipleExternalEntries' => ['Combined']] + $p, $profiles);
verify(StaticProfile::profiles($keys, $all, $profiles, $combined) === $profiles);
verify(StaticProfile::profiles($all, $keys, $combined, $profiles) === $profiles);
verify(StaticProfile::profiles([$keys[0]], $all, $combined, $combined) === [$profile]);
verify(StaticProfile::profiles([$keys[0]], $all, $combined, [$profiles[1]])[0]['multipleExternalEntries'] === []);
verify(StaticProfile::profiles([$keys[0]], $all, $profiles, [['multipleExternalEntries' => ['Ports']] + $profile])
    [0]['multipleExternalEntries'] === []);
verify(StaticProfile::profiles([], $all, $combined, $combined) === []);
verify(array_column(StaticProfile::profiles($all, $all, $combined, $combined), 'multipleExternalEntries')
    === [['Combined'], ['Combined'], ['Combined'], ['Combined'], [], [], [], [], [], []]);
configure($store, $service, ['sharing' => [$profile], 'maxEndpoints' => 0]);
$snapshot = Snapshot::local($store);
verify($snapshot['sharing'] === [$profile] && $snapshot['combinations'] === [$keys[0]]);
$candidate = Snapshot::capabilities($snapshot);
verify($candidate['compatibility'] === 'Unsupported' && !$candidate['profiles']);

// Seed a mixed shared target with a waiting declaration and an unresolved deletion.
$op = example('create-delete')[1]->request->body->upsert[0];
$peer = (object)['intent' => 'Create', 'mapping' => (object)(['mappingId' => 'm-b',
    'externalAddress' => '10.40.0.3'] + (array)$op->mapping)];
verify(array_column(applyBatch($store, $service, [$op, $peer])['results'], 'reason')
    === ['EntryConflict', 'EntryConflict']);
verify(!$store->mappings()['records']);
verify(applyBatch($store, $service, [$op])['results'][0]['outcome'] === 'Accepted');
$state = $store->mappings();
$row = $state['records']['@m-a'];
foreach (['m-b' => ['externalAddress' => '10.40.0.3'], 'm-c' => ['externalPort' => 8445]] as $id => $change) {
    $state['records']["@$id"] = ['entry' => ['mappingId' => $id] + $change + $row['entry']] + $row;
}
$state['records']['@m-c']['phase'] = 'Deleting';
$state['records']['@m-c']['withdraw'] = true;
$state = $store->locked(fn() => $store->saveMappings($state));
$store->locked(static function () use ($store, $state) {
    $store->hint->set(['revision' => $state['revision'], 'token' => 'stale', 'ready' => true,
        'pf' => 'p', 'binding' => 'b', 'local' => 'l', 'device' => 'd', 'runtime' => 'r']);
    return [];
});
$snapshot = Snapshot::local($store);
verify($snapshot['changeToken'] === null && !$snapshot['runtimeKnown']);
$config = StateStore::configuration($state);
$separate = [['multipleExternalEntries' => ['Addresses', 'Ports']] + $profile];
verify(StaticSharing::checkChange(['records' => [], 'sharing' => $separate], [$profile]));
verify(!StaticSharing::checkChange(['records' => [], 'sharing' => [$profile]], $separate));
foreach ([[], $separate] as $reduced) {
    foreach ([true, false] as $preview) {
        try {
            $service->configure(['sharing' => $reduced] + $config, $preview);
            verify(false, 'In-use switch was disabled');
        } catch (\DomainException $error) {
            verify(str_contains($error->getMessage(), 'IPv4/DNAT/TCP/Static [m-a, m-b, m-c]'));
        }
        verify($store->mappings() === $state && !StaticAnchor::$writes);
    }
}
verify(applyBatch($store, $service, [], ['m-c'])['results'][0]['outcome'] === 'Deleted');
configure($store, $service, ['sharing' => [$profiles[0]]]);
configure($store, $service, ['rules' => []]);
verify($store->mappings()['records']['@m-b']['phase'] === 'Stopped');
rejects(fn() => configure($store, $service, ['sharing' => []]));
verify(!$service->maintenance('disable', '{}')['risks']);
$retire = ['expectedRevision' => $store->snapshot()['revision'], 'confirmRetire' => true];
verify($service->maintenance('retire', json_encode($retire))['accepted']);
verify(applyBatch($store, $service, [], ['m-b'])['results'][0]['outcome'] === 'Deleted');
configure($store, $service, ['sharing' => []]);
verify(!$store->snapshot()['sharing']);
