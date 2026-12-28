<?php
namespace Clemon\ExternalNat;

require __DIR__ . '/../support/sharing.php';

foreach (['static-multiple-entries', 'static-sharing-profiles'] as $scenario) {
    $steps = example($scenario);
    sharedConfig($store, $service, $steps[0]->response->body);
    $before = $pairs = [];
    foreach (array_slice($steps, 1) as $step) {
        $request = $step->request;
        $expected = $step->response->body;
        if ($request->path === 'check') {
            $body = clone $request->body;
            $body->expectedRevision = $store->snapshot()['revision'];
            $reply = $service->execute('check', $body);
            verify(array_column($reply['results'], 'decision') === array_fill(0, count($body->candidates), 'Allow'));
        } elseif ($request->path === 'apply') {
            $reply = applyBatch($store, $service, $request->body->upsert, $request->body->delete);
            $results = array_column($reply['results'], null, 'mappingId');
            verify(!$reply['risks'] && count($results) === count($expected->results));
            foreach ($expected->results as $result) {
                $item = $results[$result->mappingId];
                verify($item['outcome'] === $result->outcome && $item['reason'] === $result->reason, $result->mappingId);
            }
            $state = $store->mappings();
            foreach ($state['records'] as $key => $row) {
                if (isset($before[$key])) {
                    verify($before[$key] === $row && ($pairs[$key] ?? null) === (StaticAnchor::$live[$key] ?? null));
                }
            }
            if ($service->needsRebind()) {
                verify($request->body->delete === ['m-c'] && !isset(StaticAnchor::$live['@m-d']));
                verify(!$service->execute('rebind', (object)[])['risks']);
                $new = $store->mappings()['records']['@m-d'];
                verify($new['mappingVersion'] === $before['@m-d']['mappingVersion']
                    && $new['endpointVersion'] > $reply['revision']);
            }
        } else {
            verify($request->path === 'observe');
            $view = $service->execute('observe', (object)[]);
            verify(!$view['risks'] && $view['coverage']['runtime'] && $view['coverage']['declarations']);
            $before = $store->mappings()['records'];
            $pairs = StaticAnchor::$live;
            verify(StaticAllocation::usage($before) === ['mappings' => count($expected->mappings), 'endpoints' => count($pairs)]);
            $mappings = [];
            foreach ($view['mappings'] as $row) {
                $mappings[$row['mapping']['mappingId']] = $row;
            }
            verify(count($mappings) === count($expected->mappings));
            foreach ($expected->mappings as $item) {
                $id = $item->mapping->mappingId;
                $row = $mappings[$id];
                verify($row['mapping'] == (array)$item->mapping && $row['phase'] === $item->phase);
                if (!$item->endpoints) {
                    verify(!$row['endpoints'] && $row['waiting'] === [(array)$item->waiting[0]] && !isset($pairs["@$id"]));
                } else {
                    verify($row['endpoints'][0]['runtime']['result'] === 'Match'
                        && $row['endpoints'][0]['commit']['result'] === 'Succeeded' && isset($pairs["@$id"]));
                }
            }
        }
    }
    verify(!$store->mappings()['records'] && !StaticAnchor::$live);
}
