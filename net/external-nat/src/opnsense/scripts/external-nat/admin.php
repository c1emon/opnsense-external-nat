<?php

use Clemon\ExternalNat\StateStore;
use Clemon\ExternalNat\MappingService;
use Clemon\ExternalNat\StaticPolicy;
use Clemon\ExternalNat\RuntimeReader;
use Clemon\ExternalNat\PfObservation;

// Local console only. No configd action or HTTP route invokes this script.
if (PHP_SAPI !== 'cli' || trim((string)shell_exec('/usr/bin/id -u')) !== '0') {
    exit(1);
}

foreach (['MappingRequest', 'MappingService', 'StateStore', 'StaticPolicy', 'StaticAnchor',
          'InterfaceFacts', 'RuntimeReader', 'DnatConflict', 'PfObservation'] as $class) {
    require_once "/usr/local/opnsense/mvc/app/library/Clemon/ExternalNat/$class.php";
}
try {
    $store = new StateStore();
    if ($argc === 2 && $argv[1] === 'initialize-new') {
        $confirmed = $store->initialize();
    } elseif ($argc === 2 && $argv[1] === 'export') {
        $confirmed = StateStore::configuration($store->mappings());
    } elseif ($argc === 2 && in_array($argv[1], ['preflight', 'commit'], true)) {
        try {
            $config = StaticPolicy::parse(stream_get_contents(STDIN));
        } catch (InvalidArgumentException | JsonException $invalid) {
            throw new DomainException($invalid->getMessage());
        }
        $confirmed = (new MappingService($store))->configure($config, $argv[1] === 'preflight');
    } elseif ($argc === 2 && $argv[1] === 'retry-withdrawals') {
        $confirmed = (new MappingService($store))->retryWithdrawals();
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
            default => throw new InvalidArgumentException(),
        };
    } else {
        fwrite(STDERR, "Usage: admin.php initialize-new | inspect-anchors | enable-anchors <revision> | export | {preflight|commit} < config.json | retry-withdrawals\n");
        exit(2);
    }
    echo json_encode($confirmed, JSON_THROW_ON_ERROR), PHP_EOL;
    exit(empty($confirmed['risks']) ? 0 : 3);
} catch (DomainException $error) {
    fwrite(STDERR, "Configuration rejected: " . $error->getMessage() . "\n");
    exit(2);
} catch (Throwable $error) {
    fwrite(STDERR, "Cannot confirm External NAT settings. Check storage, export and retry-withdrawals. Isolate if protection is uncertain.\n");
    exit(1);
}
