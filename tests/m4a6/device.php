<?php
namespace Clemon\ExternalNat;

require __DIR__ . '/../support/common.php';
require __DIR__ . '/fixture.php';
verify(PHP_SAPI === 'cli' && getenv('ENAT_DISPOSABLE_LAB') === '1'
    && trim(shell_exec('hostname')) === 'OPNsense.internal'
    && trim(shell_exec('pkg query %v opnsense')) === '26.7'
    && trim(shell_exec('pkg query %v os-external-nat')) === '0.10.0'
    && trim(shell_exec('uname -m')) === 'amd64');
foreach ([0, 1, 2] as $i) {
    verify(str_contains(shell_exec("ifconfig vtnet$i"), "ether 52:54:00:00:77:0$i"));
}
classes('/usr/local/opnsense/mvc/app/library/Clemon/ExternalNat');
$action = $argv[1] ?? '';
$batch = in_array($action, ['apply', 'delete'], true);
verify($batch ? $argc === 3 : ($argc === 2 || ($action === 'configure' && $argc === 3)));
if ($action === 'busy') {
    $worker = fopen('/var/run/external-nat.worker', 'c+e');
    verify($worker && flock($worker, LOCK_SH));
}
$store = new StateStore();
$service = new MappingService($store);
$state = $store->mappings();
inventory($state);
$start = hrtime(true);
if ($action === 'configure' || $action === 'clear') {
    $mode = $action === 'clear' ? 'clear' : ($argv[2] ?? 'full');
    if ($mode === 'clear') {
        verify(!$state['records'] && PfObservation::emptyAnchor(RuntimeReader::pf(...)));
    } else {
        verify(DeviceCapabilities::full(DeviceCapabilities::build()));
    }
    $policy = labPolicy($mode);
    $result = configure($store, $service, $policy);
    if ($service->needsRebind()) {
        $service->execute('rebind', (object)[]);
    }
    $cap = Snapshot::capabilities(Snapshot::local($store));
    verify(count($cap['profiles']) === ($mode === 'clear' ? 0 : ($mode === 'revoke' ? 6 : 10)));
    $out = ['revision' => $result['revision'], 'mode' => $mode, 'profiles' => $cap['profiles'],
        'maxMappings' => $policy['maxMappings'], 'maxEndpoints' => $policy['maxEndpoints']];
} elseif ($batch) {
    if ($action !== 'delete') {
        verify(DeviceCapabilities::full(DeviceCapabilities::build()) && is_file('/tmp/m4a3.receipts')
            && trim(shell_exec('jls -j m4back name')) === 'm4back');
    }
    $out = writeBatch($store, $service, $action, $argv[2]);
} elseif ($action === 'busy') {
    verify(!isset($state['records']['@m-u']));
    $snapshot = StaticAnchor::read($state['records']);
    verify($snapshot['complete'] && $snapshot['hooks'] && !$snapshot['foreign']);
    $filter = FilterLock::acquire();
    try {
        verify(flock($filter, LOCK_EX | LOCK_NB));
        foreach (['observe', 'apply'] as $step) {
            try {
                $step === 'observe' ? observation($service) : writeBatch($store, $service, 'apply', 'u');
                verify(false, 'operation unexpectedly succeeded');
            } catch (FilterBusy) {
                $out[$step] = 'FilterBusy';
            }
        }
    } finally {
        fclose($filter);
    }
    verify($store->mappings() === $state && StaticAnchor::read($state['records'])['live'] === $snapshot['live']);
} elseif ($action === 'facts') {
    $facts = InterfaceFacts::current('wan');
    verify(preg_match('/^(vtnet[12]|pppoe[0-9]+)$/D', $facts['device']) === 1);
    $out = array_intersect_key($facts, array_flip(['device', 'link', 'bindingKnown', 'boot', 'monotonic']));
    foreach (['IPv4' => WAN4, 'IPv6' => WAN6] as $family => $scope) {
        $addresses = $facts['dynamicAddresses'][$family];
        $out[$family] = $addresses === null ? null : array_values(array_intersect($scope, $addresses));
    }
} elseif ($action === 'pf') {
    // Neither observe nor inspect. No sampling of the stability clock or rebind.
    $out = $store->locked(static function () use ($store) {
        $state = $store->mappings();
        inventory($state);
        $pf = StaticAnchor::read($state['records']);
        verify($pf['complete'] && $pf['hooks'] && !$pf['foreign']);
        $rows = [];
        foreach ($state['records'] as $key => $row) {
            $rows[$key] = array_intersect_key($row, array_flip(['phase', 'baseRevision', 'mappingVersion',
                'endpointVersion', 'device', 'appliedAt', 'withdraw', 'result']));
        }
        return ['revision' => $state['revision'], 'live' => array_keys($pf['live']), 'rows' => $rows];
    });
} elseif ($action === 'interfaces') {
    $out = InterfaceQuery::snapshot($store);
} elseif ($action === 'observe') {
    $out = observation($service);
} elseif ($action === 'inspect') {
    $service->inspectCycle();
    $out = ['inspected' => true];
} elseif ($action === 'status') {
    $local = Snapshot::local($store);
    $out = Snapshot::capabilities($local) + ["status" => Snapshot::status($local)];
} else {
    verify(false, 'unknown step');
}
$after = $store->mappings();
inventory($after);
$out += ['after' => $after['revision'], 'usage' => StaticAllocation::usage($after['records']),
    'elapsedMs' => intdiv(hrtime(true) - $start, 1000000)];
echo json_encode($out, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), "\n";
