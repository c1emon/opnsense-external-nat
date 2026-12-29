<?php

namespace Clemon\ExternalNat;

use DomainException;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/** Local administrator actions. Never dispatch a caller-supplied console command. */
final class ManagementService
{
    public function __construct(private readonly StateStore $store)
    {
    }

    public function execute(string $action, string $raw): array
    {
        if ($action === 'settings' && $raw === '') {
            $state = $this->store->mappings();
            $usage = StaticAllocation::usage($state['records']);
            return ['configuration' => StateStore::configuration($state), 'registerAnchors' => $state['registerAnchors'],
                'usedMappings' => $usage['mappings'], 'usedEndpoints' => $usage['endpoints']];
        }
        try {
            $body = (array)MappingRequest::decode($raw);
        } catch (\JsonException) {
            throw new InvalidArgumentException('InvalidRequest');
        }
        if ($action === 'preflight' || $action === 'commit') {
            foreach (['sharing', 'stabilitySeconds', 'inspectionMinutes'] as $field) {
                if (!array_key_exists($field, $body)) {
                    throw new InvalidArgumentException("Invalid $field");
                }
            }
            try {
                return $this->configure(StaticPolicy::decoded($body), $action === 'preflight');
            } catch (DomainException $error) {
                throw new DomainException(match ($error->getMessage()) {
                    'Stale revision' => 'StaleRevision',
                    'Clear declarations before changing interface' => 'InterfaceInUse',
                    'Rollback protection permits only confirmed reductions' => 'RollbackProtected',
                    default => 'SharingInUse',
                });
            }
        }
        if ($action === 'initialize' && $body === ['confirmNew' => true]) {
            $this->store->initialize();
            $state = $this->store->mappings();
            if ($state['revision'] !== '0' || $state['registerAnchors'] || $state['records']) {
                throw new RuntimeException('Initialization unconfirmed');
            }
            return ['configuration' => StateStore::configuration($state), 'registerAnchors' => false];
        }
        if ($action === 'retry' && !$body) {
            return (new MappingService($this->store))->retryWithdrawals(reportProtection: true);
        }
        if ($action === 'verifyAnchors' && !$body) {
            return $this->verify();
        }
        $revision = $body['revision'] ?? null;
        if (!is_string($revision) || !preg_match('/^(0|[1-9][0-9]*)$/D', $revision)) {
            throw new InvalidArgumentException('Invalid revision');
        }
        if ($action === 'register' && count($body) === 1) {
            try {
                $state = $this->store->enableAnchors($revision, RuntimeReader::nameAvailable(...));
            } catch (DomainException) {
                throw new DomainException('AnchorOccupied');
            } catch (RuntimeException $error) {
                throw match ($error->getMessage()) {
                    'Stale revision' => new DomainException('StaleRevision'),
                    'Gateway protected' => new DomainException('GatewayProtected'),
                    default => $error,
                };
            }
            return ['revision' => $state['revision'], 'registerAnchors' => $state['registerAnchors']];
        }
        if ($action === 'reload' && count($body) === 2 && ($body['confirmGlobal'] ?? null) === true) {
            return $this->reload($revision);
        }
        throw new InvalidArgumentException('InvalidRequest');
    }

    /** Shared with the local console. A later PF failure cannot undo a confirmed commit. */
    public function configure(array $config, bool $preview): array
    {
        $service = new MappingService($this->store);
        $confirmed = $service->configure($config, $preview);
        if ($preview) {
            return $confirmed;
        }
        if ($confirmed['rebindRequired']) {
            try {
                $confirmed['recalculation'] = $service->recalculate();
            } catch (Throwable) {
                $confirmed['recalculation'] = ['error' => 'EvidenceIncomplete'];
                syslog(LOG_ERR, 'External NAT recalculation unconfirmed');
            }
        }
        return $confirmed;
    }

    private function reload(string $revision): array
    {
        $this->store->firewallLocked(function ($lock, $filter) use ($revision) {
            $state = $this->store->mappings();
            if ($state['revision'] !== $revision) {
                throw new DomainException('StaleRevision');
            }
            if (!$state['registerAnchors'] || $this->protectedGateway($state, $lock)) {
                throw new DomainException('GatewayProtected');
            }
            // Core can repair the hooks without changing our configuration revision.
            $check = $this->verifyLocked($state, $lock, $filter);
            if ($check['protected'] || $check['revision'] !== $revision) {
                throw new DomainException('GatewayProtected');
            }
            if ($check['anchors'] !== 'Mismatch') {
                throw new DomainException($check['anchors'] === 'Verified' ? 'AlreadyMounted' : 'MountUnconfirmed');
            }
            return [];
        });
        // Core takes the exclusive filter lock and calls back into the plugin.
        return ['reloadConfirmed' => NativeReload::run()];
    }

    private function protectedGateway(array $state, $lock): bool
    {
        $signal = RestoreAudit::latest();
        return $state['rollbackId'] || $state['incidents'] || $state['retiring']
            || $state['emergencyDisabled'] || $this->store->disabling() || StateStore::markers($lock)
            || ($signal && $signal !== $state['audit']);
    }

    private function verify(): array
    {
        return $this->store->firewallLocked(fn($lock, $filter) =>
            $this->verifyLocked($this->store->mappings(), $lock, $filter));
    }

    private function missingAnchorName(string $revision): bool
    {
        try {
            $missing = RuntimeReader::nameAvailable();
        } catch (RuntimeException $error) {
            $this->store->hint->sample($revision, 'pf', null, $error instanceof PfUnavailable);
            throw $error;
        }
        if ($missing) {
            $this->store->hint->sample($revision, 'pf', null, true);
        }
        return $missing;
    }

    private function verifyLocked(array $state, $lock, $filter): array
    {
        $nameAvailable = null;
        $anchors = 'Unknown';
        try {
            if (!$state['registerAnchors']) {
                $nameAvailable = RuntimeReader::nameAvailable();
            } elseif (!$state['records'] && !$state['orphans'] && !$this->protectedGateway($state, $lock)
                && $this->missingAnchorName($state['revision'])) {
                // Before the first mount FreeBSD rejects reads scoped to the absent child.
                $anchors = RuntimeReader::mountAbsent() ? 'Mismatch' : 'Unknown';
            } else {
                $run = new MappingOperation($this->store, $lock, [], $filter);
                $run->state = $state;
                $pf = IncidentRecorder::inspectAndContain($run, cleanup: true, save: !StateStore::markers($lock));
                $anchors = $pf['hooks'] ? 'Verified' : 'Mismatch';
                foreach ($pf['reports'] as $key => $report) {
                    $row = $state['records'][$key];
                    $expected = $row['phase'] === 'Active' && !$row['withdraw'] && $row['result'] === 'Succeeded'
                        ? 'Match' : 'Missing';
                    if ($row['confirming'] || $row['result'] === 'Pending'
                        || $report['runtime']['result'] !== $expected || ($expected === 'Missing' && $report['runtime']['rules'])) {
                        // A mapping fault is not permission to reload the whole firewall.
                        $anchors = 'Unknown';
                        break;
                    }
                }
            }
        } catch (RuntimeException) {
            // Containment may itself advance the revision. Never report the previous state.
            $state = $this->store->mappings();
        }
        return ['revision' => $state['revision'], 'registerAnchors' => $state['registerAnchors'],
            'interface' => $state['interface'], 'protected' => $this->protectedGateway($state, $lock),
            'nameAvailable' => $nameAvailable, 'anchors' => $anchors];
    }
}
