<?php
namespace Clemon\ExternalNat;

require __DIR__ . '/../support/common.php';
require_once __DIR__ . '/../../net/external-nat/src/opnsense/mvc/app/library/Clemon/ExternalNat/autoload.php';

final class RuntimeReader
{
    public static bool $absent = false;
    public static array $change = [];
    public static int $samples = 0;

    public static function mountAbsent(): bool
    {
        return self::$absent;
    }

    public static function pf(): array
    {
        ++self::$samples;
        return self::$change + [
            'nat' => "rdr-anchor \"external-nat\" all\n", 'filter' => "anchor \"external-nat\" all\n",
            'rdrRules' => '', 'filterRules' => '', 'children' => '',
        ];
    }
}

final class NativeReload
{
    public static int $calls = 0;
    public static function run(): bool
    {
        global $store;
        // The callback must see registration disabled and be able to take both locks.
        $filter = fopen(simulatedFilterFile(), 'r');
        verify(flock($filter, LOCK_EX | LOCK_NB));
        try {
            $state = $store->locked(fn() => $store->mappings());
            verify(!$state['registerAnchors'] && $state['retiring'] && $state['emergencyDisabled']);
            verify(!$state['rules'] && !$state['sharing'] && !$state['maxMappings'] && !$state['maxEndpoints']);
        } finally {
            fclose($filter);
        }
        RuntimeReader::$absent = ++self::$calls === 3;
        return self::$calls !== 1;
    }
}

umask(0077);
$dir = sys_get_temp_dir() . '/enat-' . bin2hex(random_bytes(8));
$store = simulatedStore($dir);
$job = new LifecycleRetirement($store);
rejects($job->verify(...));
$store->initialize();
$store->enableAnchors('0');
$detach = fn() => $job->detach($store->snapshot()['revision'], true, true);
rejects($detach);
$save = fn(array $changes) => $store->firewallLocked(fn() => $store->saveMappings(array_replace($store->mappings(), $changes)));
$save(['retiring' => true, 'emergencyDisabled' => true, 'rules' => [rule()], 'maxMappings' => 1, 'maxEndpoints' => 1,
    'orphans' => [['address' => null, 'externalPort' => null, 'protocol' => 'TCP', 'targetAddress' => '10.0.0.1',
        'targetPort' => 443, 'endpointVersion' => null, 'withdrawal' => 'Unknown']]]);
rejects($detach);
$before = $save(['orphans' => []]);
$revision = $before['revision'];
rejects(fn() => $job->detach($revision, false, true));
rejects(fn() => $job->detach($revision, true, false));
rejects(fn() => $job->detach('0', true, true));
file_put_contents("$dir.lock", "\0");
rejects($detach);
file_put_contents("$dir.lock", '');
verify($store->requestDisable());
rejects($detach);
$store->consumeDisable();
verify(RuntimeReader::$samples === 0);
foreach ([['filter' => ''], ['nat' => ''], ['children' => "child\n"], ['filterRules' => "pass all\n"],
    ['rdrRules' => "rdr\n"], ['nat' => "truncated"]] as $change) {
    RuntimeReader::$change = $change;
    rejects($detach);
}
verify($store->mappings() === $before && NativeReload::$calls === 0);
RuntimeReader::$change = [
    'nat' => "rdr-anchor \"external-nat\" all\nrdr-anchor \"neighbor\" all\n",
    'filter' => "anchor \"external-nat\" all\nanchor \"neighbor\" all\n",
];
rejects($detach); // Lost acknowledgement after commit.
$after = $store->mappings();
verify($after['revision'] !== $revision && !$after['registerAnchors'] && NativeReload::$calls === 1);
rejects($job->verify(...));
rejects(fn() => $job->detach($revision, true, true));
rejects($detach); // Ownership cannot be inferred once registration is off.
verify(NativeReload::$calls === 1 && $store->mappings() === $after);
RuntimeReader::$absent = true; // Independently reviewed native reload.
verify($job->verify()['localRemovalVerified'] && !$job->verify()['controllerHandoffVerified']);
verify($detach()['reloadConfirmed'] === null && NativeReload::$calls === 1 && $store->mappings() === $after);
rejects(fn() => $store->enableAnchors($after['revision']));
verify($store->requestDisable());
rejects($job->verify(...));
$store->consumeDisable();
$save(['audit' => str_repeat('a', 64), 'rollbackId' => str_repeat('b', 32)]);
rejects($job->verify(...));
rejects($detach);

foreach (['unowned', 'still-mounted', 'removed'] as $scenario) {
    RuntimeReader::$absent = false;
    $store = simulatedStore("$dir-$scenario");
    $store->initialize();
    $job = new LifecycleRetirement($store);
    if ($scenario !== 'unowned') {
        $store->enableAnchors('0');
    }
    $state = $store->locked(fn() => $store->saveMappings(array_replace(
        $store->mappings(), ['retiring' => true, 'emergencyDisabled' => true]
    )));
    $attempt = fn() => $job->detach($state['revision'], true, true);
    if ($scenario === 'removed') {
        verify($attempt()['reloadConfirmed'] === true && $job->verify()['localRemovalVerified']);
    } else {
        rejects($attempt);
        rejects($job->verify(...));
        if ($scenario === 'unowned') {
            verify(NativeReload::$calls === 1 && $store->mappings() === $state);
        }
    }
}
