<?php
namespace Clemon\ExternalNat;
require __DIR__ . '/../support/common.php';

// Override one invocation in the test process only. Installed worker and subsequent PF are real.
function proc_open($command, $spec, &$pipes, $cwd, $env)
{
    global $fail;
    if ($fail && $command === ['/sbin/pfctl', '-a', 'external-nat', '-f', '-']) {
        $fail = false;
        $command = ['/usr/bin/false'];
    }
    return \proc_open($command, $spec, $pipes, $cwd, $env);
}

$worker = fopen('/var/run/external-nat.worker', 'r');
verify($worker && flock($worker, LOCK_SH));
[$store, $service] = guest();
$op = example('create-delete')[1]->request->body->upsert[0];
$op->mapping->externalAddress = '10.0.2.15';
configure($store, $service, ['rules' => [array_replace(rule(), ['externalCIDRs' => ['10.0.2.15/32']])],
    'maxMappings' => 1, 'maxEndpoints' => 1]);
$fail = true;
applyBatch($store, $service, [$op]);
$row = $store->mappings()['records']['@m-a'];
verify(!$fail && $row['result'] === 'Failed' && !$row['appliedAt'] && $row['retry']['failures'] === 1);
verify(PfObservation::emptyAnchor(RuntimeReader::pf(...)));
$service->execute('rebind', (object)[]);
verify($store->mappings()['records']['@m-a'] === $row);
echo "Failed attempt retained, immediate rebind suppressed\n";
flock($worker, LOCK_UN);
$deadline = $row['retry']['due'] + 100;
do {
    sleep(2);
    $new = $store->mappings()['records']['@m-a'];
    if (time() < $row['retry']['due']) {
        verify($new['endpointVersion'] === $row['endpointVersion']);
    }
} while (($new['result'] !== 'Succeeded' || $new['confirming']) && time() < $deadline);
verify(flock($worker, LOCK_SH));
verify($new['result'] === 'Succeeded' && !$new['confirming'] && !isset($new['retry'])
    && $new['mappingVersion'] === $row['mappingVersion'] && $new['endpointVersion'] > $row['endpointVersion']
    && strtotime($new['appliedAt']) >= $row['retry']['due']);
verify(StaticAnchor::read(['@m-a' => $new])['live'] === ['@m-a' => $new]);
clearLab($store, $service);
echo "Cron retried at or after due time, new version live and cleaned\n";
