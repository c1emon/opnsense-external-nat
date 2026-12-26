<?php
namespace Clemon\ExternalNat;
require __DIR__ . '/../support/simulation.php';

function compareObservation(object $expected, array $actual): void
{
    verify(count($actual['mappings']) === count($expected->mappings));
    foreach ($expected->mappings as $i => $row) {
        $item = $actual['mappings'][$i];
        $endpoint = $item['endpoints'][0];
        verify($item['mapping']['mappingId'] === $row->mapping->mappingId && $row->phase === $item['phase']);
        verify($row->endpoints[0]->commit->result === $endpoint['commit']['result']);
        verify($row->endpoints[0]->runtime->result === $endpoint['runtime']['result']);
    }
}

$observe = fn() => $service->execute('observe', (object)[]);
$steps = example('autonomous-retry');
StaticAnchor::$failLoads = 1;
$reply = applyBatch($store, $service, $steps[0]->request->body->upsert);
verify($reply['results'][0]['reason'] === $steps[0]->response->body->results[0]->reason);
compareObservation($steps[1]->response->body, $observe());
$state = $store->mappings();
$failed = $state['records']['@m-a'];
$state['records']['@m-a']['retry']['due'] = time();
$store->locked(fn() => $store->saveMappings($state));
$service->execute('rebind', (object)[]);
compareObservation($steps[3]->response->body, $observe());
$current = $store->mappings()['records']['@m-a'];
verify($current['mappingVersion'] === $failed['mappingVersion'] && $current['endpointVersion'] > $failed['endpointVersion']);
applyBatch($store, $service, [], ['m-a']);
$steps = example('separate-repair');
configure($store, $service, ['rules' => [array_replace(rule(), ['externalPorts' => ['8443', '8444', '8445']])]]);
foreach ([0, 1] as $i) {
    $reply = applyBatch($store, $service, $steps[$i]->request->body->upsert);
    verify($reply['results'][0]['outcome'] === 'Accepted');
}
$b = $store->mappings()['records']['@m-b'];
unset(StaticAnchor::$live['@m-b']);
compareObservation($steps[3]->response->body, $observe());
$reply = applyBatch($store, $service, [], $steps[4]->request->body->delete);
verify(!StaticAnchor::$live && count($reply['results']) === 1 && $reply['results'][0]['mappingId'] === 'm-a');
$service->execute('rebind', (object)[]);
compareObservation($steps[6]->response->body, $observe());
verify($store->mappings()['records']['@m-b'] === $b);
$bad = example('apply-versions')[0]->request->body->upsert[2];
$bad->mapping->targetPort = 65536;
$reply = applyBatch($store, $service, [$bad], ['m-b']);
verify(array_column($reply['results'], 'outcome') === ['Deleted', 'Rejected']
    && $reply['results'][1]['reason'] === 'InvalidEntry' && !$store->mappings()['records']);
rejects(fn() => MappingRequest::decode('{"upsert":[{"mapping":{"metadata":{"owner":"a","o\\u0077ner":"b"}}}]}'));
echo "Controller retry and repair observations, mixed deletion and nested duplicate keys passed\n";
