<?php
namespace Clemon\ExternalNat;

require __DIR__ . '/../support/simulation.php';

$service->inspectCycle();
$state = $store->mappings();
$hint = $store->hint;
$original = $hint->get();
verify($original['ready'] && is_string($original['token']) && !$original['failure']);

// Keep the old inode open so a redundant replacement cannot reuse its number.
$path = $dir . '.lock.hint';
$file = fopen($path, 'r');
$service->execute('recover', (object)[]);
clearstatcache(true, $path);
verify(fileinode($path) === fstat($file)['ino']);
fclose($file);

$store->locked(static function () use ($hint, $original, $path, $state): array {
    $hint->set(['checkedAt' => '2000-01-01T00:00:00Z'] + $original);
    touch($path . '.new');
    verify($hint->token($state['revision']) === null);
    verify($hint->sample($state['revision'], 'device', ['vtnet2']) === null);
    verify($hint->token($state['revision']) === null);
    return [];
});
$service->inspectCycle();
$after = $hint->get();
verify($after['checkedAt'] !== '2000-01-01T00:00:00Z' && !$after['failure']);
verify(!file_exists($path . '.new') && is_string($after['token']) && $after['token'] !== $original['token']);
verify($store->mappings() === $state && !StaticAnchor::$writes);
