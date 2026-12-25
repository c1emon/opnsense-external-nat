<?php

use Clemon\ExternalNat\StateStore;
use Clemon\ExternalNat\StaticPolicy;
use Clemon\ExternalNat\RuntimeReader;
use Clemon\ExternalNat\PfObservation;

// Local console only. No configd action or HTTP route invokes this script.
if (PHP_SAPI !== 'cli' || trim((string)shell_exec('/usr/bin/id -u')) !== '0') {
    exit(1);
}

require_once '/usr/local/opnsense/mvc/app/library/Clemon/ExternalNat/StateStore.php';
require_once '/usr/local/opnsense/mvc/app/library/Clemon/ExternalNat/StaticPolicy.php';
require_once '/usr/local/opnsense/mvc/app/library/Clemon/ExternalNat/MappingRequest.php';
require_once '/usr/local/opnsense/mvc/app/library/Clemon/ExternalNat/RuntimeReader.php';
require_once '/usr/local/opnsense/mvc/app/library/Clemon/ExternalNat/PfObservation.php';
try {
    $store = new StateStore();
    if ($argc === 2 && $argv[1] === 'initialize-new') {
        $confirmed = $store->initialize();
    } elseif ($argc === 6 && $argv[1] === 'allow-static') {
        $confirmed = $store->configure($argv[2], StaticPolicy::grant($argv[3], $argv[4], $argv[5]));
    } elseif ($argc === 3 && $argv[1] === 'deny-static') {
        $confirmed = $store->configure($argv[2], null);
    } elseif ($argc === 2 && $argv[1] === 'inspect-anchors') {
        $current = $store->snapshot();
        $empty = $current['registerAnchors'] && PfObservation::emptyAnchor(RuntimeReader::pf(...))
            && $store->snapshot() === $current;
        echo json_encode(['emptyVerified' => $empty, 'anchorRisk' => !$empty]), PHP_EOL;
        exit($empty ? 0 : 1);
    } elseif ($argc === 3 && preg_match('/^(0|[1-9][0-9]*)$/D', $argv[2])) {
        if ($argv[1] === 'enable-anchors' && !$store->snapshot()['registerAnchors'] && !RuntimeReader::nameAvailable()) {
            fwrite(STDERR, "External NAT anchor already present. Check ownership.\n");
            exit(1);
        }
        $confirmed = match ($argv[1]) {
            'enable-anchors' => $store->enableAnchors($argv[2]),
            'allow-wan-read', 'deny-wan-read' => $store->allowWanRead($argv[2], $argv[1] === 'allow-wan-read'),
            default => throw new InvalidArgumentException(),
        };
    } else {
        fwrite(STDERR, "Usage: admin.php initialize-new | inspect-anchors | {enable-anchors|allow-wan-read|deny-wan-read|deny-static} <revision> | allow-static <revision> <WAN> <VIP> <external:target,...>\n");
        exit(2);
    }
    echo json_encode($confirmed, JSON_THROW_ON_ERROR), PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, "Cannot confirm External NAT settings. Check storage and current revision.\n");
    exit(1);
}
