<?php
namespace Clemon\ExternalNat;

// Shared by the simulation and the installed guest service.
$op = example('create-delete')[1]->request->body->upsert[0];
$op->mapping->metadata = (object)['owner' => 'demo', 'description' => '初始'];
$base = $store->snapshot()['revision'];
$sent = json_encode(['expectedRevision' => $base, 'upsert' => [$op], 'delete' => []]);
$service->execute('apply', MappingRequest::parse('apply', $sent)); // lost reply
$view = $service->execute('observe', (object)[]);
$first = $view['mappings'][0];
verify($first['baseRevision'] === $base && $first['endpoints'][0]['runtime']['result'] === 'Match');
verify($service->execute('apply', MappingRequest::parse('apply', $sent))['error']['code'] === 'RevisionConflict');
$initial = $store->mappings()['records']['@m-a'];
verify(applyBatch($store, $service, [$op])['revision'] === $view['revision']);
$op->mapping->metadata = (object)['owner' => 'changed'];
verify(applyBatch($store, $service, [$op])['results'][0]['outcome'] === 'Rejected');
$op->intent = 'Update';
$answer = applyBatch($store, $service, [$op]);
verify($answer['results'][0]['effects'] === ['MetadataSaved', 'RevisionAdvanced']);
$initial['entry']['metadata'] = ['owner' => 'changed'];
verify($initial === $store->mappings()['records']['@m-a']);
unset($op->mapping->metadata);
verify(applyBatch($store, $service, [$op])['revision'] === $answer['revision']);
$op->mapping->targetPort = 999;
verify(applyBatch($store, $service, [$op])['results'][0]['reason'] === 'IdMismatch');
$op->mapping->targetPort = 443;
$op->mapping->metadata = (object)[];
verify(applyBatch($store, $service, [$op])['results'][0]['outcome'] === 'Updated');
unset($initial['entry']['metadata']);
verify($initial === $store->mappings()['records']['@m-a']);
