<?php
namespace Clemon\ExternalNat;

// Only between return6 and delete4 on the disposable fixed-backend candidate.
require __DIR__ . '/../support/common.php';
verify(PHP_SAPI === 'cli' && $argc === 1 && getenv('ENAT_DISPOSABLE_LAB') === '1'
    && trim(shell_exec('id -u')) === '0' && trim(shell_exec('hostname')) === 'OPNsense.internal'
    && trim(shell_exec('pkg query %v opnsense')) === '26.7'
    && trim(shell_exec('pkg query %v os-external-nat')) === '0.8.1'
    && in_array(trim(shell_exec('command -v pgrep')), ['/bin/pgrep', '/usr/bin/pgrep'], true)
    && !file_exists('/root/m4a2-before-loss.json'));
foreach ([0, 1, 2] as $i) {
    verify(str_contains(shell_exec("ifconfig vtnet$i"), "ether 52:54:00:00:77:0$i"));
}
$worker = fopen('/var/run/external-nat.worker', 'c+');
verify($worker && flock($worker, LOCK_SH));
classes('/usr/local/opnsense/mvc/app/library/Clemon/ExternalNat');
$binding = ['device' => 'vtnet1', 'IPv4' => '10.40.0.2', 'IPv6' => 'fd40::2'];
verify(InterfaceFacts::binding('/conf/config.xml', 'wan') === $binding);
require_once 'config.inc';
require_once 'util.inc';
verify(class_exists(\OPNsense\Core\Backend::class) && $config['interfaces']['lan']['if'] === 'vtnet0');
$wan = $config['interfaces']['wan'];
verify($wan['if'] === 'vtnet1' && $wan['ipaddr'] === '10.40.0.2' && $wan['subnet'] === '24'
    && $wan['ipaddrv6'] === 'fd40::2' && $wan['subnetv6'] === '64');
$store = new StateStore();
$snapshot = Snapshot::local($store);
verify($snapshot['verifiedBuild'] && Snapshot::capabilities($snapshot)['compatibility'] === 'Unsupported'
    && $snapshot['registerAnchors'] && !$snapshot['pending'] && !$snapshot['retiring']
    && !$snapshot['emergencyDisabled'] && !$snapshot['disabling'] && !$snapshot['saveFailed']);
$owned = [];
foreach (example('static-dual-stack')[4]->request->body->upsert as $op) {
    $owned['@' . $op->mapping->mappingId] = (array)$op->mapping;
}
verify(count($owned) === 4);

function checkSharedAnchor(StateStore $store, array $owned, bool $paused): array
{
    $state = $store->mappings();
    $rows = $state['records'];
    verify($state['interface'] === 'wan' && !$state['incidents'] && !$state['orphans']
        && count($rows) === 4 && !array_diff_key($owned, $rows));
    $pf = StaticAnchor::read($rows);
    verify($pf['hooks'] && $pf['complete'] && count($pf['live']) === ($paused ? 2 : 4));
    foreach ($rows as $key => $row) {
        $waiting = $paused && $row['entry']['family'] === 'IPv4';
        verify(MappingIdentity::sameNetwork($owned[$key], $row['entry']) && $row['device'] === 'vtnet1'
            && !$row['withdraw'] && !$row['confirming'] && !$row['deviations']
            && $row['phase'] === ($waiting ? 'Paused' : 'Active'));
        if ($waiting) {
            verify(!isset($pf['live'][$key]) && !$pf['reports'][$key]['runtime']['rules']);
        } else {
            verify($row['result'] === 'Succeeded' && $pf['reports'][$key]['conflict'] === 'Clear'
                && $pf['reports'][$key]['runtime']['result'] === 'Match');
        }
    }
    return $state;
}

function sharedFacts(bool $v4, ?bool $v6): void
{
    $facts = InterfaceFacts::current('wan');
    verify($facts['device'] === 'vtnet1' && $facts['link'] === 'Up'
        && OperationFacts::available($facts, '10.40.0.2') === $v4
        && OperationFacts::available($facts, 'fd40::2') === $v6
        && str_contains(shell_exec('ifconfig vtnet1'), 'inet6 fd40::2 '));
}

