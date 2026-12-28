<?php
namespace Clemon\ExternalNat;

require __DIR__ . '/../support/simulation.php';

verify(IpAddress::canonical('FD40:0000:0000:0000:0000:0000:0000:0002') === 'fd40::2');
foreach (['::ffff:10.40.0.2', '::ffff:a28:2', 'fd40::2%wan', 'fd40::2/128', '[fd40::2]'] as $ip) {
    verify(IpAddress::canonical($ip) === null);
}
foreach (['::', '::1', 'fe80::1', 'ff02::1', '2001:db8::1', '3fff::1'] as $ip) {
    verify(StaticPolicy::category($ip) === null);
}
verify(StaticPolicy::category('fd40::2') === 'ULA');
verify(StaticPolicy::category('2606:4700:4700::1111') === 'GlobalUnicast');
verify(IpAddress::contains(['::/0'], 'fd40::2') && !IpAddress::contains(['::/0'], '10.40.0.2'));
verify(IpAddress::contains(['fd40::/65'], 'fd40::2') && !IpAddress::contains(['fd40::/65'], 'fd40::8000:0:0:2'));
verify(IpAddress::contains(['fd40::2/128'], 'fd40::2') && !IpAddress::contains(['fd40::2/128'], 'fd40::3'));

$rule6 = ['name' => 'v6', 'families' => ['IPv6'], 'protocols' => ['UDP'], 'addressCategories' => ['ULA'],
    'externalCIDRs' => ['fd40::2/128'], 'targetCIDRs' => ['fd92::/64'], 'externalPorts' => ['56301']] + rule();
verify(StaticPolicy::allowsAddress($rule6, 'fd40::2') && !StaticPolicy::allowsAddress($rule6, 'fd40::3'));
verify(!StaticPolicy::allowsAddress(['addressCategories' => ['GlobalUnicast']] + $rule6, 'fd40::2'));
verify(!StaticPolicy::allowsAddress(['families' => ['IPv4']] + $rule6, 'fd40::2'));
$combinations = StaticProfile::combinations([rule(), $rule6]);
verify($combinations === ['IPv4/DNAT/TCP/Static', 'IPv6/DNAT/UDP/Static']);
verify(array_column(StaticProfile::profiles($combinations, StaticProfile::COMBINATIONS), 'protocol', 'family')
    === ['IPv4' => 'TCP', 'IPv6' => 'UDP']);
verify(StaticProfile::profiles($combinations, ['IPv4/DNAT/UDP/Static', 'IPv6/DNAT/TCP/Static']) === []);
$config = StateStore::configuration($store->mappings());
foreach (['fd40::/129', 'fd40::/-1', '::ffff:a28:2/128', '0.0.0.0/0'] as $bad) {
    rejects(fn() => StaticPolicy::config(['rules' => [['externalCIDRs' => [$bad]] + $rule6]] + $config));
}
configure($store, $service, ['rules' => [rule(), $rule6]]);
$state = $store->mappings();
verify(StaticProfile::combinations($state['rules']) === $combinations);
$cap = Snapshot::capabilities(['verifiedBuild' => true, 'pluginVersion' => '0.9.0', 'platformVersion' => '26.7',
    'combinations' => $combinations, 'authorized' => true, 'registerAnchors' => true]);
verify($cap['compatibility'] === 'Full' && $cap['profiles'] === StaticProfile::profiles($combinations, StaticProfile::COMBINATIONS));
$entry = example('create-delete')[1]->request->body->upsert[0]->mapping;
$entry = (object)(['family' => 'IPv6', 'protocol' => 'UDP', 'externalAddress' => 'FD40:0::2',
    'targetAddress' => 'fd92:0::0040', 'externalPort' => 56301, 'targetPort' => 56301] + (array)$entry);
$parsed = MappingRequest::parse('check', json_encode(['candidates' => [$entry], 'expectedRevision' => '0']));
verify($parsed->candidates[0]->externalAddress === 'fd40::2' && $parsed->candidates[0]->targetAddress === 'fd92::40');
InterfaceFacts::$addresses6 = ['fd40::2'];
$op = (object)['intent' => 'Create', 'mapping' => $entry];
$check = static function () use ($op, $store, $service) {
    $request = MappingRequest::parse('check', json_encode(['candidates' => [$op->mapping],
        'expectedRevision' => $store->snapshot()['revision']]));
    return $service->execute('check', $request)['results'][0]['decision'];
};
verify($check() === 'Allow');
$entry->protocol = 'TCP';
verify($check() === 'Deny');
$entry->protocol = 'UDP';
$entry->targetAddress = 'fd93::40';
verify($check() === 'Deny');
$entry->targetAddress = 'FD92::0040';
RuntimeReader::$local[] = 'fd92::40';
verify($check() === 'Deny');
verify(applyBatch($store, $service, [$op])['results'][0]['reason'] === 'LocalDenied');
verify(!StaticAnchor::$live && !$store->mappings()['records']);
array_pop(RuntimeReader::$local);
verify(applyBatch($store, $service, [$op])['results'][0]['outcome'] === 'Accepted');
$entry->targetAddress = 'fd92::40';
$entry->externalAddress = 'fd40::2';
verify(applyBatch($store, $service, [$op])['results'][0]['outcome'] === 'Unchanged');
$entry->mappingId = 'other';
$entry->externalAddress = 'FD40:0::2';
verify(applyBatch($store, $service, [$op])['results'][0]['reason'] === 'EntryConflict');
RuntimeReader::$local[] = 'fd92::40';
$service->execute('observe', (object)[]);
verify(!StaticAnchor::$live && array_values($store->mappings()['records'])[0]['phase'] === 'Stopped');
