<?php
namespace Clemon\ExternalNat;
require __DIR__ . '/common.php';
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
foreach (['create-delete', 'local-denial', 'lost-response'] as $name) {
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
            verify($reply['results'] === json_decode(json_encode($expected->results), true));
        } elseif ($req->path === 'apply') {
            verify(validVersions($body->expectedRevision, $revision, $reply['results']) && !$reply['risks']);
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
            verify($item['mappingVersion'] === ($want->mappingVersion === null ? null : $known));
        } else {
            verify($reply['coverage']['declarations'] && $reply['coverage']['runtime'] && $reply['coverage']['risks']
                && !$reply['risks'] && count($reply['mappings']) === count($expected->mappings));
            $size = count($reply['mappings']);
            $usage = callApi('read', 'status')['usage'];
            verify($usage === ['mappings' => $size, 'endpoints' => $size]);
            if ($size) {
                $row = $reply['mappings'][0];
                $known ??= $row['mappingVersion'];
                verify($row['baseRevision'] === $versions['10'] && $row['mappingVersion'] === $known
                    && $row['mapping']['mappingId'] === 'm-a' && $row['phase'] === 'Active');
                $ep = $row['endpoints'][0];
                verify($ep['runtime']['result'] === 'Match' && $ep['commit']['result'] === 'Succeeded');
                $identity = [$known, $ep['endpointVersion'], $ep['commit']['appliedAt']];
                verify(($last ?? $identity) === $identity);
                $last = $identity;
            }
        }
    }
    echo "$name passed\n";
}
clearLab($store, $service);
