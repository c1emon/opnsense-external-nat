<?php

use Clemon\ExternalNat\StateStore;
use Clemon\ExternalNat\Snapshot;
use Clemon\ExternalNat\MappingService;
use Clemon\ExternalNat\StaticPolicy;
use Clemon\ExternalNat\RuntimeReader;
use Clemon\ExternalNat\PfObservation;

// Local console only. No configd action or HTTP route invokes this script.
if (PHP_SAPI !== 'cli' || trim((string)shell_exec('/usr/bin/id -u')) !== '0') {
    exit(1);
}

foreach (['Snapshot', 'MappingRequest', 'MappingService', 'StateStore', 'StaticPolicy', 'StaticAnchor',
          'InterfaceFacts', 'RuntimeReader', 'DnatConflict', 'PfObservation'] as $class) {
    require_once "/usr/local/opnsense/mvc/app/library/Clemon/ExternalNat/$class.php";
}
try {
    $store = new StateStore();
    if ($argc === 2 && $argv[1] === 'initialize-new') {
        $confirmed = $store->initialize();
    } elseif ($argc === 2 && in_array($argv[1], ['emergency-disable', 'emergency-enable', 'retire', 'cleanup-orphan'], true)) {
        $confirmed = (new MappingService($store))->maintenance(
            str_replace(['emergency-', '-orphan'], '', $argv[1]), stream_get_contents(STDIN, 16385)
        );
    } elseif ($argc === 2 && $argv[1] === 'status') {
        $data = Snapshot::local($store, true);
        $confirmed = [
            'rollbackId' => $data['rollbackId'],
            'inspection' => $data['inspection'],
            'retries' => $data['retries'],
            'apiVersion' => 'v1', 'revision' => $data['revision'], 'interface' => $data['interface'],
            'registerAnchors' => $data['registerAnchors'], 'limits' => Snapshot::limits($data),
        ] + Snapshot::capabilities($data) + Snapshot::status($data);
    } elseif ($argc === 4 && $argv[1] === 'acknowledge-rollback') {
        $confirmed = (new MappingService($store))->acknowledgeRollback($argv[2], $argv[3]);
    } elseif ($argc === 2 && $argv[1] === 'mappings') {
        $confirmed = (new MappingService($store))->execute('mappings', (object)[]);
    } elseif ($argc === 2 && $argv[1] === 'export') {
        $confirmed = StateStore::configuration($store->mappings());
    } elseif ($argc === 2 && in_array($argv[1], ['preflight', 'commit'], true)) {
        try {
            $config = StaticPolicy::parse(stream_get_contents(STDIN));
        } catch (InvalidArgumentException | JsonException $invalid) {
            throw new DomainException($invalid->getMessage());
        }
        $service = new MappingService($store);
        $confirmed = $service->configure($config, $argv[1] === 'preflight');
        if ($service->needsRebind()) {
            try {
                $confirmed['recalculation'] = $service->execute('rebind', (object)[]);
            } catch (Throwable) {
                $confirmed['recalculation'] = ['error' => 'EvidenceIncomplete'];
                syslog(LOG_ERR, 'External NAT recalculation unconfirmed');
            }
        }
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
        fwrite(STDERR, "Usage: admin.php initialize-new | status | mappings | inspect-anchors | enable-anchors <revision> | export | {preflight|commit} < config.json | retry-withdrawals | {emergency-disable|emergency-enable|retire|cleanup-orphan} < request.json\n");
        exit(2);
    }
    echo json_encode($confirmed, JSON_THROW_ON_ERROR), PHP_EOL;
    exit(($confirmed['accepted'] ?? !array_key_exists('accepted', $confirmed)) && empty($confirmed['risks']) && empty($confirmed['recalculation']['risks'])
        && empty($confirmed['recalculation']['error']) ? 0 : 3);
} catch (DomainException $error) {
    fwrite(STDERR, "Configuration rejected: " . $error->getMessage() . "\n");
    exit(2);
} catch (Throwable $error) {
    fwrite(STDERR, "Cannot confirm External NAT settings. Check storage, export and retry-withdrawals. Isolate if protection is uncertain.\n");
    exit(1);
}
