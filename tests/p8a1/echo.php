<?php
// One listener per target in the disposable M4A.6 backend jail.
if (PHP_SAPI !== 'cli' || trim(shell_exec('sysctl -n security.jail.jailed')) !== '1'
    || !str_contains(shell_exec('ifconfig epair0b'), 'inet 10.92.0.40 ')
    || !is_file('/tmp/p8a1.receipts')) {
    exit(2);
}
$listeners = [];
foreach (range(30000, 30057) as $port) {
    $listeners[$port] = stream_socket_server("tcp://10.92.0.40:$port");
    if (!$listeners[$port]) {
        exit(1);
    }
}
while (true) {
    $read = $listeners;
    $write = $except = null;
    if (stream_select($read, $write, $except, null) === false) {
        exit(1);
    }
    foreach ($read as $port => $socket) {
        $client = stream_socket_accept($socket, 1);
        if (!$client) {
            continue;
        }
        stream_set_timeout($client, 3);
        $message = fgets($client, 18);
        if (is_string($message) && preg_match('/^[ -~]{15}\n$/D', $message)) {
            if (!file_put_contents('/tmp/p8a1.receipts', "TCP4 $port $message", FILE_APPEND | LOCK_EX)) {
                exit(1);
            }
            fwrite($client, $message);
        }
        fclose($client);
    }
}
