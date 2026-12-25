<?php

use Clemon\ExternalNat\StateStore;

// Local console only. No configd action or HTTP route invokes this script.
if (PHP_SAPI !== 'cli' || trim((string)shell_exec('/usr/bin/id -u')) !== '0') {
    exit(1);
}

require_once '/usr/local/opnsense/mvc/app/library/Clemon/ExternalNat/StateStore.php';
try {
    $store = new StateStore();
    if ($argc === 2 && $argv[1] === 'initialize-new') {
        $confirmed = $store->initialize();
    } elseif ($argc === 3 && $argv[1] === 'enable-anchors' && preg_match('/^(0|[1-9][0-9]*)$/D', $argv[2])) {
        $confirmed = $store->enableAnchors($argv[2]);
    } else {
        fwrite(STDERR, "Usage: admin.php initialize-new | enable-anchors <revision>\n");
        exit(2);
    }
    echo json_encode($confirmed, JSON_THROW_ON_ERROR), PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, "Cannot confirm External NAT settings. Check storage and current revision.\n");
    exit(1);
}
