<?php
// Replace configd only. The MVC end uses its production Unix socket, action and nonce checks.
namespace OPNsense\Core;

class Backend
{
    public static bool $mismatch = false;
    public static $child;

    public function configdStream(string $command)
    {
        [$module, $action, $nonce] = explode(' ', $command);
        if ($module !== 'external-nat' || !preg_match('/^[a-f0-9]{32}$/D', $nonce)) {
            throw new \RuntimeException();
        }
        $script = <<<'WORKER'
        [, $action, $nonce, $mismatch] = $argv;
        $socket = stream_socket_client("unix:///tmp/external-nat-$nonce/$action");
        stream_set_timeout($socket, 2);
        $raw = stream_get_contents($socket);
        $result = ['size' => strlen($raw)];
        if ($mismatch) {
            $action = 'commit';
        }
        fwrite($socket, json_encode(compact('action', 'nonce', 'result')));
        fclose($socket);
        WORKER;
        self::$child = proc_open([PHP_BINARY, '-r', $script, $action, $nonce, (int)self::$mismatch],
            [1 => ['pipe', 'w']], $pipes);
        return $pipes[1];
    }
}

namespace Clemon\ExternalNat;

use OPNsense\Core\Backend;

require __DIR__ . '/../support/common.php';
require __DIR__ . '/../../net/external-nat/src/opnsense/mvc/app/library/Clemon/ExternalNat/autoload.php';

foreach (['status' => '', 'mappings' => '{}', 'preflight' => str_repeat(' ', ManagementRequest::LIMIT)] as $action => $raw) {
    verify(MappingChannel::exchange($action, $raw) === ['size' => strlen($raw)]);
    verify(proc_close(Backend::$child) === 0);
}
Backend::$mismatch = true;
rejects(fn() => MappingChannel::exchange('status', ''));
verify(proc_close(Backend::$child) === 0);
rejects(fn() => MappingChannel::exchange('unknown', ''));
