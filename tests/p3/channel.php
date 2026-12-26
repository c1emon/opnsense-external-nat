<?php
namespace Clemon\ExternalNat;
require __DIR__ . '/../support/common.php';
[$store, $service] = guest();
configure($store, $service, ['rules' => [rule()], 'maxMappings' => 2, 'maxEndpoints' => 2]);

// Exercise the installed configd action. Deliberately abandon the client socket after submission.
$op = example('lost-response')[1]->request->body;
$op->expectedRevision = $store->mappings()['revision'];
$raw = json_encode($op, JSON_THROW_ON_ERROR);
$body = MappingRequest::parse('apply', $raw);
$nonce = bin2hex(random_bytes(16));
$directory = "/tmp/external-nat-$nonce";
$path = "$directory/apply";
verify(mkdir($directory, 0700));
try {
    $listener = stream_socket_server("unix://$path");
    verify($listener !== false);
    $proc = proc_open(['/usr/local/sbin/configctl', 'external-nat', 'apply', $nonce],
        [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
    verify(is_resource($proc));
    $socket = stream_socket_accept($listener, 12);
    verify($socket && fwrite($socket, $raw) === strlen($raw));
    stream_socket_shutdown($socket, STREAM_SHUT_WR);
    fclose($socket);
    fclose($listener);
    $code = proc_close($proc);
} finally {
    if (file_exists($path)) {
        unlink($path);
    }
    rmdir($directory);
}
$state = $store->mappings();
$row = $state['records']['@m-a'];
verify($row['result'] === 'Succeeded' && !$row['confirming'] && $row['baseRevision'] === $op->expectedRevision);
verify($service->execute('apply', $body)['error']['code'] === 'RevisionConflict');
verify($state === $store->mappings() && StaticAnchor::read($state['records'])['live'] === $state['records']);
echo "Lost configd response, verified persisted success and stale rejection (client exit $code)\n";
$bad = example('apply-versions')[0]->request->body->upsert[2];
$bad->mapping->targetPort = 65536;
$reply = applyBatch($store, $service, [$bad], ['m-a']);
verify(array_column($reply['results'], 'outcome') === ['Deleted', 'Rejected']
    && $reply['results'][1]['reason'] === 'InvalidEntry');
clearLab($store, $service);
echo "Independent delete survived invalid peer\n";
