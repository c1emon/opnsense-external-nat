<?php
namespace Clemon\ExternalNat;

require __DIR__ . '/../support/common.php';
classes(__DIR__ . '/../../net/external-nat/src/opnsense/mvc/app/library/Clemon/ExternalNat');

$entry = (array)example('create-delete')[1]->request->body->upsert[0]->mapping;
$expected = ['family' => 'IPv4', 'mode' => 'DNAT', 'protocol' => 'TCP', 'addressType' => 'Static'];
verify(StaticProfile::supports($entry) && StaticProfile::authorized([rule()]));
$disabled = ['enabled' => false] + rule();
verify(!StaticProfile::authorized([$disabled]));
$cap = ['verifiedBuild' => true, 'platformVersion' => '26.7', 'pluginVersion' => '0.9.0', 'combinations' => ['IPv4/DNAT/TCP/Static'], 'registerAnchors' => true, 'authorized' => true];
verify(Snapshot::capabilities($cap)['profiles'] === [$expected + ['multipleExternalEntries' => []]]);
verify(StaticProfile::profiles($cap['combinations'], StaticProfile::COMBINATIONS) === [$expected + ['multipleExternalEntries' => []]]);
foreach (['registerAnchors', 'authorized'] as $key) {
    verify(Snapshot::capabilities([$key => false] + $cap)['profiles'] === []);
}

$row = ['entry' => $entry, 'device' => 'vtnet1', 'endpointVersion' => '7'];
$keys = MappingIdentity::reservations($entry);
verify(MappingIdentity::sameNetwork($entry, ['metadata' => ['owner' => 'lab']] + array_reverse($entry)));
verify(MappingIdentity::reservations(['mappingId' => 'other'] + $entry) === $keys);
verify(MappingIdentity::reservations(['externalPort' => 8445] + $entry)[1] === $keys[1]);
verify(MappingIdentity::reservations(['targetPort' => 444] + $entry)[0] === $keys[0]);
verify(!array_intersect($keys, MappingIdentity::reservations(['protocol' => 'UDP'] + $entry)));

$ipv6 = ['family' => 'IPv6', 'externalAddress' => '2001:db8::1', 'targetAddress' => '2001:db8::2'];
$direct = ['mode' => 'Firewall', 'addressType' => 'Direct', 'externalPort' => 443,
    'externalAddress' => '2001:db8::2'] + $ipv6;
$same = ['externalAddress' => '2606:4700::1', 'targetAddress' => '2606:4700:0::1'];
verify(StaticPolicy::invalid((object)($same + $direct + $entry)) === null);
verify(StaticPolicy::invalid((object)($same + $ipv6 + $entry)) === 'InvalidEntry');
foreach ([['externalPort' => 444], ['targetAddress' => '2606:4700::2'], ['mode' => 'DNAT']] as $bad) {
    verify(StaticPolicy::invalid((object)($bad + $same + $direct + $entry)) === 'InvalidEntry');
}
verify(StaticPolicy::invalid((object)($ipv6 + $entry)) === 'InvalidEntry');
rejects(fn() => StaticAnchor::render([['entry' => $ipv6 + $entry] + $row]));
foreach ([$direct, ['addressType' => 'Dynamic', 'externalAddress' => '']] as $change) {
    $other = $change + $entry;
    verify(!MappingIdentity::sameNetwork($entry, $other));
    verify(StaticPolicy::invalid((object)$other) === ($change === $direct ? 'InvalidEntry' : 'UnsupportedProfile'));
    if ($change !== $direct) {
        verify(DnatConflict::forEntry([], 'vtnet1', $other) === 'Unknown');
    }
    rejects(fn() => StaticAnchor::render([['entry' => $other] + $row]));
}

$tag = 'enat_534fd882a9ce4b29';
$rdr = "rdr on vtnet1 inet proto tcp from any to 10.40.0.2 port 8443 tag $tag -> 10.50.0.10 port 443";
$pass = "pass in quick on vtnet1 inet proto tcp from any to 10.50.0.10 port 443 tagged $tag keep state label \"$tag\"";
verify(StaticAnchor::render([$row]) === "$rdr\n$pass\n");
$sets = ['stable' => true, 'hooks' => true, 'children' => [], 'nat' => [],
    'rdrRules' => [str_replace('port 8443', 'port = 8443', $rdr)],
    'filterRules' => ["pass in quick on vtnet1 inet proto tcp from any to 10.50.0.10 port = 443 flags S/SA keep state label \"$tag\" tagged $tag"]];
$records = ['@m-a' => $row];
$pf = StaticAnchor::reconcile($records, $sets);
verify($pf['complete'] && $pf['live'] === $records && $pf['reports']['@m-a']['conflict'] === 'Clear');
verifyAnchorDrift($row, fn($expected) => StaticAnchor::reconcile($expected, $sets));
$sets['filterRules'][0] = str_replace('proto tcp', 'proto udp', $sets['filterRules'][0]);
verifyUnparseableFilter(StaticAnchor::reconcile($records, $sets));
