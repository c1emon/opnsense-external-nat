<?php

function external_nat_firewall($fw)
{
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
