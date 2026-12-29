<?php
namespace Clemon\ExternalNat;

require __DIR__ . '/../support/simulation.php';

$manage = new ManagementService($store);
$empty = $manage->execute('settings', '')['configuration'];
$raise = json_encode(['maxMappings' => 5] + $empty);
verify($manage->execute('preflight', $raise)['rebindRequired'] === false);
$committed = $manage->execute('commit', $raise);
verify($committed['committed'] && !$committed['rebindRequired'] && !isset($committed['recalculation']));
verify($committed['withdrawalCheck'] === 'NotRun');
StaticAnchor::$missingHooksAt = 1;
verify($service->recalculate()['error'] === 'EvidenceIncomplete');
$op = example('create-delete')[1]->request->body->upsert[0];
verify(applyBatch($store, $service, [$op])['results'][0]['outcome'] === 'Accepted');
$change = json_encode(['inspectionMinutes' => 5] + $manage->execute('settings', '')['configuration']);
$reads = 0;
StaticAnchor::$onRead = static function () use (&$reads) { ++$reads; };
verify($manage->execute('preflight', $change)['rebindRequired'] === false);
$changed = $manage->execute('commit', $change);
verify(!$reads && $changed['withdrawalCheck'] === 'NotRun' && !$changed['rebindRequired']);
StaticAnchor::$onRead = null;
$settings = $manage->execute('settings', '');
$before = $store->mappings();
verify($settings['configuration'] === StateStore::configuration($before)
    && $settings['usedMappings'] === 1 && $settings['usedEndpoints'] === 1);
$writes = StaticAnchor::$writes;
verify($manage->execute('verifyAnchors', '{}')['anchors'] === 'Verified');
verify(StaticAnchor::$writes === $writes);

$config = $settings['configuration'];
foreach (['inspectionMinutes', 'stabilitySeconds', 'sharing'] as $key) {
    $partial = $config;
    unset($partial[$key]);
    rejects(fn() => $manage->execute('commit', json_encode($partial)));
}
rejects(fn() => $manage->execute('commit', json_encode(['interface' => 'lan'] + $config)));
$draft = json_encode(['rules' => []] + $config);
$preview = $manage->execute('preflight', $draft);
verify($preview['affected'] === ['m-a'] && $preview['stopped'] === ['m-a']
    && $preview['withdrawals'] === ['m-a'] && $preview['rebindRequired'] === null);
verify($store->mappings() === $before && StaticAnchor::$writes === $writes);
StaticAnchor::$readable = false;
$result = $manage->execute('commit', $draft);
verify($result['withdrawalCheck'] === 'Unconfirmed');
verify($result['committed'] && $result['risks'] && $result['revision'] !== $config['revision']);
verify($store->mappings()['records']['@m-a']['phase'] === 'Stopped');
try {
    $manage->execute('commit', $draft);
    verify(false);
} catch (\DomainException $error) {
    verify($error->getMessage() === 'StaleRevision');
}

// A later confirmed commit can drain previously unresolved work even without new denials.
StaticAnchor::$readable = true;
$retry = json_encode($manage->execute('settings', '')['configuration']);
verify($manage->execute('preflight', $retry)['rebindRequired'] === null);
$resolved = $manage->execute('commit', $retry);
verify($resolved['withdrawalCheck'] === 'Checked' && !$resolved['risks'] && !StaticAnchor::$live);
