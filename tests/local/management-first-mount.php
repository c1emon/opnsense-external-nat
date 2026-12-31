<?php
namespace Clemon\ExternalNat;

require __DIR__ . '/../support/common.php';
require_once __DIR__ . '/../../net/external-nat/src/opnsense/mvc/app/library/Clemon/ExternalNat/autoload.php';

class NativeReload
{
    public static int $calls = 0;
    public static function run(): bool
    {
        ++self::$calls;
        return true;
    }
}

class InterfaceFacts
{
    public static function current(string $interface): array
    {
        return ['device' => 'vtnet2', 'link' => 'Up'];
    }

    public static function binding(string $path, string $interface): array
    {
        return self::current($interface);
    }
}

// Real pipes, fake pfctl. An absent child rejects every scoped read.
function proc_open($command, $spec, &$pipes, $cwd, $env)
{
    global $mode, $round, $scoped;
    if (array_slice($command, 4) === ['/usr/local/libexec/external-nat-ifprobe', '--local']) {
        return \proc_open([PHP_BINARY, '-n', '-r', 'echo json_encode(["192.168.1.1"]);'], $spec, $pipes, $cwd, $env);
    }
    verify($command[4] === '/sbin/pfctl');
    $args = array_slice($command, 5);
    if ($args === ['-si']) {
        ++$round;
    }
    if ($args[0] === '-a') {
        ++$scoped;
    }
    $raw = match ($args) {
        ['-si'] => $mode === 'disabled' && $round === 2 ? "Status: Disabled\n" : "Status: Enabled for test\n",
        ['-s', 'Anchors'] => match ($mode) {
            'unreadable' => null,
            'truncatedNames' => "other\nexternal-na",
            'emptyNames' => '',
            'occupied' => $round === 2 ? "/external-nat/sub\n" : "other\n",
            'same' => $round > 0 ? "external-nat\n" : "other\n",
            'similar' => "other-external-nat\nexternal-nat-old\n",
            default => "other\n",
        },
        ['-Psn'] => match ($mode) {
            'similar' => "rdr-anchor \"external-nat-old\" all\n",
            'partial' => "rdr-anchor \"external-nat\" all\n",
            'unstable' => "rule $round\n",
            'truncated' => 'rule',
            'failed' => null,
            default => '',
        },
        ['-Psr'] => $mode === 'filter' ? "anchor \"external-nat\" all\n" : "pass all\n",
        default => null,
    };
    $script = $raw === null ? 'fwrite(STDERR, "Anchor does not exist"); exit(1);' : 'echo $argv[1];';
    return \proc_open([PHP_BINARY, '-n', '-r', $script, $raw ?? ''], $spec, $pipes, $cwd, $env);
}

umask(0077);
$round = $scoped = 0;
$store = simulatedStore(sys_get_temp_dir() . '/enat-' . bin2hex(random_bytes(8)));
$manage = new ManagementService($store);
$manage->execute('initialize', '{"confirmNew":true}');
foreach (['truncatedNames', 'unreadable'] as $mode) {
    rejects(RuntimeReader::nameAvailable(...));
    rejects(RuntimeReader::anchor(...));
    rejects(fn() => $manage->execute('register', '{"revision":"0"}'));
    verify(!$store->mappings()['registerAnchors'] && !$scoped, $mode);
}
$mode = 'emptyNames';
verify(RuntimeReader::anchor() === ['children' => '', 'rdrRules' => '', 'filterRules' => ''] && !$scoped);
$manage->execute('register', '{"revision":"0"}');
$mode = 'absent';
$reload = fn() => $manage->execute('reload', '{"revision":"1","confirmGlobal":true}');
verify($manage->execute('verifyAnchors', '{}')['anchors'] === 'Mismatch' && $round === 2);
verify($reload()['reloadConfirmed'] && $round === 4 && NativeReload::$calls === 1);
foreach (['similar' => 'Mismatch', 'unreadable' => 'Unknown', 'truncatedNames' => 'Unknown'] as $mode => $expected) {
    $token = $store->hint->sample('1', 'runtime', []);
    ManagementEvidence::publish($store, '1', 'inspection', ['mappings' => [], 'changeToken' => $token]);
    verify(ManagementEvidence::read($store, $store->mappings())['fresh']);
    verify($manage->execute('verifyAnchors', '{}')['anchors'] === $expected);
    verify(!ManagementEvidence::read($store, $store->mappings())['fresh']);
}
foreach (['disabled', 'occupied', 'same', 'partial', 'filter', 'unstable', 'truncated', 'failed'] as $mode) {
    $round = 0;
    verify($manage->execute('verifyAnchors', '{}')['anchors'] === 'Unknown', $mode);
    $round = 0;
    rejects($reload);
}
verify(!$scoped && NativeReload::$calls === 1);
$mode = 'absent';
verify(!PfObservation::sample(RuntimeReader::pf(...))['stable'] && $scoped === 6);
verify($store->requestDisable());
verify($manage->execute('verifyAnchors', '{}')['anchors'] === 'Unknown');
rejects($reload);
verify(NativeReload::$calls === 1);

