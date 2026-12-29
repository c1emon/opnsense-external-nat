<?php
namespace Clemon\ExternalNat;

require __DIR__ . '/../support/common.php';
require __DIR__ . '/policy.php';

[$action, $total] = measurement(array_slice($argv, 1));
verify(PHP_SAPI === 'cli' && PHP_OS_FAMILY === 'BSD' && getenv('ENAT_DISPOSABLE_LAB') === '1'
    && preg_match('~^/tmp/p8b\.[a-zA-Z0-9]{8}/tests/p8b$~D', __DIR__)
    && trim(shell_exec('hostname')) === 'OPNsense.internal'
    && trim(shell_exec('pkg query %v opnsense')) === '26.7'
    && trim(shell_exec('pkg query %v os-external-nat')) === '0.10.0'
    && trim(shell_exec('uname -m')) === 'amd64' && !spl_autoload_functions());
foreach ([0, 1, 2] as $i) {
    $nic = shell_exec("ifconfig vtnet$i");
    verify(str_contains($nic, "ether 52:54:00:00:77:0$i"));
    if ($i === 1) {
        verify(preg_match_all('/\binet (\S+) netmask (\S+)/', $nic, $addresses) === 1
            && $addresses[1][0] === '10.40.0.2' && $addresses[2][0] === '0xffffff00');
    }
}
classes('/usr/local/opnsense/mvc/app/library/Clemon/ExternalNat');
verify(DeviceCapabilities::full(DeviceCapabilities::build()) && count(VerifiedBuild::COMBINATIONS) === 10);
$store = new StateStore();
$inspect = static function (int $expected) use ($store): string {
    $state = $store->locked(static function ($lock) use ($store, $expected) {
        verify(!StateStore::markers($lock) && !$store->disabling());
        $state = $store->mappings();
        checkEmpty($state, $expected);
        $pf = StaticAnchor::read([]);
        verify($pf['complete'] && $pf['hooks'] && !$pf['foreign'] && !$pf['live']
            && PfObservation::emptyAnchor(RuntimeReader::pf(...)), 'Expected empty hooked anchor');
        return $state;
    });
    return $state['revision'];
};
$revision = $inspect($action === 'clear' ? $total : 0);
if ($action === 'configure') {
    verify(is_file('/tmp/p8a1.receipts') && trim(shell_exec('jls -j m4back name')) === 'm4back');
    exec('jexec m4back sockstat -4 -wl -P tcp', $lines, $exit);
    verify($exit === 0);
    $ports = [];
    foreach ($lines as $line) {
        if (preg_match('/\s10\.92\.0\.40:(30[0-4][0-9]{2}|3050[0-7])\s/', $line, $match)) {
            $ports[] = (int)$match[1];
        }
    }
    sort($ports);
    verify($ports === range(30000, 30507), 'Incomplete TCP4 backend');
}
if ($action !== 'empty') {
    $target = $action === 'configure' ? $total : 0;
    $service = new MappingService($store);
    $result = $service->configure(grant($revision, $target), false);
    verify($result['committed'] && !$result['risks'] && !$result['affected'] && !$service->needsRebind());
    verify($inspect($target) === $result['revision']);
    $cap = Snapshot::capabilities(Snapshot::local($store));
    $profile = ['family' => 'IPv4', 'mode' => 'DNAT', 'protocol' => 'TCP',
        'addressType' => 'Static', 'multipleExternalEntries' => []];
    verify($cap['compatibility'] === 'Full' && $cap['profiles'] === ($target ? [$profile] : []));
}
echo "P8B $action OK\n";
