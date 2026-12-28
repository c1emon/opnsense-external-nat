<?php
namespace Clemon\ExternalNat;

require __DIR__ . '/../support/common.php';
verify(PHP_SAPI === 'cli' && getenv('ENAT_DISPOSABLE_LAB') === '1'
    && trim(shell_exec('hostname')) === 'OPNsense.internal'
    && trim(shell_exec('pkg query %v opnsense')) === '26.7'
    && trim(shell_exec('pkg query %v os-external-nat')) === '0.8.1'
    && str_contains(shell_exec('ifconfig vtnet1'), 'ether 52:54:00:00:77:01')
    && str_contains(shell_exec('ifconfig vtnet1'), 'inet 10.40.0.2 '));
classes('/usr/local/opnsense/mvc/app/library/Clemon/ExternalNat');
$store = new StateStore();
$service = new MappingService($store);
$worker = fopen('/var/run/external-nat.worker', 'c+');
verify($worker && flock($worker, LOCK_SH));
$action = $argv[1] ?? '';
$baseline = '/root/m4a2-before-loss.json';
$ops = example('static-dual-stack')[4]->request->body->upsert;
$owned = [];
foreach ($ops as $op) {
    $owned['@' . $op->mapping->mappingId] = $op;
}
$state = $store->mappings();
$rows = $state['records'];
verify(!$state['incidents'] && !$state['orphans']);
foreach ($rows as $key => $row) {
    verify(isset($owned[$key]) && MappingIdentity::sameNetwork((array)$owned[$key]->mapping, $row['entry']));
}
switch ($action) {
case 'lb':
    verify(Snapshot::capabilities(Snapshot::local($store))['compatibility'] === 'Full');
    // Fall through.
case 'fixed':
case 'clear':
    verify(!$rows && PfObservation::emptyAnchor(RuntimeReader::pf(...)));
    $facts = InterfaceFacts::current('wan');
    verify(OperationFacts::available($facts, '10.40.0.2') && OperationFacts::available($facts, 'fd40::2'));
    $rule = ['families' => ['IPv4', 'IPv6'], 'protocols' => ['TCP', 'UDP'], 'addressCategories' => ['Private', 'ULA'],
        'externalPorts' => ['56301'], 'targetPorts' => ['56301'], 'externalCIDRs' => ['10.40.0.2/32', 'fd40::2/128'],
        'targetCIDRs' => ['10.92.0.40/32', $action === 'lb' ? 'fd88:92::40/128' : 'fd92::40/128']] + rule();
    $limit = $action === 'clear' ? 0 : 4;
    configure($store, $service, ['rules' => $limit ? [$rule] : [], 'maxMappings' => $limit, 'maxEndpoints' => $limit]);
    break;
case 'open':
case 'restore6udp':
    verify($action === 'open' ? !$rows : (count($rows) === 3 && !isset($rows['@m6-udp'])));
    $create = $action === 'open' ? $ops : [$owned['@m6-udp']];
    $reply = applyBatch($store, $service, $create);
    verify(array_column($reply['results'], 'outcome') === array_fill(0, count($create), 'Accepted'));
    break;
case 'delete6udp':
case 'delete4':
case 'delete6':
    $ids = match ($action) {
        'delete6udp' => ['m6-udp'],
        'delete4' => ['m4-tcp', 'm4-udp'],
        'delete6' => ['m6-tcp', 'm6-udp'],
    };
    foreach ($ids as $id) {
        verify(isset($rows['@' . $id]));
    }
    $reply = applyBatch($store, $service, [], $ids);
    verify(array_column($reply['results'], 'outcome') === array_fill(0, count($ids), 'Deleted'));
    break;
case 'lost6':
case 'return6':
    verify(count($rows) === 4 && OperationFacts::available(InterfaceFacts::current('wan'), 'fd40::2') === ($action === 'return6'));
    require_once 'config.inc';
    $reply = MappingChannel::request('observe', '{}');
    verify(!isset($reply['error']) && $reply['risks'] === [] && $reply['coverage']['declarations']
        && $reply['coverage']['risks'] && $reply['protection']['complete'] && count($reply['mappings']) === 4);
    $seen = [];
    foreach ($reply['mappings'] as $mapping) {
        $key = '@' . $mapping['mapping']['mappingId'];
        verify(isset($rows[$key]) && !isset($seen[$key]));
        $seen[$key] = true;
        $v6 = $rows[$key]['entry']['family'] === 'IPv6';
        verify($mapping['phase'] === ($v6 ? 'Paused' : 'Active')
            && $mapping['mappingVersion'] === $rows[$key]['mappingVersion'] && count($mapping['endpoints']) === 1
            && $mapping['endpoints'][0]['endpointVersion'] === $rows[$key]['endpointVersion']);
        if ($v6 && $action === 'return6') {
            verify($rows[$key]['phase'] === 'Paused' && $mapping['reasons'] === []);
        }
    }
    echo 'configd observe revision ', $reply['revision'], " IPv6 Paused with prior versions\n";
    if ($action === 'return6') {
        // Keep the inspection worker excluded. Only the original request may trigger rebind.
        verify($reply['revision'] === $state['revision']);
        $deadline = hrtime(true) + 40_000_000_000;
        do {
            usleep(100000);
            $current = $store->mappings();
            verify(!$current['incidents'] && !$current['orphans'] && count($current['records']) === 4);
            $pending = array_filter($current['records'], static fn($row) => $row['phase'] !== 'Active'
                || $row['result'] !== 'Succeeded' || $row['confirming'] || $row['withdraw']);
        } while ($pending && hrtime(true) < $deadline);
        verify(!$pending && (int)$current['revision'] > (int)$reply['revision']);
    }
    break;
case 'before6':
    verify(!file_exists($baseline) && count($rows) === 4);
    break;
case 'inspect':
    break;
default:
    exit(2);
}
$state = $store->mappings();
$pf = StaticAnchor::read($state['records']);
verify($pf['complete'] && $pf['hooks'] && !$state['incidents'] && !$state['orphans']);
$expected = count($state['records']);
if (in_array($action, ['before6', 'lost6', 'return6'], true)) {
    verify($expected === 4 && !array_diff_key($owned, $state['records']));
    $versions = array_map(static fn($row) => [$row['mappingVersion'], $row['endpointVersion']], $state['records']);
    if ($action !== 'before6') {
        $old = json_decode(file_get_contents($baseline), true, 4, JSON_THROW_ON_ERROR);
        foreach ($versions as $key => [$mapping, $endpoint]) {
            verify($mapping === $old[$key][0]);
            if ($owned[$key]->mapping->family === 'IPv4' || $action === 'lost6') {
                verify($endpoint === $old[$key][1]);
            } elseif ($action === 'return6') {
                verify(MappingRecord::version($endpoint) && (int)$endpoint > (int)$old[$key][1]
                    && (int)$endpoint > (int)$reply['revision']);
            }
        }
    }
}
foreach ($state['records'] as $key => $row) {
    if ($action === 'lost6' && $row['entry']['family'] === 'IPv6') {
        verify($row['phase'] === 'Paused' && !$row['withdraw'] && !isset($pf['live'][$key]));
        echo $key, " Paused\n";
        --$expected;
        continue;
    }
    verify($row['phase'] === 'Active' && $row['result'] === 'Succeeded' && !$row['deviations']
        && $pf['reports'][$key]['conflict'] === 'Clear' && $pf['reports'][$key]['runtime']['result'] === 'Match');
    echo $key, ' version ', $row['mappingVersion'], ' endpoint ', $row['endpointVersion'], " Match\n";
}
verify(count($pf['live']) === $expected);
if ($action === 'before6') {
    umask(0077);
    $file = fopen($baseline, 'x');
    $text = json_encode($versions, JSON_THROW_ON_ERROR);
    verify($file && fwrite($file, $text) === strlen($text) && fclose($file));
}
if ($action === 'return6') {
    verify(unlink($baseline));
}
echo 'revision ', $state['revision'], ' live ', count($pf['live']), "\n";
