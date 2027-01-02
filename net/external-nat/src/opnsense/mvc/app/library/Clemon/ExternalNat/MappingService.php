<?php

namespace Clemon\ExternalNat;

use RuntimeException;
use Throwable;

/** One lock per operation. Only follow-up decisions survive the lock. */
final class MappingService
{
    private bool $followUp = false;
    private bool $outage = false;
    private array $early = [];

    public function __construct(private readonly StateStore $store)
    {
    }

    private function locked(
        callable $work,
        bool $rebind = false,
        bool $waitForRead = false,
        ?InspectionAttempt $attempt = null
    ): array {
        $early = $rebind ? $this->early : [];
        $this->early = [];
        $this->followUp = $this->outage = false;
        $deferred = false;
        $reply = $this->store->firewallLocked(function ($lock, $filter) use ($work, $early, &$deferred) {
            $run = new MappingOperation($this->store, $lock, $early, $filter);
            $result = $work($run);
            $deferred = $run->deferred;
            $this->followUp = $run->needsRebind();
            $this->outage = $run->outage;
            $this->early = $this->followUp ? $run->early : [];
            return $result;
        }, $waitForRead, $attempt);
        if ($deferred) {
            $this->store->promptInspection();
        }
        return $reply;
    }

    public function execute(string $action, object $body): array
    {
        $rebind = in_array($action, ['rebind', 'rebindAfterObserve'], true);
        return $this->locked(static fn($run) => $run->execute($action, $body), $rebind,
            waitForRead: in_array($action, ['mappings', 'check', 'observe'], true));
    }

    /** The reply must be delivered outside the request lock, before any autonomous work. */
    public function dispatch(string $action, string $raw, callable $reply): void
    {
        if (in_array($action, MappingRequest::MAINTENANCE, true)) {
            try {
                $result = $this->maintenance($action, $raw);
            } catch (\DomainException $error) {
                $result = ['error' => ['code' => $error->getMessage()]];
            }
        } else {
            $result = $this->execute($action, MappingRequest::parse($action, $raw));
        }
        $reply($result);
        if (in_array($action, ['observe', 'apply'], true) && $this->needsRebind()) {
            try {
                // Reacquire the lock and read fresh declarations, interface facts and PF.
                $this->execute($action === 'observe' ? 'rebindAfterObserve' : 'rebind', (object)[]);
            } catch (Throwable) {
                syslog(LOG_ERR, 'External NAT post-reply recalculation failed');
            }
        }
    }

    public function maintenance(string $action, string $raw): array
    {
        if (!in_array($action, MappingRequest::MAINTENANCE, true)) {
            throw new \InvalidArgumentException();
        }
        $body = MappingRequest::parse($action, $raw);
        $force = $action === 'disable' && !$this->store->requestDisable();
        try {
            return $this->locked(static fn($run) => MappingMaintenance::perform($run, $action, $body, $force))
                + ($action === 'disable' ? ['markerPublished' => !$force] : []);
        } catch (FilterUnavailable $error) {
            if ($action === 'disable') {
                MappingRecovery::deferDisable($this->store, $force);
            }
            throw $error;
        }
    }

    /** CLI and management UI. A preview never consumes a recovery marker or writes PF. */
    public function configure(array $config, bool $preview): array
    {
        return $this->locked(static fn($run) => MappingMaintenance::configure($run, $config, $preview));
    }

    public function retryWithdrawals(bool $reportProtection = false): array
    {
        return $this->locked(static fn($run) => MappingMaintenance::retryWithdrawals($run)
            + ($reportProtection ? ['accepted' => true, 'protection' => $run->protection()] : []));
    }

    public function acknowledgeRollback(string $revision, string $event): array
    {
        $incident = false;
        try {
            return $this->locked(static function ($run) use ($revision, $event, &$incident) {
                return MappingMaintenance::acknowledgeRollback($run, $revision, $event, $incident);
            });
        } finally {
            // The acknowledgement never loads PF. Hand off only after releasing its lock.
            if ($incident) {
                try {
                    if ($this->retryWithdrawals()['risks']) {
                        throw new RuntimeException();
                    }
                } catch (Throwable) {
                    syslog(LOG_CRIT, 'External NAT incident withdrawal pending. Isolate and retry.');
                }
            }
        }
    }

    public function needsRebind(): bool
    {
        return $this->followUp;
    }

    public function recalculate(): array
    {
        $result = $this->execute('rebind', (object)[]);
        if ($this->outage) {
            $result['error'] = 'EvidenceIncomplete';
        }
        return $result;
    }

    public function inspectCycle(?InspectionAttempt $attempt = null): void
    {
        if ($attempt !== null) {
            $attempt->stage = 'inspect';
        }
        $inspection = $this->locked(static fn($run) => $run->execute('inspect', (object)[]), attempt: $attempt);
        $failure = $inspection['failure'];
        $pending = $inspection['pendingInspection'];
        if ($failure && !$this->needsRebind()) {
            throw new RuntimeException('Incomplete inspection');
        }
        if (!$this->needsRebind()) {
            return;
        }
        if ($attempt !== null) {
            $attempt->stage = 'rebind';
        }
        try {
            $this->locked(static function (MappingOperation $run) use ($pending) {
                $result = $run->execute('rebind', (object)[]);
                if ($run->outage || $result['risks'] || isset($result['error'])) {
                    throw new RuntimeException('Incomplete recalculation');
                }
                if ($pending !== null) {
                    Reconciliation::finishInspection($run->store, $pending, true);
                }
                return $result;
            }, true, attempt: $attempt);
        } catch (Throwable $error) {
            if ($pending !== null) {
                try {
                    $this->store->locked(function () use ($pending) {
                        Reconciliation::finishInspection($this->store, $pending, false);
                        return [];
                    });
                } catch (Throwable $cleanup) {
                    // Preserve the initiating error, including the worker's filter/disable handoff.
                    QueryDiagnostics::log('inspection failure recording', $cleanup);
                }
            }
            throw $error;
        }
        // Independent work never upgrades incomplete coverage to a healthy inspection.
        if ($failure) {
            if ($attempt !== null) {
                $attempt->stage = 'inspect';
            }
            throw new RuntimeException('Incomplete inspection');
        }
    }
}
