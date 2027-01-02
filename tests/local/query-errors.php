<?php
namespace Clemon\ExternalNat;

require __DIR__ . '/../support/simulation.php';

function expectFailure(string $code, callable $work): void
{
    try {
        $work();
    } catch (\Throwable $error) {
        verify(QueryDiagnostics::reason($error) === $code, $code);
        return;
    }
    verify(false, "Expected $code");
}

$read = fn() => $store->locked(fn() => $store->operationState());
$before = $read();
$store->locked(static function () use ($read) {
    expectFailure('StateBusy', $read);
    return [];
});
expectFailure('StorageUnavailable', fn() => (new StateStore($dir, $dir))->locked(fn() => []));
verify(QueryDiagnostics::reason(new \RuntimeException('State operation unavailable', 5)) === 'EvidenceIncomplete');
$filter = fopen(simulatedFilterFile(), 're');
verify(flock($filter, LOCK_EX | LOCK_NB));
expectFailure('FilterBusy', fn() => $store->firewallLocked(fn() => []));
fclose($filter);
expectFailure('FilterUnavailable', fn() => FilterLock::acquire($dir));
foreach (['{', '{"orphans":"bad"}', '{"incidents":[{}]}'] as $raw) {
    file_put_contents("$dir.lock", $raw);
    expectFailure('StateInvalid', fn() => $store->locked(StateStore::markers(...)));
}
$rollback = ['rollbackId' => str_repeat('a', 32), 'audit' => str_repeat('b', 64)];
file_put_contents("$dir.lock", json_encode(['rollback' => $rollback]));
verify($store->locked(StateStore::markers(...)) === ['rollback' => $rollback]);
foreach ([true, null, [], ['audit' => $rollback['audit']], ['audit' => 1] + $rollback,
    ['audit' => str_repeat('a', 63)] + $rollback, ['rollbackId' => str_repeat('g', 32)] + $rollback,
    $rollback + ['emergencyDisabled' => false]] as $invalid) {
    $raw = json_encode(['rollback' => $invalid], JSON_THROW_ON_ERROR);
    file_put_contents("$dir.lock", $raw);
    expectFailure('StateInvalid', fn() => ManagementStatus::console($store));
    expectFailure('StateInvalid', $service->inspectCycle(...));
    verify(file_get_contents("$dir.lock") === $raw && $read() === $before);
}
file_put_contents("$dir.lock", '');

// A reserved writer allows a reader. EXCLUSIVE blocks SQLite even with the operation lock free.
$db = new \SQLite3("$dir/state.sqlite", SQLITE3_OPEN_READWRITE);
$db->enableExceptions(true);
$db->exec('BEGIN IMMEDIATE');
verify($read() === $before);
$db->exec('ROLLBACK');
$db->exec('BEGIN EXCLUSIVE');
expectFailure('StorageBusy', $read);
$db->exec('ROLLBACK');
verify($read() === $before);
$db->exec("UPDATE protection SET incidents='{'");
expectFailure('StateInvalid', $read);
expectFailure('StateInvalid', $store->recoverStorage(...));
expectFailure('StateInvalid', $store->snapshot(...));
$db->exec("UPDATE protection SET incidents='{\"aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa\":{\"reason\":\"PortViolation\",\"items\":\"x\"}}'");
expectFailure('StateInvalid', $read);
foreach (['status' => '', 'mappings' => '{}'] as $action => $raw) {
    verify(ManagementRequest::execute($store, $action, $raw)['error'] === ['status' => 503, 'code' => 'StateInvalid']);
}
verify(ManagementRequest::execute($store, 'mappings', '{')['error']['status'] === 400);
$db->close();
chmod("$dir/state.sqlite", 0644);
expectFailure('StorageUnavailable', $read);
chmod("$dir/state.sqlite", 0600);
file_put_contents("$dir/state.sqlite", str_repeat('invalid', 512));
expectFailure('StateInvalid', $read);
