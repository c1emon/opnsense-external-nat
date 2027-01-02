<?php
namespace Clemon\ExternalNat;

// Prepend only to the disposable CLI subprocess. Capture the plugin's syslog on a separate descriptor.
function syslog(int $level, string $message): bool
{
    static $log;
    $log ??= fopen('php://fd/3', 'w');
    return fwrite($log, $message . "\n") !== false;
}

function stream_get_contents(...$args): never
{
    if ($GLOBALS['argv'][1] === 'mappings') {
        trigger_error('private-fixture-warning', E_USER_WARNING);
    }
    throw new \LogicException('private-fixture-exception');
}
