<?php
namespace Clemon\ExternalNat;

require __DIR__ . '/../support/common.php';
classes(__DIR__ . '/../../net/external-nat/src/opnsense/mvc/app/library/Clemon/ExternalNat');

$path = sys_get_temp_dir() . '/enat-' . bin2hex(random_bytes(8));
$stability = new AddressStability($path);
$v4 = ['addressTypes' => ['Dynamic']] + rule();
$v6 = ['name' => 'v6', 'families' => ['IPv6'], 'addressCategories' => ['GlobalUnicast', 'ULA'],
    'externalCIDRs' => ['2606:4700::/32', 'fd40::/64']] + $v4;
$state = ['stabilitySeconds' => 60, 'revision' => '1', 'interface' => 'wan', 'rules' => [$v4, $v6]];
$binding = ['device' => 'vtnet1', 'IPv4' => 'dhcp', 'IPv6' => 'dhcp6'];
$flags = array_fill_keys(['temporary', 'deprecated', 'tentative', 'duplicated', 'detached', 'anycast'], false);
$a = ['address' => '2606:4700:0:0::1', 'prefixLength' => 64, 'flags' => $flags,
    'preferredUntil' => 80, 'validUntil' => 90];
$b = ['address' => '2606:4700::2', 'preferredUntil' => -1, 'validUntil' => -1] + $a;
$sample = ['index' => 4, 'now' => 10, 'monotonic' => 10000, 'observed' => 12, 'link' => 'Up',
    'carrier' => 'Ethernet', 'boot' => 'boot1', 'instance' => 'link1', 'ipv6Enabled' => true,
    'IPv4' => [['address' => '10.40.0.2', 'prefixLength' => 24], ['address' => '10.41.0.2', 'prefixLength' => 24]],
    'IPv6' => [$a, $b, ['address' => 'fd40::3'] + $b, ['address' => 'fe80::2'] + $b]];
