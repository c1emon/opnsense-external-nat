<?php
namespace Clemon\ExternalNat;
require __DIR__ . '/../support/simulation.php';

$tcp = example('create-delete')[1]->request->body->upsert[0];
$udp = clone $tcp;
$udp->mapping = clone $tcp->mapping;
$udp->mapping->protocol = 'UDP';
$udp->mapping->mappingId = 'm-udp';
$onlyUdp = ['name' => 'dns', 'protocols' => ['UDP']] + rule();
$both = ['protocols' => ['UDP', 'TCP']] + rule();

verify(StaticProfile::protocols([rule(), ['enabled' => false] + $onlyUdp]) === ['TCP']);
verify(StaticProfile::protocols([$onlyUdp]) === ['UDP']);
verify(StaticProfile::protocols([$both, $onlyUdp]) === ['TCP', 'UDP']);
$profiles = StaticProfile::profiles(['TCP', 'UDP'], ['UDP', 'TCP']);
verify(array_column($profiles, 'protocol') === ['TCP', 'UDP']);
verify(array_column($profiles, 'multipleExternalEntries') === [[], []]);
verify(StaticProfile::profiles(['UDP'], ['TCP']) === []);
$cap = ['platformVersion' => '26.7', 'pluginVersion' => '0.7.0', 'registerAnchors' => true,
    'verifiedBuild' => true, 'authorized' => true];
foreach ([['TCP'], ['UDP'], ['UDP', 'TCP']] as $protocols) {
    $result = Snapshot::capabilities($cap + ['protocols' => $protocols]);
    verify($result['compatibility'] === 'Full');
    verify(array_column($result['profiles'], 'protocol') === array_values(array_intersect(['TCP', 'UDP'], $protocols)));
}
$cap['protocols'] = ['TCP', 'UDP'];
foreach ([['verifiedBuild' => false], ['platformVersion' => '26.7.1'], ['pluginVersion' => '0.6.7'],
    ['pluginVersion' => '0.7.1']] as $change) {
    $result = Snapshot::capabilities($change + $cap);
    verify($result['compatibility'] === 'Unsupported' && !$result['profiles']);
}
verify(!Snapshot::capabilities(['registerAnchors' => false] + $cap)['profiles']);

// A TCP port grant and a UDP grant on another port must never combine.
foreach ([[rule()], [rule(), ['externalPorts' => ['8445']] + $onlyUdp]] as $rules) {
    configure($store, $service, ['rules' => $rules]);
    $check = $service->execute('check', (object)['expectedRevision' => $store->snapshot()['revision'],
        'candidates' => [$tcp->mapping, $udp->mapping]]);
    verify(array_column($check['results'], 'decision') === ['Allow', 'Deny']);
    verify(applyBatch($store, $service, [$udp])['results'][0]['reason'] === 'LocalDenied');
    verify(!$store->mappings()['records'] && !StaticAnchor::$live);
}
configure($store, $service, ['rules' => [$onlyUdp]]);
verify(StaticPolicy::denial($tcp->mapping, $store->mappings()) === 'LocalDenied');
verify(StaticPolicy::denial($udp->mapping, $store->mappings()) === null);
verify(InterfaceQuery::discover($store->mappings(), InterfaceFacts::current(...))['interfaces'][0]['state'] === 'Ready');

// Read the earlier administrative RDR, including an unspecified protocol.
foreach (['tcp', 'udp', '', 'other'] as $proto) {
    $part = $proto === '' ? '' : " proto $proto";
    $nat = ["rdr on vtnet2 inet$part from any to 10.40.0.2 port = 8443 -> 10.50.0.99 port 443"];
    foreach ([$tcp, $udp] as $op) {
        $want = match ($proto) {
            'other' => 'Unknown',
            '', strtolower($op->mapping->protocol) => 'AdminConflict',
            default => 'Clear',
        };
        verify(DnatConflict::forEntry($nat, 'vtnet2', (array)$op->mapping) === $want);
    }
}

configure($store, $service, ['rules' => [$both]]);
applyBatch($store, $service, [$tcp, $udp]);
$state = $store->mappings();
verify(count($state['records']) === 2 && count(StaticAnchor::$live) === 2);
$rules = StaticAnchor::render($state['records']);
verify(substr_count($rules, ' inet proto udp ') === 2 && substr_count($rules, ' inet proto tcp ') === 2);
StaticAnchor::$nat = ['rdr on vtnet2 inet proto udp from any to 10.40.0.2 port = 8443 -> 10.50.0.99 port 443'];
$service->execute('observe', (object)[]);
$records = $store->mappings()['records'];
verify($records['@m-udp']['phase'] === 'Stopped' && $records['@m-udp']['reason'] === 'AdminConflict');
verify(array_keys(StaticAnchor::$live) === ['@m-a'] && $records['@m-a']['phase'] === 'Active');
