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

verify(StaticProfile::combinations([rule(), ['enabled' => false] + $onlyUdp]) === ['IPv4/DNAT/TCP/Static']);
verify(StaticProfile::combinations([$onlyUdp]) === ['IPv4/DNAT/UDP/Static']);
verify(StaticProfile::combinations([$both, $onlyUdp]) === ['IPv4/DNAT/TCP/Static', 'IPv4/DNAT/UDP/Static']);
$profiles = StaticProfile::profiles(['IPv4/DNAT/TCP/Static', 'IPv4/DNAT/UDP/Static'], ['IPv4/DNAT/UDP/Static', 'IPv4/DNAT/TCP/Static']);
verify(array_column($profiles, 'protocol') === ['TCP', 'UDP']);
verify(array_column($profiles, 'multipleExternalEntries') === [[], []]);
verify(StaticProfile::profiles(['IPv4/DNAT/UDP/Static'], ['IPv4/DNAT/TCP/Static']) === []);
$cap = ['platformVersion' => '26.7', 'pluginVersion' => '0.9.0', 'registerAnchors' => true,
    'verifiedBuild' => true, 'authorized' => true, 'combinations' => StaticProfile::COMBINATIONS];
$all = StaticProfile::profiles($cap['combinations'], StaticProfile::COMBINATIONS);
verify(array_map(static fn($p) => implode('/', array_slice($p, 0, 4)), $all) === [
    'IPv4/DNAT/TCP/Static', 'IPv4/DNAT/UDP/Static', 'IPv6/DNAT/TCP/Static', 'IPv6/DNAT/UDP/Static',
    'IPv6/Firewall/TCP/Direct', 'IPv6/Firewall/UDP/Direct',
    'IPv4/DNAT/TCP/Dynamic', 'IPv4/DNAT/UDP/Dynamic', 'IPv6/DNAT/TCP/Dynamic', 'IPv6/DNAT/UDP/Dynamic',
]);
foreach ([[], ['pluginVersion' => '0.10.0'], ['verifiedBuild' => false], ['platformVersion' => '26.7.1'], ['pluginVersion' => '0.6.7'],
    ['pluginVersion' => '0.7.0'], ['pluginVersion' => '0.7.1'], ['pluginVersion' => '0.8.0'],
    ['pluginVersion' => '0.8.1']] as $change) {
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