$probe = static function (
    array $values = [], array $config = [], array $last = [], array $after = []
) use ($sample, $binding) {
    $samples = [$values + $sample, $last + $values + $sample];
    $bindings = [$config + $binding, $after + $config + $binding];
    return InterfaceFacts::collect(static function () use (&$bindings) {
        return array_shift($bindings);
    }, static fn() => json_encode($samples[0], JSON_THROW_ON_ERROR) . "\n"
        . json_encode($samples[1], JSON_THROW_ON_ERROR) . "\n");
};
$poll = static function (array $facts) use ($state, $stability) {
    $stability->poll($state, static fn() => $facts);
    return $stability->read($state, $facts)['dynamic'];
};
$discover = static function (array $facts, array $extra = []) use ($state, $stability) {
    $config = $state;
    array_push($config['rules'], ...$extra);
    return InterfaceQuery::discover($config, static fn() => $stability->read($config, $facts))['interfaces'];
};
$initial = $probe();
// Neither a static list nor a missing family attestation can establish continuity.
$staticOnly = $initial;
unset($staticOnly['dynamicAddresses']);
verify($staticOnly['addresses']['IPv4'] && $poll($staticOnly) === ['IPv4' => null, 'IPv6' => null]);
$unverified = $initial;
$unverified['bindingKnown']['IPv4'] = false;
$partial = AddressHistory::evaluate($state, $unverified, [], true)[0];
verify($partial['IPv4'] === null && $partial['IPv6']['2606:4700::2'] === 'Stabilizing');
$view = $discover($initial);
verify(!file_exists($path));
verify(array_column($view, 'state') === ['NotReady', 'NotReady']);
verify($view[0]['reasons'] === ['AddressStabilizing'] && array_column($view[0]['addresses'], 'address') === ['10.40.0.2']);
verify(array_column($view[1]['addresses'], 'address') === ['2606:4700::1', '2606:4700::2']);
$raw = static fn($items) => json_encode(['revision' => '1', 'interfaces' => $items], JSON_THROW_ON_ERROR);
verify(count(InterfaceQuery::response($raw($view), [])['interfaces']) === 2);
verify(InterfaceQuery::response($raw($view), ['opt1/IPv4' => true])['error']['code'] === 'LocalDenied');
verify(!str_contains($raw($view), 'link1') && !str_contains($raw($view), 'vtnet1'));
foreach ([['state' => 'Ready', 'reasons' => []], ['addresses' => []], ['reasons' => ['NoAddress']]] as $bad) {
    rejects(static fn() => InterfaceQuery::response($raw([$bad + $view[0]]), []));
}
$overlap = $discover($initial, [rule()]);
verify($overlap[0]['state'] === 'Ready' && array_column($overlap[0]['addresses'], 'state') === ['Available']);
verify($initial['addresses']['IPv6'] === null); // DHCPv6 does not widen the Static profile.
$poll($initial);
$at = static fn($millis) => ['now' => intdiv($millis, 1000), 'monotonic' => $millis];
$before = $poll($probe($at(69999)));
verify($before['IPv4'] === ['10.40.0.2' => 'Stabilizing']);
$due = $probe($at(70000));
$previous = file_get_contents($path);
verify($discover($due)[0]['state'] === 'NotReady' && file_get_contents($path) === $previous);
$ready = $poll($due);
verify($ready['IPv4'] === ['10.40.0.2' => 'Available']);
verify($ready['IPv6'] === ['2606:4700::1' => 'Available', '2606:4700::2' => 'Available']);
verify($discover($due)[1]['state'] === 'Ready');
// A read may shorten an expiry or discard an address, never reset another address's clock.
$reduced = $probe($at(71000) + ['IPv6' => [['preferredUntil' => 72] + $a, $b]]);
verify($discover($reduced)[1]['state'] === 'Ready');
$afterExpiry = $discover($probe($at(73000)));
verify(array_column($afterExpiry[1]['addresses'], 'state') === ['Stabilizing', 'Available']);
verify($discover($probe($at(74000) + ['IPv6' => [$b]]))[1]['state'] === 'Ready');
verify(array_column($discover($probe($at(75000)))[1]['addresses'], 'state') === ['Stabilizing', 'Available']);
$poll($initial);
$poll($due);
// A renewal seen only after the last confirmed deadline cannot bridge the gap for A.
$renewed = $probe($at(80000) + ['IPv6' => [['preferredUntil' => 89] + $a, $b]]);
verify($poll($renewed)['IPv6'] === ['2606:4700::1' => 'Stabilizing', '2606:4700::2' => 'Available']);
// A confirmed loss cannot extend a previous preferred lifetime.
$poll($initial);
$poll($due);
verify($poll($probe($at(79000) + ['IPv6' => []]))['IPv6'] === []);
verify($poll($renewed)['IPv6'] === ['2606:4700::1' => 'Stabilizing', '2606:4700::2' => 'Available']);
$mixed = $discover($renewed);
verify(InterfaceQuery::response($raw($mixed), [])['interfaces'][1]->state === 'Ready');
foreach (array_keys($flags) as $flag) {
    $excluded = ['flags' => [$flag => true] + $flags] + $b;
    verify($probe(['IPv6' => [$excluded]])['dynamicAddresses']['IPv6'] === []);
}
verify($probe($at(80000))['dynamicAddresses']['IPv6'] === ['2606:4700::2', 'fd40::3', 'fe80::2']);
foreach ([['flags' => null], ['preferredUntil' => null], ['validUntil' => null], ['preferredUntil' => 91]] as $bad) {
    $missing = $probe($at(81000) + ['IPv6' => [$bad + $a, $b]]);
    verify(array_column($discover($missing), 'state') === ['Ready', 'Unknown']);
}
verify($poll($missing)['IPv6'] === null);
$recovered = $poll($probe($at(82000)));
verify($recovered['IPv6'] === ['2606:4700::2' => 'Stabilizing'] && $recovered['IPv4'] === $ready['IPv4']);
foreach (['index' => 5, 'instance' => 'link2', 'boot' => 'boot2', 'carrier' => 'PPP', 'link' => 'Down'] as $key => $other) {
    rejects(static fn() => $probe([], [], [$key => $other]));
}
rejects(static fn() => $probe([], [], [], ['device' => 'vtnet2']));
$modeChange = $probe([], [], [], ['IPv6' => 'slaac']);
verify($modeChange['bindingKnown']['IPv6'] === false && $modeChange['dynamicAddresses']['IPv6'] === null);
verify($modeChange['dynamicAddresses']['IPv4'] === $initial['dynamicAddresses']['IPv4']);
$rebuilt = $poll($probe($at(83000) + ['instance' => 'link2']));
verify($rebuilt === $recovered);
$down = $probe($at(84000) + ['link' => 'Down']);
verify($poll($down) === ['IPv4' => [], 'IPv6' => []]);
verify($discover($down)[0]['reasons'] === ['LinkDown']);
$up = $probe($at(85000));
verify($discover($up)[0]['state'] === 'NotReady');
verify($poll($up)['IPv4'] === $ready['IPv4']);
// Carrier addresses alone do not attest to either IPCP or IPv6CP.
foreach ([['carrier' => 'PPP'], ['instance' => null], ['boot' => null], []] as $bad) {
    $unknown = $probe($bad, $bad ? [] : ['device' => 'pppoe0', 'IPv4' => 'pppoe']);
    verify(array_column($discover($unknown), 'state') === ['Unknown', 'Unknown']);
}
foreach ([$at(9000), $at(71000) + ['boot' => 'boot2'], $at(161000)] as $break) {
    $poll($initial);
    $poll($due);
    verify($poll($probe($break))['IPv4'] === ['10.40.0.2' => 'Stabilizing']);
}
file_put_contents($path, '{"now":"broken"}');
verify($discover($initial)[0]['state'] === 'NotReady');
rejects(static fn() => $stability->poll($state, static fn() => throw new \RuntimeException()));
verify(!file_exists($path));
// Same device, index and addresses on both sides of a missed PPPoE redial.
$wan = ['device' => 'pppoe0', 'IPv4' => 'pppoe', 'IPv6' => 'dhcp6'];
$session = ['carrier' => 'PPPoE', 'instance' => '15.16.17.18.19', 'pppIPv6' => true, 'IPv6' => [$b]];
$ppp = static fn(int $ms, array $extra = [], array $last = []) =>
    $probe($at($ms) + $extra + $session, $wan, $last);
