<?php
namespace Clemon\ExternalNat;
// Same private guest account provider and pinned TLS as P4. Only Read is used.
require __DIR__ . '/../p4/https.php';
$worker = fopen('/var/run/external-nat.worker', 'c+');
verify($worker && flock($worker, LOCK_SH));
$routes = ['v1/status', 'v1/observe'];
$before = $store->mappings();
foreach ($routes as $route) {
    $reply = callApi('read', $route);
    verify($reply['revision'] === $before['revision'] && $reply['protection']['complete']);
}
$store->locked(function () use ($routes) {
    foreach ($routes as $route) {
        $reply = callApi('read', $route, null, 503);
        verify(array_key_exists('revision', $reply) && $reply['revision'] === null
            && $reply['error']['code'] === 'EvidenceIncomplete');
        echo "Locked $route HTTP 503 EvidenceIncomplete\n";
    }
    return [];
});
foreach ($routes as $route) {
    $reply = callApi('read', $route);
    verify($reply['revision'] === $before['revision'] && $reply['protection']['complete']);
}
verify($before === $store->mappings());
echo "Both reads HTTP 200 after release, state unchanged\n";
