<?php

use Clemon\ExternalNat\StateStore;

if (PHP_SAPI !== 'cli' || $argc !== 1) {
    exit(1);
}

require_once '/usr/local/opnsense/mvc/app/library/Clemon/ExternalNat/StateStore.php';

require_once '/usr/local/opnsense/mvc/app/library/Clemon/ExternalNat/StaticPolicy.php';
require_once '/usr/local/opnsense/mvc/app/library/Clemon/ExternalNat/MappingRequest.php';

try {
    $snapshot = (new StateStore())->snapshot();
    foreach (['core' => 'platformVersion', 'external-nat' => 'pluginVersion'] as $product => $field) {
        $raw = @file_get_contents('/usr/local/opnsense/version/' . $product);
        if ($raw === false) {
            throw new RuntimeException('Unavailable product metadata');
        }
        $info = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        if (!is_string($info['product_version'] ?? null) || $info['product_version'] === '') {
            throw new RuntimeException('Missing product version');
        }
        $snapshot[$field] = $info['product_version'];
    }
    echo json_encode($snapshot, JSON_THROW_ON_ERROR), PHP_EOL;
} catch (Exception $error) {
    // A handled failure must let configd finish and remove its script_output file.
    syslog(LOG_ERR, 'External NAT storage or version unavailable');
    echo '{"error":"EvidenceIncomplete"}', PHP_EOL;
} catch (Throwable $error) {
    syslog(LOG_ERR, 'External NAT snapshot execution failed');
    exit(1);
}
