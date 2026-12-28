<?php
namespace Clemon\ExternalNat;

// Only the two disposable 26.7 guests. In lb mode the Controller owns all mapping writes.
require __DIR__ . '/../support/common.php';
verify(PHP_SAPI === 'cli' && getenv('ENAT_DISPOSABLE_LAB') === '1'
    && trim(shell_exec('hostname')) === 'OPNsense.internal'
    && trim(shell_exec('pkg query %v opnsense')) === '26.7'
    && trim(shell_exec('pkg query %v os-external-nat')) === '0.9.0'
    && str_contains(shell_exec('ifconfig vtnet1'), 'ether 52:54:00:00:77:01')
    && str_contains(shell_exec('ifconfig vtnet1'), 'inet 10.40.0.2 ')
    && str_contains(shell_exec('ifconfig vtnet1'), 'inet6 fd40::2 '));
classes('/usr/local/opnsense/mvc/app/library/Clemon/ExternalNat');
$worker = fopen('/var/run/external-nat.worker', 'c+');
verify($worker && flock($worker, LOCK_SH));
$store = new StateStore();
$service = new MappingService($store);
$action = $argv[1] ?? '';
$cap = Snapshot::capabilities(Snapshot::local($store));
if (!in_array($action, ['clear', 'inspect'], true)) {
    verify($cap['compatibility'] === ($action === 'lb' ? 'Full' : 'Unsupported'));
}
$vip = '3ffe:6e61:7403::40';
[$t4, $u4, $t6, $u6] = example('static-dual-stack')[4]->request->body->upsert;
[$tcp, $udp] = example('ipv6-firewall')[3]->request->body->upsert;
foreach ([$t6, $u6, $tcp, $udp] as $op) {
    $op->mapping->targetAddress = $vip;
    if ($op->mapping->mode === 'Firewall') {
        $op->mapping->externalAddress = $vip;
        $op->mapping->externalPort = $op->mapping->targetPort = 56301;
    }
}
$ops = [$t4, $u4, $tcp, $udp];
$owned = [];
foreach ([...$ops, $t6, $u6] as $op) {
    $owned['@' . $op->mapping->mappingId] = $op;
}
$state = $store->mappings();
$rows = $state['records'];
verify(!$state['orphans'] && ($action === 'restore' || !$state['incidents']));
foreach ($rows as $key => $row) {
    verify(isset($owned[$key]) && MappingIdentity::sameNetwork((array)$owned[$key]->mapping, $row['entry']));
}
$v4 = ['m4-tcp', 'm4-udp'];
$fw = ['direct-tcp', 'direct-udp'];
$nat6 = ['m6-tcp', 'm6-udp'];
$expect = static function (array $ids) use ($rows): void {
    verify(count($ids) === count($rows) && !array_diff($ids, array_column(array_column($rows, 'entry'), 'mappingId')));
};
switch ($action) {
case 'lb':
case 'fixed':
case 'clear':
    verify(!$rows && PfObservation::emptyAnchor(RuntimeReader::pf(...)));
    $facts = InterfaceFacts::current('wan');
    verify(OperationFacts::available($facts, '10.40.0.2') && OperationFacts::available($facts, 'fd40::2'));
    $ports = ['enabled' => true, 'protocols' => ['TCP', 'UDP'], 'externalPorts' => ['56301'], 'targetPorts' => ['56301']];
    $nat = ['families' => ['IPv4', 'IPv6'], 'addressCategories' => ['Private', 'ULA'],
        'externalCIDRs' => ['10.40.0.2/32', 'fd40::2/128'], 'targetCIDRs' => ['10.92.0.40/32', "$vip/128"]] + $ports + rule();
    $direct = ['name' => 'direct', 'families' => ['IPv6'], 'modes' => ['Firewall'], 'addressTypes' => ['Direct'],
        'addressCategories' => ['GlobalUnicast'], 'targetCIDRs' => ["$vip/128"]] + $ports;
    $limit = $action === 'clear' ? 0 : 4;
    configure($store, $service, ['rules' => $limit ? [$nat, $direct] : [], 'maxMappings' => $limit, 'maxEndpoints' => $limit]);
    $cap = Snapshot::capabilities(Snapshot::local($store));
    verify(count($cap['profiles']) === ($action === 'lb' ? 6 : 0));
    if ($action === 'fixed') {
        $denied = clone $tcp->mapping;
        $denied->mappingId = 'outside';
        $denied->externalAddress = $denied->targetAddress = '3ffe:6e61:7403::41';
        $check = $service->execute('check', (object)['expectedRevision' => $store->snapshot()['revision'],
            'candidates' => [$tcp->mapping, $udp->mapping, $denied]]);
        verify(array_column($check['results'], 'decision') === ['Allow', 'Allow', 'Deny']
            && $check['results'][2]['reason'] === 'LocalDenied');
        echo "Direct TCP UDP allowed, adjacent VIP denied\n";
    }
    break;
case 'open':
case 'reopen':
case 'nat6':
case 'direct6':
case 'restore':
    $expect(match ($action) {
        'open' => [], 'reopen' => [...$v4, 'direct-tcp'], 'restore' => [...$v4, ...$fw], default => $v4,
    });
    if ($action === 'restore') {
        verify(array_column($state['incidents'], 'reason') === ['PortViolation']);
        $reply = $service->execute('resume', (object)['eventId' => array_key_first($state['incidents']),
            'expectedRevision' => $state['revision']]);
        verify($reply['outcome'] === 'Resolved' && !isset(StaticAnchor::read($rows)['live']['@direct-tcp']));
    }
    $create = match ($action) {
        'open' => $ops, 'reopen' => [$udp], 'nat6' => [$t6, $u6], 'direct6' => [$tcp, $udp],
        'restore' => [(object)['intent' => 'Restore', 'mapping' => $tcp->mapping]],
    };
    $reply = applyBatch($store, $service, $create);
    verify(array_column($reply['results'], 'outcome') === array_fill(0, count($create), 'Accepted'));
    break;
case 'drift':
    $expect([...$v4, ...$fw]);
    $changed = $rows;
    $changed['@direct-tcp']['entry']['targetPort'] = $changed['@direct-tcp']['entry']['externalPort'] = 56302;
    $store->locked(function ($lock) use ($changed) {
        StaticAnchor::load($changed, $lock);
        return [];
    });
    $report = StaticAnchor::read($rows)['reports']['@direct-tcp']['runtime'];
    verify($report['result'] === 'Different' && array_column($report['rules'], 'kind') === ['Filter']);
    $service->execute('observe', (object)[]);
    break;
case 'delete-udp':
case 'delete4':
case 'delete6':
case 'to-nat':
case 'to-direct':
    $expect(match ($action) {
        'delete6' => $fw, 'to-direct' => [...$v4, ...$nat6], default => [...$v4, ...$fw],
    });
    $remove = match ($action) {
        'delete-udp' => ['direct-udp'], 'delete4' => $v4, 'to-direct' => $nat6, default => $fw,
    };
    $blocked = match ($action) {
        'to-nat' => [$t6, $u6], 'to-direct' => [$tcp, $udp], default => [],
    };
    $reply = applyBatch($store, $service, $blocked, $remove);
    verify(array_column($reply['results'], 'outcome') === array_merge(array_fill(0, count($remove), 'Deleted'),
        array_fill(0, count($blocked), 'Rejected')));
    if ($blocked) {
        verify(array_column(array_slice($reply['results'], 2), 'reason') === ['EntryConflict', 'EntryConflict']);
        $view = $service->execute('observe', (object)[]);
        verify($view['coverage']['declarations'] && $view['coverage']['runtime'] && $view['coverage']['risks']
            && $view['protection']['complete'] && !$view['risks'] && count($view['mappings']) === 2
            && array_column(array_column($view['mappings'], 'mapping'), 'family') === ['IPv4', 'IPv4']);
        echo "Same-batch mode change blocked, previous IPv6 entries withdrawn\n";
    }
    break;
case 'inspect':
    break;
default:
    exit(2);
}
$state = $store->mappings();
$pf = StaticAnchor::read($state['records']);
verify($pf['complete'] && $pf['hooks'] && !$state['orphans']);
verify(array_column($state['incidents'], 'reason') === ($action === 'drift' ? ['PortViolation'] : []));
foreach ($state['records'] as $key => $row) {
    if ($action === 'drift' && $key === '@direct-tcp') {
        verify($row['phase'] === 'Stopped' && !$row['withdraw'] && !isset($pf['live'][$key])
            && count($row['deviations']) === 1 && $row['deviations'][0]['externalPort'] === 56302
            && $row['deviations'][0]['withdrawal'] === 'Verified');
        echo "Direct TCP port deviation stopped and verified absent\n";
        continue;
    }
    if (isset($rows[$key])) {
        if ($action === 'restore' && $key === '@direct-tcp') {
            verify($row['endpointVersion'] > $rows[$key]['endpointVersion']);
        } else {
            verify($row['mappingVersion'] === $rows[$key]['mappingVersion']
                && $row['endpointVersion'] === $rows[$key]['endpointVersion']);
        }
    }
    verify($row['phase'] === 'Active' && $row['result'] === 'Succeeded' && !$row['deviations']
        && $pf['reports'][$key]['conflict'] === 'Clear' && $pf['reports'][$key]['runtime']['result'] === 'Match');
    echo $key, ' version ', $row['mappingVersion'], ' endpoint ', $row['endpointVersion'], " Match\n";
}
verify(count($pf['live']) === count($state['records']) - (int)($action === 'drift'));
echo 'revision ', $state['revision'], ' live ', count($pf['live']), "\n";
