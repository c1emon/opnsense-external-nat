<?php

function external_nat_firewall($fw)
{
    external_nat_notify();
    try {
        $settings = (new \Clemon\ExternalNat\StateStore())->snapshot();
    } catch (\Throwable $error) {
        syslog(LOG_ERR, 'External NAT storage unavailable, skipping anchor registration');
        return;
    }
    if (!$settings['registerAnchors']) {
        return;
    }

    // Administrator reservation remains necessary between generation and PF load.
    try {
        $empty = \Clemon\ExternalNat\RuntimeReader::mountable();
    } catch (\Throwable $error) {
        $empty = false;
    }
    if (!$empty) {
        syslog(LOG_ERR, 'External NAT anchor occupied or unreadable, skipping both registrations');
        return;
    }
    $fw->registerAnchor('external-nat', 'rdr', 0, 'tail');
    $fw->registerAnchor('external-nat', 'fw', 0, 'tail');
}

function external_nat_cron()
{
    return [['autocron' => ['/usr/local/sbin/configctl -d external-nat inspect', '*']]];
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
    exec('/usr/local/sbin/configctl -d external-nat inspect >/dev/null 2>&1', $output, $code);
    if ($code !== 0) {
        syslog(LOG_ERR, 'External NAT notification failed, waiting for inspection');
    }
}
