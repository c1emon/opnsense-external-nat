<?php
namespace Clemon\ExternalNat;
require __DIR__ . '/../support/common.php';
[$store, $service] = guest();
verify(trim(shell_exec('/usr/bin/id -u')) === '0');
$private = '/root/enat-accounts.php';
verify(!is_link($private) && fileperms($private) === 0100600 && fileowner($private) === 0);
require $private;
$credentials = disposableUsers();

function callApi(string $role, string $path, ?object $body = null, int $expected = 200): array
{
    global $credentials;
    $ch = curl_init("https://OPNsense.internal/api/external_nat/$path");
    curl_setopt_array($ch, [
        CURLOPT_RESOLVE => ['OPNsense.internal:443:127.0.0.1'], CURLOPT_PROXY => '',
        CURLOPT_CAINFO => '/usr/local/etc/lighttpd_webgui/cert.pem',
        CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_TIMEOUT => 70, CURLOPT_RETURNTRANSFER => true,
        CURLOPT_USERPWD => $credentials[$role], CURLOPT_HTTPHEADER => $body ? ['Accept: application/json', 'Content-Type: application/json'] : ['Accept: application/json'],
    ]);
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_THROW_ON_ERROR));
    }
    $raw = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    verify($code === $expected, "$path HTTP $code curl " . curl_errno($ch));
    if ($code === 403) {
        return [];
    }
    $data = json_decode($raw, true, 24, JSON_THROW_ON_ERROR);
    verify(is_array($data));
    return $data;
}
