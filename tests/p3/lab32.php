<?php
namespace Clemon\ExternalNat;
require __DIR__ . '/../support/common.php';
[$store, $service] = guest();
$op = example('create-delete')[1]->request->body->upsert[0];
configure($store, $service, ['rules' => [rule()], 'maxMappings' => 2, 'maxEndpoints' => 2]);
applyBatch($store, $service, [$op]);
$row = $store->mappings()['records']['@m-a'];
verify($row['result'] === 'Succeeded');
$token = $service->execute('observe', (object)[])['changeToken'];
verify(is_string($token));
$before = $store->mappings();
exec('configctl external-nat inspect', $out, $code);
verify($code === 0 && $store->mappings() === $before && $store->hint->token($before['revision']) === $token);
echo "Fixed action left versions, appliedAt and token unchanged\n";
exec('ifconfig vtnet1 inet 10.40.0.2 -alias', $out, $code);
verify($code === 0);
$deadline = time() + 125;
do {
    sleep(3);
    $current = $store->mappings()['records']['@m-a'];
} while (($current['phase'] !== 'Paused' || $current['withdraw']) && time() < $deadline);
verify($current['phase'] === 'Paused' && !$current['withdraw'] && PfObservation::emptyAnchor(RuntimeReader::pf(...)));
echo "Autonomous address loss withdrawal verified\n";
exec('ifconfig vtnet1 inet 10.40.0.2/24 alias', $out, $code);
verify($code === 0);
$deadline = time() + 125;
do {
    sleep(3);
    $current = $store->mappings()['records']['@m-a'];
} while (($current['phase'] !== 'Active' || $current['result'] !== 'Succeeded') && time() < $deadline);
verify($current['endpointVersion'] > $row['endpointVersion'] && $current['result'] === 'Succeeded'
    && isset(StaticAnchor::read($store->mappings()['records'])['live']['@m-a']));
echo "Autonomous address recovery allocated a fresh version\n";
// SQLite may be visible before the worker releases its lock. Serialize only lab teardown.
$worker = fopen('/var/run/external-nat.worker', 'r');
verify($worker && flock($worker, LOCK_SH));
clearLab($store, $service);
fclose($worker);
