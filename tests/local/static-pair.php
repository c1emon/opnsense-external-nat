<?php
namespace Clemon\ExternalNat;

require __DIR__ . '/../support/common.php';
classes(__DIR__ . '/../../net/external-nat/src/opnsense/mvc/app/library/Clemon/ExternalNat');

$steps = example('static-tcp-udp');
foreach ($steps as $step) {
    $request = $step->request;
    if ($request->method === 'POST') {
        MappingRequest::parse($request->path, json_encode($request->body, JSON_THROW_ON_ERROR));
    }
}
[$tcp, $udp] = $steps[1]->request->body->upsert;
$rival = $steps[3]->request->body->upsert[0];
$keys = static fn($op) => MappingIdentity::reservations((array)$op->mapping);
verify($tcp->mapping->protocol === 'TCP' && $udp->mapping->protocol === 'UDP');
verify(!array_intersect($keys($tcp), $keys($udp)));
verify($rival->mapping->mappingId !== $udp->mapping->mappingId && $keys($udp) === $keys($rival));
verify($steps[3]->response->body->results[0]->reason === 'EntryConflict');
verify($steps[4]->request->body->delete === [$udp->mapping->mappingId]);
verify($steps[5]->response->body->mappings == [$steps[2]->response->body->mappings[0]]);
verify($steps[6]->request->body->delete === [$tcp->mapping->mappingId]);
verify(!$steps[7]->response->body->mappings);