$again = ['instance' => '15.16.17.18.20'];
foreach (['down', '15.16.17.18', '15.16.17.18.18', '15.16.17.18.0', '15.16.17.18.4294967296'] as $id) {
    verify(array_column($discover($ppp(10000, ['instance' => $id])), 'state') === ['Unknown', 'Unknown']);
}
foreach ([['IPv4' => 'dhcp'], ['device' => 'ppp0'], ['device' => 'vtnet1']] as $wrong) {
    verify(array_column($discover($probe($session, $wrong + $wan)), 'state') === ['Unknown', 'Unknown']);
}
rejects(static fn() => $ppp(10000, [], $again));
// IPv6CP does not make a tentative or expired host address eligible.
foreach ([['flags' => ['tentative' => true] + $flags] + $b, $a] as $residual) {
    verify($ppp(80000, ['IPv6' => [$residual]])['dynamicAddresses']['IPv6'] === []);
}
verify($ppp(10000, [], ['IPv6' => []])['dynamicAddresses']['IPv6'] === null);
$static6 = $probe($session, ['IPv6' => '2606:4700::ff'] + $wan);
verify($static6['dynamicAddresses']['IPv6'] === null && $static6['dynamicAddresses']['IPv4'] !== null);
$old = $ppp(10000);
verify($old['addresses'] === ['IPv4' => null, 'IPv6' => null] && $old['ipv6Enabled'] === null);
$poll($old);
verify($poll($ppp(69999, $again)) === [
    'IPv4' => ['10.40.0.2' => 'Stabilizing'], 'IPv6' => ['2606:4700::2' => 'Stabilizing'],
]);
$poll($ppp(70000));
$view = $discover($ppp(70000));
verify(array_column($view, 'state') === ['Ready', 'Ready']);
verify(!str_contains($raw($view), $session['instance']) && !str_contains($raw($view), 'pppoe0'));
$same = $ppp(71000, $again);
verify($same['bindingKnown'] === ['IPv4' => true, 'IPv6' => true] && $same['dynamicAddresses'] === $old['dynamicAddresses']);
verify(OperationFacts::bindingSample($old) === OperationFacts::bindingSample($same));
verify(array_column($discover($same), 'state') === ['Ready', 'Ready']);
verify($poll($same) === ['IPv4' => $ready['IPv4'], 'IPv6' => ['2606:4700::2' => 'Available']]);
$redial = $ppp(72000, $again + ['pppIPv6' => false]);
verify($poll($redial) === ['IPv4' => $ready['IPv4'], 'IPv6' => []]);
verify($discover($ppp(73000, $again))[1]['state'] === 'NotReady');
verify($poll($ppp(74000, $again))['IPv6'] === ['2606:4700::2' => 'Available']);
// A partial NCP transition never reuses residual IPv6 or interrupts healthy IPv4.
verify($poll($ppp(75000, $again, ['pppIPv6' => false])) === ['IPv4' => $ready['IPv4'], 'IPv6' => null]);
verify($poll($ppp(76000, $again + ['pppIPv6' => null]))['IPv6'] === null);
verify($poll($ppp(77000, $again))['IPv6'] === ['2606:4700::2' => 'Stabilizing']);
verify($poll($ppp(136999, $again)) === [
    'IPv4' => ['10.40.0.2' => 'Available'], 'IPv6' => ['2606:4700::2' => 'Stabilizing'],
]);
verify($poll($ppp(137000, $again))['IPv6'] === ['2606:4700::2' => 'Available']);
$offline = $ppp(138000, ['instance' => 'down', 'link' => 'Down', 'pppIPv6' => null]);
verify($poll($offline) === ['IPv4' => [], 'IPv6' => []]);
verify(array_column($discover($offline), 'reasons') === [['LinkDown'], ['LinkDown']]);
$back = $ppp(139000);
verify(array_column($discover($back), 'state') === ['NotReady', 'NotReady']);
verify($poll($back) === ['IPv4' => $ready['IPv4'], 'IPv6' => ['2606:4700::2' => 'Available']]);
// A lease shortened to expire now supersedes the earlier infinite lifetime, even on a read.
$expired = $ppp(140000, ['IPv6' => [['preferredUntil' => 140] + $b]]);
verify($expired['dynamicAddresses']['IPv6'] === [] && $expired['deadlines'] === ['2606:4700::2' => 140]);
verify($discover($expired)[1]['state'] === 'NotReady');
verify($poll($ppp(141000)) === ['IPv4' => $ready['IPv4'], 'IPv6' => ['2606:4700::2' => 'Stabilizing']]);
unlink($path);
echo "Dynamic native samples, binding, lifetimes and monotonic continuity passed\n";
