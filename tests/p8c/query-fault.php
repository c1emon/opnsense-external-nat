<?php
namespace Clemon\ExternalNat;

// Prepend only to the disposable CLI subprocess. Capture the plugin's syslog on a separate descriptor.
function syslog(int $level, string $message): bool
{
    static $log;
    $log ??= fopen('php://fd/3', 'w');
    return fwrite($log, $message . "\n") !== false;
}

if (basename($argv[0]) === 'admin.php') {
    function stream_get_contents(...$args): never
    {
        if ($GLOBALS['argv'][1] === 'mappings') {
            trigger_error('private-fixture-warning', E_USER_WARNING);
        }
        throw new \LogicException('private-fixture-exception');
    }
} else {
    // Simulate an interrupted prompt or a new notification during a successful first round.
    function unlink(string $path): bool
    {
        static $round = 0;
        if ($path !== InspectionWorker::PENDING) {
            return \unlink($path);
        }
        ++$round;
        $scenario = getenv('PROMPT_FAULT');
        // Report prompt attempts separately from plugin logs, including a recovered failure.
        file_put_contents('php://fd/4', (string)$round);
        if (($scenario === 'recover' && $round === 1) || ($scenario === 'coalesce' && $round === 2)) {
            throw new \RuntimeException('private-fixture-exception');
        }
        return \unlink($path) && ($scenario !== 'coalesce' || \touch($path));
    }
}
