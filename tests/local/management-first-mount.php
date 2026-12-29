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

// Real pipes, fake pfctl. An absent child rejects every scoped read.
function proc_open($command, $spec, &$pipes, $cwd, $env)
{
    global $mode, $round, $scoped;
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
            'occupied' => $round === 2 ? "/external-nat/sub\n" : "other\n",
            'same' => $round > 0 ? "external-nat\n" : "other\n",
            'similar' => "other-external-nat\nexternal-nat-old\n",
            default => "other\n",
        },
        ['-Psn'] => match ($mode) {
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
$mode = 'absent';
$round = $scoped = 0;
$store = simulatedStore(sys_get_temp_dir() . '/enat-' . bin2hex(random_bytes(8)));
$manage = new ManagementService($store);
$manage->execute('initialize', '{"confirmNew":true}');
$manage->execute('register', '{"revision":"0"}');
$reload = fn() => $manage->execute('reload', '{"revision":"1","confirmGlobal":true}');
verify($manage->execute('verifyAnchors', '{}')['anchors'] === 'Mismatch' && $round === 2);
verify($reload()['reloadConfirmed'] && $round === 4 && NativeReload::$calls === 1);
foreach (['similar' => 'Mismatch', 'unreadable' => 'Unknown'] as $mode => $expected) {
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
