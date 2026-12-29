<?php

function external_nat_firewall($fw)
{
    $result = \Clemon\ExternalNat\FirewallRegistration::register(
        $fw, new \Clemon\ExternalNat\StateStore(), \Clemon\ExternalNat\RuntimeReader::anchor(...)
    );
    if (!in_array($result, ['Registered', 'Disabled'], true)) {
        syslog(LOG_ERR, "External NAT skipped both firewall hooks: $result");
    }
    // This callback runs before pfctl. The worker must wait for the core filter lock.
    external_nat_notify();
}

function external_nat_cron()
{
    return [['autocron' => ['/usr/local/sbin/configctl -d external-nat tick', '*']]];
}

function external_nat_configure()
{
    return ['newwanip' => ['external_nat_newwanip:3']];
}

function external_nat_newwanip($verbose, $interfaces, $family)
{
    if (in_array($family, ['inet', 'inet6'], true)) {
        external_nat_notify();
    }
}

function external_nat_notify()
{
    \Clemon\ExternalNat\InspectionWorker::notify();
}
