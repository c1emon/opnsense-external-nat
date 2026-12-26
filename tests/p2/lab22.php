<?php
namespace Clemon\ExternalNat;
require __DIR__ . '/../support/common.php';
$step = example('check-association')[0];
[$store, $service] = guest();
function interfaces(): array
{
    $raw = shell_exec('php /usr/local/opnsense/scripts/external-nat/interfaces.php');
    return InterfaceQuery::response($raw, [])['interfaces'];
}
verify(!interfaces());
configure($store, $service, ['interface' => 'lan', 'rules' => [rule()]]);
verify(interfaces()[0]->state === 'NotReady' && $store->snapshot()['authorized']);
configure($store, $service, ['rules' => [array_replace(rule(), ['externalCIDRs' => ['192.168.1.0/24']])]]);
verify(interfaces()[0]->addresses[0]->address === '192.168.1.1');
configure($store, $service, ['interface' => 'wan', 'rules' => [array_replace(rule(), ['externalCIDRs' => ['10.0.2.0/24', '10.40.0.0/24']])]]);
$ips = array_column(interfaces()[0]->addresses, 'address');
sort($ips);
verify($ips === ['10.0.2.15', '10.40.0.2', '10.40.0.3']);
$before = $store->mappings();
$request = $step->request->body;
$request->expectedRevision = $before['revision'];
$reply = $service->execute('check', $request);
$actual = array_column($reply['results'], 'decision', 'mappingId');
$expected = array_column($step->response->body->results, 'decision', 'mappingId');
ksort($actual);
ksort($expected);
verify($actual === $expected && count($reply['results']) === 3);
$request->candidates[0]->targetAddress = '192.168.1.1';
verify($service->execute('check', $request)['results'][0]['reason'] === 'LocalDenied');
verify($store->mappings() === $before);
configure($store, $service, ['maxMappings' => 2, 'maxEndpoints' => 2]);
$op = ['intent' => 'Create', 'mapping' => $request->candidates[0]];
verify(applyBatch($store, $service, [$op])['results'][0]['reason'] === 'LocalDenied');
verify(!$store->mappings()['records']);
$op['mapping']->targetAddress = '10.50.0.10';
verify(applyBatch($store, $service, [$op])['results'][0]['outcome'] === 'Accepted');
verify(count(StaticAnchor::read($store->mappings()['records'])['live']) === 1);
exec('/sbin/ifconfig vtnet0 inet 10.50.0.10/32 alias', $output, $status);
verify($status === 0);
try {
    $view = $service->execute('observe', (object)[]);
    verify($view['mappings'][0]['phase'] === 'Stopped' && !$view['risks']
        && PfObservation::emptyAnchor(RuntimeReader::pf(...)));
} finally {
    exec('/sbin/ifconfig vtnet0 inet 10.50.0.10 -alias', $output, $status);
    verify($status === 0);
}
clearLab($store, $service);
echo "P2.2 LAN, DHCP, aliases, check association, local target passed\n";
