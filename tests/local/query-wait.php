<?php
namespace Clemon\ExternalNat;

// Real locks, simulated contention intervals. A callback can change the holder during each sleep.
$clock = 0;
$onSleep = null;
require __DIR__ . '/../support/simulation.php';

function hrtime(bool $asNumber): int
{
    verify($asNumber);
    return $GLOBALS['clock'];
}

function usleep(int $delay): void
{
    global $clock, $onSleep;
    verify($delay > 0 && $delay <= 50000 && $onSleep !== null);
    $clock += $delay * 1000;
    $onSleep();
}

$state = fopen("$dir.lock", 'r+e');
$filter = fopen(simulatedFilterFile(), 're');
$rev = $store->snapshot()['revision'];
$check = (object)['expectedRevision' => $rev, 'candidates' => []];

// Each selected entry point succeeds after a single poll. Observe, check and mappings
// must release the shared filter lock before sleeping on the state lock.
$onSleep = static function () use ($state, $filter) {
    verify(flock($filter, LOCK_EX | LOCK_NB));
    verify(flock($filter, LOCK_UN) && flock($state, LOCK_UN));
};
foreach ([
    fn() => Snapshot::local($store), // Gateway capabilities and status
    fn() => ManagementStatus::console($store),
    fn() => InterfaceQuery::snapshot($store),
    fn() => $service->execute('check', $check),
    fn() => $service->execute('observe', (object)[]),
    fn() => $service->execute('mappings', (object)[]),
    fn() => ManagementRequest::execute($store, 'status', ''),
    fn() => ManagementRequest::execute($store, 'mappings', '{}'),
] as $read) {
    verify(flock($state, LOCK_EX | LOCK_NB));
    $clock = 0;
    $reply = $read();
    verify($clock === 50000000 && $reply['revision'] === $rev && !isset($reply['error']));
}

// A short filter reload alone is also retryable.
$clock = 0;
verify(flock($filter, LOCK_EX | LOCK_NB));
$onSleep = static function () use ($filter) {
    verify(flock($filter, LOCK_UN));
};
verify(InterfaceQuery::snapshot($store)['revision'] === $rev && $clock === 50000000);

// Both locks share a deadline. Fail before entering work even if the last sleep overshoots.
$clock = 0;
verify(flock($filter, LOCK_EX | LOCK_NB));
$onSleep = static function () use ($state, $filter) {
    global $clock;
    verify($clock <= 500000000);
    if ($clock === 200000000) {
        verify(flock($state, LOCK_EX | LOCK_NB) && flock($filter, LOCK_UN));
    }
    if ($clock === 500000000) {
        verify(flock($state, LOCK_UN));
        ++$clock;
    }
};
try {
    $service->execute('observe', (object)[]);
    verify(false);
} catch (StateBusy) {
    verify($clock === 500000001);
}

// A changed revision wins over the original preflight or detail request.
$onSleep = static function () use ($state, $store) {
    verify(flock($state, LOCK_UN));
    $store->locked(fn() => $store->saveMappings($store->mappings()));
};
verify(flock($state, LOCK_EX | LOCK_NB));
$reply = $service->execute('check', $check);
verify($reply['error']['code'] === 'RevisionConflict' && $reply['revision'] !== $rev);
verify(flock($state, LOCK_EX | LOCK_NB));
$detail = json_encode(['mappingId' => 'm-a', 'revision' => $reply['revision']]);
verify(ManagementRequest::execute($store, 'detail', $detail)['error'] === ['status' => 409, 'code' => 'StaleRevision']);

// Disable can be requested independently while a query is waiting.
$onSleep = static function () use ($state, $store) {
    verify($store->requestDisable() && flock($state, LOCK_UN));
};
verify(flock($state, LOCK_EX | LOCK_NB));
$status = ManagementStatus::console($store);
verify(!$status['protection']['complete'] && $status['health'] === 'Degraded' && $store->disabling());
$store->consumeDisable();

// Direct operations outside the worker must not enter either wait loop.
$onSleep = static function () {};
$clock = 0;
verify(flock($state, LOCK_EX | LOCK_NB));
foreach ([$store->recoverStorage(...), $service->inspectCycle(...)] as $direct) {
    try {
        $direct();
        verify(false);
    } catch (StateBusy) {
        verify($clock === 0);
    }
}
foreach (['apply', 'resume', 'inspect', 'rebind', 'rebindAfterObserve', 'recover'] as $action) {
    try {
        $service->execute($action, (object)[]);
        verify(false);
    } catch (StateBusy) {
        verify($clock === 0);
    }
}
foreach (['verifyruntime', 'retry'] as $action) {
    $reply = ManagementRequest::execute($store, $action, '{}');
    verify($reply['error'] === ['status' => 503, 'code' => 'EvidenceIncomplete'] && $clock === 0);
}
verify(flock($state, LOCK_UN));
try {
    (new StateStore($dir, $dir, simulatedFilterFile()))->firewallLocked(fn() => [], waitForRead: true);
    verify(false);
} catch (StorageUnavailable) {
    verify($clock === 0);
}

// A busy exception from inside business logic cannot authorize a second call.
foreach ([null, new InspectionAttempt()] as $attempt) {
    $calls = 0;
    try {
        $store->firewallLocked(static function () use (&$calls) {
            ++$calls;
            throw new StateBusy();
        }, waitForRead: $attempt === null, attempt: $attempt);
        verify(false);
    } catch (StateBusy) {
        verify($calls === 1 && $clock === 0);
    }
}
verify(flock($filter, LOCK_EX | LOCK_NB) && flock($state, LOCK_EX | LOCK_NB));
verify(flock($filter, LOCK_UN));

// Emergency disable must publish immediately, even when it cannot persist or withdraw yet.
try {
    $service->maintenance('disable', '{}');
    verify(false);
} catch (StateBusy) {
    verify($clock === 0 && $store->disabling() && !$store->mappings()['emergencyDisabled']);
}
fclose($state);
$store->consumeDisable();
verify(flock($filter, LOCK_EX | LOCK_NB));
try {
    $service->maintenance('disable', '{}');
    verify(false);
} catch (FilterBusy) {
    verify($clock === 0 && $store->disabling() && $store->mappings()['emergencyDisabled']);
}
fclose($filter);
$service->inspectCycle();
verify(!$store->disabling() && $store->mappings()['emergencyDisabled']);
