<?php
if (PHP_SAPI !== 'cli' || getenv('ENAT_DISPOSABLE_LAB') !== '1'
    || trim(shell_exec('hostname')) !== 'OPNsense.internal'
    || !str_contains(shell_exec('ifconfig vtnet1'), '52:54:00:00:77:01')
    || trim(shell_exec('pkg query %v opnsense')) !== '26.7'
    || file_exists('/usr/local/var/external-nat')
    || trim(shell_exec('sha256 -q /mnt/m2.pkg')) !== '1582600436058e8d3a0f05ffd10c5cf48caa3a6d86be0119e82f08f99c81fa4b') {
    exit(1);
}
require_once 'config.inc';
require_once 'util.inc';
$w = &$config['interfaces']['wan'];
if ($w['if'] !== 'vtnet1' || $w['ipaddr'] !== 'dhcp') {
    exit(2);
}
unset($w['blockpriv'], $w['blockbogons'], $w['ipaddrv6']);
$w['ipaddr'] = '10.40.0.2';
$w['subnet'] = '24';
write_config('M3 isolated WAN');
