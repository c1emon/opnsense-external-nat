<?php

use Clemon\ExternalNat\InterfaceFacts;
use Clemon\ExternalNat\InterfaceQuery;
use Clemon\ExternalNat\StateStore;

if (PHP_SAPI !== 'cli' || $argc !== 1) {
    exit(1);
}

require_once '/usr/local/opnsense/mvc/app/library/Clemon/ExternalNat/autoload.php';

try {
    $store = new StateStore();
    $data = $store->locked(function () use ($store) {
        $state = $store->mappings();
        $data = InterfaceQuery::discover($state, static fn() =>
            $store->stability->observe($state, InterfaceFacts::current(...)));
        $store->hint->sample($state['revision'], 'interfaces', InterfaceQuery::sample($data['interfaces']));
        return $data;
    });
    echo json_encode($data, JSON_THROW_ON_ERROR), PHP_EOL;
} catch (Throwable $error) {
    syslog(LOG_ERR, 'External NAT interface evidence unavailable');
    echo '{"error":"EvidenceIncomplete"}', PHP_EOL;
}