function sharedObserve(array $rows, string $phase): string
{
    $reply = MappingChannel::request('observe', '{}');
    // The socket closes before the follow-up. Wait for the installed script to exit
    // before changing interface facts or inspecting the durable result.
    $deadline = hrtime(true) + 40_000_000_000;
    do {
        usleep(100000);
        exec("pgrep -f '[/]external-nat/mapping[.]php observe ' >/dev/null", $out, $code);
    } while ($code === 0 && hrtime(true) < $deadline);
    verify($code === 1 && $reply['risks'] === [] && $reply['protection']['complete']
        && $reply['coverage']['declarations'] && $reply['coverage']['risks'] && count($reply['mappings']) === 4);
    foreach ($reply['mappings'] as $item) {
        $id = '@' . $item['mapping']['mappingId'];
        verify(isset($rows[$id]) && $item['mappingVersion'] === $rows[$id]['mappingVersion']
            && count($item['endpoints']) === 1 && $item['endpoints'][0]['endpointVersion'] === $rows[$id]['endpointVersion']);
        if ($rows[$id]['entry']['family'] === 'IPv4') {
            verify($item['phase'] === 'Paused' && $item['reasons'] === match ($phase) {
                'lost' => ['NoAddress'], 'unknown' => ['EvidenceIncomplete'], 'return' => [],
            });
        } else {
            verify($item['phase'] === 'Active' && $item['endpoints'][0]['runtime']['result'] ===
                ($phase === 'unknown' ? 'Unknown' : 'Match'));
        }
        unset($rows[$id]);
    }
    verify(!$rows && ($phase !== 'unknown' || !$reply['coverage']['runtime']));
    return $reply['revision'];
}

function restoreSharedIPv4(): void
{
    exec('/sbin/ifconfig vtnet1 inet 10.40.0.2/24 alias', $out, $code);
    verify($code === 0);
}

sharedFacts(true, true);
$initial = checkSharedAnchor($store, $owned, false);
$removed = $changed = false;
try {
    exec('/sbin/ifconfig vtnet1 inet 10.40.0.2 -alias', $out, $code);
    verify($code === 0);
    $removed = true;
    sharedFacts(false, true);
    $revision = sharedObserve($initial['records'], 'lost');
    $paused = checkSharedAnchor($store, $owned, true);
    verify($revision === $paused['revision']);
    foreach ($paused['records'] as $key => $row) {
        if ($row['entry']['family'] === 'IPv6') {
            verify($row === $initial['records'][$key]);
        }
    }
    echo "IPv4 Paused revision $revision, IPv6 Match\n";

    $changed = true;
    unset($config['interfaces']['wan']['ipaddrv6']);
    write_config('M4A.2 disposable IPv6 evidence gap');
    verify(InterfaceFacts::binding('/conf/config.xml', 'wan') === array_replace($binding, ['IPv6' => '']));
    restoreSharedIPv4();
    $removed = false;
    for ($i = 1; $i <= 2; ++$i) {
        sharedFacts(true, null);
        verify(sharedObserve($paused['records'], 'unknown') === $revision);
        verify(checkSharedAnchor($store, $owned, true) === $paused);
        echo "Observe $i IPv4 Paused EvidenceIncomplete, IPv6 Unknown, two PF pairs unchanged, revision $revision\n";
    }
} finally {
    try {
        if ($changed) {
            $config['interfaces']['wan']['ipaddrv6'] = $binding['IPv6'];
            write_config('M4A.2 restore static WAN IPv6');
        }
    } finally {
        if ($removed) {
            restoreSharedIPv4();
        }
    }
    verify(InterfaceFacts::binding('/conf/config.xml', 'wan') === $binding);
    sharedFacts(true, true);
}
verify(sharedObserve($paused['records'], 'return') === $revision);
$final = checkSharedAnchor($store, $owned, false);
foreach ($final['records'] as $key => $row) {
    $old = $initial['records'][$key];
    verify($old['mappingVersion'] === $row['mappingVersion']);
    if ($row['entry']['family'] === 'IPv6') {
        verify($row === $old);
    } else {
        verify((int)$row['endpointVersion'] > (int)$revision);
    }
    echo $key, ' endpoint ', $row['endpointVersion'], " Match\n";
}
echo 'Restored revision ', $final['revision'], " live 4\n";
