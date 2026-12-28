<?php
// Disposable 5h and 6e only. Controller exclusively owns the declarations.
namespace Clemon\ExternalNat;

require __DIR__ . '/../support/common.php';
require __DIR__ . '/lb-policy.php';

const OUT = '/root/m4a5-lb';
const ACCOUNT = 'm4a5lb';
const RIGHTS = ['page-external-nat-read', 'page-external-nat-write'];

function certificates(string $dir): array
{
    // Generate both keys in memory. Only the leaf key enters the disposable WebGUI configuration.
    $config = "$dir/extensions.cnf";
    verify(file_put_contents($config, <<<'CNF'
[req]
distinguished_name=dn
[dn]
[ca]
basicConstraints=critical,CA:TRUE,pathlen:0
keyUsage=critical,keyCertSign,cRLSign
subjectKeyIdentifier=hash
[server]
basicConstraints=critical,CA:FALSE
keyUsage=critical,digitalSignature,keyEncipherment
extendedKeyUsage=serverAuth
subjectAltName=DNS:opnsense.internal
authorityKeyIdentifier=keyid
CNF
    ) > 0);
    $options = ['config' => $config, 'digest_alg' => 'sha256', 'private_key_type' => OPENSSL_KEYTYPE_RSA,
        'private_key_bits' => 2048];
    $issuer = null;
    $caRequest = openssl_csr_new(['commonName' => 'M4A5 disposable CA'], $issuer, $options);
    $ca = openssl_csr_sign($caRequest, null, $issuer, 3, ['x509_extensions' => 'ca'] + $options, 1);
    $key = null;
    $request = openssl_csr_new(['commonName' => 'opnsense.internal'], $key, $options);
    $leaf = openssl_csr_sign($request, $ca, $issuer, 2, ['x509_extensions' => 'server'] + $options, 2);
    verify(unlink($config) && openssl_x509_export($ca, $bundle) && openssl_x509_export($leaf, $crt)
        && openssl_pkey_export($key, $prv) && openssl_x509_check_private_key($leaf, $key)
        && openssl_x509_verify($leaf, openssl_pkey_get_public($ca)) === 1);
    return [$bundle, $crt, $prv];
}

