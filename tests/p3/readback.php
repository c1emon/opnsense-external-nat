<?php
namespace Clemon\ExternalNat;

// Fail a real post-COMMIT open at the storage permission boundary, without production failpoints.
function fileperms(string $path): int|false
{
    global $failReads, $targetRevision;
    if (!empty($failReads) && str_ends_with($path, '/state.sqlite')) {
        $db = new \SQLite3($path, SQLITE3_OPEN_READONLY);
        $revision = $db->querySingle('SELECT revision FROM gateway');
        $db->close();
        if ($revision === $targetRevision) {
            --$failReads;
            return false;
        }
    }
    return \fileperms($path);
}

require __DIR__ . '/../support/simulation.php';
$op = example('create-delete')[1]->request->body->upsert[0];
foreach ([[2, 1], [3, 1], [3, 2]] as [$offset, $count]) {
    $base = $store->snapshot()['revision'];
    $targetRevision = (int)$base + $offset;
    $failReads = $count;
    $raw = json_encode(['expectedRevision' => $base, 'upsert' => [$op], 'delete' => []], JSON_THROW_ON_ERROR);
    $reply = $service->execute('apply', MappingRequest::parse('apply', $raw));
    verify($failReads === 0 && $reply['results'][0]['outcome'] === 'Accepted');
    if ($count === 2) {
        verify($reply['revision'] === null && $reply['risks'] !== []);
    }
    $row = $store->mappings()['records']['@m-a'];
    verify($row['result'] === 'Succeeded' && !$row['confirming'] && $row['phase'] === 'Active');
    verify(array_keys(StaticAnchor::$live) === ['@m-a'] && StaticAnchor::$live['@m-a']['endpointVersion'] === $row['endpointVersion']);
    $service->execute('recover', (object)[]);
    verify($store->mappings()['records']['@m-a'] === $row);
    applyBatch($store, $service, [], ['m-a']);
}
echo "Lost success and release readbacks retained confirmed history\n";