// Orphans or rollback protection still block enable even with both hooks absent.
$guarded = simulatedStore(sys_get_temp_dir() . '/enat-' . bin2hex(random_bytes(8)));
$guarded->initialize();
$guard = new MappingService($guarded);
foreach ([
    ['orphans' => [['address' => null, 'externalPort' => null, 'protocol' => 'TCP', 'targetAddress' => '10.0.0.1',
        'targetPort' => 443, 'endpointVersion' => null, 'withdrawal' => 'Unknown']]],
    ['orphans' => [], 'audit' => str_repeat('a', 64), 'rollbackId' => str_repeat('b', 32)],
] as $change) {
    $state = $guarded->locked(fn() => $guarded->saveMappings(array_replace(
        $guarded->mappings(), ['emergencyDisabled' => true], $change
    )));
    $round = 0;
    rejects(fn() => $guard->maintenance('enable', json_encode(['expectedRevision' => $state['revision']])));
    verify($guarded->mappings() === $state && !$round);
}

// A rollback may be acknowledged before registration only after two complete, identical absent reads.
$ack = fn() => $guard->acknowledgeRollback($state['revision'], $state['rollbackId']);
$scoped = 0;
foreach (['disabled', 'occupied', 'same', 'partial', 'filter', 'unstable', 'truncated', 'failed', 'unreadable'] as $mode) {
    $round = 0;
    rejects($ack);
    verify($round > 0 && !$scoped && $guarded->mappings() === $state, $mode);
}
$mode = 'absent';
$round = 0;
verify($ack()['acknowledged'] === $state['rollbackId'] && $round === 2 && !$scoped);
verify(!$guarded->mappings()['rollbackId'] && $guarded->mappings()['emergencyDisabled']);

// A disabled, never-registered database cannot be registered until enable succeeds.
$root = sys_get_temp_dir() . '/enat-' . bin2hex(random_bytes(8));
verify(mkdir($root, 0700));
$fresh = simulatedStore("$root/fresh");
$fresh->initialize();
$meta = LifecycleBackup::create($fresh, "$root/backup");
$prepared = LifecycleRestore::prepare("$root/backup", "$root/recovery", $meta['revision']);
verify(!$prepared['installed'] && $prepared['emergencyDisabled']);
$restored = simulatedStore("$root/recovery/ready");
LifecycleRestore::resetEvidence($restored, $prepared['revision']);
$disabled = (new MappingService($fresh))->maintenance('disable', '{}');
verify($disabled['accepted'] && $fresh->mappings()['emergencyDisabled']);
foreach ([$fresh, $restored] as $empty) {
    $service = new MappingService($empty);
    $setup = new ManagementSetup($empty);
    $before = $empty->mappings();
    verify(!$before['registerAnchors'] && $before['emergencyDisabled'] && !$before['records']);
    rejects(fn() => $setup->execute('register', ['revision' => $before['revision']]));
    $enable = fn() => $service->maintenance('enable', json_encode(['expectedRevision' => $before['revision']]));
    $scoped = 0;
    foreach (['disabled', 'occupied', 'same', 'partial', 'filter', 'unstable', 'truncated', 'failed', 'unreadable'] as $mode) {
        $round = 0;
        try {
            $enable();
            verify(false, $mode);
        } catch (\DomainException $e) {
            verify($e->getMessage() === 'PendingOperation' && $empty->mappings() === $before, $mode);
        }
    }
    $mode = 'absent';
    $round = 0;
    $reply = $enable();
    verify($reply['accepted'] && !$reply['risks'] && !$reply['protection']['emergencyDisabled']);
    verify(!$scoped && $round === 2 && !$empty->mappings()['registerAnchors']);
    verify($setup->execute('register', ['revision' => $reply['revision']])['registerAnchors']);
    $disabled = $service->maintenance('disable', '{}');
    rejects(fn() => $service->maintenance('enable', json_encode(['expectedRevision' => $disabled['revision']])));
    verify($empty->mappings()['emergencyDisabled'] && $scoped > 0);
    $retired = $service->maintenance('retire', json_encode([
        'expectedRevision' => $disabled['revision'], 'confirmRetire' => true,
    ]));
    verify($retired['accepted'] && $empty->mappings()['retiring']);
}
verify(NativeReload::$calls === 1);
