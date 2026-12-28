<?php
namespace Clemon\ExternalNat;

require __DIR__ . '/../support/common.php';
classes(__DIR__ . '/../../net/external-nat/src/opnsense/mvc/app/library/Clemon/ExternalNat');

$flags = array_fill_keys(['temporary', 'deprecated', 'tentative', 'duplicated', 'detached', 'anycast'], false);
$address = ['address' => 'FD40:0:0::2', 'prefixLength' => 64, 'flags' => $flags, 'preferredUntil' => -1, 'validUntil' => -1];
$sample = ['index' => 3, 'now' => 10, 'monotonic' => 10000, 'observed' => 12, 'link' => 'Up', 'ipv6Enabled' => true,
    'IPv4' => [['address' => '10.40.0.2', 'prefixLength' => 24]], 'IPv6' => [$address]];
$binding = ['device' => 'vtnet1', 'IPv4' => 'dhcp', 'IPv6' => 'fd40::2'];
$probe = static function (array $first, ?array $last = null, array $config = []) use ($binding) {
    return InterfaceFacts::collect(fn() => $config + $binding,
        fn() => json_encode($first, JSON_THROW_ON_ERROR) . "\n" . json_encode($last ?? $first, JSON_THROW_ON_ERROR) . "\n");
};
$line = json_encode($sample, JSON_THROW_ON_ERROR) . "\n";
$events = [];
InterfaceFacts::collect(static function () use (&$events, $binding) {
    $events[] = 'binding';
    return $binding;
}, static function ($device) use (&$events, $line) {
    $events[] = $device;
    return $line . $line;
});
verify($events === ['binding', 'vtnet1', 'binding']);
foreach ([$line, $line . rtrim($line), $line . "{}\n", $line . "\n", $line . $line . $line,
    $line . str_repeat(' ', 1048576) . $line] as $invalid) {
    rejects(fn() => InterfaceFacts::collect(fn() => $binding, fn() => $invalid));
}
// Every current probe reports monotonic time, even without a Dynamic carrier identity.
rejects(fn() => $probe(array_diff_key($sample, ['monotonic' => null])));
rejects(fn() => $probe(['monotonic' => 11000] + $sample));
rejects(fn() => $probe(['monotonic' => 10001] + $sample, $sample));
$both = $probe($sample);
verify($both['addresses'] === ['IPv4' => ['10.40.0.2'], 'IPv6' => ['fd40::2']]);
verify($probe($sample, null, ['IPv4' => ''])['addresses'] === ['IPv4' => null, 'IPv6' => ['fd40::2']]);
verify($probe($sample, null, ['IPv6' => '6rd'])['addresses']['IPv6'] === null);
foreach (array_keys($flags) as $flag) {
    $excluded = ['flags' => [$flag => true] + $flags] + $address;
    verify($probe(['IPv6' => [$excluded]] + $sample)['addresses']['IPv6'] === []);
}
$finite = ['preferredUntil' => 11, 'validUntil' => 14] + $address;
$before = ['IPv6' => [$finite]] + $sample;
verify($probe($before)['addresses']['IPv6'] === ['fd40::2']);
verify($probe($before, ['now' => 11, 'monotonic' => 11000] + $before)['addresses']['IPv6'] === []);
verify($probe(['ipv6Enabled' => false] + $sample)['addresses']['IPv6'] === []);
verify($probe(['link' => 'Down'] + $sample)['addresses'] === ['IPv4' => [], 'IPv6' => []]);
foreach ([['ipv6Enabled' => null], ['ipv6Enabled' => 0], ['ipv6Enabled' => '0'], ['IPv6' => [['flags' => null] + $address]],
    ['IPv6' => [['validUntil' => 10] + $address]], ['IPv6' => [$address, ['address' => 'fd40::2'] + $address]],
    ['IPv6' => [['prefixLength' => 129] + $address]]] as $broken) {
    $observed = $probe($broken + $sample);
    verify(OperationFacts::available($observed, 'fd40::2') === null);
    verify(OperationFacts::available($observed, '10.40.0.2') === true);
}
$missing = $sample;
unset($missing['ipv6Enabled']);
$direct = ['mode' => 'Firewall'];
$disabled = ['ipv6Enabled' => false] + $sample;
foreach ([$probe($missing), $probe($sample, $missing), $probe($disabled, $sample), $probe($sample, $disabled),
    $probe(['ipv6Enabled' => 1] + $sample)] as $unknown) {
    verify($unknown['ipv6Enabled'] === null && OperationFacts::entryAvailable($unknown, $direct) === null);
    verify($unknown['addresses'] === ['IPv4' => ['10.40.0.2'], 'IPv6' => null]);
}
foreach ([true, false] as $enabled) {
    $routed = $probe(['ipv6Enabled' => $enabled, 'IPv6' => []] + $sample, null, ['IPv6' => '']);
    verify($routed['addresses']['IPv6'] === null && OperationFacts::entryAvailable($routed, $direct) === $enabled);
}
verify(OperationFacts::entryAvailable(['link' => 'Up'], $direct) === null);
verify(OperationFacts::entryAvailable(['link' => 'Down', 'ipv6Enabled' => null], $direct) === false);
verify($probe($missing, $sample)['addresses'] === ['IPv4' => ['10.40.0.2'], 'IPv6' => null]);
verify($probe($missing)['addresses'] === ['IPv4' => ['10.40.0.2'], 'IPv6' => null]);
verify(OperationFacts::available($probe($sample, $before), 'fd40::2') === null);
verify(OperationFacts::available($probe(['IPv6' => []] + $sample), 'fd40::2') === false);

$rule6 = ['name' => 'v6', 'families' => ['IPv6'], 'protocols' => ['UDP'], 'addressCategories' => ['ULA'],
    'externalCIDRs' => ['fd40::/64']] + rule();
$state = ['revision' => '2', 'interface' => 'wan', 'rules' => [rule(), $rule6]];
$discover = fn($facts) => InterfaceQuery::discover($state, fn() => $facts);
$data = $discover($both);
verify(array_column($data['interfaces'], 'state') === ['Ready', 'Ready']);
verify(array_column($discover($observed)['interfaces'], 'state') === ['Ready', 'Unknown']);
verify(InterfaceQuery::sample($data['interfaces']) === InterfaceQuery::sample($discover(['observedAt' => gmdate('c', 23)] + $both)['interfaces']));
$raw = json_encode($data, JSON_THROW_ON_ERROR);
verify(count(InterfaceQuery::response($raw, [])['interfaces']) === 2);
$limited = InterfaceQuery::response($raw, ['wan/IPv6' => true]);
verify(count($limited['interfaces']) === 1 && $limited['interfaces'][0]->addresses[0]->address === 'fd40::2');
verify(InterfaceQuery::response($raw, ['wan/IPv6' => true, 'opt1/IPv4' => true])['error']['code'] === 'LocalDenied');
$duplicate = $data;
$duplicate['interfaces'][1] = $data['interfaces'][0];
rejects(fn() => InterfaceQuery::response(json_encode($duplicate), []));
$data['interfaces'][1]['addresses'] = $data['interfaces'][0]['addresses'];
rejects(fn() => InterfaceQuery::response(json_encode($data), []));
