<?php
namespace Clemon\ExternalNat;
require __DIR__ . '/../support/common.php';
[$store, $service] = guest();
configure($store, $service, ['rules' => [rule()], 'maxMappings' => 1, 'maxEndpoints' => 1]);

function proc_open($command, $spec, &$pipes, $cwd, $env)
{
    global $loads, $failProbe;
    if (!empty($failProbe) && in_array('/usr/local/libexec/external-nat-ifprobe', $command, true)
        && end($command) === 'vtnet1') {
        return false;
    }
    if ($command === ['/sbin/pfctl', '-a', 'external-nat', '-f', '-']) {
        ++$loads;
    }
    return \proc_open($command, $spec, $pipes, $cwd, $env);
}

$loads = 0;
require __DIR__ . '/lifecycle.php';
verify($loads === 1);
$failProbe = true;
$unknown = $service->execute('observe', (object)[]);
$failProbe = false;
verify(!$unknown['coverage']['runtime'] && $unknown['mappings'][0]['phase'] === 'Active'
    && $unknown['mappings'][0]['endpoints'][0]['runtime']['result'] === 'Unknown' && $loads === 1);
exec('/sbin/ifconfig vtnet1 inet 10.40.0.2 -alias', $output, $status);
verify(!$status);
try {
    $paused = $service->execute('observe', (object)[])['mappings'][0];
    verify($paused['phase'] === 'Paused' && $paused['endpoints'][0]['runtime']['result'] === 'Missing');
    $service->execute('rebind', (object)[]);
    verify(PfObservation::emptyAnchor(RuntimeReader::pf(...)));
} finally {
    exec('/sbin/ifconfig vtnet1 inet 10.40.0.2/24 alias', $output, $status);
    verify(!$status);
}
$service->execute('observe', (object)[]);
verify($service->needsRebind());
$service->execute('rebind', (object)[]);
$active = $service->execute('observe', (object)[])['mappings'][0];
verify($active['phase'] === 'Active' && $active['mappingVersion'] === $first['mappingVersion']
    && $active['endpoints'][0]['endpointVersion'] > $first['endpoints'][0]['endpointVersion']
    && $active['endpoints'][0]['runtime']['result'] === 'Match');
configure($store, $service, ['rules' => []]);
$op->mapping->metadata = (object)['owner' => 'stopped'];
verify(applyBatch($store, $service, [$op])['results'][0]['outcome'] === 'Updated');
verify($store->mappings()['records']['@m-a']['phase'] === 'Stopped');
clearLab($store, $service);
$before = $store->snapshot()['revision'];
$reply = applyBatch($store, $service, [], ['m-a']);
verify($reply['revision'] > $before && $reply['results'][0]['mappingVersion'] === null
    && $reply['results'][0]['effects'] === ['RevisionAdvanced', 'WithdrawalVerified']);
echo "P2.3 lost reply, metadata, alias withdrawal and reopening, repeated delete passed\n";
