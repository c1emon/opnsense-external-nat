<?php
// Invoked only via device.php after guest and fixture checks.
namespace Clemon\ExternalNat;
verify(isset($store, $service));
$observe = fn() => $service->execute('observe', (object)[]);
switch ($action) {
case 'revoke':
    verify($live());
    verify(configure($store, $service, ['rules' => []])['affected'] === ['m-a'] && $empty());
    break;
case 'grant':
    verify($row['phase'] === 'Stopped' && $row['reason'] === 'LocalDenied' && !$state['rules']);
    configure($store, $service, ['rules' => json_decode(file_get_contents('/mnt/wan.json'), true)['rules']]);
    $service->inspectCycle();
    verify($row === $store->mappings()['records']['@m-a'] && $empty());
    break;
case 'event':
    verify($row['phase'] === 'Stopped' && $row['reason'] === 'PortViolation' && $empty() && count($state['incidents']) === 1);
    break;
case 'resume':
    verify(!$rows && $empty());
    $before = json_decode(file_get_contents($path), true, 32, JSON_THROW_ON_ERROR);
    $events = StateStore::publicIncidents($before['incidents']);
    verify(count($events) === 1 && $observe()['protection']['incidents'] === $events);
    $body = (object)['expectedRevision' => $state['revision'], 'eventId' => $events[0]['eventId']];
    $service->execute('resume', $body);
    verify(!$observe()['protection']['incidents'] && $empty());
    $after = $store->mappings();
    verify(isset($service->execute('resume', $body)['error']));
    $body->expectedRevision = $after['revision'];
    verify($service->execute('resume', $body)['outcome'] === 'Rejected' && $store->mappings() === $after);
    break;
case 'busy':
    $store->locked(function () use ($store) {
        rejects(fn() => Snapshot::local($store));
        rejects(fn() => (new MappingService($store))->execute('observe', (object)[]));
        return [];
    });
    verify($state === $store->mappings());
    break;
default:
    exit(2);
}
