<?php
namespace Clemon\ExternalNat;
require __DIR__ . '/../support/common.php';
classes(__DIR__ . '/../../net/external-nat/src/opnsense/mvc/app/library/Clemon/ExternalNat');

$sample = ['index' => 7, 'link' => 'Up', 'now' => 10, 'monotonic' => 10000, 'observed' => 12, 'ipv6Enabled' => null,
    'IPv4' => array_map(fn($ip) => ['address' => $ip, 'prefixLength' => 24], ['10.40.0.2', '10.40.0.3', '10.41.0.2'])];
$binding = fn() => ['device' => 'vtnet1', 'IPv4' => 'dhcp'];
$pair = fn($data) => str_repeat(json_encode($data) . "\n", 2);
$collect = fn($data) => InterfaceFacts::collect($binding, fn() => $pair($data));
$state = ['revision' => '1', 'interface' => 'opt1', 'rules' => [rule(), rule()]];
$discover = fn($data) => InterfaceQuery::discover($state, fn() => $collect($data));
$raw = json_encode($discover($sample));
$query = '{"interface":"opt1","family":"IPv4"}';
$queries = InterfaceQuery::queries('{"queries":[' . $query . ']}');
rejects(fn() => InterfaceQuery::queries('{"queries":[' . $query . ',' . $query . ']}'));
verify(InterfaceQuery::response($raw, $queries + ['wan/IPv4' => true])['error']['code'] === 'LocalDenied');
$visible = InterfaceQuery::response($raw, $queries)['interfaces'][0];
verify(array_column($visible->addresses, 'address') === ['10.40.0.2', '10.40.0.3']);
verify(!str_contains($raw, 'vtnet1') && !str_contains($raw, '10.41.0.2'));
verify($discover(array_replace($sample, ['link' => 'Down']))['interfaces'][0]['reasons'] === ['LinkDown']);
verify($discover(array_replace($sample, ['IPv4' => []]))['interfaces'][0]['state'] === 'NotReady');
verify($discover(array_replace($sample, ['IPv4' => null]))['interfaces'][0]['state'] === 'Unknown');
$reads = [json_encode($sample), json_encode(array_replace($sample, ['index' => 8]))];
rejects(fn() => InterfaceFacts::collect($binding, fn() => implode("\n", $reads) . "\n"));
$none = InterfaceQuery::discover(['revision' => '0', 'rules' => []], fn() => throw new \Exception());
verify(InterfaceQuery::response(json_encode($none), [])['interfaces'] === []);
verify(InterfaceQuery::response(json_encode($none), $queries)['error']['code'] === 'LocalDenied');
$lock = tempnam(sys_get_temp_dir(), 'enat');
$missing = new StateStore($lock . '.missing', $lock, simulatedFilterFile());
$service = new MappingService($missing);
$body = example('check-association')[0]->request->body;
$reply = $service->execute('check', $body);
verify($reply['revision'] === null && array_column($reply['results'], 'decision') === array_fill(0, 3, 'Unknown'));
unlink($lock);
echo "P2.2 discovery and sample checks passed\n";

$xml = tempnam(sys_get_temp_dir(), 'enat');
$todo = $xml . '.todo';
file_put_contents($xml, '<opnsense><interfaces><opt1><if>vtnet2</if><enable/><ipaddr>dhcp</ipaddr></opt1></interfaces></opnsense>');
verify(InterfaceFacts::binding($xml, 'opt1', $todo)['device'] === 'vtnet2');
rejects(fn() => InterfaceFacts::binding($xml, 'wan', $todo));
file_put_contents($todo, '{"opt1":{"pending_action":"delete"}}');
rejects(fn() => InterfaceFacts::binding($xml, 'opt1', $todo));
unlink($todo);
unlink($xml);
$once = true;
$vanish = function () use (&$once, $binding) {
    if (!$once) {
        throw new \OutOfBoundsException();
    }
    $once = false;
    return $binding();
};
$changed = InterfaceQuery::discover($state, fn() => InterfaceFacts::collect($vanish, fn() => $pair($sample)));
verify($changed['interfaces'][0]['state'] === 'Unknown');
