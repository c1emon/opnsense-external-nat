<?php
// On a fresh 26.7 Nano guest only. Never reuse an existing WAN configuration.
if (PHP_SAPI !== 'cli' || getenv('ENAT_DISPOSABLE_LAB') !== '1'
    || trim(shell_exec('hostname')) !== 'OPNsense.internal'
    || trim(shell_exec('pkg query %v opnsense')) !== '26.7'
    || file_exists('/usr/local/var/external-nat') || trim(shell_exec('pkg query %v os-external-nat 2>/dev/null')) !== '') {
    exit(1);
}
foreach ([0, 1, 2] as $i) {
    if (!str_contains(shell_exec("ifconfig vtnet$i"), "ether 52:54:00:00:77:0$i")) {
        exit(1);
    }
}
require_once 'config.inc';
require_once 'util.inc';
$wan = &$config['interfaces']['wan'];
if ($config['interfaces']['lan']['if'] !== 'vtnet0' || $wan['if'] !== 'vtnet1' || $wan['ipaddr'] !== 'dhcp') {
    exit(2);
}
unset($wan['blockpriv'], $wan['blockbogons'], $wan['ipaddrv6']);
$wan['ipaddr'] = '10.40.0.2';
$wan['subnet'] = '24';
$wan['ipaddrv6'] = 'fd40::2';
$wan['subnetv6'] = '64';
write_config('M4A.2 disposable WAN');
