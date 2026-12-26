<?php
namespace Clemon\ExternalNat;
require __DIR__ . '/../support/common.php';
[$store, $service] = guest();
$worker = fopen('/var/run/external-nat.worker', 'c+');
verify($worker && flock($worker, LOCK_SH));

// Fail only the two independent reads after the actual retirement COMMIT.
function fileperms(string $path): int|false
{
    global $faults;
    if (!empty($faults) && str_ends_with($path, '/state.sqlite')) {
        $db = new \SQLite3($path, SQLITE3_OPEN_READONLY);
        $retired = $db->querySingle('SELECT retiring FROM protection');
        $db->close();
        if ($retired) {
            --$faults;
            return false;
        }
    }
    return \fileperms($path);
}

configure($store, $service, ['rules' => [rule()], 'maxMappings' => 1, 'maxEndpoints' => 0]);
applyBatch($store, $service, [example('create-delete')[1]->request->body->upsert[0]]);
$before = $store->mappings();
verify($before['records']['@m-a']['reason'] === 'CapacityExceeded');
$db = new \SQLite3('/usr/local/var/external-nat/state.sqlite');
$rules = $db->querySingle('SELECT rules FROM authorization');
try {
    verify($db->exec("UPDATE authorization SET rules='broken'"));
    $view = $service->execute('observe', (object)[]);
    verify($view['changeToken'] === null && $view['mappings'][0]['reasons'] === ['EvidenceIncomplete']);
} finally {
    verify($db->exec("UPDATE authorization SET rules='" . \SQLite3::escapeString($rules) . "'"));
    $db->close();
}
verify($store->mappings() === $before);
configure($store, $service, ['maxEndpoints' => 1]);
$service->inspectCycle();
$state = $store->mappings();
verify(StaticAnchor::read($state['records'])['live'] === $state['records']);
echo "Guest policy fault preserved waiting state and independent allocation matched PF\n";
$faults = 2;
$body = json_encode(['expectedRevision' => $state['revision'], 'confirmRetire' => true]);
rejects(fn() => $service->maintenance('retire', $body));
verify(!$faults && $store->mappings()['retiring'] && PfObservation::emptyAnchor(RuntimeReader::pf(...)));
$service->inspectCycle();
clearLab($store, $service);
verify($store->mappings()['retiring']);
echo "Guest confirmed immediate PF withdrawal despite two failed retirement reads\n";
