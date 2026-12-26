<?php
namespace Clemon\ExternalNat;
require __DIR__ . '/../support/common.php';
[$store, $service] = guest();
verify(trim(shell_exec('/usr/bin/id -u')) === '0');
$private = '/root/enat-accounts.php';
verify(!is_link($private) && fileperms($private) === 0100600 && fileowner($private) === 0);
require $private;
$credentials = disposableUsers();

function callApi(string $role, string $path, ?object $body = null, int $expected = 200): array
{
    global $credentials;
    $ch = curl_init("https://OPNsense.internal/api/external_nat/v1/$path");
    curl_setopt_array($ch, [
        CURLOPT_RESOLVE => ['OPNsense.internal:443:127.0.0.1'], CURLOPT_PROXY => '',
        CURLOPT_CAINFO => '/usr/local/etc/lighttpd_webgui/cert.pem',
        CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_TIMEOUT => 70, CURLOPT_RETURNTRANSFER => true,
        CURLOPT_USERPWD => $credentials[$role], CURLOPT_HTTPHEADER => $body ? ['Accept: application/json', 'Content-Type: application/json'] : ['Accept: application/json'],
    ]);
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_THROW_ON_ERROR));
    }
    $raw = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    verify($code === $expected, "$path HTTP $code curl " . curl_errno($ch));
    if ($code === 403) {
        return [];
    }
    $data = json_decode($raw, true, 24, JSON_THROW_ON_ERROR);
    verify($data['apiVersion'] === 'v1' && is_string($data['revision']));
    return $data;
}

$read = callApi('read', 'capabilities');
$write = callApi('write', 'capabilities');
verify($write['compatibility'] === 'Unsupported' && $read['permissions'] === ['Read']
    && $write['permissions'] === ['Read', 'Write'] && !$read['profiles']);
callApi('read', 'apply', example('create-delete')[1]->request->body, 403);
verify(callApi('read', 'interfaces', (object)[])['interfaces'] === []);
callApi('read', 'interfaces', (object)['queries' => [['interface' => 'wan', 'family' => 'IPv4']]], 403);
echo "HTTPS TLS, ACL and empty scope passed\n";
if (getenv('ENAT_SMOKE')) {
    exit;
}
configure($store, $service, ['rules' => [rule()], 'maxMappings' => 2, 'maxEndpoints' => 1]);
verify(count(callApi('read', 'capabilities')['profiles']) === 1);
verify(count(callApi('read', 'interfaces', (object)[])['interfaces'][0]['addresses']) === 2);
function verifyCheck(array $results, array $expected): void
{
    $byId = [];
    foreach ($results as $item) {
        verify(is_string($item['mappingId']) && !isset($byId[$item['mappingId']]));
        $byId[$item['mappingId']] = $item;
    }
    verify(count($byId) === count($expected));
    foreach ($expected as $want) {
        $item = $byId[$want->mappingId];
        verify($item['decision'] === $want->decision && array_key_exists('reason', $item)
            && $item['reason'] === $want->reason);
    }
}

function verifyEmpty(StateStore $store): void
{
    $store->locked(static function ($lock) use ($store): array {
        verify(stream_get_contents($lock, 1, 0) === '' && !$store->mappings()['records']
            && PfObservation::emptyAnchor(RuntimeReader::pf(...)));
        return [];
    });
}

