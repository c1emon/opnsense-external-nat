<?php
namespace Clemon\ExternalNat;

require __DIR__ . '/../support/common.php';
classes(__DIR__ . '/../../net/external-nat/src/opnsense/mvc/app/library/Clemon/ExternalNat');

// Exercise the real command reader without touching an interface.
function proc_open($command, $spec, &$pipes, $cwd, $env)
{
    global $calls, $fail;
    verify(array_slice($command, 0, 5) === ['/bin/timeout', '-k', '1', '2', '/usr/local/libexec/external-nat-ifprobe']);
    $calls[] = $args = array_slice($command, 5);
    $script = match ($args) {
        ['--pair', 'vtnet1'] => 'echo "first\nsecond\n"; exit(' . (int)$fail . ');',
        ['--local'] => 'echo "[\"10.40.0.2\"]\n";',
    };
    return \proc_open([PHP_BINARY, '-n', '-r', $script], $spec, $pipes, $cwd, $env);
}

$calls = [];
$fail = false;
rejects(fn() => RuntimeReader::interfacePair('--local'));
verify(RuntimeReader::interfacePair('vtnet1') === "first\nsecond\n");
$fail = true;
rejects(fn() => RuntimeReader::interfacePair('vtnet1'));
verify(RuntimeReader::localAddresses() === ['10.40.0.2']);
verify($calls === [['--pair', 'vtnet1'], ['--pair', 'vtnet1'], ['--local']]);
