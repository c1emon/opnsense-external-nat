<?php
namespace Clemon\ExternalNat;

require __DIR__ . '/../support/simulation.php';

$manage = new ManagementService($store);
$op = example('create-delete')[1]->request->body->upsert[0];
verify(applyBatch($store, $service, [$op])['results'][0]['outcome'] === 'Accepted');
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
    && $preview['withdrawals'] === ['m-a'] && $preview['rebindRequired']);
verify($store->mappings() === $before && StaticAnchor::$writes === $writes);
StaticAnchor::$readable = false;
$result = $manage->execute('commit', $draft);
verify($result['committed'] && $result['risks'] && $result['revision'] !== $config['revision']);
verify($store->mappings()['records']['@m-a']['phase'] === 'Stopped');
try {
    $manage->execute('commit', $draft);
    verify(false);
} catch (\DomainException $error) {
    verify($error->getMessage() === 'StaleRevision');
}
