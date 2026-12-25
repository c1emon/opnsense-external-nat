<?php

use Clemon\ExternalNat\InterfaceFacts;
use Clemon\ExternalNat\RuntimeReader;
use Clemon\ExternalNat\StateStore;

if (PHP_SAPI !== 'cli' || $argc !== 1) {
    exit(1);
}

$lib = '/usr/local/opnsense/mvc/app/library/Clemon/ExternalNat/';
require_once $lib . 'StateStore.php';
require_once $lib . 'RuntimeReader.php';
require_once $lib . 'InterfaceFacts.php';

try {
    $store = new StateStore();
    foreach (['StaticPolicy', 'MappingRequest'] as $class) {
        require_once $lib . $class . '.php';
    }
    $state = $store->mappings();
    try {
        $data = InterfaceFacts::collect(
            $store->snapshot(...),
            static fn() => InterfaceFacts::binding('/conf/config.xml'),
            RuntimeReader::interface(...)
        );
    } catch (Throwable) {
        $data = ['revision' => $state['revision']];
        foreach (['IPv4', 'IPv6'] as $family) {
            $data[$family] = [
                'interface' => 'wan', 'family' => $family, 'device' => null, 'link' => 'Unknown',
                'readiness' => 'Unknown', 'complete' => false, 'addresses' => [],
                'reasons' => ['EvidenceIncomplete'], 'observedAt' => gmdate('c'),
            ];
        }
    }
    if ($state['revision'] !== $data['revision'] || $store->snapshot()['revision'] !== $data['revision']) {
        throw new RuntimeException();
    }
    $data['allowed'] = [];
    foreach ($data['IPv4']['addresses'] ?? [] as $address) {
        foreach ($state['rules'] as $rule) {
            if (\Clemon\ExternalNat\StaticPolicy::allowsAddress($rule, $address['address'])) {
                $data['allowed'][] = $address['address'];
                break;
            }
        }
    }
    if (isset($data['error'])) {
        unset($data['allowed']);
    }
    echo json_encode($data, JSON_THROW_ON_ERROR), PHP_EOL;
} catch (Throwable $error) {
    syslog(LOG_ERR, 'External NAT interface evidence unavailable');
    echo '{"error":"EvidenceIncomplete"}', PHP_EOL;
}
