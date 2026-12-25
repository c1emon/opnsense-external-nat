<?php
// Disposable guest only. Interpose at the real load, after preflight, under the production lock.
namespace Clemon\ExternalNat;

if (PHP_SAPI !== 'cli' || getenv('ENAT_DISPOSABLE_LAB') !== '1'
    || trim(shell_exec('hostname')) !== 'OPNsense.internal'
    || !str_contains(shell_exec('ifconfig vtnet0'), '52:54:00:00:77:00')
    || !is_dir('/root/m14-stop') || file_exists('/root/m14-stop/ready')) {
    exit(2);
}

foreach (['MappingRequest', 'MappingService', 'StateStore', 'StaticPolicy', 'StaticAnchor',
          'InterfaceFacts', 'RuntimeReader', 'DnatConflict', 'PfObservation'] as $class) {
    require_once "/usr/local/opnsense/mvc/app/library/Clemon/ExternalNat/$class.php";
}

function proc_open($command, $spec, &$pipes, $cwd, $env)
{
    if ($command !== ['/sbin/pfctl', '-a', 'external-nat', '-f', '-']) {
        return \proc_open($command, $spec, $pipes, $cwd, $env);
    }
    $dir = '/root/m14-stop';
    $pending = (new StateStore())->mappings();
    if ($pending['records']['@m-a']['result'] !== 'Pending') {
        throw new \RuntimeException();
    }
    file_put_contents("$dir/input", stream_get_contents($spec[0]));
    $spec[0] = fopen("$dir/fifo", 'r');
    $child = \proc_open($command, $spec, $pipes, $cwd, $env);
    file_put_contents("$dir/ready", getmypid() . ' ' . proc_get_status($child)['pid'] . ' ' . $pending['revision'] . "\n");
    return $child;
}

$store = new StateStore();
$s = $store->mappings();
if ($s['records'] || $s['grant'] !== StaticPolicy::grant('10.40.0.2', '10.50.0.10', '8443:443,8444:444')) {
    exit(2);
}
$sample = json_decode(file_get_contents(__DIR__ . '/../../contracts/gateway/v1/examples/create-delete.json'));
$request = $sample->steps[1]->request->body;
$request->expectedRevision = $s['revision'];
(new MappingService($store))->execute('apply', MappingRequest::parse('apply', json_encode($request)));
throw new \RuntimeException('Parent survived fault injection');
