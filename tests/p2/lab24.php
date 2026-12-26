<?php
namespace Clemon\ExternalNat;
require __DIR__ . '/../support/common.php';
[$store, $service] = guest();
require __DIR__ . '/allocation.php';
clearLab($store, $service);
configure($store, $service, ['rules' => [rule()], 'maxMappings' => 3, 'maxEndpoints' => 1]);
applyBatch($store, $service, [$b, $a]);
exec('/sbin/ifconfig vtnet1 inet 10.40.0.3 -alias', $output, $status);
verify(!$status);
try {
    $service->execute('observe', (object)[]);
    verify($store->mappings()['records']['@b']['phase'] === 'Paused');
} finally {
    exec('/sbin/ifconfig vtnet1 inet 10.40.0.3/32 alias', $output, $status);
    verify(!$status);
}
$service->execute('observe', (object)[]);
$again = $store->mappings()['records']['@b'];
verify($again['phase'] === 'Active' && $again['reason'] === 'CapacityExceeded' && !$again['endpointVersion']);
$cfg = StateStore::configuration($store->mappings());
$cfg['rules'][0]['externalCIDRs'] = ['10.40.0.3/32'];
$proc = proc_open(['php', '/usr/local/opnsense/scripts/external-nat/admin.php', 'commit'],
    [['pipe', 'r'], ['pipe', 'w'], STDERR], $pipes);
fwrite($pipes[0], json_encode($cfg));
fclose($pipes[0]);
$reply = json_decode(stream_get_contents($pipes[1]), true, 10, JSON_THROW_ON_ERROR);
fclose($pipes[1]);
verify(proc_close($proc) === 0 && $reply['affected'] === ['a'] && $reply['recalculation']['revision'] > $reply['revision']);
verify(array_keys(StaticAnchor::read($store->mappings()['records'])['live']) === ['@b']);
clearLab($store, $service);
echo "P2.4 conflicts, mixed batch, capacity, independent operations and admin commit passed\n";
