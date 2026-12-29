<?php
namespace Clemon\ExternalNat;

$clock = 0;
$now = 1800000000;
require __DIR__ . '/../support/simulation.php';

function hrtime(bool $asNumber): int
{
    global $clock;
    verify($asNumber);
    return $clock;
}

function time(): int
{
    global $now;
    return $now;
}

if (($argv[1] ?? '') === 'resume') {
    // Only carry simulated PF across processes. Reopen the parent's SQLite and hints on disk.
    StaticAnchor::$live = json_decode($argv[4], true, 16, JSON_THROW_ON_ERROR);
    $worker = new MappingService(new StateStore($argv[2], $argv[2] . '.lock', $argv[3]));
    $worker->inspectCycle();
    verify(StaticAnchor::$writes === 1, 'Deferred peer must retry before its original deadline');
    verify(StaticAnchor::$live == json_decode($argv[5], true, 16, JSON_THROW_ON_ERROR));
    $worker->inspectCycle();
    verify(StaticAnchor::$writes === 1, 'No repeated early attempt');
    exit;
}

$ops = example('static-tcp-udp')[1]->request->body->upsert;
$rule = ['externalPorts' => ['56301'], 'targetPorts' => ['56301'], 'protocols' => ['TCP', 'UDP']] + rule();
configure($store, $service, ['rules' => [$rule]]);
foreach ([false, true] as $failFirst) {
    verify(array_column(applyBatch($store, $service, $ops)['results'], 'outcome') === ['Accepted', 'Accepted']);
    $expected = StaticAnchor::$live;
    $original = $store->mappings()['records'];
    [$first, $second] = array_keys($original);

    // Two failed same-version repairs enter backoff. Wall time never advances.
    StaticAnchor::$live = [];
    StaticAnchor::$failLoads = 2;
    $service->inspectCycle();
    $backoff = $store->mappings()['records'];
    foreach ($backoff as $row) {
        verify($row['retry'] === ['failures' => 1, 'due' => $now + 60]);
    }
    StaticAnchor::$disabled = true;
    rejects(fn() => $service->inspectCycle());
    StaticAnchor::$disabled = false;
    StaticAnchor::$failLoads = (int)$failFirst;
    StaticAnchor::$beforeLoad = static function () use (&$clock): void {
        $clock += 4000000000;
    };
    $writes = StaticAnchor::$writes;
    $service->inspectCycle();
    verify(StaticAnchor::$writes === $writes + 1);
    $after = $store->mappings()['records'];
    verify($after[$second] === $backoff[$second]);
    if ($failFirst) {
        unset($expected[$first]);
        $original[$first] = $backoff[$first];
        $original[$first]['retry'] = ['failures' => 2, 'due' => $now + 120];
    }
    verify($after[$first] === $original[$first] && StaticAnchor::$live === array_diff_key($expected, [$second => true]));

    $process = proc_open([PHP_BINARY, __FILE__, 'resume', $dir, simulatedFilterFile(),
        json_encode(StaticAnchor::$live, JSON_THROW_ON_ERROR), json_encode($expected, JSON_THROW_ON_ERROR)], [], $pipes);
    verify(is_resource($process) && proc_close($process) === 0);
    verify($store->mappings()['records'] === $original);
    StaticAnchor::$live = $expected;
    applyBatch($store, $service, [], array_column(array_column($original, 'entry'), 'mappingId'));
}