function main(string $action, string $scenario): void
{
    $profiles = match ($scenario) {
        'combined' => 1, 'firewall' => 6, 'dynamic' => 4,
    };
    verify(PHP_SAPI === 'cli' && in_array($action, ['setup', 'clear'], true)
        && getenv('ENAT_DISPOSABLE_LAB') === '1' && trim(shell_exec('id -u')) === '0'
        && trim(shell_exec('pkg query %v opnsense')) === '26.7'
        && trim(shell_exec('pkg query %v os-external-nat')) === '0.10.0');
    [$store, $service] = guest();
    $state = $store->mappings();
    verify($state['registerAnchors'] && $state['interface'] === 'wan' && !$state['retiring']
        && !$state['incidents'] && !$state['orphans'] && DeviceCapabilities::full(DeviceCapabilities::build()));
    foreach ([0, 1, 2] as $i) {
        $nic = shell_exec("ifconfig vtnet$i");
        verify(str_contains($nic, "ether 52:54:00:00:77:0$i"));
    }
    $cfg = \OPNsense\Core\Config::getInstance();
    $cfg->lock();
    $xml = $cfg->object();
    verify((string)$xml->interfaces->lan->if === 'vtnet0' && (string)$xml->interfaces->lan->ipaddr === '192.168.1.1'
        && (string)$xml->system->webgui->protocol === 'https' && !$xml->xpath('/opnsense/interfaces/*[if="vtnet2"]'));
    $wan = $xml->interfaces->wan;
    if ($scenario === 'dynamic') {
        verify((string)$wan->if === 'pppoe0' && (string)$xml->ppps->ppp->ports === 'vtnet1');
    } else {
        verify((string)$wan->if === 'vtnet1' && (string)$wan->ipaddr === '10.40.0.2'
            && (string)$wan->ipaddrv6 === 'fd40::2' && !isset($xml->ppps->ppp));
    }
    $users = new \OPNsense\Auth\User();
    $user = $users->getUserByName(ACCOUNT);
    if ($action === 'clear') {
        verify($user && $users->getUserPrivs(ACCOUNT) === RIGHTS && $users->user->del($user->getAttribute('uuid')));
        verify($users->serializeToConfig());
        $cfg->save('M4A.5 remove temporary API account');
        verify(!(new \OPNsense\Auth\User())->getUserByName(ACCOUNT));
        foreach (['api', 'ca.crt'] as $file) {
            if (file_exists(OUT . "/$file")) {
                verify(unlink(OUT . "/$file"));
            }
        }
        $policy = ['rules' => [], 'sharing' => [], 'maxMappings' => 0, 'maxEndpoints' => 0];
    } else {
        verify(!$user && !$state['rules'] && !$state['sharing'] && !$state['maxMappings'] && !$state['maxEndpoints']
            && !preg_match('/\binet6? (?!fe80:)/', $nic) && !file_exists(OUT)
            && trim(shell_exec('sysctl -n net.inet.ip.forwarding')) === '1'
            && trim(shell_exec('sysctl -n net.inet6.ip6.forwarding')) === '1');
        $policy = $scenario === 'dynamic' ? lbPolicy() : staticLBPolicy($scenario);
        $mask = umask(0077);
        verify(mkdir(OUT, 0700));
        [$ca, $crt, $prv] = certificates(OUT);
        umask($mask);
        $user = $users->user->add();
        $user->name = ACCOUNT;
        $user->password = $users->generatePasswordHash(bin2hex(random_bytes(32)));
        $user->priv = implode(',', RIGHTS);
        $pair = $user->apikeys->add();
        verify($users->serializeToConfig());
        $cert = $cfg->object()->addChild('cert');
        $cert->refid = bin2hex(random_bytes(7));
        $cert->descr = 'M4A5 temporary WebGUI';
        $cert->crt = base64_encode($crt);
        $cert->prv = base64_encode($prv);
        $cfg->object()->system->webgui->{'ssl-certref'} = (string)$cert->refid;
        $cfg->save('M4A.5 isolated WebGUI and API account');
        $users = new \OPNsense\Auth\User();
        $saved = $users->getApiKeySecret($pair['key']);
        verify($users->getUserPrivs(ACCOUNT) === RIGHTS && $saved['name'] === ACCOUNT
            && password_verify($pair['secret'], $saved['secret']));
        $commands = ['ifconfig vtnet2 inet 10.51.0.2/24 up', 'route add -host 10.92.0.40 10.51.0.1'];
        if ($scenario === 'combined') {
            $commands[] = 'ifconfig vtnet1 inet 10.40.0.3/32 alias';
        } else {
            $commands[] = 'ifconfig vtnet2 inet6 -ifdisabled';
            $commands[] = 'ifconfig vtnet2 inet6 fd51::2/64 alias';
            $commands[] = $scenario === 'dynamic' ? 'route add -inet6 -host fd88:92::40 fd51::1'
                : 'route add -inet6 -host 3ffe:6e61:7403::40 fd51::1';
        }
        foreach ($commands as $command) {
            exec($command, $lines, $code);
            verify($code === 0, $command);
        }
        umask(0077);
        $api = $pair['key'] . ':' . $pair['secret'];
        verify(file_put_contents(OUT . '/ca.crt', $ca) === strlen($ca)
            && file_put_contents(OUT . '/api', $api) === strlen($api));
        umask($mask);
        echo 'CA file SHA256 ', hash('sha256', $ca), "\nLeaf SHA256 ", openssl_x509_fingerprint($crt, 'sha256'), "\n";
    }
    $result = configure($store, $service, $policy);
    $cap = Snapshot::capabilities(Snapshot::local($store));
    verify(count($cap['profiles']) === ($action === 'setup' ? $profiles : 0));
    echo 'revision ', $result['revision'], ' profiles ', count($cap['profiles']), "\n";
}

try {
    verify(PHP_SAPI === "cli" && getenv("ENAT_DISPOSABLE_LAB") === "1" && trim(shell_exec("hostname")) === "OPNsense.internal");
    require_once "config.inc";
    if (defined(__NAMESPACE__ . '\\M4A6_LB')) {
        verify($argc === 3);
        main($argv[1], $argv[2]);
    } else {
        main($argc === 2 ? $argv[1] : '', 'dynamic');
    }
} catch (\Throwable $e) {
    // Never send exception arguments, config, private keys or API values to the serial log.
    fwrite(STDERR, basename($e->getFile()) . ':' . $e->getLine() . ' ' . get_class($e)
        . ($e instanceof \RuntimeException && preg_match('/^lb\.php:[0-9]+ /', $e->getMessage()) ? ' ' . $e->getMessage() : '') . "\n");
    exit(1);
}
