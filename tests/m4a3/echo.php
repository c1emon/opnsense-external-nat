<?php
// Only run in the temporary backend VNET. Echo one bounded experiment marker.
if (PHP_SAPI !== 'cli' || trim(shell_exec('sysctl -n security.jail.jailed')) !== '1'
    || !str_contains(shell_exec('ifconfig epair0b'), 'inet 10.92.0.40 ')
    || !str_contains(shell_exec('ifconfig epair0b'), 'inet6 3ffe:6e61:7403::40 ')
    || !in_array($argv[1] ?? '', ['tcp4', 'udp4', 'tcp6', 'udp6'], true)) {
    exit(2);
}
$tcp = str_starts_with($argv[1], 'tcp');
$ip = str_ends_with($argv[1], '4') ? '10.92.0.40' : '[3ffe:6e61:7403::40]';
$socket = stream_socket_server(substr($argv[1], 0, 3) . "://$ip:56301", $errno, $message,
    STREAM_SERVER_BIND | ($tcp ? STREAM_SERVER_LISTEN : 0));
if (!$socket) {
    exit(1);
}
while (true) {
    if ($tcp) {
        $client = stream_socket_accept($socket, -1);
        if (!$client) {
            continue;
        }
        stream_set_timeout($client, 3);
        $message = fgets($client, 18);
    } else {
        $message = stream_socket_recvfrom($socket, 17, 0, $peer);
    }
    if (is_string($message) && preg_match('/^[ -~]{15}\n$/D', $message)) {
        if (!file_put_contents('/tmp/m4a3.receipts', strtoupper($argv[1]) . ' ' . $message, FILE_APPEND | LOCK_EX)) {
            exit(1);
        }
        if ($tcp) {
            fwrite($client, $message);
        } else {
            stream_socket_sendto($socket, $message, 0, $peer);
        }
    }
    if ($tcp) {
        fclose($client);
    }
}
