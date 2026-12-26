<?php
namespace Clemon\ExternalNat;
require '/mnt/common.php';
verify(PHP_SAPI === 'cli' && getenv('ENAT_DISPOSABLE_LAB') === '1'
    && trim(shell_exec('hostname')) === 'OPNsense.internal'
    && trim(shell_exec('sha256 -q /mnt/m2.pkg')) === '1582600436058e8d3a0f05ffd10c5cf48caa3a6d86be0119e82f08f99c81fa4b'
    && str_contains(shell_exec('ifconfig vtnet1'), '52:54:00:00:77:01')
    && trim(shell_exec('pkg query %v os-external-nat')) === '0.6.7');
putenv('ENAT_EXAMPLES=/mnt/examples');
classes('/usr/local/opnsense/mvc/app/library/Clemon/ExternalNat');
$store = new StateStore();
$service = new MappingService($store);
// Keep scripted multi-call assertions separate from the concurrent-read test.
if (in_array($argv[1] ?? "", ["resume", "restore", "grant", "revoke"], true)) {
    $worker = fopen("/var/run/external-nat.worker", "c+");
    verify($worker && flock($worker, LOCK_SH));
}
$state = $store->mappings();
$rows = $state['records'];
$key = array_key_first($rows);
$row = $rows[$key] ?? null;
$action = $argv[1] ?? '';
$op = example('create-delete')[1]->request->body->upsert[0];
if ($rows) {
    verify(count($rows) === 1 && $key === '@' . $row['entry']['mappingId']
        && MappingIdentity::sameNetwork($row['entry'], ['mappingId' => $row['entry']['mappingId']] + (array)$op->mapping));
    if ($key !== '@m-a') {
        verify(in_array($action, ['live', 'paused', 'stopped', 'missing', 'orphan', 'wrong', 'port', 'drift', 'event'], true));
    }
}
$empty = fn() => PfObservation::emptyAnchor(RuntimeReader::pf(...));
$live = fn() => $row && $row['result'] === 'Succeeded' && !$row['confirming'] && $row['phase'] === 'Active'
    && StaticAnchor::read($rows)['live'] === $rows;
$path = '/root/m3-before.json';
switch ($action) {
case 'create':
    verify(!$rows && $empty());
    verify(applyBatch($store, $service, [$op])['results'][0]['outcome'] === 'Accepted');
    break;
case 'live':
    verify($live());
    break;
case 'paused':
    verify($row['phase'] === 'Paused' && $empty());
    break;
case 'stopped':
    verify($row['phase'] === 'Stopped' && $empty());
    break;
case 'empty':
    verify(!$rows && $empty());
    break;
case 'delete':
    verify($row !== null && applyBatch($store, $service, [], ['m-a'])['results'][0]['outcome'] === 'Deleted');
    break;
case 'missing':
case 'orphan':
case 'wrong':
case 'port':
    verify($live());
    $store->locked(function ($lock) use ($rows, $key, $live, $action, $store, $state) {
        verify($state === $store->mappings() && $live());
        if ($action === 'missing' || $action === 'orphan') {
            exec('/sbin/pfctl -a external-nat -F ' . ($action === 'missing' ? 'rules' : 'nat'), $out, $code);
            verify(!$code);
        } else {
            if ($action === 'wrong') {
                $rows[$key]['entry']['targetAddress'] = '10.50.0.11';
            } else {
                $rows[$key]['entry']['externalPort'] = 9443;
            }
            StaticAnchor::load($rows, $lock);
            verify(StaticAnchor::read($rows)['live'] === $rows);
        }
        return [];
    });
    break;
case 'drift':
    verify($row['phase'] === 'Stopped' && $row['reason'] === 'TargetMismatch' && $empty());
    verify(count($row['deviations']) > 0);
    foreach ($row['deviations'] as $item) {
        verify($item['targetAddress'] === '10.50.0.11' && $item['withdrawal'] === 'Verified');
    }
    break;
case 'restore':
    verify($row['phase'] === 'Stopped' && $empty());
    $restore = example('stopped-restore')[3]->request->body->upsert[0];
    verify(applyBatch($store, $service, [$restore])['results'][0]['outcome'] === 'Accepted');
    verify($store->mappings()['records']['@m-a']['mappingVersion'] > $row['mappingVersion']);
    break;
case 'save':
case 'pending':
case 'deleting':
    verify($live() || ($action === 'save' && $row['phase'] === 'Stopped' && $empty()));
    if ($action !== 'save') {
        $state = $store->locked(function ($lock) use ($store, $action, $state) {
            verify($store->mappings() === $state);
            $r = &$state['records']['@m-a'];
            if ($action === 'pending') {
                $r['result'] = 'Pending';
                $r['appliedAt'] = null;
            } else {
                $r['phase'] = 'Deleting';
                $r['withdraw'] = true;
            }
            $saved = $store->saveMappings($state);
            StaticAnchor::load([], $lock);
            return $saved;
        });
    }
    verify(file_put_contents($path, json_encode($state, JSON_THROW_ON_ERROR)) > 0);
    break;
case 'same':
case 'failed':
case 'retried':
    $before = json_decode(file_get_contents($path), true, 32, JSON_THROW_ON_ERROR);
    $old = $before['records']['@m-a'];
    verify($row['entry'] === $old['entry'] && $row['mappingVersion'] === $old['mappingVersion']);
    if ($action === 'same') {
        verify($rows === $before['records'] && $state['incidents'] === $before['incidents']);
        verify($row['phase'] === 'Stopped' ? $empty() : $live());
    } elseif ($action === 'failed') {
        verify($old['result'] === 'Pending' && $row['result'] === 'Failed' && $row['retry']['failures'] === 1 && $empty());
    } else {
        verify($old['result'] === 'Pending' && $live() && $row['endpointVersion'] > $old['endpointVersion'] && !isset($row['retry']));
    }
    break;
default:
    require __DIR__ . '/extra.php';
}
echo "PASS $action revision " . $store->mappings()['revision'] . "\n";
