<?php
namespace Clemon\ExternalNat;
require __DIR__ . '/../support/common.php';
verify(getenv('ENAT_DISPOSABLE_LAB') === '1' && trim(shell_exec('hostname')) === 'OPNsense.internal'
    && str_contains(shell_exec('ifconfig vtnet1'), '52:54:00:00:77:01'));
classes('/usr/local/opnsense/mvc/app/library/Clemon/ExternalNat');
$store = new StateStore();
$expected = json_decode(file_get_contents('/root/enat-before-reboot.json'), true, 12, JSON_THROW_ON_ERROR);
if (($argv[1] ?? '') === 'arm') {
    $store->locked(function ($lock) use ($store, $expected) {
        $state = $store->mappings();
        verify($state['records'] === ['@m-a' => $expected] && $expected['result'] === 'Succeeded');
        verify(StaticAnchor::read($state['records'])['live'] === $state['records']);
        $state['records']['@m-a']['confirming'] = true;
        $store->saveMappings($state);
        StaticAnchor::load([], $lock);
        verify(PfObservation::emptyAnchor(RuntimeReader::pf(...)));
        return [];
    });
    echo "Guard committed, PF withdrawn, no stop saved\n";
} elseif (($argv[1] ?? '') === 'verify') {
    $expected['phase'] = 'Stopped';
    $expected['reason'] = 'RecoveryBlocked';
    verify($store->mappings()['records'] === ['@m-a' => $expected]);
    verify(PfObservation::emptyAnchor(RuntimeReader::pf(...)));
    echo "After reboot: guarded version stopped, success history intact and PF empty\n";
} else {
    exit(2);
}
