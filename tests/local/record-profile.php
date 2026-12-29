<?php
namespace Clemon\ExternalNat;

// Simulate a release dropping UDP admission while the stored policy still parses.
final class StaticProfile
{
    public const PROTOCOLS = ['TCP'];
    public const FAMILIES = ['IPv4'];
    public const RULE_FIELDS = ['families' => ['IPv4'], 'modes' => ['DNAT'],
        'protocols' => ['TCP', 'UDP'], 'addressTypes' => ['Static']];
    public static bool $udp = true;

    public static function supports(array $entry): bool
    {
        return $entry['protocol'] === 'TCP' || self::$udp;
    }

    public static function authorized(array $rules): bool
    {
        return (bool)$rules;
    }

    public static function ruleKeys(array $rule): array
    {
        return array_map(static fn($protocol) => "IPv4/DNAT/$protocol/Static", $rule['protocols']);
    }

    public static function enabled(array $rule): bool
    {
        return $rule['enabled'];
    }

    public static function combinations(array $rules): array
    {
        return self::ruleKeys($rules[0]);
    }

    public static function profiles(array $enabled, array $verified): array
    {
        return array_map(static function ($tuple) {
            [$family, $mode, $protocol, $addressType] = explode('/', $tuple);
            return compact('family', 'mode', 'protocol', 'addressType') + ['multipleExternalEntries' => []];
        }, array_intersect($enabled, $verified));
    }
}

require __DIR__ . '/../support/simulation.php';

[$tcp, $udp] = example('static-tcp-udp')[1]->request->body->upsert;
configure($store, $service, ['rules' => [['externalPorts' => ['56301'], 'protocols' => ['TCP', 'UDP']] + rule()]]);
$reply = applyBatch($store, $service, [$tcp, $udp]);
verify(array_column($reply['results'], 'outcome') === ['Accepted', 'Accepted']);
$records = $store->mappings()['records'];
$tcpPair = StaticAnchor::$live['@m-tcp'];

$db = new \SQLite3("$dir/state.sqlite");
$db->enableExceptions(true);
StaticProfile::$udp = false;
$store = simulatedStore($dir);
$service = new MappingService($store);
$state = $store->mappings();
verify($records === $state['records']);
$row = $records['@m-udp'];
verify(StaticPolicy::denial((object)$row['entry'], $state) === 'UnsupportedProfile');
rejects(fn() => StaticAnchor::render([$row]));
$pf = StaticAnchor::read($records);
verify($pf['complete'] && $pf['live'] === $records && $pf['reports']['@m-udp']['conflict'] === 'Clear');

// Reject invalid network identity even when the key and attempt remain intact.
foreach ([['externalPort' => 0], ['targetPort' => '56301'], ['protocol' => 'SCTP'],
    ['targetAddress' => $row['entry']['externalAddress']], ['externalAddress' => '192.0.2.3'],
    ['targetAddress' => 'fd92::40'], ['family' => 'IPv6', 'externalAddress' => 'FD40::2', 'targetAddress' => 'fd92::40'],
    ['addressType' => 'Dynamic', 'externalAddress' => '']] as $change) {
    $bad = $change + $row['entry'];
    rejects(fn() => MappingDeclaration::fromStatic('@m-udp', ['entry' => $bad] + $row, $state));
}

$db->exec("CREATE TRIGGER outage BEFORE UPDATE ON gateway BEGIN SELECT RAISE(ABORT, 'outage'); END");
rejects(fn() => $store->locked(fn() => $store->saveMappings($state)));
verify($store->mappings() === $state);
$db->exec('DROP TRIGGER outage');
verify(applyBatch($store, $service, [], ['m-udp'])['results'][0]['outcome'] === 'Deleted');
configure($store, $service, ['maxEndpoints' => 3]);
verify($db->querySingle('PRAGMA user_version') === 11);
$db->close();
verify(StaticAnchor::$live === ['@m-tcp' => $tcpPair] && $store->mappings()['records'] === ['@m-tcp' => $records['@m-tcp']]);
verify(applyBatch($store, $service, [$udp])['results'][0]['reason'] === 'UnsupportedProfile');
verify(StaticAnchor::$live === ['@m-tcp' => $tcpPair]);
