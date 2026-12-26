<?php
namespace Clemon\ExternalNat;
require __DIR__ . '/../support/common.php';
[$store, $service] = guest();

// In the worker, hand the real pfctl the supervisor's still-open input pipe and the operation lock.
function proc_open($command, $spec, &$pipes, $cwd, $env)
{
    global $worker;
    if (!$worker || $command !== ['/sbin/pfctl', '-a', 'external-nat', '-f', '-']) {
        return \proc_open($command, $spec, $pipes, $cwd, $env);
    }
    $payload = stream_get_contents($spec[0]);
    $spec[0] = STDIN;
    $proc = \proc_open($command, $spec, $pipes, $cwd, $env);
    verify(proc_get_status($proc)['running']);
    echo json_encode([getmypid(), $payload]), PHP_EOL;
    fflush(STDOUT);
    return $proc;
}

$worker = ($argv[1] ?? '') === 'worker';
if ($worker) {
    applyBatch($store, $service, example('create-delete')[1]->request->body->upsert);
    throw new \RuntimeException('Worker survived');
}
configure($store, $service, ['rules' => [rule()], 'maxMappings' => 1, 'maxEndpoints' => 1]);
$proc = \proc_open([PHP_BINARY, __FILE__, 'worker'], [['pipe', 'r'], ['pipe', 'w'], STDERR], $pipes);
stream_set_timeout($pipes[1], 40);
[$pid, $input] = json_decode(fgets($pipes[1]), true, 3, JSON_THROW_ON_ERROR);
$pending = $store->mappings();
$status = proc_get_status($proc);
verify($status['running'] && $pid === $status['pid'] && $pending['records']['@m-a']['result'] === 'Pending');
verify($input === StaticAnchor::render($pending['records']));
verify(proc_terminate($proc, 9));
for ($i = 0; $i < 50 && proc_get_status($proc)['running']; ++$i) {
    usleep(50000);
}
verify(!proc_get_status($proc)['running']);
try {
    applyBatch($store, $service, [], ['m-a']);
    verify(false, 'Inherited lock missing');
} catch (\RuntimeException $error) {
    verify($error->getMessage() === 'State operation unavailable');
}
verify(fwrite($pipes[0], $input) === strlen($input));
fclose($pipes[0]);
fclose($pipes[1]);
proc_close($proc);
for ($i = 0; $i < 60; ++$i) {
    try {
        $store->locked(fn() => []);
        break;
    } catch (\RuntimeException) {
        usleep(100000);
    }
}
verify($i < 60 && isset(StaticAnchor::read($pending['records'])['live']['@m-a']));
$view = $service->execute('observe', (object)[]);
verify(!$view['risks'] && $view['mappings'][0]['endpoints'][0]['commit']['result'] === 'Failed'
    && PfObservation::emptyAnchor(RuntimeReader::pf(...)));
clearLab($store, $service);
echo "Inherited lock, late PF arrival and pending cleanup passed\n";
