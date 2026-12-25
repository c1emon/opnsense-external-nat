<?php

function externalnat_firewall($fw)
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

    // Mount only after the lab administrator has reserved this name.
    $fw->registerAnchor('externalnat', 'rdr', 0, 'tail');
    $fw->registerAnchor('externalnat', 'fw', 0, 'tail');
}