$association = example('check-association')[0];
$before = $store->mappings();
$association->request->body->expectedRevision = $before['revision'];
$check = callApi('read', 'check', $association->request->body);
verifyCheck($check['results'], $association->response->body->results);
verify($check['revision'] === $before['revision'] && $store->mappings() === $before);
echo "check-association passed\n";
foreach (['create-delete', 'local-denial', 'lost-response'] as $name) {
    verifyEmpty($store);
    $before = $store->mappings();
    $versions = ['10' => callApi('read', 'status')['revision']];
    $known = $last = null;
    foreach (example($name) as $step) {
        $req = $step->request;
        $expected = $step->response->body;
        $body = $req->body ?? null;
        if (isset($body->expectedRevision)) {
            $body->expectedRevision = $versions[$body->expectedRevision];
        }
        $reply = callApi($req->path === 'apply' ? 'write' : 'read', $req->path, $body, $step->response->status);
        if ($name === 'local-denial') {
            verify($store->mappings() === $before);
            verifyEmpty($store);
        }
        if ($step->discardResponse ?? false) {
            unset($reply);
            continue;
        }
        $revision = $reply['revision'];
        verify(($versions[$expected->revision] ?? $revision) === $revision);
        $versions[$expected->revision] = $revision;
        if ($step->response->status === 409) {
            verify($reply['error']['code'] === 'RevisionConflict');
        } elseif ($req->path === 'check') {
            verifyCheck($reply['results'], $expected->results);
            $candidate = (array)$body->candidates[0];
        } elseif ($req->path === 'apply') {
            verify(validVersions($body->expectedRevision, $revision, $reply['results']) && $reply['risks'] === []);
            $item = $reply['results'][0];
            $want = $expected->results[0];
            verify(count($reply['results']) === 1 && $item['operation'] === $want->operation
                && $item['mappingId'] === $want->mappingId && $item['outcome'] === $want->outcome && $item['reason'] === $want->reason);
            sort($want->effects);
            sort($item['effects']);
            verify($item['effects'] === $want->effects);
            if ($item['outcome'] === 'Accepted') {
                $known = $item['mappingVersion'];
            }
            verify(array_key_exists('mappingVersion', $item)
                && $item['mappingVersion'] === ($want->mappingVersion === null ? null : $known));
            if ($item['outcome'] === 'Deleted') {
                verify($revision > $body->expectedRevision && $store->snapshot()['revision'] === $revision);
                verifyEmpty($store);
            }
        } else {
            verify($reply['coverage']['declarations'] && $reply['coverage']['runtime'] && $reply['coverage']['risks']
                && $reply['risks'] === [] && count($reply['mappings']) === count($expected->mappings));
            $size = count($reply['mappings']);
            $usage = callApi('read', 'status')['usage'];
            verify($usage === ['mappings' => $size, 'endpoints' => $size]);
            if ($size) {
                $row = $reply['mappings'][0];
                $known ??= $row['mappingVersion'];
                verify($row['baseRevision'] === $versions['10'] && $row['mappingVersion'] === $known
                    && $row['mapping']['mappingId'] === 'm-a' && $row['phase'] === 'Active');
                $mapping = $row['mapping'];
                ksort($mapping);
                ksort($candidate);
                verify($mapping === $candidate && count($row['endpoints']) === 1 && $row['deviations'] === []);
                $ep = $row['endpoints'][0];
                verify($ep['address'] === $candidate['externalAddress'] && $known > $row['baseRevision']
                    && $ep['endpointVersion'] >= $known && $ep['endpointVersion'] <= $revision
                    && is_string($ep['commit']['appliedAt']) && strtotime($ep['commit']['appliedAt']) !== false);
                $records = $store->mappings()['records'];
                $pf = StaticAnchor::read($records);
                $saved = $records['@m-a'];
                ksort($saved['entry']);
                verify($pf['complete'] && array_keys($pf['live']) === ['@m-a'] && $saved['entry'] === $candidate
                    && $saved['baseRevision'] === $row['baseRevision'] && $saved['mappingVersion'] === $known
                    && $saved['endpointVersion'] === $ep['endpointVersion']
                    && $saved['appliedAt'] === $ep['commit']['appliedAt']);
                verify($ep['runtime']['result'] === 'Match' && $ep['commit']['result'] === 'Succeeded');
                $identity = [$known, $ep['endpointVersion'], $ep['commit']['appliedAt']];
                verify(($last ?? $identity) === $identity);
                $last = $identity;
            }
        }
    }
    verifyEmpty($store);
    echo "$name passed revisions=" . implode(',', $versions) . "\n";
}
clearLab($store, $service);
