<?php
// One-shot conversion after tests/m4a5/build.sh. No live reconfiguration here.
namespace Clemon\ExternalNat;

require __DIR__ . '/../../support/common.php';
verify(PHP_SAPI === 'cli' && $argc === 1 && getenv('ENAT_DISPOSABLE_LAB') === '1'
    && trim(shell_exec('hostname')) === 'OPNsense.internal'
    && trim(shell_exec('pkg query %v opnsense')) === '26.7'
    && trim(shell_exec('pkg query %v os-external-nat')) === '0.10.0'
    && trim(shell_exec('id -u')) === '0');
foreach ([0, 1, 2] as $i) {
    verify(str_contains(shell_exec("ifconfig vtnet$i"), "ether 52:54:00:00:77:0$i"));
}
require_once '/usr/local/opnsense/mvc/app/library/Clemon/ExternalNat/autoload.php';
require_once 'config.inc';
$cfg = \OPNsense\Core\Config::getInstance();
$xml = $cfg->object();
$wan = $xml->interfaces->wan;
verify((string)$xml->interfaces->lan->if === 'vtnet0' && (string)$wan->if === 'vtnet1'
    && (string)$wan->ipaddr === '10.40.0.2' && (string)$wan->subnet === '24'
    && (string)$wan->ipaddrv6 === 'fd40::2' && (string)$wan->subnetv6 === '64'
    && !isset($wan->blockpriv) && !isset($wan->blockbogons)
    && !isset($xml->ppps->ppp) && !isset($xml->virtualip->vip));
$state = (new StateStore())->mappings();
verify(!$state['records'] && !$state['incidents'] && !$state['orphans'] && !$state['retiring']
    && !$state['rules'] && !$state['sharing'] && $state['maxMappings'] === 0 && $state['maxEndpoints'] === 0
    && $state['registerAnchors'] && PfObservation::emptyAnchor(RuntimeReader::pf(...)));

unset($wan->subnet, $wan->subnetv6);
$wan->if = 'pppoe0';
$wan->ipaddr = 'pppoe';
$wan->ipaddrv6 = 'dhcp6';
if (!isset($xml->ppps)) {
    $xml->addChild('ppps');
}
$ppp = $xml->ppps->addChild('ppp');
$ppp->ptpid = '0';
$ppp->type = 'pppoe';
$ppp->if = 'pppoe0';
$ppp->ports = 'vtnet1';
$ppp->mtu = '1492';
$ppp->username = 'lab';
$ppp->password = base64_encode(bin2hex(random_bytes(16)));
$cfg->save('M4A.5 isolated PPPoE WAN on vtnet1');
