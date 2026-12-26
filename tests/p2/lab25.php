<?php
namespace Clemon\ExternalNat;
require __DIR__ . '/../support/common.php';
[$store, $service] = guest();
$sample = example('create-delete');
$first = $sample[1]->request->body->upsert[0];
$other = example('check-association')[0]->request->body->candidates[2];
$second = (object)['intent' => 'Create', 'mapping' => $other];

function console(string $action): array
{
    $output = shell_exec('/usr/local/bin/php /usr/local/opnsense/scripts/external-nat/admin.php ' . escapeshellarg($action));
    return json_decode($output, true, 24, JSON_THROW_ON_ERROR);
}

// As in M1.4, selectively fail the independent read after a successful attempt COMMIT.
function fileperms($path)
{
    global $failures, $deleting;
    if ($failures > 0 && str_ends_with($path, 'state.sqlite')) {
        $db = new \SQLite3($path, SQLITE3_OPEN_READONLY);
        $raw = $db->querySingle($deleting ? "SELECT payload FROM declarations WHERE mapping_id='m-a'"
            : "SELECT payload FROM attempts WHERE mapping_id='m-a'");
        $db->close();
        if ($raw && ($deleting ? json_decode($raw)->phase === 'Deleting' : json_decode($raw)->result === 'Succeeded')) {
            --$failures;
            throw new \RuntimeException('Unconfirmed final save');
        }
    }
    return \fileperms($path);
}

$deleting = false;
$failures = 0;
configure($store, $service, ['rules' => [rule()], 'maxMappings' => 2, 'maxEndpoints' => 2]);
verify(console('status')['usage'] === ['mappings' => 0, 'endpoints' => 0]);
applyBatch($store, $service, [$first, $second]);
$before = $store->mappings();
verify(console('status')['usage'] === ['mappings' => 2, 'endpoints' => 2]);
$store->locked(function ($lock) use ($before) {
    StaticAnchor::load(['@m-a' => $before['records']['@m-a']], $lock);
    return [];
});
$view = console('mappings');
verify($before === $store->mappings() && !$view['risks'] && $view['coverage']['runtime']
    && $view['mappings'][1]['endpoints'][0]['runtime']['result'] === 'Missing');
verify(applyBatch($store, $service, [], ['m-a'])['results'][0]['outcome'] === 'Deleted');
verify(PfObservation::emptyAnchor(RuntimeReader::pf(...)) && $store->mappings()['records']['@m-c'] === $before['records']['@m-c']);
applyBatch($store, $service, [], ['m-c']);
foreach ([1, 2, 3] as $n) {
    $failures = $n;
    $reply = applyBatch($store, $service, [$first]);
    $item = $reply['results'][0];
    verify(!$failures && $item['outcome'] === 'Accepted' && $item['mappingVersion'] !== null);
    verify(in_array('RecoveryBlocked', $item['effects'], true) === ($n === 2));
    verify(in_array('WithdrawalVerified', $item['effects'], true) === ($n > 1));
    if ($n === 3) {
        $current = $store->mappings();
        verify($reply['risks'] && console('mappings')['risks'] && $current === $store->mappings());
    }
    $row = $service->execute('observe', (object)[])['mappings'][0];
    verify($row['phase'] === ($n === 1 ? 'Active' : 'Stopped') && $row['endpoints'][0]['commit']['appliedAt'] !== null
        && $row['endpoints'][0]['runtime']['result'] === ($n === 1 ? 'Match' : 'Missing'));
    verify(console('status')['usage'] === ['mappings' => 1, 'endpoints' => (int)($n === 1)]);
    applyBatch($store, $service, [], ['m-a']);
}
applyBatch($store, $service, [$first, $second]);
$deleting = true;
$failures = 2;
$unconfirmed = applyBatch($store, $service, [], ['m-a']);
verify(!$failures && $unconfirmed['results'][0]['outcome'] === 'Unknown' && $unconfirmed['risks']);
$remaining = $store->mappings()['records'];
verify($remaining['@m-a']['phase'] === 'Deleting' && array_keys(StaticAnchor::read($remaining)['live']) === ['@m-c']);
clearLab($store, $service);
// An independent deviation discovered while the delete commit cannot be read back.
configure($store, $service, ['rules' => [rule()], 'maxMappings' => 2, 'maxEndpoints' => 2]);
applyBatch($store, $service, [$first, $second]);
$changed = $store->mappings()['records'];
$changed['@m-c']['entry']['targetAddress'] = '10.50.0.11';
$store->locked(function ($lock) use ($changed) {
    StaticAnchor::load($changed, $lock);
    return [];
});
$failures = 2;
$reply = applyBatch($store, $service, [], ['m-a']);
verify(!$failures && $reply['results'][0]['outcome'] === 'Unknown' && $reply['risks']
    && PfObservation::emptyAnchor(RuntimeReader::pf(...)));
$service->execute('observe', (object)[]);
$peer = $store->mappings()['records']['@m-c'];
verify($peer['phase'] === 'Stopped' && $peer['deviations'][0]['targetAddress'] === '10.50.0.11'
    && $peer['deviations'][0]['withdrawal'] === 'Verified');
clearLab($store, $service);
echo "P2.5 usage, read-only inspection, independent removal and post-commit failures passed\n";
