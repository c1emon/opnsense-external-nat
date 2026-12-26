<?php
namespace Clemon\ExternalNat;

require __DIR__ . '/../support/common.php';
[$store, $service] = guest();
verify(InterfaceFacts::current('opt9')['device'] === 'epair0a');
$original = hash_file('sha256', '/conf/config.xml');
$main = RuntimeReader::pf();
verify($main['nat'] && $main['filter']);
$listener = <<<'SERVER'
$socket = stream_socket_server('tcp://10.51.0.10:443');
if (!$socket) exit(2);
echo "ready\n";
while ($client = @stream_socket_accept($socket, 45)) {
    fwrite($client, "enat-backend\n");
    fclose($client);
}
SERVER;
$server = proc_open(['/usr/sbin/jexec', 'enatserver', PHP_BINARY, '-r', $listener],
    [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => STDERR], $pipes);
function connectTest(string $address, int $port): bool
{
    global $server;
    verify(proc_get_status($server)['running']);
    exec("/usr/sbin/jexec enatclient /usr/bin/nc -w 2 $address $port </dev/null", $lines, $rc);
    verify(($rc === 1 && !$lines) || ($rc === 0 && $lines === ['enat-backend']));
    return $rc === 0;
}
try {
    verify(trim(fgets($pipes[1])) === 'ready');
    $op = example('create-delete')[1]->request->body->upsert[0];
    $op->mapping->interface = 'opt9';
    $op->mapping->externalAddress = '10.41.0.2';
    $op->mapping->targetAddress = '10.51.0.10';
    configure($store, $service, ['interface' => 'opt9', 'maxMappings' => 1, 'maxEndpoints' => 1,
        'rules' => [array_replace(rule(), ['externalCIDRs' => ['10.41.0.2/32']])]]);
    verify(!connectTest('10.41.0.2', 8443));
    $reply = applyBatch($store, $service, [$op]);
    verify($reply['results'][0]['outcome'] === 'Accepted' && !$reply['risks']);
    verify(connectTest('10.41.0.2', 8443));
    verify(!connectTest('10.41.0.2', 8444) && !connectTest('10.51.0.10', 443));
    verify(connectTest('10.41.0.2', 8443));
    $deleted = applyBatch($store, $service, [], [$op->mapping->mappingId]);
    verify($deleted['results'][0]['outcome'] === 'Deleted' && !$deleted['risks']
        && !$store->mappings()['records'] && PfObservation::emptyAnchor(RuntimeReader::pf(...)));
    verify(!connectTest('10.41.0.2', 8443));
    clearLab($store, $service);
    $after = RuntimeReader::pf();
    verify($main['nat'] === $after['nat'] && $main['filter'] === $after['filter']
        && hash_file('sha256', '/conf/config.xml') === $original);
    echo "New TCP connections, direct VIP denial, draft isolation and deletion passed\n";
} finally {
    proc_terminate($server);
    fclose($pipes[1]);
    proc_close($server);
}
