<?php
namespace Clemon\ExternalNat;

// Real flock and SQLite. Advance acquisition time independently of the sampled interface clock.
$clock = 1000000000;
$onSleep = null;
$filterCountdown = 0;
require __DIR__ . '/../support/sharing.php';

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

// With a pending prompt the filter opens for idle, inspection, then (if needed) rebind.
function fopen(string $path, string $mode, ...$args)
{
    global $filterCountdown, $contender;
    if ($filterCountdown > 0 && $path === simulatedFilterFile() && --$filterCountdown === 0) {
        verify(flock($contender, LOCK_EX | LOCK_NB));
    }
    return \fopen($path, $mode, ...$args);
}

$pending = "$dir/pending";
$worker = tmpfile();
$state = fopen("$dir.lock", 'r+e');
$filter = fopen(simulatedFilterFile(), 're');
verify(flock($worker, LOCK_EX | LOCK_NB));
$tick = static fn(int $minute, InspectionAttempt $attempt) =>
    InspectionWorker::tick($store, $pending, $worker, $minute, $attempt);
$stamp = static fn() => stream_get_contents($worker, -1, 0);
$op = example('create-delete')[1]->request->body->upsert[0];
unset($op->mapping->externalAddress);
$op->mapping->addressType = 'Dynamic';
configure($store, $service, ['rules' => [['addressTypes' => ['Dynamic']] + rule()]]);
InterfaceFacts::$addresses = ['10.40.0.2'];
applyBatch($store, $service, [$op]);
$tick(100, new InspectionAttempt());
InterfaceFacts::$monotonic += 60000;

// A reload blocks rebind for the remaining budget. Recording the failure also
// encounters StateBusy, which must not mask FilterBusy or mark the sample fresh.
verify(touch($pending) && flock($state, LOCK_EX | LOCK_NB));
$lastSuccess = $store->hint->get()['lastSuccessTick'];
$clock += 1000000000;
$contender = $filter;
$filterCountdown = 3;
$attempt = new InspectionAttempt();
$onSleep = static function () use ($attempt, $state) {
    if ($attempt->sleeps === 4) {
        verify(flock($state, LOCK_UN));
    } elseif ($attempt->sleeps === 5) {
        verify(flock($state, LOCK_EX | LOCK_NB));
    }
};
try {
    $tick(101, $attempt);
    verify(false);
} catch (FilterBusy) {
    verify($attempt->stage === 'rebind' && $attempt->sleeps === 10 && $attempt->acquisitionNs === 500000000);
    verify($stamp() === '' && file_exists($pending) && StaticAnchor::$writes === 0);
}
verify(flock($state, LOCK_UN) && flock($filter, LOCK_UN));
$hint = $store->hint->get();
verify(isset($hint['pendingInspection']) && $hint['lastSuccessTick'] === $lastSuccess);
verify(ManagementStatus::read($store)['inspection']['fresh'] === false);

// A reload starts after inspection. Retry rebind alone and finish the original sample.
verify(touch($pending));
$contender = $filter;
$filterCountdown = 3;
$onSleep = static function () use ($state, $filter, $store) {
    verify(flock($state, LOCK_EX | LOCK_NB) && isset($store->hint->get()['pendingInspection']));
    verify(flock($state, LOCK_UN) && flock($filter, LOCK_UN));
};
$tick(101, $attempt = new InspectionAttempt());
verify($attempt->sleeps === 1 && $stamp() === '101' && !file_exists($pending));
verify(!isset($store->hint->get()['pendingInspection']) && StaticAnchor::$writes === 1);
$observe = static fn() => $service->execute('observe', (object)[]);
$baseline = $observe();
verify($baseline['mappings'][0]['phase'] === 'Active');

// Short state contention at the next cron tick must not lose the 60 s sample.
InterfaceFacts::$monotonic += 60000;
verify(flock($state, LOCK_EX | LOCK_NB));
$onSleep = static function () use ($state) {
    verify(flock($state, LOCK_UN));
};
$tick(102, $attempt = new InspectionAttempt());
verify($attempt->sleeps === 1 && $stamp() === '102');
InterfaceFacts::$monotonic += 30001;
verify($observe()['revision'] === $baseline['revision']);

