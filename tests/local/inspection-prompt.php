<?php
namespace Clemon\ExternalNat;

require __DIR__ . '/../support/simulation.php';
require __DIR__ . '/../../net/external-nat/src/etc/inc/plugins.inc.d/external_nat.inc';

function touch(string $path): bool
{
    global $pending;
    return \touch($path === InspectionWorker::PENDING ? $pending : $path);
}

function exec(string $command, &$output, &$status): void
{
    global $pending, $dispatches;
    verify(str_contains($command, 'configctl -d external-nat inspect') && file_exists($pending));
    ++$dispatches;
    $status = 1;
}

function unlink(string $path): bool
{
    global $argv;
    $removed = \unlink($path);
    if ($removed && $path === ($argv[1] ?? null)) {
        exit(42); // Die immediately after consuming the prompt, without throwing.
    }
    return $removed;
}

if ($argc === 2) {
    InspectionWorker::inspect($store, $argv[1], fopen('php://fd/3', 'r+'));
    exit(1);
}

configure($store, $service, ['inspectionMinutes' => 1440]);
verify(InspectionWorker::intervalMinutes($store->mappings()) === 1440);
$pending = "$dir/pending";
$worker = tmpfile();
verify(flock($worker, LOCK_EX | LOCK_NB));
$tick = static fn(int $minute) => InspectionWorker::tick($store, $pending, $worker, $minute);
$last = static fn() => stream_get_contents($worker, -1, 0);
$tick(100);
$tick(101);
verify($last() === '100');

$dispatches = 0;
$mask = umask();
external_nat_notify();
verify($dispatches === 1 && umask() === $mask && (fileperms($pending) & 0777) === 0600);
$tick(102);
verify($last() === '102' && !file_exists($pending));

// An immediate success keeps the prior schedule and a concurrent prompt.
touch($pending);
StaticAnchor::$onRead = static fn() => touch($pending);
InspectionWorker::inspect($store, $pending, $worker);
StaticAnchor::$onRead = null;
verify(file_exists($pending) && $last() === '102');
InspectionWorker::inspect($store, $pending, $worker);
$tick(103);
verify(!file_exists($pending) && $last() === '102');

touch($pending);
$child = proc_open([PHP_BINARY, __FILE__, $pending], [3 => $worker], $pipes);
verify(is_resource($child) && proc_close($child) === 42);
clearstatcache();
verify(!file_exists($pending) && $last() === '');
$tick(104);
$tick(105);
verify($last() === '104');
