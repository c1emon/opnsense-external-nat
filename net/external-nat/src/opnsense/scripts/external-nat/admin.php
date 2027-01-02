<?php

use Clemon\ExternalNat\StateStore;
use Clemon\ExternalNat\QueryDiagnostics;
use Clemon\ExternalNat\ManagementStatus;
use Clemon\ExternalNat\MappingService;
use Clemon\ExternalNat\ManagementService;
use Clemon\ExternalNat\PolicyConflict;
use Clemon\ExternalNat\StaticPolicy;
use Clemon\ExternalNat\RuntimeReader;
use Clemon\ExternalNat\PfObservation;
use Clemon\ExternalNat\LifecycleBackup;
use Clemon\ExternalNat\LifecycleRestore;
use Clemon\ExternalNat\LifecycleRetirement;

// Local console only. No configd action or HTTP route invokes this script.
if (PHP_SAPI !== 'cli' || trim((string)shell_exec('/usr/bin/id -u')) !== '0') {
    exit(1);
}

require_once '/usr/local/opnsense/mvc/app/library/Clemon/ExternalNat/autoload.php';
try {
    $store = new StateStore();
    $json = null;
    if (in_array($argv[1] ?? '', ['backup', 'verify-backup', 'compare-backup', 'prepare-restore',
        'reset-restore-evidence', 'detach-anchors', 'verify-uninstall'], true)) {
        // SQLite and filesystem warnings may contain sensitive paths. Do not forward them to logs or stdout.
        set_error_handler(static function (int $level): bool {
            if (!(error_reporting() & $level)) {
                return true;
            }
            throw new RuntimeException('Lifecycle operation failed');
        });
        try {
            $confirmed = match (true) {
                $argc === 3 && $argv[1] === 'backup' => LifecycleBackup::create($store, $argv[2]),
                $argc === 3 && $argv[1] === 'verify-backup' => LifecycleBackup::verify($argv[2]),
                $argc === 3 && $argv[1] === 'compare-backup' => LifecycleBackup::compare($store, $argv[2]),
                $argc === 5 && $argv[1] === 'prepare-restore' => LifecycleRestore::prepare($argv[2], $argv[3], $argv[4]),
                $argc === 3 && $argv[1] === 'reset-restore-evidence' => LifecycleRestore::resetEvidence($store, $argv[2]),
                $argc === 5 && $argv[1] === 'detach-anchors' => (new LifecycleRetirement($store))->detach(
                    $argv[2], $argv[3] === '--handoff-complete', $argv[4] === '--reload-global-filter'
                ),
                $argc === 2 && $argv[1] === 'verify-uninstall' => (new LifecycleRetirement($store))->verify(),
                default => throw new DomainException('Invalid lifecycle arguments'),
            };
        } catch (DomainException $error) {
            throw $error;
        } catch (Throwable) {
            fwrite(STDERR, "Lifecycle operation unconfirmed. Preserve all copies and recheck storage, protection and PF before proceeding.\n");
            exit(1);
        } finally {
            restore_error_handler();
        }
    } elseif ($argc === 2 && $argv[1] === 'initialize-new') {
        $confirmed = $store->initialize();
    } elseif ($argc === 2 && in_array($argv[1], ['emergency-disable', 'emergency-enable', 'retire', 'cleanup-orphan'], true)) {
        $confirmed = (new MappingService($store))->maintenance(
            str_replace(['emergency-', '-orphan'], '', $argv[1]), stream_get_contents(STDIN, 16385)
        );
    } elseif ($argc === 2 && in_array($argv[1], ['status', 'mappings'], true)) {
        QueryDiagnostics::guardOutput();
        try {
            $confirmed = $argv[1] === 'status' ? ManagementStatus::console($store)
                : (new MappingService($store))->execute('mappings', (object)[]);
            $json = json_encode($confirmed, JSON_THROW_ON_ERROR);
        } catch (Throwable $error) {
            if (QueryDiagnostics::reason($error) === 'EvidenceIncomplete') {
                QueryDiagnostics::log('CLI ' . $argv[1], $error);
            }
            fwrite(STDERR, QueryDiagnostics::console($error) . PHP_EOL);
            exit(1);
        }
    } elseif ($argc === 4 && $argv[1] === 'acknowledge-rollback') {
        $confirmed = (new MappingService($store))->acknowledgeRollback($argv[2], $argv[3]);
    } elseif ($argc === 2 && $argv[1] === 'export') {
        $confirmed = StateStore::configuration($store->mappings());
    } elseif ($argc === 2 && in_array($argv[1], ['preflight', 'commit'], true)) {
        try {
            $config = StaticPolicy::parse(stream_get_contents(STDIN));
        } catch (InvalidArgumentException | JsonException $invalid) {
            throw new DomainException($invalid->getMessage());
        }
        $confirmed = (new ManagementService($store))->configure($config, $argv[1] === 'preflight');
    } elseif ($argc === 2 && $argv[1] === 'retry-withdrawals') {
        $confirmed = (new MappingService($store))->retryWithdrawals();
    } elseif ($argc === 2 && $argv[1] === 'inspect-anchors') {
        [$empty] = $store->firewallLocked(static function () use ($store) {
            $current = $store->snapshot();
            return [$current['registerAnchors'] && PfObservation::emptyAnchor(RuntimeReader::pf(...))
                && $store->snapshot() === $current];
        });
        echo json_encode(['emptyVerified' => $empty, 'anchorRisk' => !$empty]), PHP_EOL;
        exit($empty ? 0 : 1);
    } elseif ($argc === 3 && preg_match('/^(0|[1-9][0-9]*)$/D', $argv[2])) {
        $confirmed = match ($argv[1]) {
            'enable-anchors' => $store->enableAnchors($argv[2], RuntimeReader::nameAvailable(...)),
            default => throw new InvalidArgumentException(),
        };
    } else {
        fwrite(STDERR, "Lifecycle: admin.php backup <new-dir> | {verify-backup|compare-backup} <dir> | prepare-restore <dir> <new-workspace> <revision> | reset-restore-evidence <revision> | detach-anchors <revision> --handoff-complete --reload-global-filter | verify-uninstall\n");
        fwrite(STDERR, "Usage: admin.php initialize-new | status | mappings | inspect-anchors | enable-anchors <revision> | export | {preflight|commit} < config.json | retry-withdrawals | {emergency-disable|emergency-enable|retire|cleanup-orphan} < request.json\n");
        exit(2);
    }
    echo $json ?? json_encode($confirmed, JSON_THROW_ON_ERROR), PHP_EOL;
    if (($argv[1] ?? '') === 'status' && $confirmed['compatibility'] === null) {
        fwrite(STDERR, "Product metadata unavailable. External NAT capabilities are unconfirmed.\n");
        exit(1);
    }
    exit(($confirmed['accepted'] ?? !array_key_exists('accepted', $confirmed)) && empty($confirmed['risks']) && empty($confirmed['recalculation']['risks'])
        && empty($confirmed['recalculation']['error']) ? 0 : 3);
} catch (DomainException $error) {
    fwrite(STDERR, "Configuration rejected: " . $error->getMessage() . "\n");
    // Keep the console exit status for stale or protected anchor registration.
    if (($argv[1] ?? '') === 'enable-anchors' && $error instanceof PolicyConflict
        && in_array($error->reason, ['StaleRevision', 'GatewayProtected'], true)) {
        exit(1);
    }
    exit(2);
} catch (Throwable $error) {
    fwrite(STDERR, "Cannot confirm External NAT settings. Check storage, export and retry-withdrawals. Isolate if protection is uncertain.\n");
    exit(1);
}
