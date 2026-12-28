<?php
namespace Clemon\ExternalNat;
require __DIR__ . '/../support/common.php';
verify(PHP_SAPI === 'cli' && getenv('ENAT_DISPOSABLE_LAB') === '1'
    && trim(shell_exec('hostname')) === 'OPNsense.internal'
    && trim(shell_exec('pkg query %v opnsense')) === '26.7'
    && trim(shell_exec('pkg query %v os-external-nat')) === '0.7.0'
    && str_contains(shell_exec('ifconfig vtnet1'), '52:54:00:00:77:01')
    && str_contains(shell_exec('ifconfig vtnet1'), 'inet 10.40.0.2 '));
classes('/usr/local/opnsense/mvc/app/library/Clemon/ExternalNat');
$store = new StateStore();
$service = new MappingService($store);
$worker = fopen('/var/run/external-nat.worker', 'c+');
verify($worker && flock($worker, LOCK_SH));
$action = $argv[1] ?? '';
[$tcp, $udp] = example('static-tcp-udp')[1]->request->body->upsert;
$rows = $store->mappings()['records'];
$owned = ['@m-tcp' => $tcp, '@m-udp' => $udp];
foreach ($rows as $key => $row) {
    verify(isset($owned[$key]) && MappingIdentity::sameNetwork((array)$owned[$key]->mapping, $row['entry']));
}
switch ($action) {
case 'grant':
case 'fixed':
case 'lb':
    verify(!$rows && PfObservation::emptyAnchor(RuntimeReader::pf(...)));
    $rule = ['protocols' => ['TCP', 'UDP'], 'externalPorts' => ['56301'], 'targetPorts' => ['56301'],
        'externalCIDRs' => ['10.40.0.2/32'],
        'targetCIDRs' => [$action === 'lb' ? '10.92.0.40/32' : '10.50.0.10/32']] + rule();
    configure($store, $service, ['rules' => [$rule], 'maxMappings' => 2, 'maxEndpoints' => 2]);
    break;
case 'open':
case 'restore-udp':
    verify($action === 'open' ? !$rows : array_keys($rows) === ['@m-tcp']);
    $ops = $action === 'open' ? [$tcp, $udp] : [$udp];
    $created = applyBatch($store, $service, $ops);
    verify(array_column($created['results'], 'outcome') === array_fill(0, count($ops), 'Accepted'));
    break;
case 'delete-udp':
case 'delete-tcp':
    $id = 'm-' . substr($action, 7);
    verify(isset($rows['@' . $id]));
    $deleted = applyBatch($store, $service, [], [$id]);
    verify($deleted['results'][0]['outcome'] === 'Deleted');
    break;
case 'inspect':
    break;
default:
    exit(2);
}
$state = $store->mappings();
$pf = StaticAnchor::read($state['records']);
verify($pf['complete'] && $pf['hooks'] && !$state['incidents'] && !$state['orphans']);
verify(count($pf['live']) === count($state['records']));
foreach ($state['records'] as $key => $row) {
    verify($row['phase'] === 'Active' && $row['result'] === 'Succeeded' && !$row['deviations']
        && $pf['reports'][$key]['conflict'] === 'Clear' && $pf['reports'][$key]['runtime']['result'] === 'Match');
    echo $row['entry']['protocol'], ' version ', $row['mappingVersion'], ' endpoint ', $row['endpointVersion'], " Match\n";
}
echo 'revision ', $state['revision'], ' live ', count($pf['live']), "\n";
