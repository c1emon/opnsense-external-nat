<?php
namespace Clemon\ExternalNat;

require __DIR__ . '/../support/simulation.php';

$path = "$dir/access";
$access = new GatewayAccess($path);
verify($access->last() === null);
$access->record();
verify($access->last() !== null && filesize($path) === 0);
touch($path, time() + 600);
verify($access->last() === null);
unlink($path);
symlink("$dir/state.sqlite", $path);
$access->record();
verify($access->last() === null);
unlink($path);
$service->inspectCycle();
$hint = $store->hint->get();
verify($hint['lastSuccess'] === $hint['checkedAt']);
StaticAnchor::$readable = false;
rejects(fn() => $service->inspectCycle());
$after = $store->hint->get();
verify($after['failure'] && $after['lastSuccess'] === $hint['lastSuccess']);
