<?php
namespace Clemon\ExternalNat;

require __DIR__ . '/../support/simulation.php';

// The service is recreated across requests. SQLite persists; PF output is simulated.
$again = fn() => new MappingService(new StateStore($dir, "$dir.lock"));
$steps = example('static-tcp-udp');
[$tcp, $udp] = $steps[1]->request->body->upsert;
$rule = ['externalPorts' => ['56301'], 'targetPorts' => ['56301']] + rule();
configure($store, $service, ['rules' => [$rule], 'maxMappings' => 2, 'maxEndpoints' => 2]);
$byId = static function (array $results, string $field) {
    $indexed = array_column($results, $field, 'mappingId');
    verify(count($indexed) === count($results));
    ksort($indexed);
    return $indexed;
};
$check = function () use ($store, $again, $steps, $byId) {
    $body = clone $steps[0]->request->body;
    $body->expectedRevision = $store->snapshot()['revision'];
    $req = MappingRequest::parse('check', json_encode($body, JSON_THROW_ON_ERROR));
    return $byId($again()->execute('check', $req)['results'], 'decision');
};
verify($check() === ['m-tcp' => 'Allow', 'm-udp' => 'Deny']);
verify(applyBatch($store, $again(), [$udp])['results'][0]['reason'] === 'LocalDenied');
verify(!StaticAnchor::$writes && !$store->mappings()['records']);
configure($store, $again(), ['rules' => [['protocols' => ['TCP', 'UDP']] + $rule]]);
verify($check() === ['m-tcp' => 'Allow', 'm-udp' => 'Allow']);

$observe = function (int $count) use ($again, $store) {
    $view = $again()->execute('observe', (object)[]);
    verify(!$view['risks'] && $view['protection']['complete'] && !$view['protection']['incidents']);
    verify($view['coverage']['runtime'] && $view['coverage']['declarations'] && $view['coverage']['risks']);
    $records = $store->mappings()['records'];
    verify(StaticAllocation::usage($records) === ['mappings' => $count, 'endpoints' => $count]);
    verify(count($view['mappings']) === $count && count(StaticAnchor::$live) === $count);
    $identities = [];
    foreach ($view['mappings'] as $m) {
        $id = $m['mapping']['mappingId'];
        $protocol = $m['mapping']['protocol'];
        $ep = $m['endpoints'][0];
        verify($m['phase'] === 'Active' && !$m['deviations'] && $ep['runtime']['result'] === 'Match');
        verify($ep['commit']['result'] === 'Succeeded' && $ep['commit']['appliedAt'] !== null);
        $pf = StaticAnchor::$live['@' . $id];
        foreach (['rdrRules', 'filterRules'] as $key) {
            verify(count($pf[$key]) === 1 && str_contains($pf[$key][0], ' proto ' . strtolower($protocol) . ' '));
        }
        $identities[$id] = [$m['mappingVersion'], $m['baseRevision'], $ep['endpointVersion'], $ep['commit'], $pf];
    }
    return $identities;
};
$reply = applyBatch($store, $again(), [$tcp, $udp]);
verify($byId($reply['results'], 'outcome') === ['m-tcp' => 'Accepted', 'm-udp' => 'Accepted']);
$both = $observe(2);
$reply = applyBatch($store, $again(), $steps[3]->request->body->upsert);
verify($reply['results'][0]['reason'] === 'EntryConflict' && $observe(2) === $both);

// Discard the successful reply. Re-read before attempting a stale write.
$request = clone $steps[4]->request->body;
$request->expectedRevision = $store->snapshot()['revision'];
$again()->execute('apply', $request);
verify($observe(1) === ['m-tcp' => $both['m-tcp']]);
verify($again()->execute('apply', $request)['error']['code'] === 'RevisionConflict');
verify(applyBatch($store, $again(), [$udp])['results'][0]['outcome'] === 'Accepted');
$restored = $observe(2);
verify($restored['m-tcp'] === $both['m-tcp'] && $restored['m-udp'][0] !== $both['m-udp'][0]);
verify(applyBatch($store, $again(), [], ['m-tcp'])['results'][0]['outcome'] === 'Deleted');
verify($observe(1) === ['m-udp' => $restored['m-udp']]);
verify(applyBatch($store, $again(), [], ['m-udp'])['results'][0]['outcome'] === 'Deleted');
verify(!$observe(0));