// Consume 200 ms at storage, then contend again under the shared filter lock.
// No fresh budget for inspection. The worker never holds the filter lock while sleeping.
InterfaceFacts::$monotonic += 29999;
verify(touch($pending) && flock($state, LOCK_EX | LOCK_NB));
$contender = $state;
$filterCountdown = 2;
$attempt = new InspectionAttempt();
$onSleep = static function () use ($state, $filter, $attempt) {
    verify(flock($filter, LOCK_EX | LOCK_NB) && flock($filter, LOCK_UN));
    if ($attempt->sleeps === 4) {
        verify(flock($state, LOCK_UN));
    }
};
$hint = $store->hint->get();
try {
    $tick(103, $attempt);
    verify(false);
} catch (StateBusy $error) {
    verify($attempt->acquisitionNs === 500000000 && $attempt->diagnostic($error, 1)
        === 'round=1 stage=inspect reason=StateBusy lockSleeps=10');
    verify($stamp() === '' && file_exists($pending) && $store->hint->get() === $hint);
}
verify(flock($state, LOCK_UN));

// Sustained contention still invalidates old stability evidence beyond 90 s.
InterfaceFacts::$monotonic += 30000;
verify($observe()['revision'] === $baseline['revision']);
++InterfaceFacts::$monotonic;
$view = $observe();
verify($view['revision'] !== $baseline['revision'] && $view['mappings'][0]['reasons'] === ['Stabilizing']);
verify($view['mappings'][0]['endpoints'][0]['runtime']['result'] === 'Match' && StaticAnchor::$writes === 1);
InterfaceFacts::$monotonic += 29999;
$tick(104, new InspectionAttempt());
verify($observe()['mappings'][0]['reasons'] === ['Stabilizing']);
InterfaceFacts::$monotonic += 60000;
$tick(105, new InspectionAttempt());
verify(!$observe()['mappings'][0]['reasons'] && StaticAnchor::$writes === 1 && !file_exists($pending));

// A prompt must re-read disable intent after waiting, not reopen the old mapping.
verify(touch($pending));
$filterCountdown = 2;
$onSleep = static function () use ($store, $state) {
    verify($store->requestDisable() && flock($state, LOCK_UN));
};
InspectionWorker::inspect($store, $pending, $worker, attempt: $attempt = new InspectionAttempt());
verify($attempt->sleeps === 1 && $stamp() === '105' && !$store->disabling());
verify($store->mappings()['emergencyDisabled'] && !StaticAnchor::$live && StaticAnchor::$writes === 2);

// An unregistered gateway can become registered while waiting for discovery.
$empty = simulatedStore("$dir/new");
$empty->initialize();
$contender = fopen("$dir/new.lock", 'r+e');
verify(touch($pending));
$filterCountdown = 2;
$onSleep = static function () use ($empty, $contender) {
    verify(flock($contender, LOCK_UN));
    $empty->enableAnchors('0');
};
InspectionWorker::inspect($empty, $pending, $worker, attempt: $attempt = new InspectionAttempt());
verify($attempt->sleeps === 1 && isset($empty->hint->get()['lastSuccessTick']) && !file_exists($pending));

// Delete a newly eligible declaration while rebind is waiting. Never load the stale plan.
$other = new MappingService($empty);
configure($empty, $other, ['maxMappings' => 4, 'maxEndpoints' => 4,
    'rules' => [['addressTypes' => ['Dynamic']] + rule()]]);
applyBatch($empty, $other, [$op]);
$other->inspectCycle();
InterfaceFacts::$monotonic += 60000;
verify(touch($pending));
$filterCountdown = 3;
$onSleep = static function () use ($empty, $other, $contender) {
    verify(flock($contender, LOCK_UN) && isset($empty->hint->get()['pendingInspection']));
    verify(applyBatch($empty, $other, [], ['m-a'])['results'][0]['outcome'] === 'Deleted');
};
InspectionWorker::inspect($empty, $pending, $worker, attempt: $attempt = new InspectionAttempt());
verify($attempt->sleeps === 1 && !$empty->mappings()['records'] && !StaticAnchor::$live && StaticAnchor::$writes === 2);
fclose($contender);
unlink("$dir/new.lock.stability");
unlink($empty->evidenceFile);
unlink("$dir/new.lock.hint");
unlink("$dir/new.lock");
unlink("$dir/new/state.sqlite");
rmdir("$dir/new");
