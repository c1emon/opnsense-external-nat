<?php
namespace Clemon\ExternalNat;
require '/mnt/common.php';
verify(PHP_SAPI === 'cli' && getenv('ENAT_DISPOSABLE_LAB') === '1'
    && trim(shell_exec('hostname')) === 'OPNsense.internal'
    && str_contains(shell_exec('ifconfig vtnet1'), '52:54:00:00:77:01'));
$read = fn($name) => json_decode(file_get_contents("/root/m3-$name"), true, 32, JSON_THROW_ON_ERROR);
$saved = $read('before.json');
$early = $read('early');
$start = $read('start');
$row = $saved['records']['@m-a'];
verify(preg_match('/sec = (\d+),/', shell_exec('sysctl -n kern.boottime'), $boot) === 1);
foreach ([$early, $start] as $sample) {
    verify(array_keys($sample) === ['time', 'revision', 'phase', 'result', 'retry', 'events', 'rules']);
    verify($sample['rules'] === 0 && $sample['time'] >= (int)$boot[1] && $sample['time'] <= time());
}
verify($early['revision'] === $saved['revision'] && $early['phase'] === $row['phase']
    && $early['result'] === $row['result'] && $early['events'] === count($saved['incidents']));
verify($start['time'] >= $early['time'] && $start['events'] === $early['events']);
if ($row['phase'] === 'Stopped') {
    verify($start['revision'] === $early['revision'] && $start['phase'] === 'Stopped'
        && $start['result'] === $row['result'] && $start['events'] === 1);
} elseif ($row['phase'] === 'Deleting') {
    verify($start['revision'] > $early['revision']);
    verify($start['phase'] === null && $start['result'] === null);
} else {
    verify($start['revision'] > $early['revision'] && $start['phase'] === 'Active'
        && $row['result'] === 'Pending' && $start['result'] === 'Failed'
        && $start['retry']['failures'] === 1 && $start['retry']['due'] > $start['time']
        && $start['retry']['due'] <= $start['time'] + 60);
}
echo "Boot samples match stored duty and recovery\n";
