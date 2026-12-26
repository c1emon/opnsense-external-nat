#!/usr/local/bin/php
<?php
// Disposable boot observer. No service calls, locks, retries or writes to plugin state.
namespace Clemon\ExternalNat;
if (PHP_SAPI !== 'cli' || !is_file('/root/m3-before.json')) {
    exit(1);
}
require '/usr/local/opnsense/mvc/app/library/Clemon/ExternalNat/autoload.php';
$s = (new StateStore())->mappings();
$r = $s['records']['@m-a'] ?? [];
$early = str_contains(__FILE__, '/early/');
$lines = [];
exec('/sbin/pfctl -a external-nat -Psn 2>/dev/null && /sbin/pfctl -a external-nat -Psr 2>/dev/null', $lines, $code);
$sample = [
    'time' => time(), 'revision' => $s['revision'], 'phase' => $r['phase'] ?? null,
    'result' => $r['result'] ?? null, 'retry' => $r['retry'] ?? null,
    'events' => count($s['incidents']), 'rules' => $code ? null : count($lines),
];
umask(0077);
file_put_contents($early ? '/root/m3-early' : '/root/m3-start', json_encode($sample, JSON_THROW_ON_ERROR) . "\n");
